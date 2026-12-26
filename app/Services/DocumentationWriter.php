<?php

namespace App\Services;

use App\Models\Documentation;
use App\Traits\SyncsPivotRelations;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * 後台新增、修改、刪除文件，連同技術與實作的連結；是文章時一併同步段落單位與來源節的引用。
 *
 * `/api/documentations` 與 `/api/articles` 的寫入都走這裡，同一篇文章從哪個端點存，結果都一樣。
 * 授權、驗證與「這個編號是不是文章」由呼叫端先做完。
 */
final class DocumentationWriter
{
    use SyncsPivotRelations;

    public function __construct(
        private readonly ArticleUnitSync $unitSync,
        private readonly ArticleCitationLinker $citationLinker,
    ) {}

    /**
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
     * @param  array<string, mixed>  $data  驗證過的欄位，形狀見 `UpdateDocumentationRequest`
     *
     * @throws ValidationException 標題行尾的 `{#id}` 重複或太長（422，什麼都沒有寫入）
     */
    public function update(Documentation $documentation, array $data): bool
    {
        // 內文或分類要變、而且改完是文章，才會同步引用：先在 transaction 外抓好新來源的標題
        $body = array_key_exists('body', $data) ? (string) $data['body'] : (string) $documentation->body;
        $type = $data['type'] ?? $documentation->type;
        $citationTitles = Documentation::isArticleType($type) && ($body !== (string) $documentation->body || (int) $type !== (int) $documentation->type)
            ? $this->citationLinker->prefetchTitles([$body])
            : [];

        return DB::transaction(function () use ($data, $documentation, $citationTitles) {
            $isUpdated = $documentation->update(Arr::except($data, ['techniques', 'implementations']));
            $this->syncLinks($documentation, $data);
            $this->syncArticleContent($documentation, $citationTitles);

            return $isUpdated;
        });
    }

    /** 刪除之後 model 事件會重算被引用文件的發布狀態，跟刪除包在同一個 transaction。 */
    public function delete(Documentation $documentation): void
    {
        DB::transaction(fn () => $documentation->delete());
    }

    /**
     * 有帶的那一種連結才同步，沒帶的不動。
     *
     * @param  array<string, mixed>  $data
     */
    private function syncLinks(Documentation $documentation, array $data): void
    {
        if (isset($data['techniques'])) {
            $this->syncPivot($documentation->techniques(), $data['techniques']);
        }
        if (isset($data['implementations'])) {
            $this->syncPivot($documentation->implementations(), $data['implementations']);
        }
    }

    /**
     * 文章的內文有變就重新切段落單位、重新同步來源節的引用，跟寫文件在同一個 transaction（呼叫端包著），
     * 跟匯入同一個做法：在後台改來源節，跟改原稿再匯入的結果一樣（拿掉一項來源，那條引用邊也刪掉）。
     *
     * 新增，或更新時內文或分類變了才同步：只改標題等欄位時不動；分類改成文章時，
     * 內文沒變也要做一次。不是文章的文件不切段，也不讀引用。
     * 引用的警告（網址太長、對到已刪除的文件）不回給後台：回應沒有放警告的欄位，網址太長另外有記 log。
     * 新建的被引用文件用呼叫端在 transaction 外先抓好的標題（`ArticleCitationLinker::prefetchTitles()`），
     * 不在這裡等網路。
     *
     * @param  array<string, string>  $citationTitles  網址 => 被引用那一頁的官方標題
     *
     * @throws ValidationException 標題行尾的 `{#id}` 重複或太長（422，文件的變更連同其他寫入一起回滾）
     */
    private function syncArticleContent(Documentation $documentation, array $citationTitles): void
    {
        if (! ($documentation->wasRecentlyCreated || $documentation->wasChanged(['body', 'type'])) || ! $documentation->isArticle()) {
            return;
        }

        try {
            $this->unitSync->sync($documentation);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['body' => [$e->getMessage()]]);
        }

        $this->citationLinker->sync($documentation, 1, $citationTitles);
    }
}
