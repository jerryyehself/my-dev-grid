<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * 文章專屬的內容（`article_contents` 表）：作品（`implementations`）有這一列，就是文章。
 *
 * 主鍵就是作品的 id，一個作品最多一列；作品真的刪掉（force delete）時跟著刪，軟刪除不影響。
 * 目前只有讀取會看這張表（`Implementation::isArticle()` 看有沒有這一列，文章的端點由 `ArticleReader` 讀），還沒有程式寫入，
 * 文章仍然存在 `documentations`。
 *
 * - `body` 是 Markdown 原文，逐字存取，不要 trim 或換行轉換；不可為 NULL，沒有內文存空字串。
 * - 日期欄位不轉型，跟 `Documentation` 一樣取出資料庫的字串。
 * - `source_*` 刻意不放進 `$fillable`：只有匯入程式會寫，不能從 API 修改。
 * - 內文不能跟著作品的 API 輸出，所以 `ImplementationResource` 沒有這個關聯，也不要加。
 */
class ArticleContent extends Model
{
    protected $primaryKey = 'implementation_id';

    public $incrementing = false;

    protected $dateFormat = 'Y-m-d H:i:s';

    protected $fillable = [
        'body',
        'creation_date',
    ];

    protected function casts(): array
    {
        return [
            'implementation_id' => 'integer',
        ];
    }

    /** @return BelongsTo<Implementation, $this> */
    public function implementation(): BelongsTo
    {
        return $this->belongsTo(Implementation::class);
    }

    /**
     * 文章談到的技術，跟 `Implementation::techniques()` 是同一張連結表。
     *
     * 不帶 `manually_set_at`：那一欄只跟 GitHub 同步有關，帶了會讓文章的輸出比還在 `documentations` 時多一欄。
     *
     * @return BelongsToMany<Technique, $this>
     */
    public function techniques(): BelongsToMany
    {
        return $this->belongsToMany(Technique::class, 'technique_implementation', 'implementation_id', 'technique_id')
            ->withPivot('relation_id');
    }

    /**
     * 文章連到的專案等作品，不看是哪個述詞；文章是主詞，存在 `entity_relations`。
     *
     * 不含別的文章：文章引用文章也存在同一張表，但那是引用，不是這篇文章的專案。
     *
     * @return BelongsToMany<Implementation, $this>
     */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Implementation::class, 'entity_relations', 'subject_id', 'object_id')
            ->wherePivot('entity_type', 'implementation')
            ->withPivot('relation_id')
            ->whereDoesntHave('articleContent');
    }
}
