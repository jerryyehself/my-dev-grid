<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * 文章專屬的內容（`article_contents` 表）：作品（`implementations`）有這一列，就是文章。
 *
 * 主鍵就是作品的 id，一個作品最多一列；作品真的刪掉（force delete）時跟著刪，軟刪除不影響。
 * 寫入由 `DocumentationWriter`（文章的端點）與 `ArticleSourceService`（匯入）做，一定跟作品那一列一起。
 *
 * - `body` 是 Markdown 原文，逐字存取，不要 trim 或換行轉換；不可為 NULL，沒有內文存空字串。
 * - 日期欄位不轉型，跟 `Documentation` 一樣取出資料庫的字串。
 * - 存檔有變動時，作品的 `updated_at` 跟著更新（`$touches`）：文章的更新時間以作品那一列為準。
 * - `source_*` 刻意不放進 `$fillable`：只有匯入程式會寫，不能從 API 修改。
 * - 內文不能跟著作品的 API 輸出，所以 `ImplementationResource` 沒有這個關聯，也不要加。
 */
class ArticleContent extends Model
{
    protected $primaryKey = 'implementation_id';

    public $incrementing = false;

    protected $dateFormat = 'Y-m-d H:i:s';

    /** @var list<string> */
    protected $touches = ['implementation'];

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
     * 文章談到的技術，跟 `Implementation::techniques()` 是同一張連結表。給讀取用，寫入走 `Implementation::techniques()`。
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
}
