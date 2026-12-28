<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 把 `implementations` 的 23–33 號留給之後要搬進來的文章，讓同步或後台新增的專案拿不到這幾號。
 *
 * 11 篇文章（`documentations` 的 12–22 號）之後會搬進 `implementations`，編號固定加 11，舊網址才能一對一轉到新網址。
 * 搬之前如果有新專案先用掉其中一號，對照就壞了，所以先把流水號推過去。這支不搬文章，也不新增、修改、刪除任何一列資料，
 * 只動流水號；下一個新專案至少從 34 號開始，中間跳號是預期的。
 *
 * 做法：
 * 1. 12–22 號沒有任何文章（分類是 `post`，含草稿與已軟刪除的）就跳過：全新的資料庫、測試環境沒有要搬的文章。
 *    只要有一篇就往下做，不要求 11 篇到齊：多保留只是跳號，少保留會讓編號被佔走。
 * 2. PostgreSQL 鎖住 `implementations` 的寫入（SHARE ROW EXCLUSIVE，不擋讀取）：等進行中的寫入結束，之後的寫入等這支做完，
 *    檢查完到推流水號之間不會有人取號。最多等 5 秒，等不到就報錯、放棄這次部署。
 * 3. 23–33 號已經有列就丟例外，流水號不動。用 `DB::table()` 查，不公開（`is_visible = false`）與已軟刪除的列都算：
 *    它們一樣佔著主鍵。訊息只列編號，不列名稱。遇到時不要移動專案，改用另一段沒有人用的編號。
 * 4. 流水號設成「33、目前流水號、目前最大 id」裡最大的，所以不會倒退，跑幾次結果都一樣。
 *
 * 兩種資料庫的差別：
 * - PostgreSQL：流水號是獨立的 sequence，用 `setval()` 推。`setval()` 不跟著 transaction 退回，所以放在所有檢查之後；
 *   推完才失敗的話流水號會停在新的位置，沒有壞處，重跑也一樣。
 * - SQLite（本機、測試）：`id` 是 AUTOINCREMENT，用過的最大編號記在 `sqlite_sequence`，改那一列效果相同，而且會跟著
 *   transaction 退回。這張表要等第一次新增專案才有 `implementations` 那一列，沒有就補一列。SQLite 沒有 `LOCK TABLE`，不鎖。
 */
return new class extends Migration
{
    /** 要搬的文章在 `documentations` 的編號（起、訖） */
    public const ARTICLE_IDS = [12, 22];

    /** 留給文章的 `implementations` 編號（起、訖） */
    public const RESERVED_IDS = [23, 33];

    public function up(): void
    {
        // PostgreSQL 的 migrator 本來就會包 transaction；自己再包一層，SQLite 與直接呼叫時也一樣
        DB::transaction(function () {
            if (! $this->hasArticlesToMove()) {
                Log::info('保留文章編號：沒有要搬的文章，跳過');

                return;
            }

            $pgsql = DB::getDriverName() === 'pgsql';

            if ($pgsql) {
                DB::statement("SET LOCAL lock_timeout = '5s'");
                DB::statement('LOCK TABLE implementations IN SHARE ROW EXCLUSIVE MODE');
            }

            $taken = DB::table('implementations')->whereBetween('id', self::RESERVED_IDS)->orderBy('id')->pluck('id');
            if ($taken->isNotEmpty()) {
                throw new RuntimeException(sprintf(
                    '保留文章編號：implementations 的 %d–%d 號已經有資料（id：%s，含不公開與已軟刪除的），流水號沒有變動。請改用另一段沒有人用的編號，不要移動既有的列。',
                    ...[...self::RESERVED_IDS, $taken->implode('、')],
                ));
            }

            $maxId = (int) DB::table('implementations')->max('id');
            $pgsql ? $this->advancePostgres($maxId) : $this->advanceSqlite($maxId);

            // 不記流水號的數字：migrate 成功時的輸出會印在公開的部署日誌
            Log::info('保留文章編號：完成，新專案不會拿到保留的編號');
        });
    }

    /**
     * 刻意不做事：流水號退回去沒有用處，反而會讓新專案拿到保留的編號，或撞上這支之後已經建立的列。
     * 跳號不影響任何功能，要退這支改動時流水號留在原處就好。
     */
    public function down(): void
    {
        //
    }

    /** 不濾掉草稿與已軟刪除的文章，也不看分類是否已刪除：寧可多保留。 */
    private function hasArticlesToMove(): bool
    {
        return DB::table('documentations')
            ->whereBetween('id', self::ARTICLE_IDS)
            ->whereIn('type', DB::table('scopes')->where('name', 'post')->select('id'))
            ->exists();
    }

    private function advancePostgres(int $maxId): void
    {
        $sequence = DB::scalar("SELECT pg_get_serial_sequence('implementations', 'id')");
        if ($sequence === null) {
            // setval(NULL, …) 不會報錯、只是什麼都不做，會變成以為保留了其實沒有
            throw new RuntimeException('保留文章編號：找不到 implementations.id 的流水號，沒有保留。');
        }

        // pg_get_serial_sequence() 回傳的名稱已經加好 schema 與引號，可以直接放進 SQL
        $current = (int) DB::scalar("SELECT last_value FROM {$sequence}");
        DB::select('SELECT setval(CAST(? AS regclass), ?)', [$sequence, $this->target($current, $maxId)]);
    }

    private function advanceSqlite(int $maxId): void
    {
        $current = (int) DB::table('sqlite_sequence')->where('name', 'implementations')->value('seq');
        DB::table('sqlite_sequence')->updateOrInsert(['name' => 'implementations'], ['seq' => $this->target($current, $maxId)]);
    }

    private function target(int $current, int $maxId): int
    {
        return max(self::RESERVED_IDS[1], $current, $maxId);
    }
};
