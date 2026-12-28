<?php

namespace App\Services;

use App\Enums\ResLabelType;
use App\Logging\AdminAudit;
use App\Models\Relation;
use App\Models\ResLabel;
use App\Models\Technique;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 把一筆技術合併進另一筆：舊的那筆（$from）停用、改用留下來的那筆（$into），連結搬過去。
 *
 * 分兩段：`plan()` 只讀資料，算出每一條連結要搬、要刪還是有衝突；`merge()` 算出同一份計畫，沒有衝突才照著寫。
 * 合併預覽（`TechniqueMergePreview`）也呼叫 `plan()`，規則只有這一份，預覽跟真的合併不會各說各話。
 *
 * 寫入全部在一個 transaction 裡做，任何一步不行就整個回滾，什麼都不改：
 *
 * 1. $from 標為停用，改用 $into（`Technique::deprecate()`）。
 * 2. $from 的正式名（含版本）寫成 $into 的隱藏別名（hidden），同步與名稱比對之後經別名接到 $into。
 *    跟 $into 的正式名或既有別名正規化後相同的就不寫（同一個 res 的同一個字串只能有一種標籤）。
 * 3. $from 在 `technique_implementation`、`documentation_technique`、`entity_relations` 的連結改接到 $into：
 *    - 改接後跟 $into 既有的連結完全相同（同一個另一端、同一個述詞），刪掉 $from 那一列，留下 $into 那一列，
 *      但保留兩列裡較早的 `created_at`（照 `2026_09_30_190200_merge_duplicate_techniques.php` 的前例）：
 *      那是這條邊真正加入的時間，公開成 `/api/graph` 邊的 `added_at`。`created_at` 是 null 代表開始記錄之前
 *      就存在，算最早。三張表都照這條規則。
 *    - $from 那列是後台指定過的（`manually_set_at`）、$into 那列不是時，把指定時間帶到 $into 那列，同步才不會
 *      改它的述詞。
 *    - `entity_relations` 改接後變成自己連自己（例如 $from isVersionOf $into），也刪掉。相關（related 一族）
 *      照只存一個方向的慣例，改接後讓 id 小的當主詞，所以改接的列另外記下原本的兩端。
 * 4. 刪掉的列記整列的值，改寫過的列記改寫前的值（`updated`），都進稽核紀錄（`AdminAudit::techniqueMerged()`），
 *    要還原時查得到。
 *
 * 改用對象的合格檢查（`TechniqueReplacementIsUsable`）在 transaction 外面做，所以進 transaction 後先鎖住兩筆技術
 * 再確認一次 $into 還在、還沒停用：同時送出 A→B 與 B→C 時，後到的那個會等前一個 commit，看到 B 已停用就擋下。
 *
 * 鎖技術之前，先拿跟後台新增、刪除上下位與相關同一組述詞鎖（`SemanticTechniqueEdges::lockPredicates()`），
 * 順序同樣是述詞 → 技術。合併要讀整張上下位判斷有沒有新問題，只鎖自己的兩筆技術的話，跟一次兩端不重疊的
 * 新增會各自檢查通過、合起來卻繞成環或讓相關與上下位重疊。不會死結的前提（`entity_relations` 的
 * `subject_id`／`object_id` 沒有外鍵）寫在 `SemanticTechniqueEdges` 的類別說明；替那兩欄加外鍵時要回來重新檢查。
 *
 * 擋下、整個不做（422，訊息在 `replaced_by_id`）的情況：
 * - 兩筆是同一個技術、只差版本（`assertMergeable()`）：版本是獨立的一筆，合併會讓連結記到錯的版本，或看不出是哪一版。
 * - 同一個另一端，$from 與 $into 用的述詞不同。後台編輯器一次以技術 id 為鍵存整份清單，同一對有兩列會撞唯一索引，
 *   這種要先在後台改成同一個述詞或刪掉一列。
 * - 改接後 $into 的分類不在述詞規定的主詞或受詞分類底下（跟 `RelationFitsLinkedScopes` 同一條規則）。
 * - 改接後上下位與相關違反詞表規則（環、相關又有上下位路徑、上位重複，見 `SemanticRelations::problems()`）。
 *   合併前就已經有的問題不算。
 *
 * 後三種是計畫裡的衝突（`TechniqueMergePlan::$conflicts`），預覽會逐條列出；第一種連計畫都不算，預覽也直接回 422。
 *
 * 取消停用（`Technique::undeprecate()`）不會把連結搬回來，要還原請照稽核紀錄。
 */
final class TechniqueMerger
{
    /** 有 technique_id 的連結表 => [另一端的欄位, 技術在述詞的哪一端]。 */
    private const PIVOTS = [
        'technique_implementation' => ['implementation_id', 'subject_id'],
        'documentation_technique' => ['documentation_id', 'object_id'],
    ];

    /**
     * @return array{moved: array<string, list<int>>, removed: array<string, list<array<string, mixed>>>, updated: array<string, list<array<string, mixed>>>, label_id: int|null}
     *
     * @throws ValidationException
     */
    public function merge(Technique $from, Technique $into): array
    {
        return DB::transaction(function () use ($from, $into) {
            SemanticTechniqueEdges::lockPredicates();
            [$from, $into] = $this->lockTechniques($from, $into);

            $plan = $this->plan($from, $into);
            if ($plan->conflicts !== []) {
                throw ValidationException::withMessages(['replaced_by_id' => array_values(array_unique(array_column($plan->conflicts, 'message')))]);
            }

            $this->apply($plan);
            $from->deprecate($into);
            $summary = [
                'moved' => array_map(fn (array $links) => array_map(fn (array $link) => (int) $link['row']['id'], $links), $plan->moved),
                'removed' => array_map(fn (array $links) => array_column($links, 'row'), $plan->removed),
                'updated' => $plan->updated,
                'label_id' => $this->addOldNameAsLabel($from, $into),
            ];
            AdminAudit::techniqueMerged($from, $into, $summary);

            return $summary;
        });
    }

    /**
     * 算出合併會怎麼動每一條連結，不寫資料庫。
     *
     * 連結一次讀進記憶體，依 id 順序逐條判斷，前一條搬動的結果後一條看得到（例如 $from 自己有兩條連到同一個實作、
     * 述詞不同，第一條搬過去之後第二條就是衝突）。查詢次數固定，不隨連結數增加。
     *
     * @throws ValidationException 兩筆技術不能合併（見 `assertMergeable()`）
     */
    public function plan(Technique $from, Technique $into): TechniqueMergePlan
    {
        $this->assertMergeable($from, $into);

        $plan = new TechniqueMergePlan;
        $before = SemanticRelations::fromDatabase();
        $newProblems = array_diff_key($before->merged($from->id, $into->id)->problems(), $before->problems());
        foreach ($newProblems as [$rule]) {
            $plan->conflict($rule, self::problemMessage($rule, $from, $into));
        }

        $ancestry = ScopeAncestry::fromDatabase();
        $relations = Relation::withTrashed()->get()->keyBy('id');
        // $into 的分類不在述詞規定的那一端分類底下時回訊息，可以搬回 null。述詞已被刪除時照樣搬（邊本來就留著）
        $scopeProblem = function (int $relationId, string $end) use ($ancestry, $relations, $from, $into): ?string {
            $relation = $relations->get($relationId);

            return $relation === null || $ancestry->matches((int) $into->type, (int) $relation->{$end})
                ? null
                : "「{$into->label}」的分類不符合述詞「{$relation->name}」，「{$from->label}」用這個述詞的連結搬不過去。";
        };

        foreach (self::PIVOTS as $table => [$otherColumn, $techniqueEnd]) {
            $this->planPivotRows($plan, $table, $otherColumn, $techniqueEnd, $from, $into, $scopeProblem);
        }
        $this->planEntityRelations($plan, $from, $into, $scopeProblem);

        return $plan;
    }

    /**
     * 兩筆技術能不能合併，跟它們有哪些連結無關的條件：$into 還沒停用，而且兩筆不是同一個技術的不同版本。
     *
     * 名稱用 `NomenResolver::normalize()` 比（大小寫、標點不同仍是同一個名稱）。版本只去掉頭尾空白再比，
     * 不正規化：標點拿掉之後「3.0」跟「30」會變成一樣，就擋不到了。名稱與版本都相同的是重複建立的同一筆，可以合併。
     *
     * @throws ValidationException
     */
    private function assertMergeable(Technique $from, Technique $into): void
    {
        if ($into->isDeprecated()) {
            throw self::unusable($into);
        }

        $name = NomenResolver::normalize($from->title);
        if ($name !== '' && $name === NomenResolver::normalize($into->title) && trim((string) $from->version) !== trim((string) $into->version)) {
            throw ValidationException::withMessages(['replaced_by_id' => ["「{$from->label}」跟「{$into->label}」是同一個技術，只差版本，不能合併：合併之後，連結會記到錯的版本，或看不出是哪一版。"]]);
        }
    }

    /**
     * @param  Closure(int, string): (string|null)  $scopeProblem
     */
    private function planPivotRows(TechniqueMergePlan $plan, string $table, string $otherColumn, string $techniqueEnd, Technique $from, Technique $into, Closure $scopeProblem): void
    {
        [$rows, $existing] = DB::table($table)->whereIn('technique_id', [$from->id, $into->id])->orderBy('id')->get()
            ->partition(fn (object $row) => (int) $row->technique_id === $from->id);
        $original = $rows->concat($existing)->mapWithKeys(fn (object $row) => [(int) $row->id => (array) $row]);
        /** @var array<int, list<object>> $intoRows 另一端的 id => 那時候已經連到 $into 的列 */
        $intoRows = $existing->groupBy($otherColumn)->map(fn ($group) => $group->values()->all())->all();

        foreach ($rows as $row) {
            $other = (int) $row->{$otherColumn};
            $twins = collect($intoRows[$other] ?? []);
            $same = $twins->first(fn (object $twin) => (int) $twin->relation_id === (int) $row->relation_id);

            if ($same !== null) {
                $plan->remove($table, $original[$row->id], TechniqueMergePlan::DUPLICATE);
                $carry = self::earlierCreatedAt($row, $same);
                if (($row->manually_set_at ?? null) !== null && ($same->manually_set_at ?? null) === null) {
                    $carry['manually_set_at'] = $row->manually_set_at;
                }
                $plan->updateKept($table, $same, $carry);

                continue;
            }

            if ($twins->isNotEmpty()) {
                $plan->conflict(
                    TechniqueMergePlan::DIFFERENT_PREDICATE,
                    "「{$into->label}」跟「{$from->label}」連到同一個{$this->noun($table)}（id {$other}）用的述詞不同，請先在後台改成同一個述詞或刪掉其中一條。",
                    $table,
                    $original[$row->id],
                    $twins->map(fn (object $twin) => $original[$twin->id])->values()->all(),
                );

                continue;
            }

            $problem = $scopeProblem((int) $row->relation_id, $techniqueEnd);
            if ($problem !== null) {
                $plan->conflict(TechniqueMergePlan::SCOPE_MISMATCH, $problem, $table, $original[$row->id]);

                continue;
            }

            $plan->move($table, $original[$row->id], ['technique_id' => $into->id]);
            $intoRows[$other][] = $row;
        }
    }

    /**
     * @param  Closure(int, string): (string|null)  $scopeProblem
     */
    private function planEntityRelations(TechniqueMergePlan $plan, Technique $from, Technique $into, Closure $scopeProblem): void
    {
        $table = 'entity_relations';
        $related = SemanticRelations::predicateFamilies()[SemanticRelations::RELATED];
        $rows = DB::table($table)->where('entity_type', 'technique')
            ->where(fn ($query) => $query->whereIn('subject_id', [$from->id, $into->id])->orWhereIn('object_id', [$from->id, $into->id]))
            ->orderBy('id')
            ->get();

        /** @var array<string, array<int, object>> $current 「述詞:主詞:受詞」 => 那時候的列（id => 列） */
        $current = [];
        foreach ($rows as $row) {
            $current["{$row->relation_id}:{$row->subject_id}:{$row->object_id}"][(int) $row->id] = $row;
        }

        foreach ($rows as $row) {
            [$oldSubject, $oldObject] = [(int) $row->subject_id, (int) $row->object_id];
            if ($oldSubject !== $from->id && $oldObject !== $from->id) {
                continue;
            }

            $subject = $oldSubject === $from->id ? $into->id : $oldSubject;
            $object = $oldObject === $from->id ? $into->id : $oldObject;
            $isRelated = in_array((int) $row->relation_id, $related, true);
            if ($isRelated && $subject > $object) {
                [$subject, $object] = [$object, $subject];
            }

            $twins = ($current["{$row->relation_id}:{$subject}:{$object}"] ?? [])
                + ($isRelated ? $current["{$row->relation_id}:{$object}:{$subject}"] ?? [] : []);
            unset($twins[(int) $row->id]);
            ksort($twins);
            $duplicate = $twins === [] ? null : reset($twins);

            if ($subject === $object || $duplicate !== null) {
                $plan->remove($table, (array) $row, $subject === $object ? TechniqueMergePlan::SELF_LINK : TechniqueMergePlan::DUPLICATE);
                if ($duplicate !== null) {
                    $plan->updateKept($table, $duplicate, self::earlierCreatedAt($row, $duplicate));
                }

                continue;
            }

            $relationId = (int) $row->relation_id;
            $problem = $scopeProblem($relationId, $oldSubject === $from->id ? 'subject_id' : 'object_id');
            if ($problem !== null) {
                $plan->conflict(TechniqueMergePlan::SCOPE_MISMATCH, $problem, $table, (array) $row);

                continue;
            }

            // 改接時兩端可能對調（相關照 id 小的當主詞），只記 id 還原不了方向
            $plan->move($table, (array) $row, ['subject_id' => $subject, 'object_id' => $object], recordOriginal: true);
            $current["{$relationId}:{$subject}:{$object}"][(int) $row->id] = $row;
        }
    }

    /** 照計畫的順序寫：順序跟判斷時一樣，搬過去的列才不會撞上還沒刪掉的重複列（唯一索引）。 */
    private function apply(TechniqueMergePlan $plan): void
    {
        foreach ($plan->writes as ['table' => $table, 'id' => $id, 'values' => $values]) {
            $row = DB::table($table)->where('id', $id);
            $values === null ? $row->delete() : $row->update($values + ['updated_at' => now()]);
        }
    }

    /**
     * 鎖住兩筆技術（依 id 排序，兩個合併同時進來也不會互相等成死結），回傳鎖住之後重讀的兩筆：
     * 停用狀態、名稱與版本都可能在驗證之後被改過，`plan()` 要用重讀的判斷。
     * SQLite 沒有列鎖，`lockForUpdate()` 不起作用；SQLite 的寫入本來就一次只有一個。
     *
     * @return array{0: Technique, 1: Technique}
     *
     * @throws ValidationException
     */
    private function lockTechniques(Technique $from, Technique $into): array
    {
        $locked = Technique::whereKey([$from->id, $into->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        abort_if($locked->get($from->id) === null, 404, '技術已刪除。');

        return [$locked->get($from->id), $locked->get($into->id) ?? throw self::unusable($into)];
    }

    private static function unusable(Technique $into): ValidationException
    {
        return ValidationException::withMessages(['replaced_by_id' => ["技術「{$into->label}」已刪除或已停用，請改用仍在使用的技術。"]]);
    }

    /**
     * 刪掉 $removed、留下 $kept 時，$kept 要改成的 `created_at`：兩列裡較早的那個。null 代表開始記錄之前就存在，算最早。
     * $kept 已經比較早（或一樣）時回空陣列。
     *
     * @return array<string, string|null>
     */
    private static function earlierCreatedAt(object $removed, object $kept): array
    {
        $removedAt = $removed->created_at ?? null;
        $keptAt = $kept->created_at ?? null;

        if ($keptAt === null || ($removedAt !== null && (string) $removedAt >= (string) $keptAt)) {
            return [];
        }

        return ['created_at' => $removedAt];
    }

    private function addOldNameAsLabel(Technique $from, Technique $into): ?int
    {
        $key = NomenResolver::normalize($from->label);
        $taken = $key === '' || $key === NomenResolver::normalize($into->label)
            || ResLabel::where('res_type', 'technique')->where('res_id', $into->id)->where('normalized', $key)->exists();
        if ($taken) {
            return null;
        }

        return ResLabel::create([
            'res_type' => 'technique',
            'res_id' => $into->id,
            'label' => $from->label,
            'label_type' => ResLabelType::Hidden,
            'note' => "合併前的正式名（technique #{$from->id}）",
        ])->id;
    }

    private function noun(string $table): string
    {
        return $table === 'technique_implementation' ? '實作' : '文件';
    }

    private static function problemMessage(string $rule, Technique $from, Technique $into): string
    {
        $what = match ($rule) {
            'cycle' => '上下位會繞成環',
            'related_in_hierarchy' => '標了相關的兩個技術會有上下位路徑',
            'redundant_broader' => '會有重複的上位（已經能經別的上位走到）',
            default => '會有自己連自己的上下位或相關',
        };

        return "把「{$from->label}」合併進「{$into->label}」之後{$what}，請先在後台調整上下位與相關。";
    }
}
