<?php

namespace App\Traits;

use App\Logging\AdminAudit;
use App\Models\Implementation;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

trait SyncsPivotRelations
{
    /**
     * 把已驗證的 [{id, relation_id}, ...] 陣列，轉換成 belongsToMany::sync() 預期的
     * [id => ['relation_id' => ...]] 格式。
     */
    protected function pivotSyncData(array $items): array
    {
        return collect($items)
            ->mapWithKeys(fn (array $item) => [$item['id'] => ['relation_id' => $item['relation_id']]])
            ->all();
    }

    /**
     * sync() 並記下稽核紀錄。pivot 沒有自己的 model，sync() 不會觸發任何 model 事件，
     * AdminAudit 的 observer 看不到，所以在這裡把 sync() 回傳的增減交給它。
     *
     * 清單裡沒有的連結會移除，只有連到文章（存成作品的）的不會：文章的連結由文章自己管理。技術的讀取端點把文章
     * 列在另一個欄位，前端把讀到的實作原樣送回時不會有它們；文件那一端的則是文章的引用。
     *
     * 技術與實作之間的邊（`technique_implementation`），這次新增或改了述詞的列標成站主指定（`manually_set_at`），
     * 不然從編輯頁改的邊隔天又被 GitHub 同步改回去（見 `SaveReposDataService`）。述詞沒變、只是跟著整份清單
     * 重送的列不標：sync() 對既有的列一律下 UPDATE，從回傳值分不出哪些真的改了，所以先記下原本的述詞來比。
     * 文章的連結都不標：同步不會動它，標了只會讓技術的連結清單誤把它列成手動指定。
     */
    protected function syncPivot(BelongsToMany $relation, array $items): void
    {
        $data = $this->pivotSyncData($items);
        $current = $this->currentRelationIds($relation);
        $before = $this->ownerSetsPredicates($relation) ? $current : null;
        $articleIds = $this->articleIds($relation, [...array_keys($current), ...array_keys($data)]);

        $changes = $relation->sync($data, detaching: false);
        $detach = array_values(array_diff(array_keys($current), array_keys($data), $articleIds));
        if ($detach !== []) {
            $relation->detach($detach);
            $changes['detached'] = $detach;
        }
        AdminAudit::pivotSynced($relation, $changes);

        if ($before === null) {
            return;
        }

        $changed = collect($data)
            ->except($articleIds)
            ->filter(fn (array $pivot, int|string $relatedId) => ($before[$relatedId] ?? []) !== [(int) $pivot['relation_id']])
            ->keys()
            ->all();

        if ($changed !== []) {
            $relation->newPivotQuery()
                ->whereIn($relation->getQualifiedRelatedPivotKeyName(), $changed)
                ->update(['manually_set_at' => now()]);
        }
    }

    /** 只有技術與專案之間的邊由 GitHub 同步管理；其他連結表沒有 `manually_set_at`，文章的技術同步也不會動。 */
    private function ownerSetsPredicates(BelongsToMany $relation): bool
    {
        $owner = $relation->getParent();

        return $relation->getTable() === 'technique_implementation' && ! ($owner instanceof Implementation && $owner->isArticle());
    }

    /**
     * 連結另一端是實作時，其中的文章；另一端是別種資料時一定是空的。含已軟刪除的：文章還原之後連結要還在。
     *
     * @param  list<int|string>  $relatedIds
     * @return list<int>
     */
    private function articleIds(BelongsToMany $relation, array $relatedIds): array
    {
        return $relation->getRelated() instanceof Implementation && $relatedIds !== []
            ? Implementation::withTrashed()->articles()->whereKey($relatedIds)->pluck('id')->all()
            : [];
    }

    /** @return array<int|string, list<int>> 另一端的 id => 這一對目前的述詞 id */
    private function currentRelationIds(BelongsToMany $relation): array
    {
        return $relation->newPivotQuery()
            ->get([$relation->getRelatedPivotKeyName(), 'relation_id'])
            ->groupBy($relation->getRelatedPivotKeyName())
            ->map(fn ($rows) => $rows->pluck('relation_id')->map(fn ($id) => (int) $id)->sort()->values()->all())
            ->all();
    }
}
