<?php

namespace App\Services;

use App\Models\Documentation;
use App\Models\EntityRelation;
use App\Models\Relation;
use App\Models\Scope;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * 把文章來源節列的外部來源（`ArticleCitationExtractor`）建成文件，再用 `references` 從文章連過去。
 * 由文章匯入（`ArticleSourceService`）在新增、更新文章時呼叫，後台新增文章或改了內文時也呼叫
 * （`DocumentationController`），跟寫文章在同一個 transaction；已經在站上的文章用 `articles:sync-citations` 回填。
 *
 * 每個網址對到一筆文件（單頁；不建網站那一層），依序找：
 * 1. `citation_key` 相同的文件，含已軟刪除的。已軟刪除的不復活也不另建（鍵有唯一索引），只回警告、不連。
 * 2. `citation_key` 是 NULL、`url` 正規化之後跟這個鍵相同的文件（例如同步建的官方文件站、後台手建的文件）。
 *    共用這一筆，但不改它的任何欄位，也不補上 `citation_key`：它不是引文流程建的。
 *    同時對上好幾筆時用 id 最小的那筆。
 * 3. 都沒有就新建一筆：分類是 `document`（GitHub 程式庫首頁 `github.com/<owner>/<repo>` 是 `repository`），
 *    標題用來源節的說明（沒有說明就用網址），`url` 存原網址，`citation_key` 存去重鍵。
 *    同時有另一個請求建了同一個鍵時會撞唯一索引：新建包在 savepoint 裡，撞到就回到 savepoint 重查，
 *    外層的 transaction 照常可用（PostgreSQL 一個語句失敗後，沒回到 savepoint 的話整個 transaction 都不能用）。
 * 既有文件的標題與 `url` 一律不改：第一次建立時定下，之後在後台改。
 * 去重鍵超過 255 字（`citation_key` 是 varchar(255)）的不建，記 log 並回警告。
 *
 * 邊（`entity_relations`，`entity_type = documentation`）只看（文章, 文件, 述詞）在不在，不分文章的版本：
 * 這次清單上有、還沒有邊的補上；這篇文章用 `references`（或沿改用解析後是它的舊述詞）連出去、
 * 這次清單上沒有的刪掉（`entity_relations` 沒有軟刪除）。被引用的文件不刪，就算已經沒有文章引用它。
 * 補邊時同一篇文章的另一次同步搶先建了同一條邊，一樣撞唯一索引：包在 savepoint 裡，撞到就重查、當成已經有了。
 * 跟 `ArticleAboutLinker` 只增不刪不同：文件對文件的引用邊目前只有這裡會寫，來源節就是唯一的依據。
 *
 * 發布狀態：引文流程建的文件（`citation_key` 有值）至少有一篇已發布、沒刪除的文章引用它才是已發布，否則是草稿，
 * 只被草稿文章引用的來源不會出現在公開的讀取端點上。這次邊有變動或仍在清單上的文件都重算一次；
 * 文章本身發布、取消發布、刪除、還原時，由 `Documentation` 的 model 事件呼叫 `refreshCitedBy()` 重算它引用的文件。
 * 共用的既有文件（`citation_key` 是 NULL）不重算，維持原本的狀態。
 */
final class ArticleCitationLinker
{
    /** 文章連到被引用文件的述詞。 */
    public const PREDICATE = 'references';

    /** `documentations.citation_key` 與 `title` 的長度上限（varchar(255)）。 */
    public const MAX_LENGTH = 255;

    /**
     * GitHub 網址第一段是這些時不是某個帳號的程式庫（`github.com/features/actions` 這類站內頁面）。
     * 只列常見的；漏掉的會被當成程式庫，分類可以在後台改。
     */
    private const GITHUB_RESERVED = [
        'about', 'apps', 'codespaces', 'collections', 'contact', 'customer-stories', 'enterprise', 'events',
        'explore', 'features', 'issues', 'login', 'marketplace', 'new', 'notifications', 'orgs', 'organizations',
        'pricing', 'pulls', 'readme', 'resources', 'search', 'security', 'settings', 'signup', 'site',
        'solutions', 'sponsors', 'team', 'topics', 'trending', 'users',
    ];

    /** @var array<string, int>|null `citation_key` 是 NULL 的文件，以 `url` 的去重鍵為鍵，值是文件 id */
    private ?array $unkeyed = null;

    /** @var array<string, int> 分類名稱 => id */
    private array $scopeIds = [];

    public function __construct(private readonly ArticleCitationExtractor $extractor = new ArticleCitationExtractor) {}

    /**
     * @param  int  $firstLine  內文第一行在原稿的行號，警告的行號用原稿的
     * @return list<array{code: string, message: string, line: int|null}> 警告；沒有問題就是空的
     */
    public function sync(Documentation $article, int $firstLine = 1): array
    {
        $this->unkeyed = null;
        $warnings = [];

        // 述詞已棄用、有改用對象時改用改用對象（同 ArticleAboutLinker）；找不到就整篇不動，連刪除也不做
        $relation = Relation::resolveByName(self::PREDICATE);
        if ($relation === null) {
            return [self::warning('citation_predicate_missing', '找不到述詞「'.self::PREDICATE.'」，來源節沒有建立任何連結。', null)];
        }
        if ($relation->isDeprecated()) {
            return [self::warning('citation_predicate_deprecated', "述詞「{$relation->name}」已棄用，而且沒有可用的改用對象，來源節沒有建立任何連結。", null)];
        }
        $relationIds = Relation::idsResolvingTo($relation->id);

        $wanted = [];
        $created = 0;
        foreach ($this->extractor->extract((string) $article->body) as $citation) {
            $line = $firstLine + $citation['line'] - 1;

            if (mb_strlen($citation['key']) > self::MAX_LENGTH) {
                // 不記網址本身：只要找得到是哪篇文章的哪一行
                Log::warning('文章引文：網址的去重鍵超過長度上限，沒有建立文件。', [
                    'documentation_id' => $article->id,
                    'line' => $line,
                    'key_length' => mb_strlen($citation['key']),
                ]);
                $warnings[] = self::warning('citation_key_too_long', '來源節的網址太長（正規化後超過 '.self::MAX_LENGTH.' 字），沒有建立連結。', $line);

                continue;
            }

            [$document, $isNew] = $this->resolve($citation);
            $created += $isNew ? 1 : 0;

            if ($document->trashed()) {
                $warnings[] = self::warning('citation_document_deleted', '來源節的網址對到的文件已在站上刪除，沒有建立連結。', $line);
            } elseif ($document->id !== $article->id) {
                $wanted[$document->id] = true;
            }
        }

        $existing = EntityRelation::where('entity_type', 'documentation')
            ->where('subject_id', $article->id)
            ->whereIn('relation_id', $relationIds)
            ->pluck('object_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->all();

        $attach = array_values(array_diff(array_keys($wanted), $existing));
        $detach = array_values(array_diff($existing, array_keys($wanted)));

        $attached = 0;
        foreach ($attach as $documentId) {
            $attached += $this->attach($article->id, $documentId, $relation->id) ? 1 : 0;
        }
        if ($detach !== []) {
            EntityRelation::where('entity_type', 'documentation')
                ->where('subject_id', $article->id)
                ->whereIn('relation_id', $relationIds)
                ->whereIn('object_id', $detach)
                ->delete();
        }

        $this->refreshStatuses([...array_keys($wanted), ...$detach], $relationIds);

        if ($attached > 0 || $detach !== [] || $created > 0) {
            // entity_relations 沒有 model 事件的稽核紀錄，這裡記筆數，不記網址與標題
            Log::info('文章引文：已同步。', [
                'documentation_id' => $article->id,
                'created_documents' => $created,
                'attached' => $attached,
                'detached' => count($detach),
            ]);
        }

        return $warnings;
    }

    /**
     * 重算這篇文章用引用述詞連過去的文件的發布狀態，邊不動。文章發布、取消發布、刪除、還原之後呼叫
     * （`Documentation` 的 model 事件），規則跟 `sync()` 一樣（`refreshStatuses()`）。
     *
     * 沒有連出去的邊就直接結束，不查述詞：每次改任何文件的發布狀態都會走到這裡，大多數文件沒有引用邊。
     * 述詞已棄用也照樣重算（邊還在，狀態要對）；找不到述詞時不動，跟 `sync()` 一樣。
     */
    public function refreshCitedBy(Documentation $article): void
    {
        $edges = EntityRelation::where('entity_type', 'documentation')
            ->where('subject_id', $article->id)
            ->get(['object_id', 'relation_id']);
        if ($edges->isEmpty()) {
            return;
        }

        $relation = Relation::resolveByName(self::PREDICATE);
        if ($relation === null) {
            return;
        }
        $relationIds = Relation::idsResolvingTo($relation->id);

        $documentIds = $edges
            ->filter(fn (EntityRelation $edge) => in_array((int) $edge->relation_id, $relationIds, true))
            ->map(fn (EntityRelation $edge) => (int) $edge->object_id)
            ->unique()
            ->values()
            ->all();

        $this->refreshStatuses($documentIds, $relationIds);
    }

    /**
     * 補一條引用邊。同一篇文章的另一次同步（例如後台存檔跟匯入同時進來）搶先建了同一條邊時會撞唯一索引：
     * 包在 savepoint 裡，撞到只退回這一步再重查，外層的 transaction 照常可用（理由同 `resolve()` 新建文件那段）。
     *
     * @return bool 這次有沒有新建；重查到別人建的那條是 false
     */
    private function attach(int $articleId, int $documentId, int $relationId): bool
    {
        $edge = [
            'entity_type' => 'documentation',
            'subject_id' => $articleId,
            'object_id' => $documentId,
            'relation_id' => $relationId,
        ];

        try {
            DB::transaction(fn () => EntityRelation::create($edge));
        } catch (UniqueConstraintViolationException $e) {
            if (! EntityRelation::where($edge)->exists()) {
                // 不讓它以原本的型別往外丟：匯入把這個型別當成「同一篇文章剛被匯入過」，訊息會誤導人
                throw new LogicException('建立引用邊時撞到唯一索引，但重查不到同一條邊。', previous: $e);
            }

            return false;
        }

        return true;
    }

    /**
     * 引用的網址對到哪一筆文件，順序見類別說明。
     *
     * @param  array{url: string, key: string, label: string|null}  $citation
     * @return array{0: Documentation, 1: bool} 文件、是不是這次新建的
     */
    private function resolve(array $citation): array
    {
        $keyed = Documentation::withTrashed()->where('citation_key', $citation['key'])->first();
        if ($keyed !== null) {
            return [$keyed, false];
        }

        $this->unkeyed ??= $this->unkeyedDocuments();
        if (isset($this->unkeyed[$citation['key']])) {
            $shared = Documentation::find($this->unkeyed[$citation['key']]);
            if ($shared !== null) {
                return [$shared, false];
            }
        }

        $document = new Documentation;
        // citation_key 不在 $fillable：只有這裡寫，用 forceFill
        $document->forceFill([
            'type' => $this->scopeId($this->isRepository($citation['key']) ? 'repository' : 'document'),
            'title' => mb_substr($citation['label'] ?? $citation['url'], 0, self::MAX_LENGTH),
            'url' => $citation['url'],
            'status' => Documentation::STATUS_DRAFT,
            'citation_key' => $citation['key'],
        ]);

        try {
            // 巢狀 transaction 是 savepoint：撞到唯一索引時只退回這一步，外層的匯入還能繼續
            DB::transaction(fn () => $document->save());
        } catch (UniqueConstraintViolationException $e) {
            $winner = Documentation::withTrashed()->where('citation_key', $citation['key'])->first();
            if ($winner === null) {
                // 不讓它以原本的型別往外丟：匯入把這個型別當成「同一篇文章剛被匯入過」，訊息會誤導人
                throw new LogicException('建立被引用的文件時撞到唯一索引，但重查不到同一個去重鍵的文件。', previous: $e);
            }

            return [$winner, false];
        }

        return [$document, true];
    }

    /**
     * `citation_key` 是 NULL、有 `url` 的文件（不含已刪除的），以 `url` 的去重鍵為鍵；同一個鍵留 id 最小的。
     * 在 PHP 裡正規化：規則（拿掉 www、結尾斜線、utm 參數）寫不成兩種資料庫通用的 SQL。
     * 這種文件是手建或同步建的，筆數少（官方文件站這類），整份撈出來沒有問題。
     *
     * @return array<string, int>
     */
    private function unkeyedDocuments(): array
    {
        $byKey = [];
        foreach (Documentation::whereNull('citation_key')->whereNotNull('url')->orderBy('id')->get(['id', 'url']) as $document) {
            $key = $this->extractor->keyFor((string) $document->url);
            if ($key !== null && ! isset($byKey[$key])) {
                $byKey[$key] = (int) $document->id;
            }
        }

        return $byKey;
    }

    /** GitHub 程式庫的首頁：`github.com/<owner>/<repo>`，後面沒有其他路徑與查詢字串。 */
    private function isRepository(string $key): bool
    {
        return preg_match('~^github\.com/([^/?]+)/[^/?]+$~', $key, $match) === 1
            && ! in_array(strtolower($match[1]), self::GITHUB_RESERVED, true);
    }

    private function scopeId(string $name): int
    {
        // 分類是預設資料（ScopeSeeder），找不到代表部署的 seed 沒跑，整批匯入失敗比建出分類錯的文件好
        return $this->scopeIds[$name] ??= (int) (Scope::where('name', $name)->orderBy('id')->value('id')
            ?? throw new LogicException("找不到分類「{$name}」，沒辦法建立被引用的文件。"));
    }

    /**
     * 重算引文流程建的文件的發布狀態：至少一篇已發布、沒刪除的文章用引用述詞連過來才是已發布。
     *
     * @param  list<int>  $documentIds
     * @param  list<int>  $relationIds  引用述詞，以及沿改用解析後是它的舊述詞
     */
    private function refreshStatuses(array $documentIds, array $relationIds): void
    {
        if ($documentIds === []) {
            return;
        }

        $published = EntityRelation::query()
            ->where('entity_type', 'documentation')
            ->whereIn('relation_id', $relationIds)
            ->whereIn('object_id', $documentIds)
            ->whereExists(fn ($query) => $query->selectRaw('1')
                ->from('documentations as citing')
                ->whereColumn('citing.id', 'entity_relations.subject_id')
                ->where('citing.status', Documentation::STATUS_PUBLISHED)
                ->whereNull('citing.deleted_at'))
            ->pluck('object_id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        $documents = Documentation::whereIn('id', array_unique($documentIds))->whereNotNull('citation_key')->get();
        foreach ($documents as $document) {
            $status = $published->has($document->id) ? Documentation::STATUS_PUBLISHED : Documentation::STATUS_DRAFT;
            if ($document->status === null || (int) $document->status !== $status) {
                // 用 save()，後台稽核紀錄（AdminAudit）才記得到
                $document->status = $status;
                $document->save();
            }
        }
    }

    /** @return array{code: string, message: string, line: int|null} */
    private static function warning(string $code, string $message, ?int $line): array
    {
        return ['code' => $code, 'message' => $message, 'line' => $line];
    }
}
