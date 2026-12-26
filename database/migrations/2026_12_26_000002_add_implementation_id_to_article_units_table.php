<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `article_units` 加 `implementation_id`，並把 `article_id` 改成可為空：文章之後改成作品，段落單位要能改掛到
 * 作品底下。這一步只準備欄位，沒有回填，也還沒有程式讀寫新欄位；唯一索引在下一支 migration。
 *
 * - 舊版程式寫入時不帶 `implementation_id`（存成 NULL），而且一定會帶 `article_id`，兩個改動都不影響它。
 * - 刪除行為：兩個外鍵都是連帶刪除，任何一邊的那一列真的刪掉（force delete），單位就跟著刪，**即使另一欄還指著
 *   存在的列**。所以要刪掉其中一邊的舊資料之前，先把那一欄清成 NULL，否則還在用的單位會一起消失。
 *   兩邊的軟刪除都不影響單位。
 * - 不用 `nullOnDelete`：作品刪掉之後會留下兩欄都是 NULL、不屬於任何文章的單位。
 * - PostgreSQL 上 `article_id` 不用 `change()`：它一定會送 `ALTER COLUMN ... TYPE`，型別沒變也會把這一欄的外鍵拆掉
 *   重建，連帶對 `documentations` 拿 ACCESS EXCLUSIVE，擋住所有讀文件的請求（在 PostgreSQL 16 上查 `pg_locks` 量過）。
 *   只送 `DROP NOT NULL` 就只鎖 `article_units`。
 */
return new class extends Migration
{
    public function up(): void
    {
        // 改 article_units 要拿 ACCESS EXCLUSIVE（擋讀寫），外鍵另外對 implementations 拿 SHARE ROW EXCLUSIVE（擋寫入）；
        // 排隊等鎖時會擋住後面的查詢，等太久就放棄這次部署
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }

        Schema::table('article_units', function (Blueprint $table) {
            // comment() 要寫在 constrained() 前面：後面的呼叫是設在外鍵上，欄位不會有註解
            $table->foreignId('implementation_id')->nullable()->comment('所屬的作品（implementations.id）；還掛在 documentations 的文章底下時是空值')->constrained('implementations')->cascadeOnDelete();
        });

        $this->setArticleIdNullable(true);
    }

    /**
     * 已經有單位只掛在作品底下（`article_id` 是 NULL）時停下來，不刪資料也不亂填：拿掉 `implementation_id` 之後，
     * 就分不出那些單位屬於哪一篇文章。
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }

        $orphans = DB::table('article_units')->whereNull('article_id')->count();
        if ($orphans > 0) {
            throw new RuntimeException("有 {$orphans} 個段落單位只掛在作品底下，退回後會不屬於任何文章；先處理這些單位再退");
        }

        Schema::table('article_units', function (Blueprint $table) {
            $table->dropConstrainedForeignId('implementation_id');
        });
        $this->setArticleIdNullable(false);
    }

    private function setArticleIdNullable(bool $nullable): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            Schema::table('article_units', function (Blueprint $table) use ($nullable) {
                $table->unsignedBigInteger('article_id')->nullable($nullable)->change();
            });

            return;
        }

        DB::statement('ALTER TABLE article_units ALTER COLUMN article_id '.($nullable ? 'DROP' : 'SET').' NOT NULL');
        // 原本的結構沒有這個註解，退回時拿掉
        DB::statement('COMMENT ON COLUMN article_units.article_id IS '.($nullable ? "'所屬的文章（documentations.id）；只掛在作品底下時是空值'" : 'NULL'));
    }
};
