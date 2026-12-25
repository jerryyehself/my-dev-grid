<?php

namespace App\Services;

use App\Models\EntityRelation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Technique;
use App\Models\TechniqueImplementationLink;
use Illuminate\Support\Collection;

/**
 * 輸出專案與技術的連結時，拿掉版本已經代表到的那一條。
 *
 * 同一個專案同時連到沒有版本的技術（Vue）和它的版本（Vue 3，`Vue 3 isVersionOf Vue`）時，只輸出版本那一條：
 * 用哪一版已經知道了，沒有版本的那一條從 `isVersionOf` 推得出來。只看兩端有沒有連到，不看兩條邊各是什麼述詞。
 * 只影響讀取的輸出，資料庫的列照舊。圖譜、最短路徑、首頁版面與實作、技術的讀取端點都用這一份規則；
 * 寫入端點的回應，以及管理資料用的述詞的邊清單（`RelationEdgeQuery`）與技術的連結清單（`TechniqueLinks`，另外標出
 * 哪幾條會被略過），照樣列出資料庫裡的每一條。
 *
 * 版本關係在建立時一次讀完，之後逐一判斷不再查資料庫。
 */
final class ImpliedBaseTechniques
{
    /** @param  array<int, list<int>>  $basesByVersion  版本的技術 id => 它是哪些沒有版本之技術的版本 */
    private function __construct(private readonly array $basesByVersion) {}

    public static function fromDatabase(): self
    {
        $isVersionOf = Relation::resolveByName('isVersionOf');
        if ($isVersionOf === null) {
            return new self([]);
        }

        // 述詞棄用、改用別條之後，舊述詞建的版本邊一樣算（跟同步判斷邊在不在同一套）
        $edges = EntityRelation::where('entity_type', 'technique')
            ->whereIn('relation_id', Relation::idsResolvingTo($isVersionOf->id))
            ->get(['subject_id', 'object_id']);

        // 軟刪除的技術不在裡面：它的連結不會輸出，不能反過來讓沒有版本的那一條消失
        $techniques = Technique::whereIn('id', $edges->pluck('subject_id')->concat($edges->pluck('object_id'))->unique())
            ->get(['id', 'version'])
            ->keyBy('id');

        $basesByVersion = [];
        foreach ($edges as $edge) {
            $version = $techniques->get($edge->subject_id);
            $base = $techniques->get($edge->object_id);

            // 主詞要有版本、受詞要沒有版本：合併或手動改資料可能讓 isVersionOf 連到別種組合，
            // 那種情況分不出哪一條是多的，兩條都留
            if ($version !== null && $base !== null && filled($version->version) && blank($base->version)) {
                $basesByVersion[$version->id][] = $base->id;
            }
        }

        return new self($basesByVersion);
    }

    /**
     * 從 `technique_implementation` 的列裡拿掉多出來的那幾列，專案之間互不影響。
     *
     * @template TLink of object
     *
     * @param  Collection<int, TLink>  $links  每一列要有 `technique_id` 與 `implementation_id`
     * @return Collection<int, TLink>
     */
    public function withoutImpliedLinks(Collection $links): Collection
    {
        $implied = $links->groupBy('implementation_id')
            ->map(fn (Collection $rows) => $this->among($rows->pluck('technique_id')));

        return $links
            ->reject(fn (object $link) => isset($implied[$link->implementation_id][(int) $link->technique_id]))
            ->values();
    }

    /** 把專案已載入的 `techniques` 換成過濾後的清單。只改記憶體裡的這一份，給讀取端點輸出用。 */
    public function applyToImplementation(Implementation $implementation): void
    {
        $implied = $this->among($implementation->techniques->modelKeys());

        $implementation->setRelation(
            'techniques',
            $implementation->techniques->reject(fn (Technique $technique) => isset($implied[$technique->id]))->values(),
        );
    }

    /**
     * 從技術這一端看的同一條規則：把技術已載入的 `implementations` 裡，同時連到它某個版本的專案拿掉。
     */
    public function applyToTechnique(Technique $technique): void
    {
        $covered = $this->versionsByImplementation($technique);

        $technique->setRelation(
            'implementations',
            $technique->implementations->reject(fn (Implementation $implementation) => isset($covered[$implementation->id]))->values(),
        );
    }

    /**
     * 同時連到 $technique 某個版本的專案：讀取端點略過 $technique 連到這些專案的連結。
     *
     * @return array<int, list<int>> 專案 id => 它連到的版本（技術 id，由小到大）
     */
    public function versionsByImplementation(Technique $technique): array
    {
        $versionIds = array_keys(array_filter(
            $this->basesByVersion,
            fn (array $baseIds) => in_array($technique->id, $baseIds, true),
        ));
        if ($versionIds === []) {
            return [];
        }

        $versions = [];
        $links = TechniqueImplementationLink::whereIn('technique_id', $versionIds)->distinct()->orderBy('technique_id')
            ->get(['implementation_id', 'technique_id']);
        foreach ($links as $link) {
            $versions[(int) $link->implementation_id][] = (int) $link->technique_id;
        }

        return $versions;
    }

    /**
     * 一個專案連到的技術裡，要從輸出拿掉的那幾個。
     *
     * @param  iterable<int>  $techniqueIds  這個專案連到的技術 id
     * @return array<int, true> 以技術 id 為 key
     */
    private function among(iterable $techniqueIds): array
    {
        $implied = [];
        foreach ($techniqueIds as $id) {
            foreach ($this->basesByVersion[(int) $id] ?? [] as $baseId) {
                $implied[$baseId] = true;
            }
        }

        return $implied;
    }
}
