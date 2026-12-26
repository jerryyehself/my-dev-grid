<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 新增 `article_contents`：文章之後改成作品（`implementations` 的一種），文章專屬的欄位放在這張側表，
 * 一篇文章一列。這一步只建空表，還沒有程式讀寫它。
 *
 * - 不加在 `implementations`：專案用不到這些欄位；分開放，讀作品的 API 也不會不小心把內文帶出去。
 *   有這一列的作品就是文章，不用再靠分類猜。
 * - 主鍵就是 `implementation_id`，所以一個作品最多一列，文章的編號就是作品的 id，不另外存編號。
 * - 作品真的刪掉（force delete）時內容跟著刪；軟刪除不影響，還原後內文還在。
 * - `body` 必填：沒有內文的文章存空字串。`documentations.body` 可為 NULL，是因為那張表還有外部文件。
 * - 其他欄位的型別與意思跟 `documentations` 的同名欄位相同，搬過來時不用轉換。
 * - `(source_repo, source_key)` 唯一：同一份原稿只能對到一篇文章。手寫的文章兩欄都是 NULL，SQLite 與
 *   PostgreSQL 都把 NULL 當成彼此不同，不會互相衝突。這張表沒有 `deleted_at`，軟刪除的作品仍然佔著這組鍵，
 *   重新匯入不會把刪掉的文章帶回來。索引跟著空表一起建，沒有資料要掃，也沒有人在用這張表，不需要 CONCURRENTLY。
 */
return new class extends Migration
{
    public function up(): void
    {
        // 外鍵會對 implementations 拿 SHARE ROW EXCLUSIVE，排隊等鎖時會擋住後面對 implementations 的寫入；等太久就放棄這次部署
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }

        Schema::create('article_contents', function (Blueprint $table) {
            $table->foreignId('implementation_id')->primary()->comment('所屬的作品（implementations.id），也是文章的編號')->constrained('implementations')->cascadeOnDelete();
            $table->text('body')->comment('內文（Markdown 原文），逐字保存；沒有內文是空字串');
            $table->timestamp('creation_date')->nullable()->comment('文章的建立日期，顯示與排序用');
            $table->string('source_repo')->nullable()->comment('匯入來源的 repo');
            $table->string('source_key')->nullable()->comment('來源文章的 slug（front matter），同一個 repo 內唯一');
            $table->text('source_path')->nullable()->comment('來源檔案在 repo 裡的路徑');
            $table->char('source_blob_sha', 40)->nullable()->comment('匯入時來源檔案的 git blob SHA-1');
            $table->char('source_commit_sha', 40)->nullable()->comment('匯入時來源 repo 的 commit SHA-1');
            $table->timestamp('source_imported_at')->nullable()->comment('最後一次匯入的時間');
            $table->char('source_body_hash', 64)->nullable()->comment('匯入時寫入的標題、日期與內文的 SHA-256（hex）');
            $table->timestamps();

            $table->unique(['source_repo', 'source_key']);
        });
    }

    public function down(): void
    {
        // 表裡如果已經有文章，內文會一起消失、回不來；正式環境退版不跑 down()（docs/zero-downtime-migrations.md §5.4）
        Schema::dropIfExists('article_contents');
    }
};
