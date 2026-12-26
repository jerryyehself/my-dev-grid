<?php

namespace App\Models;

use App\Services\ArticleCitationLinker;
use App\Traits\ResolvesPositiveIntegerRouteKeys;
use Database\Factories\DocumentationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Documentation extends Model
{
    /** @use HasFactory<DocumentationFactory> */
    use HasFactory, ResolvesPositiveIntegerRouteKeys, SoftDeletes;

    protected $fillable = [
        'type',
        'title',
        'url',
        'uri',
        'body',
        'note',
        'status',
        'creation_date',
    ];

    protected $dateFormat = 'Y-m-d H:i:s';

    /** 已發布。0 是草稿（my-dev-grid-front 編輯頁的「草稿／已發布」切換）。 */
    public const STATUS_PUBLISHED = 1;

    /** 草稿。從文章來源 repo 匯入的新文章一律是草稿，發布要另外在編輯器做。 */
    public const STATUS_DRAFT = 0;

    /**
     * 文章引用的文件，發布狀態跟著引用它的文章走（至少一篇已發布、沒刪除的文章引用才公開，`ArticleCitationLinker`）。
     * 文章的發布狀態改了、被刪除（含強制刪除）或還原，都要重算它引用的文件。放在 model 事件，
     * 不管從後台 API、artisan 指令還是 tinker 改都算得到；漏一條路，取消發布的文章引用的來源就會一直公開。
     *
     * 分類從 `post` 改成別的，就不再是文章：它的引用邊一併刪掉、重算（`unlinkAll()`），
     * 不然它之後發布時，引用的文件會跟著公開，回填指令（只跑文章）也不會修正。
     *
     * 用 query builder 整批改 `status`、`type`（`Documentation::whereKey()->update()`）不會觸發事件，不會重算。
     * 新建的文件還沒有連出去的邊，不用算；內文改了、或分類改成文章，要重建邊的情況由呼叫端呼叫 `ArticleCitationLinker::sync()`。
     */
    protected static function booted(): void
    {
        static::updated(function (Documentation $documentation) {
            $linker = new ArticleCitationLinker;
            // updated 事件時 getOriginal() 還是改之前的值（存檔完才同步）
            if ($documentation->wasChanged('type') && self::isArticleType($documentation->getOriginal('type')) && ! $documentation->isArticle()) {
                $linker->unlinkAll($documentation);
            }
            if ($documentation->wasChanged('status')) {
                $linker->refreshCitedBy($documentation);
            }
        });
        static::deleted(fn (Documentation $documentation) => (new ArticleCitationLinker)->refreshCitedBy($documentation));
        static::restored(fn (Documentation $documentation) => (new ArticleCitationLinker)->refreshCitedBy($documentation));
    }

    /**
     * 這次請求看不看得到草稿。
     *
     * 讀取端點（index/show、/api/graph、述詞底下的邊）完全公開、沒有掛 auth middleware，
     * 所以要自己看請求有沒有帶登入態。`auth('sanctum')` 同時認 Bearer token
     * （my-dev-grid-front）與同源 session。門檻跟寫入的 DocumentationPolicy
     * 一樣：有登入就行。
     *
     * 2026-09-30 之前沒有這道檢查：草稿的標題與內文從公開的 `/api/documentations`、
     * `/api/graph` 都拿得到，前端只是自己濾掉不顯示。
     */
    public static function viewerCanSeeDrafts(): bool
    {
        return User::viewerIsSignedIn();
    }

    /** 沒登入的請求只留已發布的。 */
    public function scopeVisibleToViewer(Builder $query): Builder
    {
        return self::viewerCanSeeDrafts() ? $query : $query->where('status', self::STATUS_PUBLISHED);
    }

    /**
     * 草稿，不管這次請求有沒有登入。用來算出要從公開計數拿掉的端點。
     *
     * `status` 為 NULL 也算草稿，條件跟 `isPublished()` 一致（圖譜用它決定節點的 `active`）。
     */
    public function scopeDraft(Builder $query): Builder
    {
        return $query->where(fn (Builder $draft) => $draft
            ->where($query->qualifyColumn('status'), '!=', self::STATUS_PUBLISHED)
            ->orWhereNull($query->qualifyColumn('status')));
    }

    public function isPublished(): bool
    {
        return (int) $this->status === self::STATUS_PUBLISHED;
    }

    /**
     * 是不是文章：分類是 `post`。匯入新文章時用同一個條件（最小 id 的 `post` 分類）選分類，
     * 文章才有段落單位（`article_units`）；其他分類的文件不切段。
     */
    public function isArticle(): bool
    {
        return self::isArticleType($this->type);
    }

    /** 這個分類 id 是不是文章的分類（最小 id 的 `post`）。 */
    public static function isArticleType(mixed $type): bool
    {
        $post = self::articleTypeId();

        return $post !== null && $type !== null && (int) $type === $post;
    }

    /** 文章的分類 id；沒有 `post` 分類時是 null。一次判斷很多筆文件時先取一次，不要逐筆呼叫 isArticleType()。 */
    public static function articleTypeId(): ?int
    {
        $id = Scope::where('name', 'post')->orderBy('id')->value('id');

        return $id === null ? null : (int) $id;
    }

    /** 文章的內文、日期與來源欄位（`source_*`）放在哪一筆：還存成文件的文章就在自己身上。見 `Implementation::articleFields()`。 */
    public function articleFields(): self
    {
        return $this;
    }

    /** 只留文章，條件跟 `isArticle()` 一致。 */
    public function scopeArticles(Builder $query): Builder
    {
        return $query->whereIn($query->qualifyColumn('type'), array_filter([self::articleTypeId()]));
    }

    public function scope()
    {
        return $this->belongsTo(Scope::class, 'type');
    }

    public function techniques()
    {
        return $this->belongsToMany(Technique::class)->withPivot('relation_id')->withTimestamps();
    }

    public function implementations()
    {
        return $this->belongsToMany(Implementation::class)->withPivot('relation_id')->withTimestamps();
    }

    /**
     * 文章切成的段落單位（`article_units`），含已標成移除的；只有文章（`isArticle()`）會寫入。
     * 沒有排序：單位在文章裡的順序不存，以原稿為準。
     *
     * @return HasMany<ArticleUnit, $this>
     */
    public function units(): HasMany
    {
        return $this->hasMany(ArticleUnit::class, 'article_id');
    }
}
