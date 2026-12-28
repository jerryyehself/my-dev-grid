<?php

namespace App\Http\Resources;

use App\Models\Documentation;
use App\Models\Implementation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 文章的輸出形狀。文章可能還在 `documentations`，也可能已經是有 `article_contents` 的作品，兩種的欄位一樣。
 *
 * 欄位與格式跟 `DocumentationResource` 相同（`ArticleReadTest` 逐欄比對），改其中一邊時另一邊要一起改。
 *
 * 下面的 mixin 只給 Scramble 看：它只認一種 model，推不出兩種時的型別，所以有些欄位用 `@var` 寫明。
 *
 * @mixin Documentation
 */
class ArticleResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Documentation|Implementation $article */
        $article = $this->resource;
        $work = $article instanceof Implementation ? $article : null;
        // 內文、日期、技術與專案的連結：作品放在 articleContent，文件就在自己身上
        $content = $work === null ? $article : $work->articleContent;

        return [
            /** 文章目前的編號。部分文章有兩個編號，用另一個編號查詢時，這個值跟網址上的不同。 */
            'id' => $article->id,
            /** 所屬分類的 id。 */
            'type' => $article->type,
            'title' => $article->title,
            'url' => $work === null ? $article->url : null,
            'uri' => $work === null ? $article->uri : null,
            /**
             * 內文（Markdown 原文），逐字輸出。
             *
             * @var string|null
             */
            'body' => $content->body,
            'note' => $work === null ? $article->note : null,
            /** 1 是已發布，其他值（含 null）是草稿。未登入時只看得到 1。 */
            'status' => $work === null ? $article->status : ($work->is_visible ? Documentation::STATUS_PUBLISHED : Documentation::STATUS_DRAFT),
            /**
             * 文章的建立日期（`Y-m-d H:i:s`），沒有時是 null。
             *
             * @var string|null
             */
            'creation_date' => $content->creation_date,
            'created_at' => optional($article->created_at)->format('Y-m-d H:i:s'),
            'updated_at' => optional($article->updated_at)->format('Y-m-d H:i:s'),
            'scope' => new ScopeResource($article->scope),
            /** 文章談到的技術；`relation_id` 是這條連結的述詞。 */
            'techniques' => TechniqueResource::collection($content->techniques),
            /** 文章連到的專案，不含其他文章；`relation_id` 是這條連結的述詞。未登入時不含設為不公開的專案。 */
            'implementations' => ImplementationResource::collection($work === null ? $article->implementations : $content->projects),
        ];
    }
}
