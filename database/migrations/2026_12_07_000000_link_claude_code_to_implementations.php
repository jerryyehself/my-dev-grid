<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 把技術「Claude Code」連到三個實際用它寫程式、提交程式碼的專案：述詞 `usedBy`（技術 usedBy 專案），
 * 讀的方向反過來就是「專案 uses Claude Code」。
 *
 * 為什麼是 `usedBy`、不是 `assists`／`assisted-by`：`RelationSeeder` 把兩組述詞的差別定義為
 * 「AI 只提供建議（assisted-by/assists），還是直接產出/執行成品（uses/usedBy）」。這三個專案裡，
 * Claude Code 直接寫程式並提交（commit 有共同作者署名、repo 有它的設定檔），屬於後者。
 * 其他實作沒有這類痕跡，不連。
 *
 * `technique_implementation` 一律以技術當主詞，所以存的是 `usedBy`，跟 GitHub 同步寫的邊同一個方向
 * （見 `SaveReposDataService::save_repos_data()`），圖譜 API 的邊是 source＝技術、target＝專案。
 *
 * 做法：
 * - 技術用 title 找（沒軟刪除，剛好一筆）；專案用 url 找（沒軟刪除，剛好一筆）；述詞用 name 找。不寫死 id，
 *   正式環境與本機的 id 不同。找不到、或同一個條件對到好幾筆分不出是哪一筆，就跳過那一筆並記一筆 warning log，不丟例外
 *   （全新的資料庫、測試環境都沒有這些資料，不能讓整批 migration 掛掉）。
 * - 只新增不修改：同一對已經有 `usedBy` 就不動；已經有站主指定過的列（`manually_set_at` 有值，任何述詞）或
 *   `subjectOfProject` 也跳過，因為同步規定同一對最多一列由它管、站主指定過的整對不再新增
 *   （見 `SaveReposDataService::link_project_to_techniques()`），多長一列之後後台編輯器依技術 id 同步時會撞唯一索引。
 *   其他述詞的列（例如手動建的 assists）不影響，照常新增。可重跑：跑第二次什麼都不新增。
 * - 新增的列 `created_at`／`updated_at`／`manually_set_at` 一律用 ADDED_AT，當成這支 migration 的記號：`down()` 只刪
 *   「這一對、`usedBy`、`created_at` 與 `manually_set_at` 都等於 ADDED_AT」的列，所以原本就存在的邊（`up()` 跳過的）
 *   不會被連帶刪掉。邊的加入時間因此顯示為 ADDED_AT 這天。
 * - 設 `manually_set_at`：這三條是站主點頭的邊，標成手動指定後，同步不改它的述詞，之後依 `manually_set_at` 為 null
 *   篩選的資料清理（例如 2026_11_23_000000 那支）也不會動到它們。
 * - 不改資料表結構，不備份（只新增列，`down()` 靠記號刪回去）。
 *
 * `down()` 只給本機與測試用；正式環境要退，寫新的 migration，不跑 rollback。
 */
return new class extends Migration
{
    /** 技術的 title */
    public const TECHNIQUE_TITLE = 'Claude Code';

    /** 要連的專案，用 `implementations.url` 找 */
    public const IMPLEMENTATION_URLS = [
        'https://github.com/jerryyehself/my-dev-grid',
        'https://github.com/jerryyehself/my-dev-grid-front',
        'https://github.com/jerryyehself/laravel-migration-visualizer',
    ];

    /** 新增的邊的 created_at／updated_at／manually_set_at，同時是 down() 認「這支 migration 建的」的記號 */
    public const ADDED_AT = '2026-12-07 00:00:00';

    public function up(): void
    {
        DB::transaction(function () {
            $inserted = [];
            $existing = [];
            $skipped = [];

            $technique = $this->uniqueId('techniques', 'title', self::TECHNIQUE_TITLE);
            $usedBy = $this->relationId('usedBy');
            $about = $this->relationId('subjectOfProject');

            if ($technique === null || $usedBy === null) {
                $skipped[] = $technique === null ? '技術 '.self::TECHNIQUE_TITLE : '述詞 usedBy';
            } else {
                foreach (self::IMPLEMENTATION_URLS as $url) {
                    $implementation = $this->uniqueId('implementations', 'url', $url);
                    if ($implementation === null) {
                        $skipped[] = $url;

                        continue;
                    }

                    $pair = ['technique_id' => $technique, 'implementation_id' => $implementation];
                    if (DB::table('technique_implementation')->where($pair)->where('relation_id', $usedBy)->exists()) {
                        $existing[] = $url;
                    } elseif (DB::table('technique_implementation')->where($pair)->whereNotNull('manually_set_at')->exists()) {
                        $skipped[] = $url.'（同一對已有站主指定的列）';
                    } elseif ($about !== null && DB::table('technique_implementation')->where($pair)->where('relation_id', $about)->exists()) {
                        $skipped[] = $url.'（同一對已有 subjectOfProject）';
                    } else {
                        DB::table('technique_implementation')->insert($pair + [
                            'relation_id' => $usedBy,
                            'manually_set_at' => self::ADDED_AT,
                            'created_at' => self::ADDED_AT,
                            'updated_at' => self::ADDED_AT,
                        ]);
                        $inserted[] = $url;
                    }
                }
            }

            if ($skipped !== []) {
                Log::warning('資料修正：Claude Code 連到專案時有項目被跳過', ['skipped' => $skipped]);
            }
            Log::info('資料修正：Claude Code 連到專案', [
                'inserted' => $inserted,
                'already_linked' => $existing,
                'skipped' => $skipped,
            ]);
        });
    }

    /**
     * 刪掉 `up()` 建的邊：這一對、`usedBy`、`created_at` 與 `manually_set_at` 都等於 ADDED_AT。原本就有的邊（時間不是記號）不刪。
     */
    public function down(): void
    {
        $technique = $this->uniqueId('techniques', 'title', self::TECHNIQUE_TITLE);
        $usedBy = $this->relationId('usedBy');
        if ($technique === null || $usedBy === null) {
            return;
        }

        $implementations = [];
        foreach (self::IMPLEMENTATION_URLS as $url) {
            $id = $this->uniqueId('implementations', 'url', $url);
            if ($id !== null) {
                $implementations[] = $id;
            }
        }

        DB::table('technique_implementation')
            ->where('technique_id', $technique)
            ->whereIn('implementation_id', $implementations)
            ->where('relation_id', $usedBy)
            ->where('created_at', self::ADDED_AT)
            ->where('manually_set_at', self::ADDED_AT)
            ->delete();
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
