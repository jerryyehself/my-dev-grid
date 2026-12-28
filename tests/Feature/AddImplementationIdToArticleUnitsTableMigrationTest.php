<?php

namespace Tests\Feature;

use App\Models\ArticleUnit;
use App\Models\Documentation;
use App\Models\Implementation;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\TestDox;
use RuntimeException;
use Tests\TestCase;

/**
 * 2026_12_26_000002_add_implementation_id_to_article_units_table 與
 * 2026_12_26_000003_add_implementation_unit_unique_index_to_article_units_table：段落單位可以掛在作品底下。
 *
 * 舊版程式的寫法（只帶 `article_id`）要照舊；兩個外鍵的刪除行為；down() 不能弄丟單位。
 * SQLite 與 PostgreSQL 都要成立。
 */
class AddImplementationIdToArticleUnitsTableMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const COLUMN_MIGRATION = 'migrations/2026_12_26_000002_add_implementation_id_to_article_units_table.php';

    private const INDEX_MIGRATION = 'migrations/2026_12_26_000003_add_implementation_unit_unique_index_to_article_units_table.php';

    /** down() 不能動到的既有欄位。 */
    private const ORIGINAL_COLUMNS = ['id', 'article_id', 'unit_id', 'parent_id', 'role', 'level', 'heading', 'content', 'content_hash', 'removed_at', 'is_container', 'footnotes', 'chunks', 'created_at', 'updated_at'];

    /** @param  array<string, mixed>  $overrides */
    private static function insertUnit(array $overrides): int
    {
        return DB::table('article_units')->insertGetId($overrides + [
            'unit_id' => 'a',
            'role' => 'body',
            'level' => 2,
            'heading' => '標題',
            'content' => '內容',
            'content_hash' => str_repeat('0', 64),
        ]);
    }

    #[TestDox('舊版程式的寫法（只帶 article_id）照舊，implementation_id 是 NULL')]
    public function test_rows_written_the_old_way_have_no_implementation(): void
    {
        self::insertUnit(['article_id' => $article = Documentation::factory()->create()->id]);

        $unit = ArticleUnit::sole();
        $this->assertSame($article, $unit->article_id);
        $this->assertNull($unit->implementation_id);
        $this->assertNull($unit->implementation);
    }

    #[TestDox('單位可以只掛在作品底下；指向不存在的作品會被外鍵擋下')]
    public function test_a_unit_can_belong_only_to_an_implementation(): void
    {
        $implementation = Implementation::factory()->create();
        self::insertUnit(['implementation_id' => $implementation->id]);

        $this->assertNull(ArticleUnit::sole()->article_id);
        $this->assertTrue(ArticleUnit::sole()->implementation->is($implementation));

        $this->expectException(QueryException::class);
        self::insertUnit(['implementation_id' => 999999]);
    }

    #[TestDox('不同作品可以用同一個 unit_id，還沒有 ID 或還沒掛作品的單位不受唯一索引影響')]
    public function test_null_ids_and_other_implementations_coexist(): void
    {
        [$first, $second] = Implementation::factory()->count(2)->create()->modelKeys();
        self::insertUnit(['implementation_id' => $first]);
        self::insertUnit(['implementation_id' => $second]);
        self::insertUnit(['implementation_id' => $first, 'unit_id' => null]);
        self::insertUnit(['implementation_id' => $first, 'unit_id' => null]);
        self::insertUnit(['article_id' => Documentation::factory()->create()->id]);
        self::insertUnit(['article_id' => Documentation::factory()->create()->id]);

        $this->assertDatabaseCount('article_units', 6);
    }

    #[TestDox('同一個作品的同一個 unit_id 插入第二列會被唯一索引擋下')]
    public function test_duplicate_unit_id_in_one_implementation_is_rejected(): void
    {
        $id = Implementation::factory()->create()->id;
        self::insertUnit(['implementation_id' => $id]);

        $this->expectException(UniqueConstraintViolationException::class);
        self::insertUnit(['implementation_id' => $id]);
    }

    #[TestDox('文章與作品軟刪除都不影響單位')]
    public function test_soft_deletes_keep_the_units(): void
    {
        $article = Documentation::factory()->create();
        $implementation = Implementation::factory()->create();
        self::insertUnit(['article_id' => $article->id, 'implementation_id' => $implementation->id]);

        $article->delete();
        $implementation->delete();

        $this->assertDatabaseCount('article_units', 1);
    }

    #[TestDox('文章或作品任一邊真的刪掉，單位就跟著刪，即使另一邊還在')]
    public function test_force_deleting_either_owner_deletes_the_units(): void
    {
        foreach (['article', 'implementation'] as $deleted) {
            $owners = ['article' => Documentation::factory()->create(), 'implementation' => Implementation::factory()->create()];
            self::insertUnit(['article_id' => $owners['article']->id, 'implementation_id' => $owners['implementation']->id]);
            $kept = self::insertUnit(['article_id' => Documentation::factory()->create()->id]);

            $owners[$deleted]->forceDelete();

            $this->assertSame([$kept], DB::table('article_units')->pluck('id')->all(), "刪掉 {$deleted}");
            DB::table('article_units')->delete();
        }
    }

    #[TestDox('先把要刪的那一邊的欄位清成 NULL，單位就會留下來')]
    public function test_clearing_the_column_first_keeps_the_units(): void
    {
        $article = Documentation::factory()->create();
        $implementation = Implementation::factory()->create();
        $unit = self::insertUnit(['article_id' => $article->id, 'implementation_id' => $implementation->id]);

        DB::table('article_units')->where('article_id', $article->id)->update(['article_id' => null]);
        $article->forceDelete();

        $this->assertDatabaseHas('article_units', ['id' => $unit, 'article_id' => null, 'implementation_id' => $implementation->id]);
    }

    #[TestDox('down() 只拿掉新索引與新欄位，單位不變，article_id 回到必填；再跑 up() 不回填')]
    public function test_down_restores_the_previous_structure_and_keeps_the_units(): void
    {
        $columnMigration = require database_path(self::COLUMN_MIGRATION);
        $article = Documentation::factory()->create()->id;
        $implementation = Implementation::factory()->create()->id;
        $parent = self::insertUnit(['article_id' => $article, 'implementation_id' => $implementation]);
        // SQLite 改欄位時會重建整張表，而測試包在 transaction 裡，Laravel 關不掉外鍵檢查，刪舊表那一步會把
        // parent_id 清空；用 artisan 真的跑 migrate、rollback 時沒有 transaction，不會這樣。所以上層單位只在 PostgreSQL 驗
        self::insertUnit(['article_id' => $article, 'unit_id' => 'b', 'level' => 3, 'parent_id' => DB::getDriverName() === 'pgsql' ? $parent : null]);
        $before = $this->originalColumnsSnapshot();

        // 依 migrate:rollback 的順序：後跑的先退
        (require database_path(self::INDEX_MIGRATION))->down();
        $this->assertFalse(Schema::hasIndex('article_units', ['implementation_id', 'unit_id'], 'unique'));
        $columnMigration->down();

        $this->assertEqualsCanonicalizing(self::ORIGINAL_COLUMNS, Schema::getColumnListing('article_units'));
        $this->assertFalse(collect(Schema::getColumns('article_units'))->keyBy('name')['article_id']['nullable']);
        $this->assertTrue(Schema::hasIndex('article_units', ['article_id', 'unit_id'], 'unique'));
        $this->assertSame(['article_units' => 'set null', 'documentations' => 'cascade'], $this->foreignKeys());
        $this->assertEquals($before, $this->originalColumnsSnapshot());

        // 索引那支用 CREATE INDEX CONCURRENTLY，不能在測試的 transaction 裡跑；它的 up() 由每次測試前的 migrate 跑過
        $columnMigration->up();

        $this->assertTrue(collect(Schema::getColumns('article_units'))->keyBy('name')['article_id']['nullable']);
        $this->assertTrue(Schema::hasIndex('article_units', ['article_id', 'unit_id'], 'unique'));
        $this->assertSame(['article_units' => 'set null', 'documentations' => 'cascade', 'implementations' => 'cascade'], $this->foreignKeys());
        $this->assertEquals($before, $this->originalColumnsSnapshot());
        $this->assertSame(0, DB::table('article_units')->whereNotNull('implementation_id')->count(), 'up() 不回填');
    }

    #[TestDox('已經有單位只掛在作品底下時，down() 停下來，結構與單位都不變')]
    public function test_down_refuses_when_a_unit_belongs_only_to_an_implementation(): void
    {
        self::insertUnit(['implementation_id' => Implementation::factory()->create()->id]);
        $before = DB::table('article_units')->get()->all();

        try {
            (require database_path(self::COLUMN_MIGRATION))->down();
            $this->fail('down() 應該停下來');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 個段落單位', $e->getMessage());
        }

        $this->assertEquals($before, DB::table('article_units')->get()->all());
    }

    /** @return array<string, string> 指向的表 => 刪除時的行為 */
    private function foreignKeys(): array
    {
        return collect(Schema::getForeignKeys('article_units'))->pluck('on_delete', 'foreign_table')->sortKeys()->all();
    }

    /** @return list<array<string, mixed>> */
    private function originalColumnsSnapshot(): array
    {
        return DB::table('article_units')->orderBy('id')->get(self::ORIGINAL_COLUMNS)->map(fn (object $row) => (array) $row)->all();
    }
}
