<?php

namespace App\Services;

use App\Models\Documentation;
use App\Models\Implementation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 讀文章，不管它現在存在哪一張表：還沒搬的是 `documentations` 裡的文章（`Documentation::isArticle()`），
 * 搬完的是有 `article_contents` 的作品（`Implementation`）。
 *
 * 不判斷「現在是搬之前還是之後」，每次兩邊都看：搬家的 migration 跑完、新版還沒上線之間，接流量的就是這份程式，
 * 退回時也是。兩種 model 都由 `ArticleResource` 輸出成同一種形狀。
 */
final class ArticleReader
{
    /**
     * 這次請求看得到的文章，依標題排序。
     *
     * 先讀文件表、再讀作品表：剛好跨過搬家那一刻的請求，反過來讀會兩邊都是空的。照這個順序最多是同一篇讀到兩次，
     * 留作品那一筆。只有一邊有資料時，順序就是資料庫排好的標題順序；兩邊都有（搬完之後又新增了文件裡的文章）才合起來重排。
     *
     * @return Collection<int, Documentation|Implementation>
     */
    public function visible(): Collection
    {
        $documentations = $this->documentations()->visibleToViewer()->orderBy('title')->get()->toBase();
        $works = $this->works()->visibleToViewer()->orderBy('title')->get()->toBase();

        // 編號相同也算同一篇，跟 find() 一樣以作品為準
        $moved = $works->keyBy('id');

        $remaining = $documentations
            ->reject(fn (Documentation $documentation) => $moved->hasAny(array_filter([$documentation->id, ArticleIdMap::counterpart($documentation->id)])));
        $articles = $remaining->concat($works);

        return $remaining->isEmpty() || $works->isEmpty() ? $articles->values() : $this->sortByTitle($articles);
    }

    /**
     * 兩張表的文章依標題合排。交給資料庫排，不在 PHP 排：正式環境的 PostgreSQL 照語系排序，跟 PHP 比對字串的順序
     * 不同，只有一張表有文章時的順序就會跟兩張表都有時對不起來。
     *
     * @param  Collection<int, Documentation|Implementation>  $articles  編號不重複
     * @return Collection<int, Documentation|Implementation>
     */
    private function sortByTitle(Collection $articles): Collection
    {
        [$documentations, $works] = $articles->partition(fn (Documentation|Implementation $article) => $article instanceof Documentation);
        $titles = fn (string $table, Collection $rows) => DB::table($table)->select(['id', 'title'])->whereIn('id', $rows->pluck('id'));

        $byId = $articles->keyBy('id');

        return DB::query()
            ->fromSub($titles('documentations', $documentations)->unionAll($titles('implementations', $works)), 'articles')
            ->orderBy('title')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (int $id) => $byId[$id]);
    }

    /**
     * 用新編號或舊編號找一篇文章；找不到，或這次請求看不到（草稿、不公開），都是 null。
     *
     * 先用原本的編號找，找不到才換成另一個編號再找一次。舊編號有一部分同時是專案的編號，作品要有文章內容才算。
     *
     * @param  string  $id  網址上的值，還沒驗證
     */
    public function find(string $id): Documentation|Implementation|null
    {
        // 先擋再轉整數：(int) '023'、(int) '23abc' 都是 23，會變成一個網址對到別的寫法
        if (! Implementation::isPositiveBigint($id)) {
            return null;
        }

        $counterpart = ArticleIdMap::counterpart((int) $id);
        $article = $this->findByCurrentId((int) $id) ?? ($counterpart === null ? null : $this->findByCurrentId($counterpart));

        return $article !== null && $this->isVisibleToViewer($article) ? $article : null;
    }

    /**
     * 要修改或刪除的文章。只認目前的編號，不換成另一個編號再找：舊分頁拿著搬家前的編號來存檔時，不能改到
     * 它沒看過的那一份。不過濾草稿：寫入都要先登入。
     *
     * 已經改存成作品的文章，寫入還沒有支援，回 409：文章明明打得開，回 404 會讓人以為它不見了。
     *
     * @param  string  $id  網址上的值，還沒驗證
     */
    public function findForWriting(string $id): Documentation
    {
        $article = Implementation::isPositiveBigint($id) ? $this->findByCurrentId((int) $id) : null;

        abort_if($article === null, 404);
        abort_if($article instanceof Implementation, 409, '這篇文章已經換了存放的地方，目前還不能修改或刪除。');

        return $article;
    }

    /** 寫入之後重新讀一次，讓寫入端點的回應跟讀取端點完全相同（連結的順序、日期的格式、資料庫的預設值）。 */
    public function reload(Documentation $article): Documentation
    {
        return $this->documentations()->findOrFail($article->id);
    }

    /**
     * 這幾筆文件對應的文章目前的編號。不是文章的不列。
     *
     * 已刪除的那一列有兩種：文章真的刪掉了，編號照舊；或是改存成作品了，目前的編號是作品的。
     *
     * @param  Collection<int, Documentation>  $documentations  可以含已軟刪除的
     * @return array<int, int> 文件的 id => 文章目前的編號
     */
    public function currentIds(Collection $documentations): array
    {
        $post = Documentation::articleTypeId();
        $articles = $documentations->filter(fn (Documentation $documentation) => $post !== null && (int) $documentation->type === $post);
        $counterparts = $articles
            ->filter(fn (Documentation $article) => $article->trashed())
            ->mapWithKeys(fn (Documentation $article) => [$article->id => ArticleIdMap::counterpart($article->id)])
            ->filter();
        $moved = $counterparts->isEmpty() ? [] : $this->works()->whereKey($counterparts->values()->all())->pluck('id')->all();

        return $counterparts->intersect($moved)->all() + $articles->mapWithKeys(fn (Documentation $article) => [$article->id => $article->id])->all();
    }

    private function findByCurrentId(int $id): Documentation|Implementation|null
    {
        return $this->works()->find($id) ?? $this->documentations()->find($id);
    }

    private function isVisibleToViewer(Documentation|Implementation $article): bool
    {
        return $article instanceof Documentation
            ? $article->isPublished() || Documentation::viewerCanSeeDrafts()
            : $article->is_visible || Implementation::viewerCanSeeHidden();
    }

    /** @return Builder<Documentation> */
    private function documentations(): Builder
    {
        return Documentation::query()->articles()
            ->with([
                'scope',
                'techniques' => fn ($query) => $this->orderById($query),
                'implementations' => fn ($query) => $this->orderById($query->visibleToViewer()),
            ]);
    }

    /**
     * 不套 `ImpliedBaseTechniques`：文章談到 Vue 又談到 Vue 3 時兩個都要列，跟搬之前的文章一樣。
     *
     * @return Builder<Implementation>
     */
    private function works(): Builder
    {
        return Implementation::query()->whereHas('articleContent')
            ->with([
                'scope',
                'articleContent.techniques' => fn ($query) => $this->orderById($query),
                'articleContent.projects' => fn ($query) => $this->orderById($query->visibleToViewer()),
            ]);
    }

    /**
     * 技術與專案固定照 id 排。沒寫排序時順序看資料庫怎麼查，搬到另一張連結表之後，同一篇文章的技術順序可能會變。
     *
     * @template TQuery of Builder|Relation
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    private function orderById(Builder|Relation $query): Builder|Relation
    {
        return $query->orderBy($query->qualifyColumn('id'));
    }
}
