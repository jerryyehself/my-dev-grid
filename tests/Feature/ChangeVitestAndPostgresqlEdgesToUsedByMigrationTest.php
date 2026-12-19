<?php

namespace Tests\Feature;

use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Scope;
use App\Models\Technique;
use App\Services\SaveReposDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * 2026_12_12_000000_change_vitest_and_postgresql_edges_to_used_by：vitest → my-dev-grid-front、
 * postgresql → my-dev-grid 兩條邊從 `subjectOfProject` 改成 `usedBy` 並標成站主指定。
 * 只改這兩列、可重跑、缺資料跳過並記 log、down() 只還原這支改的列，之後的同步不會改回去。
 *
 * 資料照正式環境 /api/graph（2026-12-12）的形狀：兩條要改的邊、同一個 vitest 連到另一個專案的
 * `subjectOfProject`（不在範圍內）、已經是 `usedBy` 的一對（vite → my-dev-grid-front）、
 * 站主指定過的一對（Claude Code → my-dev-grid）。邊的 created_at 用正式環境的加入時間。
 */
class ChangeVitestAndPostgresqlEdgesToUsedByMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_12_000000_change_vitest_and_postgresql_edges_to_used_by.php';

    private const BACK_URL = 'https://github.com/jerryyehself/my-dev-grid';

    private const FRONT_URL = 'https://github.com/jerryyehself/my-dev-grid-front';

    private const VISUALIZER_URL = 'https://github.com/jerryyehself/laravel-migration-visualizer';

    private const LAST_SEEN = '2026-12-11 19:17:40';

    private object $migration;

    private int $usedBy;

    private int $about;

    /** @var array<string, Implementation> 以網址為 key */
    private array $projects = [];

    /** @var array<string, int> 技術 title => id */
    private array $techniques = [];

    /** @var array<string, int> 邊的代號 => technique_implementation.id */
    private array $edges = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->migration = require database_path(self::MIGRATION);
        $this->usedBy = Relation::where('name', 'usedBy')->value('id');
        $this->about = Relation::where('name', 'subjectOfProject')->value('id');
    }

    private function project(string $url, int $gitRepoId): Implementation
    {
        return $this->projects[$url] = Implementation::factory()->create([
            'git_repo_id' => $gitRepoId,
            'title' => basename($url),
            'url' => $url,
            'type' => Scope::where('name', 'project')->value('id'),
        ]);
    }

    private function technique(string $title): int
    {
        return $this->techniques[$title] = Technique::where('title', $title)->value('id')
            ?? Technique::factory()->create(['title' => $title, 'version' => null, 'type' => Scope::where('name', 'packagetool')->value('id')])->id;
    }

    private function edge(string $key, string $title, string $url, int $relationId, string $createdAt, ?string $manuallySetAt = null): void
    {
        $this->edges[$key] = DB::table('technique_implementation')->insertGetId([
            'technique_id' => $this->technique($title),
            'implementation_id' => $this->projects[$url]->id,
            'relation_id' => $relationId,
            'manually_set_at' => $manuallySetAt,
            'last_seen_at' => self::LAST_SEEN,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    /** 正式環境的形狀，見類別說明 */
    private function productionShape(): void
    {
        $this->project(self::BACK_URL, 1001);
        $this->project(self::FRONT_URL, 1002);
        $this->project(self::VISUALIZER_URL, 1003);

        $this->edge('vitest-front', 'vitest', self::FRONT_URL, $this->about, '2026-11-21 19:17:41');
        $this->edge('postgresql-back', 'postgresql', self::BACK_URL, $this->about, '2026-11-21 19:17:40');
        $this->edge('vitest-visualizer', 'vitest', self::VISUALIZER_URL, $this->about, '2026-11-21 19:17:40');
        $this->edge('vite-front', 'vite', self::FRONT_URL, $this->usedBy, '2026-11-15 19:17:39');
        $this->edge('claude-back', 'Claude Code', self::BACK_URL, $this->usedBy, '2026-12-07 00:00:00', '2026-12-07 00:00:00');
    }

    /** @return array<int, array<string, mixed>> 整張 technique_implementation，以 id 為 key */
    private function snapshot(): array
    {
        return DB::table('technique_implementation')->orderBy('id')->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->id => array_map(fn ($v) => $v === null ? null : (string) $v, (array) $row)])
            ->all();
    }

    private function row(string $key): object
    {
        return DB::table('technique_implementation')->where('id', $this->edges[$key])->first();
    }

    #[TestDox('只把兩條邊改成 usedBy 並標成站主指定，時間欄與其他列都不動')]
    public function test_up_changes_exactly_the_two_edges(): void
    {
        $this->productionShape();
        $before = $this->snapshot();

        $this->migration->up();

        $after = $this->snapshot();
        $changedIds = [$this->edges['vitest-front'], $this->edges['postgresql-back']];
        foreach ($changedIds as $id) {
            $expected = ['relation_id' => (string) $this->usedBy, 'manually_set_at' => $this->migration::CHANGED_AT] + $before[$id];
            $this->assertEquals($expected, $after[$id]);
        }
        $this->assertSame(
            array_diff_key($before, array_flip($changedIds)),
            array_diff_key($after, array_flip($changedIds)),
            '其他列（含 vitest 連到別的專案、已經是 usedBy 的、站主指定過的）都不動',
        );
    }

    #[TestDox('跑第二次什麼都不改，也不記 warning')]
    public function test_up_is_idempotent(): void
    {
        $this->productionShape();
        $this->migration->up();
        $before = $this->snapshot();
        Log::spy();

        $this->migration->up();

        $this->assertSame($before, $this->snapshot());
        Log::shouldNotHaveReceived('warning');
        Log::shouldHaveReceived('info')->once()->withArgs(
            fn (string $message, array $context) => $context['changed'] === [] && count($context['already_used_by']) === 2,
        );
    }

    #[TestDox('down() 把整張表還原成 up() 之前的樣子')]
    public function test_down_restores_the_table_exactly(): void
    {
        $this->productionShape();
        $before = $this->snapshot();

        $this->migration->up();
        $this->migration->down();

        $this->assertSame($before, $this->snapshot());
    }

    #[TestDox('down() 不動站主之後改過的列，也不動名單以外、記號一樣的列')]
    public function test_down_only_restores_rows_still_carrying_the_marker(): void
    {
        $this->productionShape();
        // 名單以外的一對，述詞與記號跟這支改的一模一樣：不是這支改的，down() 不能還原
        $this->edge('vite-back', 'vite', self::BACK_URL, $this->usedBy, '2026-11-15 19:17:39', $this->migration::CHANGED_AT);
        $this->migration->up();
        // 站主之後在後台又指定一次（manually_set_at 變成當時的時間）
        DB::table('technique_implementation')->where('id', $this->edges['postgresql-back'])->update(['manually_set_at' => '2026-12-20 10:00:00']);
        $before = $this->snapshot();

        $this->migration->down();

        $after = $this->snapshot();
        $vitest = $this->edges['vitest-front'];
        $this->assertSame((string) $this->about, $after[$vitest]['relation_id']);
        $this->assertNull($after[$vitest]['manually_set_at']);
        unset($before[$vitest], $after[$vitest]);
        $this->assertSame($before, $after);
    }

    #[TestDox('全新的資料庫（沒有這些技術與專案）什麼都不改，記一筆 warning，不丟例外')]
    public function test_missing_data_is_skipped_with_a_warning(): void
    {
        Log::spy();

        $this->migration->up();
        $this->migration->down();

        $this->assertSame(0, DB::table('technique_implementation')->count());
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context['skipped'] === [
            'vitest → '.self::FRONT_URL.'（技術或專案找不到或不只一筆）',
            'postgresql → '.self::BACK_URL.'（技術或專案找不到或不只一筆）',
        ]);
    }

    #[TestDox('沒有 subjectOfProject 述詞時什麼都不改，記一筆 warning')]
    public function test_missing_relation_is_skipped_with_a_warning(): void
    {
        $this->productionShape();
        $before = $this->snapshot();
        Relation::where('name', 'subjectOfProject')->delete();
        Log::spy();

        $this->migration->up();

        $this->assertSame($before, $this->snapshot());
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => $context['skipped'] === ['述詞 subjectOfProject'],
        );
    }

    #[TestDox('技術名稱有兩筆、或專案已軟刪除時，那一對跳過，另一對照改')]
    public function test_ambiguous_technique_or_soft_deleted_project_is_skipped(): void
    {
        $this->productionShape();
        Technique::factory()->create(['title' => 'vitest', 'version' => '2', 'type' => Scope::where('name', 'packagetool')->value('id')]);
        Log::spy();

        $this->migration->up();

        $this->assertSame($this->about, (int) $this->row('vitest-front')->relation_id);
        $this->assertNull($this->row('vitest-front')->manually_set_at);
        $this->assertSame($this->usedBy, (int) $this->row('postgresql-back')->relation_id);
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => $context['skipped'] === ['vitest → '.self::FRONT_URL.'（技術或專案找不到或不只一筆）'],
        );

        $this->migration->down();
        $this->projects[self::BACK_URL]->delete();

        $this->migration->up();

        $this->assertSame($this->about, (int) $this->row('postgresql-back')->relation_id);
    }

    #[TestDox('網址只差一點（大小寫、結尾斜線）的專案不算，跳過')]
    public function test_near_miss_url_is_not_matched(): void
    {
        $this->productionShape();
        DB::table('implementations')->where('id', $this->projects[self::FRONT_URL]->id)->update(['url' => self::FRONT_URL.'/']);
        DB::table('implementations')->where('id', $this->projects[self::BACK_URL]->id)->update(['url' => 'https://github.com/jerryyehself/My-Dev-Grid']);
        $before = $this->snapshot();

        $this->migration->up();

        $this->assertSame($before, $this->snapshot());
    }

    #[TestDox('同一對已有站主指定的別的述詞時跳過，記 warning，站主的決定優先')]
    public function test_owner_set_pair_with_another_predicate_is_left_alone(): void
    {
        $this->productionShape();
        $assists = Relation::where('name', 'assists')->value('id');
        DB::table('technique_implementation')->where('id', $this->edges['vitest-front'])->update(['relation_id' => $assists, 'manually_set_at' => '2026-12-01 00:00:00']);
        $before = $this->snapshot();
        Log::spy();

        $this->migration->up();

        $after = $this->snapshot();
        $this->assertSame($before[$this->edges['vitest-front']], $after[$this->edges['vitest-front']]);
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => $context['skipped'] === ['vitest → '.self::FRONT_URL.'（同一對已有站主指定的列）'],
        );
    }

    #[TestDox('同一對已經另有一列 usedBy 時跳過，不撞唯一索引')]
    public function test_pair_with_both_predicates_is_skipped(): void
    {
        $this->productionShape();
        $this->edge('vitest-front-uses', 'vitest', self::FRONT_URL, $this->usedBy, '2026-12-01 00:00:00');
        $before = $this->snapshot();
        Log::spy();

        $this->migration->up();

        $after = $this->snapshot();
        foreach (['vitest-front', 'vitest-front-uses'] as $key) {
            $this->assertSame($before[$this->edges[$key]], $after[$this->edges[$key]]);
        }
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => $context['skipped'] === ['vitest → '.self::FRONT_URL.'（同一對已有 usedBy）'],
        );
    }

    #[TestDox('同一對沒有 subjectOfProject 時不新增，記 warning')]
    public function test_pair_without_subject_of_project_inserts_nothing(): void
    {
        $this->productionShape();
        DB::table('technique_implementation')->where('id', $this->edges['postgresql-back'])->delete();
        $before = $this->snapshot();
        Log::spy();

        $this->migration->up();

        $this->assertSame(count($before), DB::table('technique_implementation')->count());
        $this->assertFalse(DB::table('technique_implementation')->where([
            'technique_id' => $this->techniques['postgresql'],
            'implementation_id' => $this->projects[self::BACK_URL]->id,
        ])->exists());
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => $context['skipped'] === ['postgresql → '.self::BACK_URL.'（同一對沒有 subjectOfProject）'],
        );
    }

    #[TestDox('down() 時同一對已經又有 subjectOfProject，那一對不還原、記 warning，不丟例外')]
    public function test_down_skips_pair_that_regained_subject_of_project(): void
    {
        $this->productionShape();
        $this->migration->up();
        $this->edge('vitest-front-about-again', 'vitest', self::FRONT_URL, $this->about, '2026-12-20 00:00:00');
        Log::spy();

        $this->migration->down();

        $this->assertSame($this->usedBy, (int) $this->row('vitest-front')->relation_id);
        $this->assertSame($this->about, (int) $this->row('postgresql-back')->relation_id);
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => $context['skipped'] === ['vitest → '.self::FRONT_URL],
        );
    }

    #[TestDox('之後的 GitHub 同步只看到 topic，也不會改回 subjectOfProject 或多長一列')]
    public function test_sync_does_not_revert_or_duplicate(): void
    {
        $this->productionShape();
        $repo = fn (string $url, int $id, array $topics) => [
            'id' => $id,
            'git_repo_id' => $id,
            'title' => basename($url),
            'html_url' => $url,
            'description' => null,
            'topics' => $topics,
            'languages' => [],
            'language_bytes' => [],
            'packages' => [],
            'package_versions' => [],
            'created_at' => '2025-06-11T00:00:00Z',
            'archived' => false,
            'owner' => basename(dirname($url)),
        ];
        $repos = collect([
            $repo(self::FRONT_URL, 1002, ['vitest']),
            $repo(self::BACK_URL, 1001, ['postgresql']),
            $repo(self::VISUALIZER_URL, 1003, ['vitest']),
        ]);
        $this->migration->up();
        $before = $this->snapshot();

        Carbon::setTestNow('2026-12-13 03:17:00');
        try {
            (new SaveReposDataService($repos))->save_repos_data();
        } finally {
            Carbon::setTestNow();
        }

        $pairs = fn () => DB::table('technique_implementation')
            ->whereIn('technique_id', [$this->techniques['vitest'], $this->techniques['postgresql']])
            ->orderBy('id')
            ->get(['id', 'relation_id', 'manually_set_at'])
            ->map(fn (object $row) => [(int) $row->id, (int) $row->relation_id, $row->manually_set_at === null ? null : (string) $row->manually_set_at])
            ->all();
        $this->assertSame([
            [$this->edges['vitest-front'], $this->usedBy, $this->migration::CHANGED_AT],
            [$this->edges['postgresql-back'], $this->usedBy, $this->migration::CHANGED_AT],
            [$this->edges['vitest-visualizer'], $this->about, null],
        ], $pairs());
        // 同步確實看過這兩對（只更新 last_seen_at）
        $this->assertNotSame($before[$this->edges['vitest-front']]['last_seen_at'], (string) $this->row('vitest-front')->last_seen_at);
    }
}
