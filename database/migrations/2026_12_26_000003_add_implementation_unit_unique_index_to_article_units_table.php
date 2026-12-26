<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 同一個作品底下，一個 `unit_id` 只能有一個段落單位，跟既有的 `(article_id, unit_id)` 對稱。
 *
 * 也當成 `implementation_id` 外鍵的索引：找一個作品的單位、刪作品時連帶刪單位，都靠它。
 *
 * 還沒掛到作品的單位 `implementation_id` 是 NULL、還沒有 ID 的單位 `unit_id` 是 NULL，都不受影響：
 * PostgreSQL 的唯一索引預設 NULLS DISTINCT，SQLite 也把每個 NULL 當成不同的值。
 *
 * PostgreSQL 上分兩步，不用 `unique()->online()`（見 docs/zero-downtime-migrations.md §4.3）：
 *
 * 1. `CREATE UNIQUE INDEX CONCURRENTLY`：不擋讀寫，但不能在 transaction 裡跑，所以這支關掉 transaction。
 * 2. `ADD CONSTRAINT ... UNIQUE USING INDEX` 把索引掛成約束：只改目錄、很快，但要拿 ACCESS EXCLUSIVE，
 *    排隊等鎖時會擋住後面的查詢。包在自己的 transaction 裡加 `SET LOCAL lock_timeout`，等太久就放棄這次部署。
 *
 * 不用整個連線的 `SET lock_timeout`：它也會套到第 1 步，CONCURRENTLY 要等表上進行中的 transaction 結束，
 * 等超過時限就失敗，留下 INVALID 索引。
 *
 * 這支失敗時不會記進 `migrations` 表，但第 1 步建好的索引（INVALID，或已建好但還沒掛成約束）會留著，
 * 重跑會撞 already exists。先刪掉再重跑：
 * `DROP INDEX CONCURRENTLY IF EXISTS article_units_implementation_id_unit_id_unique;`
 * 索引已經掛成約束（這支其實跑完了）時，這句會報錯、不會刪掉，要改成補記這支，步驟見上面那份文件的 §4.3。
 */
return new class extends Migration
{
    // CREATE INDEX CONCURRENTLY 不能在 transaction 裡跑
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            Schema::table('article_units', function (Blueprint $table) {
                $table->unique(['implementation_id', 'unit_id']);
            });

            return;
        }

        DB::statement('CREATE UNIQUE INDEX CONCURRENTLY article_units_implementation_id_unit_id_unique ON article_units (implementation_id, unit_id)');

        DB::transaction(function () {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement('ALTER TABLE article_units ADD CONSTRAINT article_units_implementation_id_unit_id_unique UNIQUE USING INDEX article_units_implementation_id_unit_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('article_units', function (Blueprint $table) {
            $table->dropUnique(['implementation_id', 'unit_id']);
        });
    }
};
