<?php

namespace App\Services;

use App\Models\Technique;
use Illuminate\Validation\ValidationException;

/**
 * 合併前先列出會搬、會刪哪些連結，以及擋住合併的衝突。
 *
 * 判斷全部來自 `TechniqueMerger::plan()`，這裡只把計畫裡的列換成看得懂的名稱，不要在這裡加任何合併規則。
 */
final class TechniqueMergePreview
{
    public function __construct(
        private readonly TechniqueMerger $merger,
        private readonly TechniqueLinks $links,
    ) {}

    /**
     * 有衝突時合併整個不做，所以搬與刪的清單都是空的。
     *
     * @return array{can_merge: bool, moved: list<array<string, mixed>>, removed: list<array<string, mixed>>, conflicts: list<array<string, mixed>>}
     *
     * @throws ValidationException 兩筆技術不能合併（只差版本，或改用對象已停用），跟真的合併同一個訊息
     */
    public function between(Technique $from, Technique $into): array
    {
        $plan = $this->merger->plan($from, $into);

        if ($plan->conflicts !== []) {
            return ['can_merge' => false, 'moved' => [], 'removed' => [], 'conflicts' => $this->conflicts($plan)];
        }

        return ['can_merge' => true, 'moved' => $this->moved($plan), 'removed' => $this->removed($plan), 'conflicts' => []];
    }

    /** @return list<array<string, mixed>> */
    private function moved(TechniqueMergePlan $plan): array
    {
        $entries = self::entries($plan->moved);
        // 同一條連結搬過去之後的樣子：相關的兩端可能對調，不能只把舊的 id 換掉
        $after = $this->links->describe(array_map(fn (array $entry) => ['table' => $entry['table'], 'row' => $entry['values'] + $entry['row']], $entries));

        $links = [];
        foreach ($this->describe($entries) as $index => $link) {
            $links[] = $link + ['after' => array_intersect_key($after[$index]['link'], array_flip(['subject_id', 'subject_title', 'object_id', 'object_title']))];
        }

        return TechniqueLinks::sorted($links);
    }

    /** @return list<array<string, mixed>> */
    private function removed(TechniqueMergePlan $plan): array
    {
        $entries = self::entries($plan->removed);

        $links = [];
        foreach ($this->describe($entries) as $index => $link) {
            $links[] = $link + ['reason' => $entries[$index]['reason']];
        }

        return TechniqueLinks::sorted($links);
    }

    /** @return list<array{reason: string, message: string, link: array<string, mixed>|null, existing_links: list<array<string, mixed>>}> */
    private function conflicts(TechniqueMergePlan $plan): array
    {
        // 先收齊每個衝突牽涉的列，一次查完名稱，再分回去
        $entries = [];
        foreach ($plan->conflicts as $conflict) {
            foreach (array_filter([$conflict['row'], ...$conflict['existing']]) as $row) {
                $entries[] = ['table' => $conflict['table'], 'row' => $row];
            }
        }
        $described = $this->describe($entries);

        $conflicts = [];
        foreach ($plan->conflicts as $conflict) {
            $conflicts[] = [
                'reason' => $conflict['reason'],
                'message' => $conflict['message'],
                'link' => $conflict['row'] === null ? null : array_shift($described),
                'existing_links' => array_splice($described, 0, count($conflict['existing'])),
            ];
        }

        return $conflicts;
    }

    /**
     * @param  list<array{table: string, row: array<string, mixed>, ...}>  $entries
     * @return list<array<string, mixed>> 順序跟 $entries 一樣
     */
    private function describe(array $entries): array
    {
        return array_map(
            fn (array $described) => $described['link'] + ['end_deleted' => $described['end_deleted']],
            $this->links->describe($entries),
        );
    }

    /**
     * 把「連結表 => 清單」攤平，每一筆帶著自己的連結表。
     *
     * @param  array<string, list<array<string, mixed>>>  $byTable
     * @return list<array<string, mixed>>
     */
    private static function entries(array $byTable): array
    {
        $entries = [];
        foreach ($byTable as $table => $items) {
            foreach ($items as $item) {
                $entries[] = ['table' => $table] + $item;
            }
        }

        return $entries;
    }
}
