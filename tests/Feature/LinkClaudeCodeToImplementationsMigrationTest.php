<?php

namespace Tests\Feature;

use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Scope;
use App\Models\Technique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * 2026_12_07_000000_link_claude_code_to_implementations：技術「Claude Code」連到三個專案，
 * 述詞 `usedBy`（技術 usedBy 專案，跟同步寫的邊同方向）。可重跑、缺節點跳過並記 log、
 * down() 只刪這支建的邊。
 *
 * 資料照正式資料的形狀：TechniqueSeeder 種的 Claude Code，加上網址跟正式環境一樣的專案。
 */
class LinkClaudeCodeToImplementationsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_07_000000_link_claude_code_to_implementations.php';

    private object $migration;

    private Technique $claudeCode;

    private int $usedBy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->migration = require database_path(self::MIGRATION);
        $this->claudeCode = Technique::where('title', 'Claude Code')->firstOrFail();
        $this->usedBy = Relation::where('name', 'usedBy')->value('id');
    }

    /** 要連的三個專案，key 是網址 */
    private function createTargets(): array
    {
        $type = Scope::where('name', 'project')->value('id') ?? Scope::factory()->create()->id;
        $targets = [];
        foreach ($this->migration::IMPLEMENTATION_URLS as $url) {
            $targets[$url] = Implementation::factory()->create(['type' => $type, 'url' => $url, 'title' => basename($url)]);
        }

        return $targets;
    }

    /** Claude Code 的所有邊，`技術 id:專案 id:述詞 id` 排序 */
    private function edgesOfClaudeCode(): array
    {
        return DB::table('technique_implementation')
            ->where('technique_id', $this->claudeCode->id)
            ->orderBy('implementation_id')
            ->get()
            ->map(fn ($row) => "{$row->technique_id}:{$row->implementation_id}:{$row->relation_id}")
            ->all();
    }

    private function expectedEdges(array $targets): array
    {
        return collect($targets)
            ->map(fn (Implementation $implementation) => "{$this->claudeCode->id}:{$implementation->id}:{$this->usedBy}")
            ->sort()
            ->values()
            ->all();
    }

    #[TestDox('三個專案都在時，新增三條 Claude Code usedBy 專案的邊')]
    public function test_up_inserts_three_edges(): void
    {
        $targets = $this->createTargets();

        $this->migration->up();

        $this->assertSame($this->expectedEdges($targets), $this->edgesOfClaudeCode());
        $this->assertSame(3, DB::table('technique_implementation')->where([
            'technique_id' => $this->claudeCode->id,
            'relation_id' => $this->usedBy,
            'manually_set_at' => $this->migration::ADDED_AT,
            'created_at' => $this->migration::ADDED_AT,
        ])->count(), '新增的三條都標成手動指定');
    }

    #[TestDox('跑第二次不新增也不改任何一列')]
    public function test_up_is_idempotent(): void
    {
        $this->createTargets();
        $this->migration->up();
        $before = DB::table('technique_implementation')->orderBy('id')->get()->all();

        $this->migration->up();

        $this->assertEquals($before, DB::table('technique_implementation')->orderBy('id')->get()->all());
    }

    #[TestDox('缺一個專案時，其餘照常新增，並記一筆 warning')]
    public function test_missing_implementation_is_skipped_and_logged(): void
    {
        $targets = $this->createTargets();
        $missing = array_key_last($targets);
        $targets[$missing]->forceDelete();
        unset($targets[$missing]);
        Log::spy();

        $this->migration->up();

        $this->assertSame($this->expectedEdges($targets), $this->edgesOfClaudeCode());
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => $context['skipped'] === [$missing],
        );
    }

    #[TestDox('專案已軟刪除或網址重複分不出是哪一筆時，那一條跳過')]
    public function test_soft_deleted_or_ambiguous_implementation_is_skipped(): void
    {
        $targets = $this->createTargets();
        [$deletedUrl, $duplicatedUrl, $okUrl] = array_keys($targets);
        $targets[$deletedUrl]->delete();
        Implementation::factory()->create(['type' => $targets[$duplicatedUrl]->type, 'url' => $duplicatedUrl]);

        $this->migration->up();

        $this->assertSame(
            [$this->claudeCode->id.':'.$targets[$okUrl]->id.':'.$this->usedBy],
            $this->edgesOfClaudeCode(),
        );
    }

    #[TestDox('沒有 Claude Code 技術時，什麼都不新增也不丟例外')]
    public function test_missing_technique_inserts_nothing(): void
    {
        $this->createTargets();
        $this->claudeCode->forceDelete();
        Log::spy();

        $this->migration->up();

        $this->assertSame(0, DB::table('technique_implementation')->count());
        Log::shouldHaveReceived('warning')->once();
    }

    #[TestDox('沒有 usedBy 述詞時，什麼都不新增也不丟例外')]
    public function test_missing_relation_inserts_nothing(): void
    {
        $this->createTargets();
        Relation::where('name', 'usedBy')->delete();
        Log::spy();

        $this->migration->up();

        $this->assertSame(0, DB::table('technique_implementation')->count());
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => $context['skipped'] === ['述詞 usedBy'],
        );
    }

    #[TestDox('技術名稱有兩筆（含沒軟刪除的重複）時不猜，什麼都不新增')]
    public function test_ambiguous_technique_inserts_nothing(): void
    {
        $this->createTargets();
        Technique::factory()->create(['type' => $this->claudeCode->type, 'title' => 'Claude Code', 'version' => '2']);

        $this->migration->up();

        $this->assertSame(0, DB::table('technique_implementation')->count());
    }

    #[TestDox('同一對已有 usedBy 時不動，也不改它的時間')]
    public function test_existing_used_by_edge_is_untouched(): void
    {
        $targets = $this->createTargets();
        $first = array_values($targets)[0];
        DB::table('technique_implementation')->insert([
            'technique_id' => $this->claudeCode->id,
            'implementation_id' => $first->id,
            'relation_id' => $this->usedBy,
            'last_seen_at' => '2026-12-01 00:00:00',
            'created_at' => '2026-12-01 00:00:00',
            'updated_at' => '2026-12-01 00:00:00',
        ]);

        $this->migration->up();

        $this->assertSame($this->expectedEdges($targets), $this->edgesOfClaudeCode());
        $this->assertDatabaseHas('technique_implementation', [
            'implementation_id' => $first->id,
            'created_at' => '2026-12-01 00:00:00',
            'last_seen_at' => '2026-12-01 00:00:00',
        ]);
    }

    #[TestDox('同一對已有 subjectOfProject 時跳過，不長出第二列由同步管的邊')]
    public function test_existing_subject_of_project_edge_is_not_doubled(): void
    {
        $targets = $this->createTargets();
        $first = array_values($targets)[0];
        $about = Relation::where('name', 'subjectOfProject')->value('id');
        DB::table('technique_implementation')->insert([
            'technique_id' => $this->claudeCode->id,
            'implementation_id' => $first->id,
            'relation_id' => $about,
            'created_at' => '2026-12-01 00:00:00',
            'updated_at' => '2026-12-01 00:00:00',
        ]);
        Log::spy();

        $this->migration->up();

        $this->assertSame(3, DB::table('technique_implementation')->count());
        $this->assertSame(1, DB::table('technique_implementation')->where('implementation_id', $first->id)->count());
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => $context['skipped'] === [array_key_first($targets).'（同一對已有 subjectOfProject）'],
        );
    }

    #[TestDox('同一對已有站主指定的列（任何述詞）時跳過，不長出第二列')]
    public function test_existing_owner_set_edge_with_any_predicate_is_not_doubled(): void
    {
        $targets = $this->createTargets();
        $first = array_values($targets)[0];
        $assists = Relation::where('name', 'assists')->value('id');
        DB::table('technique_implementation')->insert([
            'technique_id' => $this->claudeCode->id,
            'implementation_id' => $first->id,
            'relation_id' => $assists,
            'manually_set_at' => '2026-12-01 00:00:00',
            'created_at' => '2026-12-01 00:00:00',
            'updated_at' => '2026-12-01 00:00:00',
        ]);
        Log::spy();

        $this->migration->up();

        $this->assertSame(3, DB::table('technique_implementation')->count());
        $this->assertSame(1, DB::table('technique_implementation')->where('implementation_id', $first->id)->count());
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => $context['skipped'] === [array_key_first($targets).'（同一對已有站主指定的列）'],
        );
    }

    #[TestDox('down() 只刪這支建的邊，原本就有的 usedBy、別的述詞、別的技術與專案都不動')]
    public function test_down_removes_only_inserted_edges(): void
    {
        $targets = $this->createTargets();
        $urls = array_keys($targets);
        $preExisting = $targets[$urls[0]];
        $other = Implementation::factory()->create(['type' => $preExisting->type, 'url' => 'https://github.com/jerryyehself/api-demo']);
        $markedOther = Implementation::factory()->create(['type' => $preExisting->type, 'url' => 'https://github.com/jerryyehself/shorturl']);
        $otherTechnique = Technique::factory()->create(['type' => $this->claudeCode->type]);
        $assists = Relation::where('name', 'assists')->value('id');
        $keep = [
            // 原本就有的 usedBy（up() 跳過它），時間不是記號
            ['technique_id' => $this->claudeCode->id, 'implementation_id' => $preExisting->id, 'relation_id' => $this->usedBy, 'manually_set_at' => null, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'],
            // 同一對的別的述詞
            ['technique_id' => $this->claudeCode->id, 'implementation_id' => $targets[$urls[1]]->id, 'relation_id' => $assists, 'manually_set_at' => null, 'created_at' => null, 'updated_at' => null],
            // Claude Code 連到別的專案
            ['technique_id' => $this->claudeCode->id, 'implementation_id' => $other->id, 'relation_id' => $this->usedBy, 'manually_set_at' => null, 'created_at' => null, 'updated_at' => null],
            // 記號一模一樣、但連到不在名單上的專案：不是這支 migration 建的（名單以外），down() 也不能刪
            ['technique_id' => $this->claudeCode->id, 'implementation_id' => $markedOther->id, 'relation_id' => $this->usedBy, 'manually_set_at' => $this->migration::ADDED_AT, 'created_at' => $this->migration::ADDED_AT, 'updated_at' => $this->migration::ADDED_AT],
            // 別的技術連到要連的專案
            ['technique_id' => $otherTechnique->id, 'implementation_id' => $preExisting->id, 'relation_id' => $this->usedBy, 'manually_set_at' => null, 'created_at' => null, 'updated_at' => null],
        ];
        DB::table('technique_implementation')->insert($keep);
        $this->migration->up();
        // up() 新增了 2 條（原本就有的那條跳過）
        $this->assertSame(count($keep) + 2, DB::table('technique_implementation')->count());

        $this->migration->down();

        $remaining = DB::table('technique_implementation')->orderBy('id')->get(['technique_id', 'implementation_id', 'relation_id', 'manually_set_at', 'created_at', 'updated_at'])
            ->map(fn ($row) => (array) $row)->all();
        $this->assertEquals($keep, $remaining);
    }

    #[TestDox('up、down、up 之後的結果跟第一次 up 一樣')]
    public function test_up_down_up_round_trip(): void
    {
        $targets = $this->createTargets();

        $this->migration->up();
        $this->migration->down();
        $this->assertSame([], $this->edgesOfClaudeCode());
        $this->migration->up();

        $this->assertSame($this->expectedEdges($targets), $this->edgesOfClaudeCode());
    }

    #[TestDox('圖譜 API 回的邊是 Claude Code 節點 usedBy 專案節點，跟其他技術的邊同方向')]
    public function test_graph_api_exposes_edges_in_the_same_direction_as_other_techniques(): void
    {
        $targets = $this->createTargets();
        $otherTechnique = Technique::factory()->create(['type' => $this->claudeCode->type]);
        $reference = array_values($targets)[0];
        DB::table('technique_implementation')->insert([
            'technique_id' => $otherTechnique->id,
            'implementation_id' => $reference->id,
            'relation_id' => $this->usedBy,
        ]);

        $this->migration->up();

        $edges = collect($this->getJson('/api/graph')->assertOk()->json('edges'));
        $ofClaudeCode = $edges->where('source', "technique-{$this->claudeCode->id}");
        $this->assertEqualsCanonicalizing(
            collect($targets)->map(fn (Implementation $i) => "implementation-{$i->id}")->values()->all(),
            $ofClaudeCode->pluck('target')->all(),
        );
        $this->assertSame(['usedBy'], $ofClaudeCode->pluck('predicate')->unique()->values()->all());
        $this->assertSame([$this->usedBy], $ofClaudeCode->pluck('relation_id')->unique()->values()->all());

        // 對照組：既有的其他技術邊用同一個方向與述詞
        $this->assertTrue($edges->contains(fn (array $edge) => $edge['source'] === "technique-{$otherTechnique->id}"
            && $edge['target'] === "implementation-{$reference->id}"
            && $edge['predicate'] === 'usedBy'));

        // 節點兩端都在圖上
        $nodeIds = collect($this->getJson('/api/graph')->json('nodes'))->pluck('id');
        $this->assertTrue($nodeIds->contains("technique-{$this->claudeCode->id}"));
        foreach ($targets as $implementation) {
            $this->assertTrue($nodeIds->contains("implementation-{$implementation->id}"));
        }
    }
}
