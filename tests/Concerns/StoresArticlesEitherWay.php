<?php

namespace Tests\Concerns;

use App\Models\Documentation;
use App\Models\Implementation;
use App\Models\Scope;

/**
 * 同一組測試在文章的兩種存法各跑一次：預設存成作品；子類別把 `$storesDocuments` 設成 true，就改成存成文件。
 *
 * 要先有分類 `post` 與 `work`。
 */
trait StoresArticlesEitherWay
{
    protected bool $storesDocuments = false;

    /** @param  array<string, mixed>  $attributes  欄位名稱用文件的那一套 */
    protected function storeArticle(array $attributes = []): StoredArticle
    {
        $attributes += ['title' => '站上的文章', 'body' => "站上的內文。\n", 'status' => Documentation::STATUS_PUBLISHED];
        if ($this->storesDocuments) {
            return new StoredArticle(Documentation::factory()->create($attributes + ['type' => Scope::where('name', 'post')->sole()->id])->refresh());
        }

        $work = Implementation::create([
            'type' => Scope::where('name', 'work')->sole()->id,
            'title' => $attributes['title'],
            'is_visible' => $attributes['status'] === Documentation::STATUS_PUBLISHED,
        ]);
        $work->articleContent()->create(['body' => $attributes['body'], 'creation_date' => $attributes['creation_date'] ?? null]);

        return new StoredArticle($work->refresh());
    }

    /** 站上有幾篇文章，兩種存法合計，含已刪除的。 */
    protected function articleCount(): int
    {
        return Documentation::withTrashed()->where('type', Documentation::articleTypeId())->count()
            + Implementation::withTrashed()->articles()->count();
    }
}
