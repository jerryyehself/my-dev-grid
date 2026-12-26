<?php

namespace App\Services;

use App\Models\Documentation;
use App\Models\DocumentationImplementationLink;
use App\Models\EntityRelation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * 把文章來源節列的外部來源（`ArticleCitationExtractor`）建成文件，再從文章連過去。
 * 由文章匯入（`ArticleSourceService`）在新增、更新文章時呼叫，後台新增文章或改了內文時也呼叫
 * （`DocumentationWriter`），跟寫文章在同一個 transaction；已經在站上的文章用 `articles:sync-citations` 回填。
 *
 * 引用邊放在哪裡看文章的存法，規則兩種都一樣：
 * - 存成作品的文章：`documentation_implementation`，述詞 `documentReferencedBy`（這張表的主詞固定是文件）。
 * - 還存成文件的文章：`entity_relations`（`entity_type = documentation`），述詞 `references`，文章是主詞。
 *
 * 每個網址對到一筆文件（單頁；不建網站那一層），依序找：
 * 1. `citation_key` 相同的文件，含已軟刪除的。已軟刪除的不復活也不另建（鍵有唯一索引），只回警告、不連。
 * 2. `citation_key` 是 NULL、`url` 正規化之後跟這個鍵相同的文件（例如同步建的官方文件站、後台手建的文件）。
 *    共用這一筆，但不改它的任何欄位，也不補上 `citation_key`：它不是引文流程建的。
 *    同時對上好幾筆時用 id 最小的那筆。
 * 3. 都沒有就新建一筆：分類是 `document`（GitHub 程式庫首頁 `github.com/<owner>/<repo>` 是 `repository`），
 *    `url` 存原網址，`citation_key` 存去重鍵。標題是那一頁的官方標題，依序取：
 *    作者在來源節指定的（連結的 title，寫法見 `ArticleCitationExtractor`）、建立前抓到的（`prefetchTitles()`，
 *    呼叫端在開 transaction 之前抓）、來源節的說明、網址本身。說明是作者自由寫的連結文字，不是那一頁的標題，只當備案。
 *    同時有另一個請求建了同一個鍵時會撞唯一索引：新建包在 savepoint 裡，撞到就回到 savepoint 重查，
 *    外層的 transaction 照常可用（PostgreSQL 一個語句失敗後，沒回到 savepoint 的話整個 transaction 都不能用）。
 * 既有文件的 `url` 一律不改，標題只在作者指定時改：引文流程建的文件（`citation_key` 有值）換成指定的標題
 * （好幾篇文章指定不同的標題時，最後同步的那篇算數）；共用的既有文件不改，回警告 `citation_title_not_applied`。
 * 既有文件不重抓標題（每次匯入都抓會拖慢匯入），要重抓用 `articles:sync-citations --refresh-titles`（`refreshTitles()`）。
 * 抓標題不在寫入的 transaction 裡：匯入、後台、回填指令都先 `prefetchTitles()` 再開 transaction 呼叫 `sync()`
 * （回填指令的 `--dry-run` 例外：整批包在一個要回滾的 transaction 裡）。抓不到不影響匯入。
 * 去重鍵超過 255 字（`citation_key` 是 varchar(255)）的不建，記 log 並回警告。
 *
 * 邊只看（文章, 文件, 述詞）在不在，不分文章的版本：這次清單上有、還沒有邊的補上；這篇文章用引用述詞
 * （或沿改用解析後是它的舊述詞）連出去、這次清單上沒有的刪掉（連結表沒有軟刪除）。
 * 被引用的文件不刪，就算已經沒有文章引用它。
 * 補邊時同一篇文章的另一次同步搶先建了同一條邊，一樣撞唯一索引：包在 savepoint 裡，撞到就重查、當成已經有了。
 * 跟 `ArticleAboutLinker` 只增不刪不同：引用邊只有這裡會寫，來源節就是唯一的依據。
 *
 * 發布狀態：引文流程建的文件（`citation_key` 有值）至少有一篇已發布、沒刪除的文章引用它才是已發布，否則是草稿，
 * 只被草稿文章引用的來源不會出現在公開的讀取端點上。兩種存法的文章都算，不管是從哪一種觸發重算的。
 * 這次邊有變動或仍在清單上的文件都重算一次；
 * 文章本身發布、取消發布、刪除、還原時，由 `Documentation`、`Implementation` 的 model 事件重算它引用的文件；
 * 還存成文件的文章，分類從 `post` 改成別的時，`Documentation` 的事件呼叫 `unlinkAll()` 刪掉它的引用邊再重算（不是文章就不算引用）。
 * 共用的既有文件（`citation_key` 是 NULL）不重算，維持原本的狀態。
 */
final class ArticleCitationLinker
{
    /** 文章連到被引用文件的述詞，文章還存成文件時用。 */
    public const PREDICATE = 'references';

    /** 同一件事，文章存成作品時用；主詞是被引用的文件。 */
    public const WORK_PREDICATE = 'documentReferencedBy';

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

    /**
     * 兩個都給預設值：容器在沒有綁定時直接用預設值（不是 null），測試綁一個假的就會用假的。
     * model 事件自己 `new` 一個，只重算狀態，不會呼叫抓標題。
     */
    public function __construct(
        private readonly ArticleCitationExtractor $extractor = new ArticleCitationExtractor,
        private readonly CitationTitleFetcher $titles = new CitationTitleFetcher,
    ) {}

    /**
     * 這裡不連網：新建文件的官方標題由呼叫端在開 transaction 之前用 `prefetchTitles()` 抓好傳進來，
     * 不拿著資料庫的鎖等被引用的網站。沒傳（或那個網址不在裡面）就用說明或網址。
     *
     * @param  int  $firstLine  內文第一行在原稿的行號，警告的行號用原稿的
     * @param  array<string, string>  $titles  網址 => 那一頁的官方標題（`prefetchTitles()` 的結果）
     * @return list<array{code: string, message: string, line: int|null}> 警告；沒有問題就是空的
     */
    public function sync(Documentation|Implementation $article, int $firstLine = 1, array $titles = []): array
    {
        $this->unkeyed = null;
        $warnings = [];

        // 述詞已棄用、有改用對象時改用改用對象（同 ArticleAboutLinker）；找不到就整篇不動，連刪除也不做
        $predicate = $article instanceof Implementation ? self::WORK_PREDICATE : self::PREDICATE;
        $relation = Relation::resolveByName($predicate);
        if ($relation === null) {
            return [self::warning('citation_predicate_missing', "找不到述詞「{$predicate}」，來源節沒有建立任何連結。", null)];
        }
        if ($relation->isDeprecated()) {
            return [self::warning('citation_predicate_deprecated', "述詞「{$relation->name}」已棄用，而且沒有可用的改用對象，來源節沒有建立任何連結。", null)];
        }
        $relationIds = Relation::idsResolvingTo($relation->id);

        $citations = $this->extractor->extract((string) $article->articleFields()->body);

        $found = [];
        foreach ($citations as $i => $citation) {
            if (mb_strlen($citation['key']) <= self::MAX_LENGTH) {
                $found[$i] = $this->find($citation);
            }
        }

        $wanted = [];
        $created = 0;
        $retitled = 0;
        foreach ($citations as $i => $citation) {
            $line = $firstLine + $citation['line'] - 1;

            if (! array_key_exists($i, $found)) {
                // 不記網址本身：只要找得到是哪篇文章的哪一行
                Log::warning('文章引文：網址的去重鍵超過長度上限，沒有建立文件。', [
                    NomenRecorder::articleContext($article).'_id' => $article->id,
                    'line' => $line,
                    'key_length' => mb_strlen($citation['key']),
                ]);
                $warnings[] = self::warning('citation_key_too_long', '來源節的網址太長（正規化後超過 '.self::MAX_LENGTH.' 字），沒有建立連結。', $line);

                continue;
            }

            if ($found[$i] === null) {
                [$document, $isNew] = $this->create($citation, $citation['title'] ?? $titles[$citation['url']] ?? $citation['label'] ?? $citation['url']);
                $created += $isNew ? 1 : 0;
            } else {
                [$document, $isNew] = [$found[$i], false];
            }

            if ($document->trashed()) {
                $warnings[] = self::warning('citation_document_deleted', '來源節的網址對到的文件已在站上刪除，沒有建立連結。', $line);

                continue;
            }
            if (! $isNew && $citation['title'] !== null) {
                if ($document->citation_key === null) {
                    $warnings[] = self::warning('citation_title_not_applied', '來源節指定的標題沒有套用：這個網址對到站上原有的文件（不是引文建立的），標題請在後台改。', $line);
                } elseif ($this->retitle($document, $citation['title'])) {
                    $retitled++;
                }
            }
            // 作品的 id 跟文件的 id 是兩套編號，相同時不是同一筆
            if ($article instanceof Implementation || $document->id !== $article->id) {
                $wanted[$document->id] = true;
            }
        }

        $existing = self::citedIds($article, $relationIds);

        $attach = array_values(array_diff(array_keys($wanted), $existing));
        $detach = array_values(array_diff($existing, array_keys($wanted)));

        $attached = 0;
        foreach ($attach as $documentId) {
            $attached += $this->attach($article, $documentId, $relation->id) ? 1 : 0;
        }
        if ($detach !== []) {
            self::edges($article)
                ->whereIn('relation_id', $relationIds)
                ->whereIn(self::citedColumn($article), $detach)
                ->delete();
        }

        $this->refreshDocuments([...array_keys($wanted), ...$detach]);

        if ($attached > 0 || $detach !== [] || $created > 0 || $retitled > 0) {
            // 引用邊沒有 model 事件的稽核紀錄，這裡記筆數，不記網址與標題
            Log::info('文章引文：已同步。', [
                NomenRecorder::articleContext($article).'_id' => $article->id,
                'created_documents' => $created,
                'retitled_documents' => $retitled,
                'attached' => $attached,
                'detached' => count($detach),
            ]);
        }

        return $warnings;
    }

    /**
     * 先抓好這幾篇文章的來源節裡、站上還沒有文件的網址的官方標題，給之後的 `sync()` 用。
     * 在開 transaction 之前呼叫：會連到被引用的網站（時間上限見 `CitationTitleFetcher`）。
     * 作者已經指定標題的、去重鍵太長的、已經有文件的都不抓。抓完到 `sync()` 之間別人建了同一個網址的文件也沒關係，
     * `sync()` 會用那一筆，這裡抓到的就用不到。
     *
     * @param  iterable<string>  $bodies  文章內文
     * @return array<string, string> 網址 => 標題，只有抓到的
     */
    public function prefetchTitles(iterable $bodies): array
    {
        $this->unkeyed = null;
        $urls = [];
        foreach ($bodies as $body) {
            foreach ($this->extractor->extract($body) as $citation) {
                if ($citation['title'] === null && mb_strlen($citation['key']) <= self::MAX_LENGTH && $this->find($citation) === null) {
                    $urls[$citation['url']] = true;
                }
            }
        }

        return $urls === [] ? [] : $this->titles->fetch(array_keys($urls));
    }

    /**
     * 重算這篇文章用引用述詞連過去的文件的發布狀態，邊不動。文章發布、取消發布、刪除、還原之後呼叫
     * （`Documentation`、`Implementation` 的 model 事件），規則跟 `sync()` 一樣（`refreshDocuments()`）。
     */
    public function refreshCitedBy(Documentation|Implementation $article): void
    {
        $this->refreshDocuments($this->citedDocumentIds($article));
    }

    /**
     * 這篇文章用引用述詞連過去的文件。
     *
     * 沒有連出去的邊就直接結束，不查述詞：每次改任何文件或專案的公開狀態都會走到這裡，大多數沒有引用邊。
     * 述詞已棄用也照樣算（邊還在，狀態要對）；找不到述詞時當成沒有引用，跟 `sync()` 一樣。
     *
     * @return list<int>
     */
    public function citedDocumentIds(Documentation|Implementation $article): array
    {
        if (self::edges($article)->doesntExist()) {
            return [];
        }

        return self::citedIds($article, self::predicateIds($article instanceof Implementation ? self::WORK_PREDICATE : self::PREDICATE));
    }

    /**
     * 文章的分類從 `post` 改成別的之後呼叫（`Documentation` 的 model 事件）：刪掉它用引用述詞連出去的邊，
     * 重算那些文件的發布狀態。不是文章就沒有來源節（後台、匯入、回填指令都只替文章同步），
     * 留著邊的話，它發布時引用的文件會跟著公開，回填指令也補不到它。分類改回 `post` 時由呼叫端再跑一次 `sync()`。
     * 述詞找不到時不動，跟 `sync()` 一樣；已棄用照樣刪（邊還在，狀態要對）。
     */
    public function unlinkAll(Documentation $article): void
    {
        $relation = Relation::resolveByName(self::PREDICATE);
        if ($relation === null) {
            return;
        }
        $relationIds = Relation::idsResolvingTo($relation->id);

        $edges = EntityRelation::where('entity_type', 'documentation')
            ->where('subject_id', $article->id)
            ->whereIn('relation_id', $relationIds);
        $documentIds = (clone $edges)->pluck('object_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        if ($documentIds === []) {
            return;
        }
        $edges->delete();

        $this->refreshDocuments($documentIds);
        Log::info('文章引文：文章改成其他分類，已刪除它的引用邊。', [
            'documentation_id' => $article->id,
            'detached' => count($documentIds),
        ]);
    }

    /**
     * 重抓既有被引用文件的官方標題（`articles:sync-citations --refresh-titles`）。只看這幾篇文章來源節裡的網址
     * 對到的、引文流程建的文件（`citation_key` 有值、沒刪除），依序：
     * 1. 有文章替這個網址指定標題（連結的 title）：用指定的，不抓。好幾篇指定的不同時，用最後傳進來的那篇。
     * 2. 標題還是建立時的備案（某篇文章來源節的說明、或網址本身）：重抓，抓到而且不一樣才改。
     *    引文功能一開始用說明當標題，這些文件都在這一類；匯入時抓不到標題的也是。
     * 3. 其他（已經是抓到的標題，或站主在後台改過）：不動，不抓。
     * 共用的既有文件（`citation_key` 是 NULL）不在範圍內。用 `save()` 改，後台稽核紀錄記得到。
     *
     * @param  iterable<Documentation|Implementation>  $articles
     * @return list<array{id: int, before: string, after: string}> 改了標題的文件
     */
    public function refreshTitles(iterable $articles): array
    {
        $byKey = [];
        foreach ($articles as $article) {
            foreach ($this->extractor->extract((string) $article->articleFields()->body) as $citation) {
                // 好幾篇指定的不同時用最後一篇的，跟依序 sync() 的結果一樣
                $byKey[$citation['key']]['override'] = $citation['title'] ?? $byKey[$citation['key']]['override'] ?? null;
                $byKey[$citation['key']]['fallbacks'][] = mb_substr($citation['label'] ?? $citation['url'], 0, self::MAX_LENGTH);
                $byKey[$citation['key']]['fallbacks'][] = mb_substr($citation['url'], 0, self::MAX_LENGTH);
            }
        }

        $wanted = [];
        $toFetch = [];
        foreach (array_chunk(array_keys($byKey), 500) as $keys) {
            foreach (Documentation::whereIn('citation_key', $keys)->orderBy('id')->get() as $document) {
                $entry = $byKey[$document->citation_key];
                if ($entry['override'] !== null) {
                    $wanted[$document->id] = [$document, $entry['override']];
                } elseif (in_array($document->title, [...$entry['fallbacks'], mb_substr((string) $document->url, 0, self::MAX_LENGTH)], true)) {
                    $wanted[$document->id] = [$document, null];
                    $toFetch[] = (string) $document->url;
                }
            }
        }
        $fetched = $toFetch === [] ? [] : $this->titles->fetch($toFetch);

        $changes = [];
        foreach ($wanted as [$document, $override]) {
            $before = (string) $document->title;
            $title = $override ?? $fetched[(string) $document->url] ?? null;
            if ($title !== null && $this->retitle($document, $title)) {
                $changes[] = ['id' => (int) $document->id, 'before' => $before, 'after' => (string) $document->title];
            }
        }

        return $changes;
    }

    /**
     * 換掉被引用文件的標題（截到長度上限），一樣就不寫。用 `save()`，後台稽核紀錄才記得到。
     *
     * @return bool 有沒有改
     */
    private function retitle(Documentation $document, string $title): bool
    {
        $title = mb_substr($title, 0, self::MAX_LENGTH);
        if ($document->title === $title) {
            return false;
        }
        $document->title = $title;
        $document->save();

        return true;
    }

    /**
     * 補一條引用邊。同一篇文章的另一次同步（例如後台存檔跟匯入同時進來）搶先建了同一條邊時會撞唯一索引：
     * 包在 savepoint 裡，撞到只退回這一步再重查，外層的 transaction 照常可用（理由同 `create()`）。
     *
     * @return bool 這次有沒有新建；重查到別人建的那條是 false
     */
    private function attach(Documentation|Implementation $article, int $documentId, int $relationId): bool
    {
        $edges = self::edges($article);
        $edge = ['relation_id' => $relationId, self::citedColumn($article) => $documentId]
            + ($article instanceof Implementation ? ['implementation_id' => $article->id] : ['entity_type' => 'documentation', 'subject_id' => $article->id]);

        try {
            DB::transaction(fn () => $edges->getModel()->newQuery()->create($edge));
        } catch (UniqueConstraintViolationException $e) {
            if ($edges->where($edge)->doesntExist()) {
                // 不讓它以原本的型別往外丟：匯入把這個型別當成「同一篇文章剛被匯入過」，訊息會誤導人
                throw new LogicException('建立引用邊時撞到唯一索引，但重查不到同一條邊。', previous: $e);
            }

            return false;
        }

        return true;
    }

    /**
     * 引用的網址對到哪一筆既有的文件（類別說明的第 1、2 步），沒有是 null。
     *
     * @param  array{url: string, key: string}  $citation
     */
    private function find(array $citation): ?Documentation
    {
        $keyed = Documentation::withTrashed()->where('citation_key', $citation['key'])->first();
        if ($keyed !== null) {
            return $keyed;
        }

        $this->unkeyed ??= $this->unkeyedDocuments();
        if (isset($this->unkeyed[$citation['key']])) {
            return Documentation::find($this->unkeyed[$citation['key']]);
        }

        return null;
    }

    /**
     * 新建被引用的文件（類別說明的第 3 步）。
     *
     * @param  array{url: string, key: string}  $citation
     * @return array{0: Documentation, 1: bool} 文件、是不是這次新建的（撞到別人剛建的同一個鍵時是 false）
     */
    private function create(array $citation, string $title): array
    {
        $document = new Documentation;
        // citation_key 不在 $fillable：只有這裡寫，用 forceFill
        $document->forceFill([
            'type' => $this->scopeId($this->isRepository($citation['key']) ? 'repository' : 'document'),
            'title' => mb_substr($title, 0, self::MAX_LENGTH),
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
     * 兩種存法的引用邊都要看：同一份來源可能同時被還存成文件的文章與已經存成作品的文章引用，只看一邊會把
     * 另一邊還在引用的來源改回草稿。
     *
     * @param  list<int>  $documentIds
     */
    public function refreshDocuments(array $documentIds): void
    {
        if ($documentIds === []) {
            return;
        }

        $citedByDocumentations = EntityRelation::query()
            ->where('entity_type', 'documentation')
            ->whereIn('relation_id', self::predicateIds(self::PREDICATE))
            ->whereIn('object_id', $documentIds)
            ->whereExists(fn ($query) => $query->selectRaw('1')
                ->from('documentations as citing')
                ->whereColumn('citing.id', 'entity_relations.subject_id')
                ->where('citing.status', Documentation::STATUS_PUBLISHED)
                ->whereNull('citing.deleted_at'))
            ->pluck('object_id');
        // 專案不算引用：就算有人在後台用同一個述詞把專案連到這份文件，也不能因此公開它
        $citedByWorks = DocumentationImplementationLink::query()
            ->whereIn('relation_id', self::predicateIds(self::WORK_PREDICATE))
            ->whereIn('documentation_id', $documentIds)
            ->whereHas('implementation', fn ($citing) => $citing->articles()->where('is_visible', true))
            ->pluck('documentation_id');
        $published = $citedByDocumentations->concat($citedByWorks)->map(fn ($id) => (int) $id)->flip();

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

    /**
     * 這篇文章從放引用邊的那張連結表連出去的邊，不分述詞。
     *
     * @return Builder<EntityRelation>|Builder<DocumentationImplementationLink>
     */
    private static function edges(Documentation|Implementation $article): Builder
    {
        return $article instanceof Implementation
            ? DocumentationImplementationLink::query()->where('implementation_id', $article->id)
            : EntityRelation::query()->where('entity_type', 'documentation')->where('subject_id', $article->id);
    }

    /** `edges()` 那張表裡，被引用的文件是哪一欄。 */
    private static function citedColumn(Documentation|Implementation $article): string
    {
        return $article instanceof Implementation ? 'documentation_id' : 'object_id';
    }

    /**
     * @param  list<int>  $relationIds
     * @return list<int>
     */
    private static function citedIds(Documentation|Implementation $article, array $relationIds): array
    {
        return self::edges($article)
            ->whereIn('relation_id', $relationIds)
            ->pluck(self::citedColumn($article))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /** @return list<int> 引用述詞，以及沿改用解析後是它的舊述詞；找不到述詞時是空的 */
    private static function predicateIds(string $name): array
    {
        $relation = Relation::resolveByName($name);

        return $relation === null ? [] : Relation::idsResolvingTo($relation->id);
    }

    /** @return array{code: string, message: string, line: int|null} */
    private static function warning(string $code, string $message, ?int $line): array
    {
        return ['code' => $code, 'message' => $message, 'line' => $line];
    }
}
