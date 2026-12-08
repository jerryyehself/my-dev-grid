<?php

namespace Tests\Feature;

use App\Models\Documentation;
use App\Models\Scope;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * 2026_12_05_000000_add_citation_key_to_documentations_table 與
 * 2026_12_05_000001_add_citation_key_unique_index_to_documentations_table：文章引文的去重鍵
 * `documentations.citation_key`，以及它的唯一索引。
 *
 * 唯一索引的幾個重點在 SQLite 與 PostgreSQL 上都要成立（CI 兩種都跑）：
 * 沒有鍵（NULL）的文件不會互相衝突；同一個鍵只能有一筆，已軟刪除的那筆也算。
 */
class AddCitationKeyToDocumentationsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const COLUMNS_MIGRATION = '2026_12_05_000000_add_citation_key_to_documentations_table.php';

    private const INDEX_MIGRATION = '2026_12_05_000001_add_citation_key_unique_index_to_documentations_table.php';

    /** down() 不能動到的既有欄位（含 2026-11-12 加的匯入來源欄位）。 */
    private const ORIGINAL_COLUMNS = [
        'id', 'type', 'title', 'url', 'uri', 'body', 'note', 'status',
        'creation_date', 'deleted_at', 'created_at', 'updated_at',
        'source_repo', 'source_key', 'source_path', 'source_blob_sha',
        'source_commit_sha', 'source_imported_at', 'source_body_hash',
    ];

    #[TestDox('citation_key 欄位存在、可以是 NULL，手寫的文件不帶這個鍵')]
    public function test_the_column_exists_and_is_nullable(): void
    {
        $columns = collect(Schema::getColumns('documentations'))->keyBy('name');

        $this->assertTrue($columns->has('citation_key'));
        $this->assertTrue($columns['citation_key']['nullable']);
        $this->assertTrue(Schema::hasIndex('documentations', ['citation_key'], 'unique'));

        $documentation = Documentation::factory()->create();
        $this->assertNull($documentation->fresh()->citation_key);
    }

    #[TestDox('citation_key 不能從 fill() 寫入，只能由程式明確指定')]
    public function test_the_column_is_not_mass_assignable(): void
    {
        $this->assertNotContains('citation_key', (new Documentation)->getFillable());

        $documentation = new Documentation(['title' => 'x', 'citation_key' => 'example.com/page']);
        $this->assertNull($documentation->citation_key);
    }

    #[TestDox('沒有引文鍵（NULL）的文件可以有很多筆，不會撞唯一索引')]
    public function test_rows_without_a_key_never_collide(): void
    {
        Documentation::factory()->count(3)->create(['citation_key' => null]);

        $this->assertSame(3, Documentation::whereNull('citation_key')->count());
    }

    /** @return iterable<string, array{bool}> */
    public static function existingRowStates(): iterable
    {
        yield '既有的那筆還在' => [false];
        yield '既有的那筆已軟刪除' => [true];
    }

    #[DataProvider('existingRowStates')]
    #[TestDox('同一個 citation_key 只能有一筆，已軟刪除的也算')]
    public function test_a_duplicate_key_is_rejected(bool $existingIsTrashed): void
    {
        $existing = Documentation::factory()->create(['citation_key' => 'arxiv.org/abs/2307.03172']);
        if ($existingIsTrashed) {
            $existing->delete();
            $this->assertSoftDeleted($existing);
        }

        $this->assertRejectedAsDuplicate(['citation_key' => 'arxiv.org/abs/2307.03172']);
        $this->assertSame(1, Documentation::withTrashed()->where('citation_key', 'arxiv.org/abs/2307.03172')->count());
    }

    #[TestDox('只差在大小寫、結尾斜線的鍵是不同的鍵：正規化在寫入前做，索引只比對原字串')]
    public function test_keys_that_differ_only_after_normalisation_are_distinct(): void
    {
        // 網址正規化（網域轉小寫、拿掉結尾斜線…）是 ArticleCitationExtractor 的事；索引不另外放寬，
        // 路徑的大小寫照原樣保留（有些網站路徑分大小寫）。
        Documentation::factory()->create(['citation_key' => 'example.com/Page']);
        Documentation::factory()->create(['citation_key' => 'example.com/page']);
        Documentation::factory()->create(['citation_key' => 'example.com/page/']);

        $this->assertSame(3, Documentation::whereNotNull('citation_key')->count());
    }

    #[TestDox('citation_key 不在 $fillable：updateOrCreate 不包 unguarded 會建出沒有鍵的列；包了才以鍵去重')]
    public function test_update_or_create_on_the_key_needs_unguarded(): void
    {
        // 匯入照站主的決定用 updateOrCreate。查找條件也是經 fill() 寫進新建的列，citation_key 不在
        // $fillable 會被默默丟掉，每次匯入都多一筆鍵是 NULL 的文件，唯一索引擋不到。
        $type = Scope::factory()->create()->id;
        $unkeyed = Documentation::updateOrCreate(['citation_key' => 'example.com/unguarded'], ['type' => $type, 'title' => '沒包 unguarded']);
        $this->assertNull($unkeyed->fresh()->citation_key);

        $first = Documentation::unguarded(fn () => Documentation::updateOrCreate(
            ['citation_key' => 'react.dev/learn/creating-a-react-app'],
            ['type' => $type, 'title' => '第一次的標題', 'url' => 'https://react.dev/learn/creating-a-react-app'],
        ));
        $second = Documentation::unguarded(fn () => Documentation::updateOrCreate(
            ['citation_key' => 'react.dev/learn/creating-a-react-app'],
            ['url' => 'https://react.dev/learn/creating-a-react-app/'],
        ));

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Documentation::where('citation_key', 'react.dev/learn/creating-a-react-app')->count());
    }

    #[TestDox('down() 只拿掉索引與 citation_key，文件列與既有欄位不變')]
    public function test_down_drops_only_the_index_and_the_column(): void
    {
        $columnsMigration = require database_path('migrations/'.self::COLUMNS_MIGRATION);
        $indexMigration = require database_path('migrations/'.self::INDEX_MIGRATION);

        Documentation::factory()->withBody()->create([
            'url' => 'https://arxiv.org/abs/2307.03172',
            'citation_key' => 'arxiv.org/abs/2307.03172',
        ]);
        Documentation::factory()->withBody()->create([
            'source_repo' => 'example/articles',
            'source_key' => 'my-post',
            'source_path' => 'posts/my-post.md',
            'source_blob_sha' => str_repeat('a', 40),
            'source_commit_sha' => str_repeat('b', 40),
            'source_imported_at' => '2026-12-05 08:00:00',
            'source_body_hash' => str_repeat('c', 64),
        ]);
        Documentation::factory()->create(['status' => 0]);
        Documentation::factory()->create(['citation_key' => 'example.com/deleted'])->delete();
        $before = $this->originalColumnsSnapshot();
        $this->assertCount(4, $before);

        // 依 migrate:rollback 的順序：後跑的先退
        $indexMigration->down();
        $this->assertFalse(Schema::hasIndex('documentations', ['citation_key'], 'unique'));
        $this->assertEquals($before, $this->originalColumnsSnapshot());
        $columnsMigration->down();

        $this->assertFalse(Schema::hasColumn('documentations', 'citation_key'));
        $this->assertTrue(Schema::hasColumns('documentations', self::ORIGINAL_COLUMNS));
        $this->assertEquals($before, $this->originalColumnsSnapshot());
        // 2026-11-12 的唯一索引不受影響
        $this->assertTrue(Schema::hasIndex('documentations', ['source_repo', 'source_key'], 'unique'));

        // 欄位加回來，既有的列一樣不變，鍵是 NULL（要由引文流程重算）。索引那支用 CREATE INDEX CONCURRENTLY，
        // 不能在測試的 transaction 裡跑；它的 up() 由每次測試前的 migrate 跑過（兩種資料庫都是）。
        $columnsMigration->up();
        $this->assertTrue(Schema::hasColumn('documentations', 'citation_key'));
        $this->assertEquals($before, $this->originalColumnsSnapshot());
        $this->assertSame(0, Documentation::withTrashed()->whereNotNull('citation_key')->count());
    }

    /**
     * 包在巢狀 transaction（savepoint）裡：PostgreSQL 上一句失敗會讓整個 transaction 失效，
     * 不先退回 savepoint，後面的查詢都會失敗。
     *
     * @param  array<string, mixed>  $attributes
     */
    private function assertRejectedAsDuplicate(array $attributes): void
    {
        try {
            DB::transaction(fn () => Documentation::factory()->create($attributes));
        } catch (UniqueConstraintViolationException) {
            return;
        }

        $this->fail('重複的 citation_key 應該被唯一索引擋下');
    }

    /** @return list<array<string, mixed>> */
    private function originalColumnsSnapshot(): array
    {
        return DB::table('documentations')
            ->orderBy('id')
            ->get(self::ORIGINAL_COLUMNS)
            ->map(fn (object $row) => (array) $row)
            ->all();
    }
}
