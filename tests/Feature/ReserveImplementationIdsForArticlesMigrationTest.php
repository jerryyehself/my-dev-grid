<?php

namespace Tests\Feature;

use App\Models\Documentation;
use App\Models\Implementation;
use App\Models\Scope;
use App\Services\SaveReposDataService;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use RuntimeException;
use Tests\TestCase;

/**
 * 2026_12_26_000000_reserve_implementation_ids_for_articles：把 `implementations` 的流水號推過 23–33，
 * 之後新增的專案拿不到留給文章的編號；那一段已經有列（含不公開、已軟刪除）就丟例外、什麼都不動。
 *
 * 流水號在 PostgreSQL 是 sequence（不跟著 transaction 退回），在 SQLite 是 `sqlite_sequence` 的一列，
 * 所以每個測試先自己設好起點，結束後把 PostgreSQL 的流水號放回原處，不影響同一個資料庫裡的其他測試。
 * 表鎖與獨立的 sequence 只有 PostgreSQL 有，那三個測試在 SQLite 上跳過。
 */
class ReserveImplementationIdsForArticlesMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_26_000000_reserve_implementation_ids_for_articles.php';

    /** @var list<int> */
    private const RESERVED = [23, 24, 25, 26, 27, 28, 29, 30, 31, 32, 33];

    private object $migration;

    private int $projectType;

    /** @var array{0: int, 1: bool}|null PostgreSQL 流水號原本的 last_value、is_called */
    private ?array $originalSequence = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
        $this->migration = require database_path(self::MIGRATION);
        $this->projectType = Scope::where('name', 'project')->value('id');

        if ($this->onPostgres()) {
            $row = DB::selectOne('SELECT last_value, is_called FROM implementations_id_seq');
            $this->originalSequence = [(int) $row->last_value, (bool) $row->is_called];
        }
    }

    protected function tearDown(): void
    {
        if ($this->originalSequence !== null) {
            DB::statement(
                "SELECT setval('implementations_id_seq', ?, CAST(? AS boolean))",
                [$this->originalSequence[0], $this->originalSequence[1] ? 'true' : 'false'],
            );
        }
        parent::tearDown();
    }

    private function onPostgres(): bool
    {
        return DB::getDriverName() === 'pgsql';
    }

    private function sequence(): int
    {
        return (int) ($this->onPostgres()
            ? DB::scalar('SELECT last_value FROM implementations_id_seq')
            : DB::table('sqlite_sequence')->where('name', 'implementations')->value('seq'));
    }

    private function setSequence(int $value): void
    {
        $this->onPostgres()
            ? DB::statement("SELECT setval('implementations_id_seq', ?)", [$value])
            : DB::table('sqlite_sequence')->updateOrInsert(['name' => 'implementations'], ['seq' => $value]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function project(array $attributes = []): Implementation
    {
        return Implementation::factory()->create(['type' => $this->projectType] + $attributes);
    }

    /** @param  array<string, mixed>  $attributes */
    private function article(int $id, array $attributes = []): Documentation
    {
        return Documentation::factory()->create($attributes + ['id' => $id, 'type' => Documentation::articleTypeId()]);
    }

    /** 搬移前的形狀：專案 1–19、文章 12–22（21 是草稿），流水號停在 19 */
    private function productionShape(): void
    {
        foreach (range(1, 19) as $id) {
            $this->project(['id' => $id]);
        }
        foreach (range(12, 22) as $id) {
            $this->article($id, ['status' => $id === 21 ? null : Documentation::STATUS_PUBLISHED]);
        }
        $this->setSequence(19);
    }

    /** @return array<string, string> 兩張表的完整內容 */
    private function rows(): array
    {
        return [
            'implementations' => DB::table('implementations')->orderBy('id')->get()->toJson(),
            'documentations' => DB::table('documentations')->orderBy('id')->get()->toJson(),
        ];
    }

    #[TestDox('沒有保留的話，第四個新專案會拿到 23 號（對照組）')]
    public function test_without_the_migration_the_fourth_new_project_takes_id_23(): void
    {
        $this->productionShape();

        $ids = array_map(fn () => $this->project()->id, range(1, 4));

        $this->assertSame([20, 21, 22, 23], $ids);
    }

    #[TestDox('保留之後下一個新專案是 34 號，而且不動任何一列')]
    public function test_next_created_project_gets_id_34_and_no_row_changes(): void
    {
        $this->productionShape();
        $before = $this->rows();

        $this->migration->up();

        $this->assertSame($before, $this->rows());
        $this->assertSame(33, $this->sequence());
        $this->assertSame([34, 35], [$this->project()->id, $this->project()->id]);
    }

    #[TestDox('保留之後同步進來的新專案從 34 號開始，既有專案編號不變')]
    public function test_projects_created_by_the_sync_skip_the_reserved_ids(): void
    {
        $this->productionShape();
        DB::table('implementations')->where('id', 19)->update(['git_repo_id' => '900019']);
        $this->migration->up();

        $repos = array_map(fn (int $gitRepoId) => [
            'id' => $gitRepoId,
            'git_repo_id' => $gitRepoId,
            'title' => "demo-{$gitRepoId}",
            'html_url' => "https://github.com/example/demo-{$gitRepoId}",
            'description' => null,
            'topics' => [],
            'languages' => [],
            'language_bytes' => [],
            'packages' => [],
            'package_versions' => [],
            'created_at' => '2026-06-15T00:00:00Z',
            'archived' => false,
            'owner' => 'example',
        ], [900019, 900101, 900102, 900103, 900104]);
        (new SaveReposDataService(collect($repos)))->save_repos_data();

        $this->assertSame(19, Implementation::where('git_repo_id', '900019')->value('id'));
        $new = Implementation::whereIn('git_repo_id', ['900101', '900102', '900103', '900104'])->pluck('id')->all();
        $this->assertCount(4, $new);
        $this->assertGreaterThan(33, min($new));
        $this->assertSame(0, DB::table('implementations')->whereIn('id', self::RESERVED)->count());
    }

    #[TestDox('保留之後 23–33 號可以直接指定編號放進去，之後的新專案不會撞號')]
    public function test_reserved_ids_can_be_filled_explicitly_afterwards(): void
    {
        $this->productionShape();
        $this->migration->up();

        foreach (self::RESERVED as $id) {
            $this->project(['id' => $id]);
        }

        $this->assertSame(34, $this->project()->id);
    }

    /** @return iterable<string, array{0: int, 1: array<string, mixed>}> */
    public static function occupiedRows(): iterable
    {
        yield '公開，第一號' => [23, []];
        yield '不公開' => [27, ['is_visible' => false]];
        yield '已軟刪除' => [27, ['deleted_at' => '2026-12-01 00:00:00']];
        yield '不公開又已軟刪除，最後一號' => [33, ['is_visible' => false, 'deleted_at' => '2026-12-01 00:00:00']];
    }

    /** @param  array<string, mixed>  $attributes */
    #[DataProvider('occupiedRows')]
    #[TestDox('23–33 號已經有列就丟例外，流水號與資料都不動')]
    public function test_an_occupied_reserved_id_stops_the_migration(int $id, array $attributes): void
    {
        $this->productionShape();
        $this->project(['id' => $id, 'title' => 'occupied-title'] + $attributes);
        $this->setSequence(19); // SQLite 指定編號新增也會推流水號，放回起點
        $before = $this->rows();

        try {
            $this->migration->up();
            $this->fail('應該丟例外');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('23–33', $e->getMessage());
            $this->assertStringContainsString("id：{$id}，", $e->getMessage());
            $this->assertStringNotContainsString('occupied-title', $e->getMessage());
        }

        $this->assertSame(19, $this->sequence());
        $this->assertSame($before, $this->rows());
    }

    #[TestDox('22 與 34 號有列不算佔用')]
    public function test_rows_just_outside_the_range_do_not_stop_it(): void
    {
        $this->productionShape();
        $this->project(['id' => 22]);
        $this->project(['id' => 34]);
        $this->setSequence(22);

        $this->migration->up();

        // 34 號已經有人，流水號要越過它，下一個才不會撞主鍵
        $this->assertSame(34, $this->sequence());
        $this->assertSame(35, $this->project()->id);
    }

    #[TestDox('流水號已經超過 33 就留在原處，不倒退')]
    public function test_a_sequence_already_past_the_range_is_not_moved_back(): void
    {
        $this->productionShape();
        $this->setSequence(50);

        $this->migration->up();

        $this->assertSame(50, $this->sequence());
        $this->assertSame(51, $this->project()->id);
    }

    #[TestDox('跑第二次沒有任何變化，中間新增過專案也一樣')]
    public function test_running_it_twice_is_harmless(): void
    {
        $this->productionShape();
        $this->migration->up();
        $this->migration->up();
        $this->assertSame(33, $this->sequence());

        $this->assertSame(34, $this->project()->id);
        $before = $this->rows();
        $this->migration->up();

        $this->assertSame($before, $this->rows());
        $this->assertSame(35, $this->project()->id);
    }

    #[TestDox('還沒有任何專案、流水號沒用過時也保留得到')]
    public function test_an_unused_sequence_is_reserved_too(): void
    {
        $this->article(12);
        $this->onPostgres()
            ? DB::statement("SELECT setval('implementations_id_seq', 1, false)")
            : DB::table('sqlite_sequence')->where('name', 'implementations')->delete();

        $this->migration->up();

        $this->assertSame(34, $this->project()->id);
    }

    /** @return iterable<string, array{0: int, 1: array<string, mixed>}> */
    public static function singleArticles(): iterable
    {
        yield '第一號' => [12, []];
        yield '最後一號' => [22, []];
        yield '草稿' => [21, ['status' => null]];
        yield '已軟刪除' => [15, ['deleted_at' => '2026-12-01 00:00:00']];
    }

    /** @param  array<string, mixed>  $attributes */
    #[DataProvider('singleArticles')]
    #[TestDox('12–22 號只剩一篇文章（含草稿、已刪除）也會保留')]
    public function test_a_single_article_is_enough_to_reserve(int $id, array $attributes): void
    {
        $this->article($id, $attributes);
        $this->setSequence(19);

        $this->migration->up();

        $this->assertSame(33, $this->sequence());
    }

    #[TestDox('12–22 號沒有文章就跳過：23 號有專案也不丟例外')]
    public function test_a_database_without_the_articles_is_skipped(): void
    {
        // 範圍外的文章、範圍內但不是文章的文件，都不算要搬的文章
        $this->article(11);
        $this->article(23);
        $this->article(14, ['type' => Scope::where('name', 'sourcesite')->value('id')]);
        $this->project(['id' => 23]);
        $this->setSequence(23);
        $before = $this->rows();
        Log::spy();

        $this->migration->up();

        $this->assertSame(23, $this->sequence());
        $this->assertSame($before, $this->rows());
        Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message) => str_contains($message, '跳過'));
    }

    #[TestDox('down() 不退回流水號，也不動資料')]
    public function test_down_leaves_the_sequence_and_rows_alone(): void
    {
        $this->productionShape();
        $this->migration->up();
        $this->project();
        $before = $this->rows();

        $this->migration->down();

        $this->assertSame(34, $this->sequence());
        $this->assertSame($before, $this->rows());
    }

    #[TestDox('PostgreSQL：檢查與推流水號期間鎖住寫入')]
    public function test_postgres_holds_a_write_lock(): void
    {
        $this->skipUnlessPostgres();
        $this->productionShape();

        $this->migration->up();

        $this->assertSame(1, (int) DB::scalar(
            "SELECT count(*) FROM pg_locks WHERE pid = pg_backend_pid() AND relation = 'implementations'::regclass AND mode = 'ShareRowExclusiveLock' AND granted",
        ));
    }

    #[TestDox('PostgreSQL：有別的寫入沒結束，等 5 秒就放棄，流水號不動')]
    public function test_postgres_gives_up_when_another_write_is_in_progress(): void
    {
        $this->skipUnlessPostgres();
        $this->productionShape();
        config(['database.connections.other_writer' => config('database.connections.pgsql')]);
        $other = DB::connection('other_writer');
        $other->beginTransaction();

        try {
            // INSERT／UPDATE 拿的鎖
            $other->statement('LOCK TABLE implementations IN ROW EXCLUSIVE MODE');
            $this->migration->up();
            $this->fail('應該等不到鎖');
        } catch (QueryException $e) {
            $this->assertSame('55P03', $e->getCode());
        } finally {
            $other->rollBack();
            DB::purge('other_writer');
        }

        $this->assertSame(19, $this->sequence());
    }

    #[TestDox('PostgreSQL：找不到流水號就丟例外，不會假裝保留了')]
    public function test_postgres_without_an_owned_sequence_stops(): void
    {
        $this->skipUnlessPostgres();
        $this->productionShape();
        DB::statement('ALTER SEQUENCE implementations_id_seq OWNED BY NONE');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('找不到 implementations.id 的流水號');

        $this->migration->up();
    }

    private function skipUnlessPostgres(): void
    {
        if (! $this->onPostgres()) {
            $this->markTestSkipped('SQLite 沒有 LOCK TABLE，也沒有獨立的 sequence。');
        }
    }
}
