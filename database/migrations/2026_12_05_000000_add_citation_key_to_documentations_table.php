<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 文章引用的外部來源：文章來源節裡的每個網址會建成一筆文件，重新匯入、兩篇文章
 * 引用同一頁時，要對回同一筆，不能再建一筆。`citation_key` 是對回同一筆用的鍵：網址正規化之後的
 * 結果（規則見 `ArticleCitationExtractor`），建立時寫入、之後不跟著 `url` 改。
 *
 * 不直接拿 `url` 比對，是因為 `url` 在後台可以改：改過之後下次匯入就對不到，會再建一筆重複的。
 * 唯一索引在下一支 migration。
 *
 * 可為 NULL、沒有回填：只有引文流程建的文件才有這個鍵，手寫的文章、同步建的官方文件都是 NULL。
 * migrate Job 在新版程式接流量之前跑，舊版程式不讀這一欄，照常運作。
 *
 * 刻意不加進 `Documentation::$fillable`、`DocumentationResource` 與文件的 FormRequest：
 * 只有引文流程會寫這一欄，不透過 API 公開，也不能從 API 修改。
 */
return new class extends Migration
{
    public function up(): void
    {
        // 加欄位要拿 ACCESS EXCLUSIVE，排隊等鎖時會擋住後面的查詢；等太久就放棄這次部署
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }

        Schema::table('documentations', function (Blueprint $table) {
            $table->string('citation_key')->nullable()->comment('引文的去重鍵：網址正規化後的結果，只有文章引文建的文件才有');
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }

        Schema::table('documentations', function (Blueprint $table) {
            $table->dropColumn('citation_key');
        });
    }
};
