<?php

namespace App\Models;

use App\Services\ArticleCitationLinker;
use App\Traits\ResolvesPositiveIntegerRouteKeys;
use Database\Factories\ImplementationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Implementation extends Model
{
    /** @use HasFactory<ImplementationFactory> */
    use HasFactory, ResolvesPositiveIntegerRouteKeys, SoftDeletes;

    protected $fillable = [
        'type',
        'title',
        'sub_title',
        'description',
        'url',
        'git_repo_id',
        'git_repo_created_at',
        'is_visible',
        'maintain_status',
    ];

    protected $casts = [
        'is_visible' => 'boolean',
        'maintain_status' => 'boolean',
        'git_repo_created_at' => 'datetime',
    ];

    protected $dateFormat = 'Y-m-d H:i:s';

    /** @var list<int> 刪除前這篇文章引用的文件，見 `booted()` */
    private array $citedBeforeDelete = [];

    /**
     * 文章引用的文件，發布狀態跟著引用它的文章走，理由跟 `Documentation::booted()` 相同：公開狀態改了、被刪除或
     * 還原，都要重算。專案沒有引用邊，這裡什麼都不會動。
     *
     * 刪除前先記下引用了哪些文件：真的刪掉（force delete）時連結表的列會跟著刪，等刪完就查不到了。
     *
     * 用 query builder 整批改 `is_visible` 不會觸發事件，不會重算。
     */
    protected static function booted(): void
    {
        static::updated(function (Implementation $implementation) {
            if ($implementation->wasChanged('is_visible')) {
                (new ArticleCitationLinker)->refreshCitedBy($implementation);
            }
        });
        static::deleting(function (Implementation $implementation) {
            $implementation->citedBeforeDelete = (new ArticleCitationLinker)->citedDocumentIds($implementation);
        });
        static::deleted(fn (Implementation $implementation) => (new ArticleCitationLinker)->refreshDocuments($implementation->citedBeforeDelete));
        static::restored(fn (Implementation $implementation) => (new ArticleCitationLinker)->refreshCitedBy($implementation));
    }

    /**
     * 這次請求看不看得到設為不公開（`is_visible = false`）的專案。
     *
     * 讀取端點完全公開、沒有掛 auth middleware，所以要自己看請求有沒有帶登入態，
     * 門檻跟 `Documentation::viewerCanSeeDrafts()` 一樣：有登入就行。每個公開讀取
     * 都靠這一個方法判斷，不要在 controller 裡各自呼叫 `auth()`。
     */
    public static function viewerCanSeeHidden(): bool
    {
        return User::viewerIsSignedIn();
    }

    /**
     * 沒登入的請求只留公開的專案。
     *
     * 欄位帶表名：關聯載入（文件、技術底下的 `implementations`）時查詢會 join 連結表，
     * 帶表名才不用依賴連結表剛好沒有同名欄位。
     */
    public function scopeVisibleToViewer(Builder $query): Builder
    {
        return self::viewerCanSeeHidden() ? $query : $query->where($query->qualifyColumn('is_visible'), true);
    }

    /** 設為不公開的專案，不管這次請求有沒有登入。用來算出要從圖譜拿掉的節點。 */
    public function scopeHidden(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('is_visible'), false);
    }

    /**
     * 只留文章：有文章內容（`article_contents`）的作品。
     *
     * 不看分類是不是 `work`：同一個分類底下以後會有別種作品（演講、簡報），只看分類分不出來。
     */
    public function scopeArticles(Builder $query): Builder
    {
        return $query->whereHas('articleContent');
    }

    /** 文章以外的實作（專案等）。專案數、技術底下的專案清單都用這個，文章才不會被當成專案。 */
    public function scopeExceptArticles(Builder $query): Builder
    {
        return $query->whereDoesntHave('articleContent');
    }

    /** 一次查好每一筆是不是文章（`article_content_exists`），逐筆呼叫 `isArticle()` 就不用再查；不載入內文。 */
    public function scopeWithArticleFlag(Builder $query): Builder
    {
        return $query->withExists('articleContent');
    }

    /** 是不是文章，條件跟 `scopeArticles()` 一致。一次判斷很多筆時，查詢要先加 `withArticleFlag()`。 */
    public function isArticle(): bool
    {
        return (bool) (array_key_exists('article_content_exists', $this->attributes)
            ? $this->attributes['article_content_exists']
            : $this->articleContent()->exists());
    }

    /** 文章存成作品時的分類 id（最小 id 的 `work`）；沒有這個分類時是 null。是不是文章不看它，看 `isArticle()`。 */
    public static function articleTypeId(): ?int
    {
        $id = Scope::where('name', 'work')->orderBy('id')->value('id');

        return $id === null ? null : (int) $id;
    }

    /** 文章是不是已發布：存成作品的文章用 `is_visible` 表示，草稿就是不公開。名稱跟 `Documentation::isPublished()` 一致。 */
    public function isPublished(): bool
    {
        return (bool) $this->is_visible;
    }

    /**
     * 文章的內文、日期與來源欄位（`source_*`）放在哪一筆。只能對文章呼叫；專案沒有這一筆。
     *
     * 文章有兩種存法（見 `ArticleReader`），兩種 model 都有這個方法，處理文章的程式才不用到處分辨是哪一種。
     */
    public function articleFields(): ArticleContent
    {
        return $this->articleContent;
    }

    public function scope()
    {
        return $this->belongsTo(Scope::class, 'type');
    }

    public function documentations()
    {
        return $this->belongsToMany(Documentation::class)->withPivot('relation_id')->withTimestamps();
    }

    public function techniques()
    {
        return $this->belongsToMany(Technique::class, 'technique_implementation')->withPivot('relation_id', 'manually_set_at')->withTimestamps();
    }

    /**
     * 文章連到的專案等作品，不看是哪個述詞；文章是主詞，存在 `entity_relations`。
     *
     * 讀取時不含別的文章：文章引用文章也存在同一張表，但那是引用，不是這篇文章的專案。寫入（`attach()`、`detach()`）
     * 看的是連結表，不受這個條件影響，所以整份覆蓋時要走 `SyncsPivotRelations::syncPivot()`，它不會拿掉連到文章的連結。
     *
     * @return BelongsToMany<Implementation, $this>
     */
    public function articleProjects(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'entity_relations', 'subject_id', 'object_id')
            ->withPivotValue('entity_type', 'implementation')
            ->withPivot('relation_id')
            ->withTimestamps()
            ->whereDoesntHave('articleContent');
    }

    /**
     * 文章切成的段落單位，跟 `Documentation::units()` 相同，只是掛在作品底下。
     *
     * @return HasMany<ArticleUnit, $this>
     */
    public function units(): HasMany
    {
        return $this->hasMany(ArticleUnit::class);
    }

    /**
     * 文章專屬的內容；專案沒有這一列。不要在作品的端點載入它：內文只由文章的端點輸出。
     *
     * @return HasOne<ArticleContent, $this>
     */
    public function articleContent(): HasOne
    {
        return $this->hasOne(ArticleContent::class);
    }
}
