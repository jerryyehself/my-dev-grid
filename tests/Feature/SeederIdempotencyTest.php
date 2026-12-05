<?php

namespace Tests\Feature;

use App\Models\Relation;
use App\Models\Scope;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * ScopeSeeder／RelationSeeder 要可以重複執行（2026-10-02）：原本全部用 create()，
 * 正式環境跑第二次就整份重複一次。改成以 name 為鍵「沒有才建」之後，重跑不能
 * 重複、不能蓋掉後台改過的內容、也不能把後台刪掉的建回來。
 */
class SeederIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    #[TestDox('seeder 重複執行不會產生重複資料')]
    public function test_running_twice_creates_no_duplicates()
    {
        $this->seed(DatabaseSeeder::class);
        $scopeCount = Scope::count();
        $relationCount = Relation::count();

        $this->seed(DatabaseSeeder::class);

        $this->assertSame(17, $scopeCount);
        $this->assertSame(38, $relationCount); // 15 筆＋技術版本的 isVersionOf／hasVersion＋兩對 about＋外部參考的兩組述詞＋改作與建置產物的兩對＋專案關於技術的一對＋詞表的 broader／narrower／related＋文章引文的 references／isReferencedBy、isPartOf／hasPart
        $this->assertSame($scopeCount, Scope::count());
        $this->assertSame($relationCount, Relation::count());
        $this->assertSame($scopeCount, Scope::distinct()->count('name'));
        $this->assertSame($relationCount, Relation::distinct()->count('name'));
    }

    #[TestDox('seeder 重複執行後，反向配對仍互相指向')]
    public function test_running_twice_keeps_every_reverse_pair_mutual()
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        foreach (Relation::all() as $relation) {
            $this->assertNotNull($relation->reverse_id, "{$relation->name} 沒有反向關係");
            $this->assertSame(
                $relation->id,
                Relation::find($relation->reverse_id)->reverse_id,
                "{$relation->name} 的反向關係沒有指回來"
            );
        }
    }

    #[TestDox('重跑 seeder 不會覆蓋後台修改過的內容')]
    public function test_rerun_does_not_overwrite_edits_made_in_the_admin()
    {
        $this->seed(DatabaseSeeder::class);
        Scope::where('name', 'post')->first()->update(['comment' => '後台改過的說明']);
        Relation::where('name', 'uses')->first()->update(['note' => '後台改過的述詞說明']);

        $this->seed(DatabaseSeeder::class);

        $this->assertSame('後台改過的說明', Scope::where('name', 'post')->value('comment'));
        $this->assertSame('後台改過的述詞說明', Relation::where('name', 'uses')->value('note'));
    }

    #[TestDox('重跑 seeder 不會重建後台刪除的資料')]
    public function test_rerun_does_not_recreate_rows_deleted_in_the_admin()
    {
        $this->seed(DatabaseSeeder::class);
        Scope::where('name', 'picture')->first()->delete();
        Relation::where('name', 'precedes')->first()->delete();

        $this->seed(DatabaseSeeder::class);

        $this->assertSame(0, Scope::where('name', 'picture')->count());
        $this->assertSame(1, Scope::withTrashed()->where('name', 'picture')->count());
        $this->assertSame(0, Relation::where('name', 'precedes')->count());
        $this->assertSame(1, Relation::withTrashed()->where('name', 'precedes')->count());
    }
}
