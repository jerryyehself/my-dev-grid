<?php

namespace Tests\Concerns;

use App\Models\Documentation;
use App\Services\ArticleUnitSync;
use Illuminate\Support\Arr;

/**
 * 準備一篇還存成文件的文章。端點不再新增這種文章，所以先直接建一列空的，內容與連結再從修改端點寫進去，
 * 段落單位與引用就跟後台存檔的結果一樣。要先登入。
 */
trait CreatesArticleDocuments
{
    /** @param  array<string, mixed>  $payload  跟修改文件的請求相同，`type` 是文章的分類 */
    protected function createArticleDocument(array $payload): int
    {
        $article = Documentation::create(Arr::only($payload, ['type', 'title', 'status']))->refresh();
        app(ArticleUnitSync::class)->sync($article);
        $this->putJson("/api/documentations/{$article->id}", $payload)->assertOk();

        return $article->id;
    }
}
