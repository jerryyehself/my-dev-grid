<?php

namespace App\Services;

use App\Models\ArticleContent;
use App\Models\Documentation;
use App\Models\Implementation;
use App\Traits\SyncsPivotRelations;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;

/**
 * 後台新增、修改、刪除文件與文章，連同技術與實作的連結；是文章時一併同步段落單位與來源節的引用。
 *
 * 文章有兩種存法（見 `ArticleReader`）：
 * - 新文章一律存成作品（`createArticle()`：`implementations` 加 `article_contents`）。
 * - 修改與刪除寫在那篇文章目前存放的地方，不在這裡搬移：還存成文件的照舊寫 `documentations`。搬移前後、
 *   搬完又退回時，都是同一份程式在接寫入。
 *
 * `/api/documentations` 與 `/api/articles` 的寫入都走這裡。授權、驗證與「這個編號是不是文章」由呼叫端先做完。
 *
 * 被引用文件的標題要連網路抓，先抓好才開 transaction；抓的期間資料可能被刪除，所以 transaction 一開始先鎖住、
 * 重讀一次（`lockCurrent()`），不在了就回 404，不寫任何東西。
 */
final class DocumentationWriter
{
    use SyncsPivotRelations;

    public function __construct(
        private readonly ArticleUnitSync $unitSync,
        private readonly ArticleCitationLinker $citationLinker,
        private readonly ArticleReader $articles,
    ) {}

    /**
     * 新增一筆文件。
     *
     * @param  array<string, mixed>  $data  驗證過的欄位，形狀見 `StoreDocumentationRequest`
     *
     * @throws ValidationException 標題行尾的 `{#id}` 重複或太長（422，什麼都沒有寫入）
     */
    public function create(array $data): Documentation
    {
        $citationTitles = Documentation::isArticleType($data['type'] ?? null)
            ? $this->citationLinker->prefetchTitles([(string) ($data['body'] ?? '')])
            : [];

        return DB::transaction(function () use ($data, $citationTitles) {
            $documentation = Documentation::create(Arr::except($data, ['techniques', 'implementations']));
            $this->syncLinks($documentation, $data);
            $this->syncArticleContent($documentation, $citationTitles);

            return $documentation;
        });
    }

    /**
     * 新增一篇文章，存成作品。
     *
     * @param  array<string, mixed>  $data  驗證過的欄位，形狀見 `StoreArticleRequest`
     *
     * @throws ValidationException 標題行尾的 `{#id}` 重複或太長（422，什麼都沒有寫入）
     */
    public function createArticle(array $data): Implementation
    {
        $citationTitles = $this->citationLinker->prefetchTitles([(string) ($data['body'] ?? '')]);

        return DB::transaction(function () use ($data, $citationTitles) {
            $article = $this->insertArticle(
                // 沒帶 status 就是已發布，跟文件一樣（`documentations.status` 的預設值是 1）
                ['title' => $data['title'], 'is_visible' => ! array_key_exists('status', $data) || self::isPublishedStatus($data['status'])],
                self::contentFields($data),
            );
            $this->syncLinks($article, $data);
            $this->syncArticleContent($article, $citationTitles);

            return $article;
        });
    }

    /**
     * 建立文章的兩列：作品與文章內容。只寫欄位，連結、段落單位與引用由呼叫端接著同步；要在 transaction 裡呼叫。
     *
     * @param  array{title: string, is_visible: bool}  $work
     * @param  array<string, mixed>  $content  `article_contents` 的欄位，可以含來源欄位（`source_*`）；沒有 `body` 時存空字串
     */
    public function insertArticle(array $work, array $content): Implementation
    {
        $type = Implementation::articleTypeId() ?? throw new LogicException('找不到分類「work」，沒辦法建立文章。');

        $article = new Implementation($work + ['type' => $type]);
        $article->forceFill($this->unusedNumber($article));
        $article->save();

        $fields = (new ArticleContent)->forceFill($content + ['body' => '']);
        $article->articleContent()->save($fields);

        return $article->setRelation('articleContent', $fields);
    }

    /**
     * @param  array<string, mixed>  $data  驗證過的欄位，形狀見 `UpdateDocumentationRequest`、`UpdateArticleRequest`
     *
     * @throws ValidationException 標題行尾的 `{#id}` 重複或太長（422，什麼都沒有寫入）
     */
    public function update(Documentation|Implementation $article, array $data): bool
    {
        // 內文或分類要變、而且改完是文章，才會同步引用：先在 transaction 外抓好新來源的標題
        $body = (string) $article->articleFields()->body;
        $newBody = array_key_exists('body', $data) ? (string) $data['body'] : $body;
        $type = $data['type'] ?? $article->type;
        $syncsCitations = $article instanceof Implementation
            ? $newBody !== $body
            : Documentation::isArticleType($type) && ($newBody !== $body || (int) $type !== (int) $article->type);
        $citationTitles = $syncsCitations ? $this->citationLinker->prefetchTitles([$newBody]) : [];

        return DB::transaction(function () use ($data, $article, $citationTitles) {
            abort_unless($this->lockCurrent($article), 404);

            if ($article instanceof Implementation) {
                $isUpdated = $article->update(Arr::only($data, ['type', 'title'])
                    + (array_key_exists('status', $data) ? ['is_visible' => self::isPublishedStatus($data['status'])] : []))
                    && $article->articleFields()->update(self::contentFields($data));
            } else {
                $isUpdated = $article->update(Arr::except($data, ['techniques', 'implementations']));
            }
            $this->syncLinks($article, $data);
            $this->syncArticleContent($article, $citationTitles);

            return $isUpdated;
        });
    }

    /** 刪除之後 model 事件會重算被引用文件的發布狀態，跟刪除包在同一個 transaction。 */
    public function delete(Documentation|Implementation $article): void
    {
        DB::transaction(function () use ($article) {
            abort_unless($this->lockCurrent($article), 404);
            $article->delete();
        });
    }

    /**
     * 在 transaction 裡鎖住這一筆，並換成資料庫目前的內容，之後的寫入才不會蓋掉、也不會寫到這段時間的變動上。
     * 讀進來之後已經被刪除（或改存到別的地方）時回 false，內容不動。
     */
    public function lockCurrent(Documentation|Implementation $article): bool
    {
        $current = $article->newQuery()->lockForUpdate()->find($article->id);
        // 鎖住作品之後才讀內容：讀到的一定是上一個寫入完成後的
        $content = $current instanceof Implementation ? $current->articleContent()->first() : null;
        if ($current === null || ($current instanceof Implementation && $content === null)) {
            return false;
        }

        $article->setRawAttributes($current->getAttributes(), sync: true);
        if ($article instanceof Implementation) {
            $article->setRelation('articleContent', $content);
        }

        return true;
    }

    /** 有帶的 `status` 只有 1 是已發布，其他值（含 null）都是草稿，跟 `Documentation::isPublished()` 一致。 */
    private static function isPublishedStatus(mixed $status): bool
    {
        return (int) $status === Documentation::STATUS_PUBLISHED;
    }

    /**
     * 請求有帶的欄位裡，存在 `article_contents` 的那幾個。`body` 不可為 NULL，沒有內文存空字串。
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function contentFields(array $data): array
    {
        $fields = Arr::only($data, ['body', 'creation_date']);

        return array_key_exists('body', $fields) ? ['body' => (string) $fields['body']] + $fields : $fields;
    }

    /**
     * 還有文章存成文件時，新文章不能拿到其中一篇的編號（或它的另一個編號）：讀取時同一個編號以作品為準，那一篇會
     * 從此讀不到。正式環境的流水號已經越過這些編號，本機與測試的資料庫不一定。
     *
     * 用流水號拿一個編號、不要的就跳過，不自己算：自己算的編號不會推進流水號，之後新增的專案會撞號。
     *
     * @return array{id?: int} 空的就照常由流水號給
     */
    private function unusedNumber(Implementation $article): array
    {
        $taken = $this->articles->numbersOfDocumentations();
        if ($taken === []) {
            return [];
        }

        do {
            $id = (int) DB::table('implementations')->insertGetId(Arr::only($article->getAttributes(), ['type', 'title', 'is_visible']));
            DB::table('implementations')->where('id', $id)->delete();
        } while (in_array($id, $taken, true));

        return ['id' => $id];
    }

    /**
     * 有帶的那一種連結才同步，沒帶的不動。
     *
     * @param  array<string, mixed>  $data
     */
    private function syncLinks(Documentation|Implementation $article, array $data): void
    {
        if (isset($data['techniques'])) {
            $this->syncPivot($article->techniques(), $data['techniques']);
        }
        if (isset($data['implementations'])) {
            $this->syncPivot($article instanceof Implementation ? $article->articleProjects() : $article->implementations(), $data['implementations']);
        }
    }

    /**
     * 文章的內文有變就重新切段落單位、重新同步來源節的引用，跟寫文章在同一個 transaction（呼叫端包著），
     * 跟匯入同一個做法：在後台改來源節，跟改原稿再匯入的結果一樣（拿掉一項來源，那條引用邊也刪掉）。
     *
     * 新增，或更新時內文或分類變了才同步：只改標題等欄位時不動；文件的分類改成文章時，
     * 內文沒變也要做一次。不是文章的文件不切段，也不讀引用。
     * 引用的警告（網址太長、對到已刪除的文件）不回給後台：回應沒有放警告的欄位，網址太長另外有記 log。
     * 新建的被引用文件用呼叫端在 transaction 外先抓好的標題（`ArticleCitationLinker::prefetchTitles()`），
     * 不在這裡等網路。
     *
     * @param  array<string, string>  $citationTitles  網址 => 被引用那一頁的官方標題
     *
     * @throws ValidationException 標題行尾的 `{#id}` 重複或太長（422，文章的變更連同其他寫入一起回滾）
     */
    private function syncArticleContent(Documentation|Implementation $article, array $citationTitles): void
    {
        $changed = $article->wasRecentlyCreated || $article->articleFields()->wasChanged($article instanceof Implementation ? 'body' : ['body', 'type']);
        if (! $changed || ($article instanceof Documentation && ! $article->isArticle())) {
            return;
        }

        try {
            $this->unitSync->sync($article);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['body' => [$e->getMessage()]]);
        }

        $this->citationLinker->sync($article, 1, $citationTitles);
    }
}
