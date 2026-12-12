<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 把兩條技術與專案之間的邊從 `subjectOfProject`（專案的主題是這個技術）改成 `usedBy`（專案用到這個技術）。
 *
 * - `vitest` → my-dev-grid-front：前端的套件清單裡有 vitest，是拿來跑測試的工具，不是專案的主題。
 * - `postgresql` → my-dev-grid：後端正式環境的資料庫是 PostgreSQL，同樣是「用到」，不是「主題」。
 *
 * 這兩條原本是 GitHub 同步只在 repo topic 看到、沒在語言統計或套件對照表找到證據時寫的 `subjectOfProject`
 * （見 `SaveReposDataService` 類別說明）。只影響圖譜上這兩條邊的述詞，不動節點，也不動其他邊：
 * 例如 vitest → laravel-migration-visualizer 一樣是 `subjectOfProject`，不在這支的範圍內。
 *
 * 跟 GitHub 同步的關係（為什麼同步不會改回去、也不會多長一列）：
 * - 改的時候同時設 `manually_set_at`，等於站主在後台指定過（跟 `ManualTechniqueEdges::set()` 改的欄位一樣）。
 *   `SaveReposDataService::link_project_to_techniques()` 遇到一對專案與技術有任何一列 `manually_set_at` 有值，
 *   整對不改述詞、不新增列，只更新那幾列的 `last_seen_at`，所以下次同步看到 topic 還是只有 vitest／postgresql，
 *   也不會把這兩列改回 `subjectOfProject`，或在旁邊另長一列 `subjectOfProject`。
 * - 就算沒有 `manually_set_at`，同步也只升不降（已經是 `usedBy` 的不改成 `subjectOfProject`）；設這一欄是讓之後
 *   依 `manually_set_at` 為 null 篩選的資料清理（例如 2026_11_23_000000 那支）也跳過這兩列。
 * - 站主之後在後台「交還給同步」會清掉 `manually_set_at`，同步照證據處理，仍然只升不降，不會降回 `subjectOfProject`。
 *
 * 做法：
 * - 技術用 title 找、專案用 url 找、述詞用 name 找，都要沒軟刪除而且剛好一筆。不寫死 id，正式環境與本機的 id 不同。
 *   找不到、或同一個條件對到好幾筆分不出是哪一筆，就跳過那一對並記一筆 warning log，不丟例外
 *   （全新的資料庫、測試環境都沒有這些資料，不能讓整批 migration 掛掉）。
 * - 每一對依序判斷：
 *   1. 已經有站主指定的列（`manually_set_at` 有值）：是 `usedBy` 就當作已經改好（包括這支跑過一次），什麼都不做；
 *      是別的述詞就跳過並記 warning，站主的決定優先。
 *   2. 已經有一列（沒指定過的）`usedBy`：跳過並記 warning。把 `subjectOfProject` 那列也改成 `usedBy` 會撞唯一索引
 *      （`implementation_id`＋`technique_id`＋`relation_id`），而且同一對有兩列是要站主自己看的狀況。
 *   3. 有一列 `subjectOfProject`（沒指定過）：改成 `usedBy`，`manually_set_at` 設成 CHANGED_AT。
 *   4. 都沒有：跳過並記 warning。
 *   同一對其他述詞的列（例如手動建的 `assists`）不碰。可重跑：跑第二次全部落在第 1 步，什麼都不改。
 * - 只改 `relation_id` 與 `manually_set_at` 兩欄，`created_at`、`updated_at`、`last_seen_at` 都不動。
 *   第 3 步只挑「`subjectOfProject` 而且 `manually_set_at` 是 null」的列，所以這兩欄的原值是確定的，`down()` 不用備份表
 *   就能完整還原；`updated_at` 不改也是這個原因：改了就得另存原值才還原得回去。
 * - `manually_set_at` 的值 CHANGED_AT 同時是記號：`down()` 只還原「這兩對、`usedBy`、`manually_set_at` 等於 CHANGED_AT」的列。
 *   站主之後在後台改過的列（`manually_set_at` 會變成當時的時間）、原本就是 `usedBy` 的列（`up()` 跳過的）都不會被改回去。
 * - 不改資料表結構，不新增也不刪除列。
 *
 * `down()` 只給本機與測試用；正式環境要退，寫新的 migration，不跑 rollback。
 */
return new class extends Migration
{
    /** 要改的邊：技術 title => 專案 url（`implementations.url`） */
    public const PAIRS = [
        'vitest' => 'https://github.com/jerryyehself/my-dev-grid-front',
        'postgresql' => 'https://github.com/jerryyehself/my-dev-grid',
    ];

    /** 改過的列的 manually_set_at，同時是 down() 認「這支 migration 改的」的記號 */
    public const CHANGED_AT = '2026-12-12 00:00:00';

    public function up(): void
    {
        DB::transaction(function () {
            $changed = [];
            $existing = [];
            $skipped = [];

            $usedBy = $this->relationId('usedBy');
            $about = $this->relationId('subjectOfProject');

            if ($usedBy === null || $about === null) {
                $skipped[] = $usedBy === null ? '述詞 usedBy' : '述詞 subjectOfProject';
            } else {
                foreach (self::PAIRS as $title => $url) {
                    $label = "{$title} → {$url}";
                    $pair = $this->pair($title, $url);
                    if ($pair === null) {
                        $skipped[] = $label.'（技術或專案找不到或不只一筆）';

                        continue;
                    }

                    $rows = DB::table('technique_implementation')->where($pair)->get(['id', 'relation_id', 'manually_set_at']);
                    $manual = $rows->whereNotNull('manually_set_at');
                    $usesRow = $rows->first(fn (object $row) => (int) $row->relation_id === $usedBy);
                    $aboutRow = $rows->first(fn (object $row) => (int) $row->relation_id === $about);

                    if ($manual->isNotEmpty()) {
                        if ($manual->contains(fn (object $row) => (int) $row->relation_id === $usedBy)) {
                            $existing[] = $label;
                        } else {
                            $skipped[] = $label.'（同一對已有站主指定的列）';
                        }
                    } elseif ($usesRow !== null) {
                        $skipped[] = $label.'（同一對已有 usedBy）';
                    } elseif ($aboutRow !== null) {
                        DB::table('technique_implementation')->where('id', $aboutRow->id)->update([
                            'relation_id' => $usedBy,
                            'manually_set_at' => self::CHANGED_AT,
                        ]);
                        $changed[] = $label;
                    } else {
                        $skipped[] = $label.'（同一對沒有 subjectOfProject）';
                    }
                }
            }

            if ($skipped !== []) {
                Log::warning('資料修正：vitest、postgresql 的邊改成 usedBy 時有項目被跳過', ['skipped' => $skipped]);
            }
            Log::info('資料修正：vitest、postgresql 的邊改成 usedBy', [
                'changed' => $changed,
                'already_used_by' => $existing,
                'skipped' => $skipped,
            ]);
        });
    }

    /**
     * 把 `up()` 改的列還原成 `subjectOfProject`、`manually_set_at` 清成 null：這兩對、`usedBy`、`manually_set_at` 等於 CHANGED_AT。
     * 同一對已經又有一列 `subjectOfProject`（`up()` 之後才建的）時，還原會撞唯一索引，那一對跳過並記 warning。
     */
    public function down(): void
    {
        DB::transaction(function () {
            $usedBy = $this->relationId('usedBy');
            $about = $this->relationId('subjectOfProject');
            if ($usedBy === null || $about === null) {
                return;
            }

            $skipped = [];
            foreach (self::PAIRS as $title => $url) {
                $pair = $this->pair($title, $url);
                if ($pair === null) {
                    continue;
                }

                if (DB::table('technique_implementation')->where($pair)->where('relation_id', $about)->exists()) {
                    $skipped[] = "{$title} → {$url}";

                    continue;
                }

                DB::table('technique_implementation')
                    ->where($pair)
                    ->where('relation_id', $usedBy)
                    ->where('manually_set_at', self::CHANGED_AT)
                    ->update(['relation_id' => $about, 'manually_set_at' => null]);
            }

            if ($skipped !== []) {
                Log::warning('資料修正退回：同一對已有 subjectOfProject，沒有還原', ['skipped' => $skipped]);
            }
        });
    }

    /** @return array{technique_id: int, implementation_id: int}|null 技術或專案找不到、或不只一筆時回 null */
    private function pair(string $title, string $url): ?array
    {
        $technique = $this->uniqueId('techniques', 'title', $title);
        $implementation = $this->uniqueId('implementations', 'url', $url);

        return $technique === null || $implementation === null
            ? null
            : ['technique_id' => $technique, 'implementation_id' => $implementation];
    }

    /** 沒軟刪除、欄位值完全相等的列剛好一筆才回 id；沒有或不只一筆都回 null */
    private function uniqueId(string $table, string $column, string $value): ?int
    {
        $ids = DB::table($table)->where($column, $value)->whereNull('deleted_at')->limit(2)->pluck('id');

        return $ids->count() === 1 ? (int) $ids->first() : null;
    }

    private function relationId(string $name): ?int
    {
        $id = DB::table('relations')->where('name', $name)->whereNull('deleted_at')->value('id');

        return $id === null ? null : (int) $id;
    }
};
