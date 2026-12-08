<?php

namespace Tests\Feature;

use App\Models\Documentation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Scope;
use App\Models\Technique;
use App\Models\User;
use App\Services\HomeGraphLayout;
use App\Services\HomeGraphLayoutCache;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use RuntimeException;
use Tests\TestCase;

/**
 * `GET /api/graph` 的首頁網路圖座標（`x`、`y`、`layout`）與它的快取。
 *
 * 排版是純 PHP 的計算，測試直接用真的 `HomeGraphLayout`；怎麼算的由 `HomeGraphLayoutTest` 管，
 * 這裡管的是什麼時候重算、重算幾次、回應與快取長什麼樣。重算的次數用快取寫入的事件數：
 * 每次重算都會把新的版面寫進 `HomeGraphLayoutCache::CACHE_KEY`。
 */
class HomeGraphLayoutCacheTest extends TestCase
{
    use RefreshDatabase;

    /** 版面寫進快取的次數，也就是重算的次數。 */
    private int $layoutRuns = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->layoutRuns = 0;
        Event::listen(KeyWritten::class, function (KeyWritten $event) {
            if ($event->key === HomeGraphLayoutCache::CACHE_KEY) {
                $this->layoutRuns++;
            }
        });
    }

    /**
     * 一張小圖：公開的文件、技術、實作各一個，加上未公開的文件與不公開的實作，彼此都有邊；另有一個沒有邊的技術。
     *
     * @return array<string, string> 名稱 => 節點 id
     */
    private function smallGraph(): array
    {
        $relation = Relation::factory()->create();
        $published = Documentation::factory()->create(['status' => Documentation::STATUS_PUBLISHED]);
        $draft = Documentation::factory()->create(['status' => Documentation::STATUS_DRAFT]);
        $technique = Technique::factory()->create();
        $lonelyTechnique = Technique::factory()->create();
        $visible = Implementation::factory()->create(['is_visible' => true]);
        $hidden = Implementation::factory()->create(['is_visible' => false]);

        foreach ([$published, $draft] as $documentation) {
            $documentation->techniques()->attach($technique->id, ['relation_id' => $relation->id]);
            $documentation->implementations()->attach($visible->id, ['relation_id' => $relation->id]);
            $documentation->implementations()->attach($hidden->id, ['relation_id' => $relation->id]);
        }
        $technique->implementations()->attach($visible->id, ['relation_id' => $relation->id]);
        $technique->implementations()->attach($hidden->id, ['relation_id' => $relation->id]);

        return [
            'published' => "documentation-{$published->id}",
            'draft' => "documentation-{$draft->id}",
            'technique' => "technique-{$technique->id}",
            'lonelyTechnique' => "technique-{$lonelyTechnique->id}",
            'visible' => "implementation-{$visible->id}",
            'hidden' => "implementation-{$hidden->id}",
        ];
    }

    /** 引文流程建的文件：已發布、有 citation_key。`citation_key` 不在 `$fillable`，只能 forceFill（見 `ArticleCitationLinker`）。 */
    private function citationDocument(string $title, string $key): Documentation
    {
        $document = Documentation::factory()->create(['title' => $title, 'status' => Documentation::STATUS_PUBLISHED]);
        $document->forceFill(['citation_key' => $key])->save();

        return $document;
    }

    /**
     * @return array<string, array{0: float|null, 1: float|null}> 節點 id => [x, y]
     */
    private function coordinates(array $graph): array
    {
        return collect($graph['nodes'])->mapWithKeys(fn (array $node) => [$node['id'] => [$node['x'], $node['y']]])->all();
    }

    /**
     * 回應裡某個節點在哪一圈（`layout.rings[].key`）：用座標離圓心的距離對回半徑。
     *
     * @param  array<string, mixed>  $graph  `GET /api/graph` 的回應
     */
    private function ringOf(array $graph, string $id): string
    {
        $node = collect($graph['nodes'])->firstWhere('id', $id);
        $r = hypot($node['x'] - $graph['layout']['center']['x'], $node['y'] - $graph['layout']['center']['y']);
        $matches = array_values(array_filter($graph['layout']['rings'], fn (array $ring) => abs($r - $ring['r']) < 0.05));
        $this->assertCount(1, $matches, "{$id} 要剛好落在一圈上");

        return $matches[0]['key'];
    }

    #[TestDox('文章引用的外部來源（引文流程建的文件）照常列在回應裡，但沒有座標，也不算進任何一圈')]
    public function test_citation_documents_are_listed_but_not_laid_out()
    {
        $ids = $this->smallGraph();
        $relation = Relation::query()->firstOrFail();
        // 引文流程建的文件：已發布、有 citation_key。citation_key 不在 $fillable，只能 forceFill（見 ArticleCitationLinker）
        $citation = $this->citationDocument('被文章引用的網頁', 'example.com/cited');
        $citation->techniques()->attach(explode('-', $ids['technique'], 2)[1], ['relation_id' => $relation->id]);
        $citationId = "documentation-{$citation->id}";
        // 同樣已發布、但不是引文流程建的（站上的文章、官方文件站）：照常排
        $official = Documentation::factory()->create(['status' => Documentation::STATUS_PUBLISHED]);
        $officialId = "documentation-{$official->id}";

        $graph = $this->getJson('/api/graph')->assertOk()->json();

        $nodes = collect($graph['nodes'])->keyBy('id');
        // 回應裡照常有這個節點與連到它的邊，也是 active
        $this->assertTrue($nodes[$citationId]['active']);
        $this->assertSame('被文章引用的網頁', $nodes[$citationId]['label']);
        $this->assertTrue(collect($graph['edges'])->contains(fn (array $e) => in_array($citationId, [$e['source'], $e['target']], true)));
        // 但沒有座標
        $this->assertNull($nodes[$citationId]['x']);
        $this->assertNull($nodes[$citationId]['y']);
        $this->assertNotNull($nodes[$officialId]['x']);
        $this->assertNotNull($nodes[$ids['published']]['x']);
        // 排版只算沒有 citation_key 的文件：關係數 2 的是公開的文件、技術、實作（彼此都有邊，在 hub，第一圈）；
        // 沒有邊的技術與另一篇文件關係數是 0（在 outer）。引文文件連到技術的邊不算，技術的關係數仍是 2
        $coordinates = $this->coordinates($graph);
        $onRing = fn (array $ring) => collect($coordinates)->filter(fn (array $xy, string $id) => $xy[0] !== null
            && abs(hypot($xy[0] - $graph['layout']['center']['x'], $xy[1] - $graph['layout']['center']['y']) - $ring['r']) < 0.01);
        $this->assertSame(
            [3, 2],
            array_map(fn (array $ring) => $onRing($ring)->count(), $graph['layout']['rings']),
        );
        $this->assertSame(['hub', 'outer'], array_column($graph['layout']['rings'], 'key'));
        $this->assertSame(2, count(array_filter(array_keys($coordinates), fn (string $id) => str_starts_with($id, 'documentation-') && $coordinates[$id][0] !== null)));
    }

    #[TestDox('引文文件的出現與否不影響其他節點的座標')]
    public function test_citation_documents_do_not_move_the_other_nodes()
    {
        $this->smallGraph();
        $before = $this->coordinates($this->getJson('/api/graph')->assertOk()->json());
        $runsBefore = $this->layoutRuns;

        $citation = $this->citationDocument('引文', 'example.com/cited');
        $after = $this->getJson('/api/graph')->assertOk()->json();

        // 公開圖沒有變（引文文件不在裡面），不重算，其他節點一個都沒動
        $this->assertSame($runsBefore, $this->layoutRuns);
        $this->assertSame($before, array_diff_key($this->coordinates($after), ["documentation-{$citation->id}" => true]));

        // 沒有任何非引文的公開文件時：技術與實作各 1 條關係、沒有邊的技術是 0，兩圈
        Documentation::query()->whereNull('citation_key')->forceDelete();
        $graph = $this->getJson('/api/graph')->assertOk()->json();
        $this->assertSame(['hub', 'outer'], array_column($graph['layout']['rings'], 'key'));
        $this->assertNull(collect($graph['nodes'])->firstWhere('id', "documentation-{$citation->id}")['x']);
    }

    #[TestDox('排版本身出錯時 /api/graph 照常回 200：layout 與所有座標是 null，錯誤記進 log')]
    public function test_a_failing_layout_does_not_fail_the_graph_response()
    {
        $this->smallGraph();
        Exceptions::fake();
        $cache = Mockery::mock(Repository::class);
        $cache->shouldReceive('get')->andThrow(new RuntimeException('模擬：排版壞了'));
        $this->app->instance(HomeGraphLayoutCache::class, new HomeGraphLayoutCache(new HomeGraphLayout, $cache));

        $graph = $this->getJson('/api/graph')->assertOk()->json();

        $this->assertNull($graph['layout']);
        $this->assertNotEmpty($graph['nodes']);
        $this->assertNotEmpty($graph['edges']);
        foreach ($graph['nodes'] as $node) {
            $this->assertArrayHasKey('x', $node);
            $this->assertNull($node['x']);
            $this->assertNull($node['y']);
        }
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === '模擬：排版壞了');

        // 排版好了，下一次請求就有座標（沒有記住失敗）
        $this->app->forgetInstance(HomeGraphLayoutCache::class);
        $this->app->singleton(HomeGraphLayoutCache::class);
        $this->assertNotNull($this->getJson('/api/graph')->assertOk()->json('layout'));
    }

    #[TestDox('沒登入與登入拿到的座標相同，未公開文件與不公開實作沒有座標')]
    public function test_guests_and_signed_in_viewers_get_the_same_coordinates()
    {
        $ids = $this->smallGraph();

        $guest = $this->getJson('/api/graph')->assertOk()->json();
        Sanctum::actingAs(User::factory()->create());
        $signedIn = $this->getJson('/api/graph')->assertOk()->json();

        $guestCoordinates = $this->coordinates($guest);
        $signedInCoordinates = $this->coordinates($signedIn);
        // 登入時多出不公開的實作，其他節點的座標一模一樣
        $this->assertArrayNotHasKey($ids['hidden'], $guestCoordinates);
        $this->assertSame([null, null], $signedInCoordinates[$ids['hidden']]);
        $this->assertSame($guestCoordinates, array_diff_key($signedInCoordinates, [$ids['hidden'] => true]));
        $this->assertSame($guest['layout'], $signedIn['layout']);
        // 版面的形狀：外框、圓心與有節點的圈。小圖只有兩種關係數：文件、技術、實作都是 2 條，
        // 沒有邊的技術是 0，切成兩圈（hub 與 outer，middle 留空）；圈只有名稱與半徑，不帶節點種類
        $this->assertSame(['width', 'height', 'center', 'rings'], array_keys($guest['layout']));
        $this->assertSame(['hub', 'outer'], array_column($guest['layout']['rings'], 'key'));
        $this->assertSame(['key', 'r'], array_keys($guest['layout']['rings'][0]));
        $this->assertEquals(['x' => $guest['layout']['width'] / 2, 'y' => $guest['layout']['height'] / 2], $guest['layout']['center']);
        foreach (['published' => 0, 'technique' => 0, 'visible' => 0, 'lonelyTechnique' => 1] as $name => $ring) {
            [$x, $y] = $guestCoordinates[$ids[$name]];
            $this->assertEqualsWithDelta(
                $guest['layout']['rings'][$ring]['r'],
                hypot($x - $guest['layout']['center']['x'], $y - $guest['layout']['center']['y']),
                0.01,
                $name,
            );
        }

        // 有座標的節點剛好是沒登入時 active 的節點
        $withCoordinates = array_keys(array_filter($guestCoordinates, fn (array $xy) => $xy[0] !== null));
        $active = collect($guest['nodes'])->where('active', true)->pluck('id')->all();
        sort($withCoordinates);
        sort($active);
        $this->assertSame($active, $withCoordinates);
        $this->assertSame([null, null], $guestCoordinates[$ids['draft']]);
        foreach (['published', 'technique', 'visible', 'lonelyTechnique'] as $name) {
            $this->assertIsNumeric($guestCoordinates[$ids[$name]][0], $name);
            $this->assertIsNumeric($guestCoordinates[$ids[$name]][1], $name);
        }

        // 登入的請求先讀（快取是空的）也一樣：排版不看這次請求是誰
        Cache::flush();
        $this->assertSame($signedInCoordinates, $this->coordinates($this->getJson('/api/graph')->assertOk()->json()));
    }

    #[TestDox('公開圖沒變時從快取讀，不再重算')]
    public function test_an_unchanged_graph_is_read_from_the_cache()
    {
        $this->smallGraph();

        $first = $this->getJson('/api/graph')->assertOk()->json();
        $second = $this->getJson('/api/graph')->assertOk()->json();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/graph')->assertOk();

        $this->assertSame(1, $this->layoutRuns);
        $this->assertSame($this->coordinates($first), $this->coordinates($second));
        $this->assertSame($first['layout'], $second['layout']);
    }

    /**
     * 每一種改動都繞過 model 事件（直接寫 DB 或用 attach），只能靠讀的時候比對指紋發現。
     *
     * @return array<string, array{0: callable(array<string, string>): void, 1: bool}>
     */
    public static function graphChanges(): array
    {
        $rawId = fn (string $nodeId) => (int) explode('-', $nodeId, 2)[1];

        return [
            '公開一篇文件' => [fn (array $ids) => DB::table('documentations')->where('id', $rawId($ids['draft']))->update(['status' => Documentation::STATUS_PUBLISHED]), true],
            '取消公開一篇文件' => [fn (array $ids) => DB::table('documentations')->where('id', $rawId($ids['published']))->update(['status' => Documentation::STATUS_DRAFT]), true],
            '實作改成公開' => [fn (array $ids) => DB::table('implementations')->where('id', $rawId($ids['hidden']))->update(['is_visible' => true]), true],
            '軟刪除技術' => [fn (array $ids) => DB::table('techniques')->where('id', $rawId($ids['technique']))->update(['deleted_at' => now()]), true],
            '新增公開節點之間的邊' => [fn (array $ids) => DB::table('entity_relations')->insert([
                'entity_type' => 'technique',
                'subject_id' => $rawId($ids['technique']),
                'object_id' => $rawId($ids['lonelyTechnique']),
                'relation_id' => Relation::query()->value('id'),
            ]), true],
            '刪掉公開節點之間的邊' => [fn (array $ids) => DB::table('technique_implementation')->where('technique_id', $rawId($ids['technique']))->where('implementation_id', $rawId($ids['visible']))->delete(), true],
            // 下面這些不影響排版：分類、標題與邊的述詞不進排版，連到未公開節點的邊會被濾掉
            '技術換分類' => [fn (array $ids) => DB::table('techniques')->where('id', $rawId($ids['technique']))->update(['type' => Scope::factory()->create(['name' => 'packagetool'])->id]), false],
            '技術所屬的分類改名' => [fn (array $ids) => DB::table('scopes')->where('id', DB::table('techniques')->where('id', $rawId($ids['technique']))->value('type'))->update(['name' => 'packagetool']), false],
            '改標題' => [fn (array $ids) => DB::table('techniques')->where('id', $rawId($ids['technique']))->update(['title' => '改過的標題']), false],
            '改邊的述詞' => [fn (array $ids) => DB::table('technique_implementation')->update(['relation_id' => Relation::factory()->create()->id]), false],
            '新增連到未公開文件的邊' => [fn (array $ids) => DB::table('entity_relations')->insert([
                'entity_type' => 'documentation',
                'subject_id' => $rawId($ids['draft']),
                'object_id' => $rawId($ids['published']),
                'relation_id' => Relation::query()->value('id'),
            ]), false],
        ];
    }

    #[DataProvider('graphChanges')]
    #[TestDox('公開圖變了才在讀的時候重算：$_dataName')]
    public function test_a_changed_public_graph_is_recomputed_on_read(callable $change, bool $recomputes)
    {
        $ids = $this->smallGraph();
        $this->getJson('/api/graph')->assertOk();
        $before = Cache::get(HomeGraphLayoutCache::CACHE_KEY);
        $this->assertSame(1, $this->layoutRuns);

        $change($ids);
        $after = $this->getJson('/api/graph')->assertOk()->json();

        $this->assertSame($recomputes ? 2 : 1, $this->layoutRuns);
        $cached = Cache::get(HomeGraphLayoutCache::CACHE_KEY);
        $this->assertSame($recomputes, $before['fingerprint'] !== $cached['fingerprint']);
        // 回應的座標就是快取裡那一份
        foreach ($after['nodes'] as $node) {
            $this->assertEquals($cached['positions'][$node['id']] ?? [null, null], [$node['x'], $node['y']], $node['id']);
        }
    }

    #[TestDox('後台刪除一個實作時，送出回應前就把快取換成新的公開圖')]
    public function test_a_write_request_recomputes_before_the_response_is_sent()
    {
        $ids = $this->smallGraph();
        $this->getJson('/api/graph')->assertOk();
        $this->assertArrayHasKey($ids['visible'], Cache::get(HomeGraphLayoutCache::CACHE_KEY)['positions']);
        Sanctum::actingAs(User::factory()->create());

        // 直接交給 HTTP kernel、不呼叫 terminate()：回應送出後才做的事（terminating callback、defer()）都不會跑
        $response = $this->app->make(HttpKernel::class)->handle(Request::create(
            '/api/implementations/'.explode('-', $ids['visible'], 2)[1],
            'DELETE',
            server: ['HTTP_ACCEPT' => 'application/json'],
        ));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(2, $this->layoutRuns);
        $this->assertArrayNotHasKey($ids['visible'], Cache::get(HomeGraphLayoutCache::CACHE_KEY)['positions']);
    }

    #[TestDox('同一個請求存了好幾筆，也只重算一次')]
    public function test_many_writes_in_one_request_recompute_once()
    {
        $this->smallGraph();
        $this->getJson('/api/graph')->assertOk();
        $layouts = $this->app->make(HomeGraphLayoutCache::class);

        // 只有存檔（saved），沒有刪除；刪除那一條由上面的 DELETE 請求測
        $layouts->startRequest();
        $techniques = Technique::factory()->count(3)->create();
        $techniques[0]->update(['title' => '改過的標題']);
        $layouts->finishRequest();

        $this->assertSame(2, $this->layoutRuns);
        $positions = Cache::get(HomeGraphLayoutCache::CACHE_KEY)['positions'];
        foreach ($techniques as $technique) {
            $this->assertArrayHasKey("technique-{$technique->id}", $positions);
        }
    }

    #[TestDox('請求以外的寫入不算到下一個請求，留給讀圖的時候處理')]
    public function test_writes_outside_a_request_are_left_to_the_next_read()
    {
        $this->smallGraph();
        $this->getJson('/api/graph')->assertOk();

        // 像 seeder 或指令：不在 HTTP 請求裡
        $technique = Technique::factory()->create();
        $this->getJson('/api/relations')->assertOk();
        $this->assertSame(1, $this->layoutRuns);

        $this->getJson('/api/graph')->assertOk();
        $this->assertSame(2, $this->layoutRuns);
        $this->assertArrayHasKey("technique-{$technique->id}", Cache::get(HomeGraphLayoutCache::CACHE_KEY)['positions']);
    }

    #[TestDox('寫入請求結尾的重算出錯時，寫入照常回 200，錯誤記進 log')]
    public function test_a_failing_refresh_does_not_fail_the_write()
    {
        $ids = $this->smallGraph();
        Exceptions::fake();
        $cache = Mockery::mock(Repository::class);
        $cache->shouldReceive('get')->andThrow(new RuntimeException('模擬：快取壞了'));
        $this->app->instance(HomeGraphLayoutCache::class, new HomeGraphLayoutCache(new HomeGraphLayout, $cache));
        Sanctum::actingAs(User::factory()->create());
        $implementationId = (int) explode('-', $ids['visible'], 2)[1];

        $this->deleteJson("/api/implementations/{$implementationId}")->assertOk();

        $this->assertSoftDeleted('implementations', ['id' => $implementationId]);
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === '模擬：快取壞了');
    }

    #[TestDox('GitHub 同步指令結束時重算座標，新的實作有座標')]
    public function test_the_github_sync_command_refreshes_the_layout()
    {
        $this->seed();
        Http::fake([
            'https://api.github.com/user/repos*' => Http::sequence()->push([[
                'id' => 111,
                'private' => false,
                'html_url' => 'https://github.com/acme/demo',
                'name' => 'demo',
                'languages_url' => 'https://api.github.com/repos/acme/demo/languages',
                'topics' => ['laravel'],
                'created_at' => '2026-06-15T00:00:00Z',
            ]])->push([]),
            'https://api.github.com/repos/acme/demo/languages' => Http::response(['PHP' => 100]),
        ]);
        $this->getJson('/api/graph')->assertOk();
        $this->assertSame(1, $this->layoutRuns);

        $this->artisan('github:sync-repos')->assertSuccessful();

        $implementation = Implementation::where('git_repo_id', 111)->firstOrFail();
        $this->assertSame(2, $this->layoutRuns);
        $this->assertArrayHasKey("implementation-{$implementation->id}", Cache::get(HomeGraphLayoutCache::CACHE_KEY)['positions']);
        // 下一個讀的人直接用同步時排好的
        $this->getJson('/api/graph')->assertOk();
        $this->assertSame(2, $this->layoutRuns);
    }

    #[TestDox('技術換分類時座標不動，回應的 subtype 照常更新')]
    public function test_changing_a_technique_category_does_not_move_anything()
    {
        $ids = $this->smallGraph();
        $before = $this->getJson('/api/graph')->assertOk()->json();
        $this->assertSame('hub', $this->ringOf($before, $ids['technique']));
        $this->assertSame('outer', $this->ringOf($before, $ids['lonelyTechnique']));

        $technique = Technique::findOrFail((int) explode('-', $ids['technique'], 2)[1]);
        $technique->update(['type' => Scope::factory()->create(['name' => 'packagetool'])->id]);
        $after = $this->getJson('/api/graph')->assertOk()->json();

        $this->assertSame('packagetool', collect($after['nodes'])->firstWhere('id', $ids['technique'])['subtype']);
        $this->assertEquals($this->coordinates($before), $this->coordinates($after));
        $this->assertSame($before['layout'], $after['layout']);
        $this->assertSame(1, $this->layoutRuns);
    }

    #[TestDox('關係數只算排版用的邊，不算引文與隱藏的節點')]
    public function test_degree_counts_only_edges_between_laid_out_nodes()
    {
        $relation = Relation::factory()->create();
        $otherRelation = Relation::factory()->create();
        // 實作 R 連 3 個技術（關係數 3，是最多的）；另有 4 個沒有邊的技術
        $hubImplementation = Implementation::factory()->create(['is_visible' => true]);
        $hubTechniques = Technique::factory()->count(3)->create();
        foreach ($hubTechniques as $technique) {
            $technique->implementations()->attach($hubImplementation->id, ['relation_id' => $relation->id]);
        }
        Technique::factory()->count(4)->create();
        // 實作 S 只有一個公開鄰居（另一個實作 E），這一對用兩條 entity_relations（方向相反、述詞不同）連：只算一條
        $subject = Implementation::factory()->create(['is_visible' => true]);
        $subjectId = "implementation-{$subject->id}";
        $peer = Implementation::factory()->create(['is_visible' => true]);
        foreach ([[$subject->id, $peer->id, $relation->id], [$peer->id, $subject->id, $otherRelation->id]] as [$from, $to, $relationId]) {
            DB::table('entity_relations')->insert(['entity_type' => 'implementation', 'subject_id' => $from, 'object_id' => $to, 'relation_id' => $relationId]);
        }
        // 不算的邊：引文流程建的文件、未公開的文件、不公開的實作。全部算進去的話，S 的邊會比 R 多
        $citation = $this->citationDocument('被文章引用的網頁', 'example.com/cited');
        $draft = Documentation::factory()->create(['status' => Documentation::STATUS_DRAFT]);
        $hidden = Implementation::factory()->create(['is_visible' => false]);
        $citation->implementations()->attach($subject->id, ['relation_id' => $relation->id]);
        $draft->implementations()->attach($subject->id, ['relation_id' => $relation->id]);
        DB::table('entity_relations')->insert(['entity_type' => 'implementation', 'subject_id' => $subject->id, 'object_id' => $hidden->id, 'relation_id' => $relation->id]);

        $graph = $this->getJson('/api/graph')->assertOk()->json();

        // 關係數：R 是 3，S、E 與 R 的技術是 1，沒有邊的技術是 0；10 個節點切成 1、5、4
        $this->assertSame(['hub', 'middle', 'outer'], array_column($graph['layout']['rings'], 'key'));
        $this->assertSame('hub', $this->ringOf($graph, "implementation-{$hubImplementation->id}"));
        $this->assertSame('middle', $this->ringOf($graph, $subjectId));
        $this->assertSame('middle', $this->ringOf($graph, "implementation-{$peer->id}"));
        $this->assertNull(collect($graph['nodes'])->firstWhere('id', "documentation-{$citation->id}")['x']);
        $this->assertNull(collect($graph['nodes'])->firstWhere('id', "documentation-{$draft->id}")['x']);

        // S 多連 3 個公開的技術：關係數 4，超過 R，兩個一起進 hub
        foreach (Technique::factory()->count(3)->create() as $technique) {
            $technique->implementations()->attach($subject->id, ['relation_id' => $relation->id]);
        }
        $graph = $this->getJson('/api/graph')->assertOk()->json();

        $this->assertSame('hub', $this->ringOf($graph, $subjectId));
        $this->assertSame('hub', $this->ringOf($graph, "implementation-{$hubImplementation->id}"));
    }

    /** @return array<string, array{0: mixed}> */
    public static function unusableCacheValues(): array
    {
        return [
            'null' => [null],
            '字串' => ['layout'],
            '少了 fingerprint' => [['width' => 1.0, 'height' => 1.0, 'center' => [], 'rings' => [], 'positions' => []]],
            'height 是 null' => [['fingerprint' => 'x', 'width' => 1.0, 'height' => null, 'center' => [], 'rings' => [], 'positions' => []]],
            'width 不是數字' => [['fingerprint' => 'x', 'width' => '1', 'height' => 1.0, 'center' => [], 'rings' => [], 'positions' => []]],
            'positions 不是陣列' => [['fingerprint' => 'x', 'width' => 1.0, 'height' => 1.0, 'center' => [], 'rings' => [], 'positions' => 'x']],
            '少了 rings（換成同心圓之前的舊格式）' => [['fingerprint' => 'x', 'width' => 1.0, 'height' => 1.0, 'positions' => []]],
            '少了 center' => [['fingerprint' => 'x', 'width' => 1.0, 'height' => 1.0, 'rings' => [], 'positions' => []]],
        ];
    }

    #[DataProvider('unusableCacheValues')]
    #[TestDox('快取裡的值形狀不對時當作沒有，重新排版：$_dataName')]
    public function test_an_unusable_cache_value_is_ignored(mixed $value)
    {
        $this->smallGraph();
        Cache::forever(HomeGraphLayoutCache::CACHE_KEY, $value);
        $this->layoutRuns = 0; // 上一行自己也寫了快取

        $layout = $this->getJson('/api/graph')->assertOk()->json('layout');

        $this->assertSame(1, $this->layoutRuns);
        $this->assertCount(2, $layout['rings']);
        $this->assertEquals(Cache::get(HomeGraphLayoutCache::CACHE_KEY)['width'], $layout['width']);
    }

    #[TestDox('沒有任何公開節點時，外框是 0×0、沒有圈，所有節點的座標是 null')]
    public function test_an_empty_graph_has_an_empty_layout()
    {
        Documentation::factory()->create(['status' => Documentation::STATUS_DRAFT]);

        $graph = $this->getJson('/api/graph')->assertOk()->json();

        $this->assertEquals(['width' => 0, 'height' => 0, 'center' => ['x' => 0, 'y' => 0], 'rings' => []], $graph['layout']);
        $this->assertNull($graph['nodes'][0]['x']);
        $this->assertNull($graph['nodes'][0]['y']);
    }
}
