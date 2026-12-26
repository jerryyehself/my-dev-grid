<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 文章專屬的內容（`article_contents` 表）：作品（`implementations`）有這一列，就是文章。
 *
 * 主鍵就是作品的 id，一個作品最多一列；作品真的刪掉（force delete）時跟著刪，軟刪除不影響。
 * 目前只有讀取會看有沒有這一列（`Implementation::isArticle()`），還沒有程式寫入，文章仍然存在 `documentations`。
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
}
