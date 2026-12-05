<?php

namespace Tests\Feature;

use App\Models\Documentation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Technique;
use App\Models\User;
use App\Services\HomeGraphLayout;
use App\Services\HomeGraphLayoutCache;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\TestCase;

/**
 * `GET /api/graph` 的首頁網路圖座標（`x`、`y`、`layout`）與它的快取。
 *
 * `neato` 一律用 Process 假物件（`Tests\Concerns\FakesNeato`）：假的 `neato` 讀送進來的 DOT，依節點出現的順序給座標，
 * 所以任何一張圖都排得出來，也數得到被呼叫了幾次。真正的 Graphviz 輸出由 `HomeGraphLayoutTest` 管。
 */
class HomeGraphLayoutCacheTest extends TestCase
{
    use RefreshDatabase;

    /**
     * `smallGraph()` 用假的 `neato` 排出來的外框。三個有邊的公開節點的中心散佈 20×10，加上兩邊各 14.4 是 48.8×38.8；
     * 沒有邊的技術排在右邊一欄，一格 57.6×57.6 比主圖高，外框是 106.4×57.6。
     */
    private const SMALL_GRAPH_LAYOUT = ['width' => 106.4, 'height' => 57.6];

    /** 假的 `neato` 被呼叫的次數。 */
    private int $neatoRuns = 0;

    /** 跟 `TestCase` 預設的假 `neato` 一樣的輸出（見 `FakesNeato::fakeNeatoOutput()`），多數被呼叫的次數。 */
    private function fakeWorkingNeato(): void
    {
        $this->neatoRuns = 0;
        Process::fake(function (PendingProcess $process) {
            $this->neatoRuns++;

            return Process::result(self::fakeNeatoOutput((string) $process->input));
        });
    }

    /** 假的 `neato`：每次都非 0 結束。 */
    private function fakeBrokenNeato(): void
    {
        $this->neatoRuns = 0;
        Process::fake(function () {
            $this->neatoRuns++;

            return Process::result('', 'neato: 模擬的錯誤', 1);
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

    /**
     * @return array<string, array{0: float|null, 1: float|null}> 節點 id => [x, y]
     */
    private function coordinates(array $graph): array
    {
        return collect($graph['nodes'])->mapWithKeys(fn (array $node) => [$node['id'] => [$node['x'], $node['y']]])->all();
    }

    #[TestDox('沒登入與登入拿到的座標相同，未公開文件與不公開實作沒有座標')]
    public function test_guests_and_signed_in_viewers_get_the_same_coordinates()
    {
        $ids = $this->smallGraph();
        $this->fakeWorkingNeato();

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
        $this->assertSame(self::SMALL_GRAPH_LAYOUT, $guest['layout']);

        // 有座標的節點剛好是沒登入時 active 的節點
        $withCoordinates = array_keys(array_filter($guestCoordinates, fn (array $xy) => $xy[0] !== null));
        $active = collect($guest['nodes'])->where('active', true)->pluck('id')->all();
        sort($withCoordinates);
        sort($active);
        $this->assertSame($active, $withCoordinates);
        $this->assertSame([null, null], $guestCoordinates[$ids['draft']]);
        foreach (['published', 'technique', 'visible'] as $name) {
            $this->assertIsFloat($guestCoordinates[$ids[$name]][0], $name);
            $this->assertIsFloat($guestCoordinates[$ids[$name]][1], $name);
        }

        // 登入的請求先讀（快取是空的）也一樣：排版不看這次請求是誰
        Cache::flush();
        $this->assertSame($signedInCoordinates, $this->coordinates($this->getJson('/api/graph')->assertOk()->json()));
    }

    #[TestDox('公開圖沒變時從快取讀，不再呼叫 neato')]
    public function test_an_unchanged_graph_is_read_from_the_cache()
    {
        $this->smallGraph();
        $this->fakeWorkingNeato();

        $first = $this->getJson('/api/graph')->assertOk()->json();
        $second = $this->getJson('/api/graph')->assertOk()->json();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/graph')->assertOk();

        $this->assertSame(1, $this->neatoRuns);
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
            // 下面這些不影響排版：標題不進 DOT，邊的述詞也不進，連到未公開節點的邊會被濾掉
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
        $this->fakeWorkingNeato();
        $this->getJson('/api/graph')->assertOk();
        $before = Cache::get(HomeGraphLayoutCache::CACHE_KEY);
        $this->assertSame(1, $this->neatoRuns);

        $change($ids);
        $after = $this->getJson('/api/graph')->assertOk()->json();

        $this->assertSame($recomputes ? 2 : 1, $this->neatoRuns);
        $cached = Cache::get(HomeGraphLayoutCache::CACHE_KEY);
        $this->assertSame($recomputes, $before['fingerprint'] !== $cached['fingerprint']);
        // 回應的座標就是快取裡那一份
        foreach ($after['nodes'] as $node) {
            $this->assertSame($cached['positions'][$node['id']] ?? [null, null], [$node['x'], $node['y']], $node['id']);
        }
    }

    #[TestDox('後台刪除一個實作時，送出回應前就把快取換成新的公開圖')]
    public function test_a_write_request_recomputes_before_the_response_is_sent()
    {
        $ids = $this->smallGraph();
        $this->fakeWorkingNeato();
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
        $this->assertSame(2, $this->neatoRuns);
        $this->assertArrayNotHasKey($ids['visible'], Cache::get(HomeGraphLayoutCache::CACHE_KEY)['positions']);
    }

    #[TestDox('同一個請求存了好幾筆，也只重算一次')]
    public function test_many_writes_in_one_request_recompute_once()
    {
        $this->smallGraph();
        $this->fakeWorkingNeato();
        $this->getJson('/api/graph')->assertOk();
        $layouts = $this->app->make(HomeGraphLayoutCache::class);

        // 只有存檔（saved），沒有刪除；刪除那一條由上面的 DELETE 請求測
        $layouts->startRequest();
        $techniques = Technique::factory()->count(3)->create();
        $techniques[0]->update(['title' => '改過的標題']);
        $layouts->finishRequest();

        $this->assertSame(2, $this->neatoRuns);
        $positions = Cache::get(HomeGraphLayoutCache::CACHE_KEY)['positions'];
        foreach ($techniques as $technique) {
            $this->assertArrayHasKey("technique-{$technique->id}", $positions);
        }
    }

    #[TestDox('請求以外的寫入不算到下一個請求，留給讀圖的時候處理')]
    public function test_writes_outside_a_request_are_left_to_the_next_read()
    {
        $this->smallGraph();
        $this->fakeWorkingNeato();
        $this->getJson('/api/graph')->assertOk();

        // 像 seeder 或指令：不在 HTTP 請求裡
        $technique = Technique::factory()->create();
        $this->getJson('/api/relations')->assertOk();
        $this->assertSame(1, $this->neatoRuns);

        $this->getJson('/api/graph')->assertOk();
        $this->assertSame(2, $this->neatoRuns);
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
        $this->fakeWorkingNeato();
        $this->getJson('/api/graph')->assertOk();
        $before = Cache::get(HomeGraphLayoutCache::CACHE_KEY);
        // 預設資料只有技術、沒有邊：全部是孤立節點，排成格子，不用 neato
        $this->assertSame(0, $this->neatoRuns);
        $this->assertNotNull($before);

        $this->artisan('github:sync-repos')->assertSuccessful();

        // 同步進來的實作連到 laravel 與 PHP，圖上有了邊，這次重算才呼叫 neato
        $implementation = Implementation::where('git_repo_id', 111)->firstOrFail();
        $this->assertSame(1, $this->neatoRuns);
        $after = Cache::get(HomeGraphLayoutCache::CACHE_KEY);
        $this->assertNotSame($before['fingerprint'], $after['fingerprint']);
        $this->assertArrayHasKey("implementation-{$implementation->id}", $after['positions']);
        // 下一個讀的人直接用同步時排好的
        $this->getJson('/api/graph')->assertOk();
        $this->assertSame(1, $this->neatoRuns);
        $this->assertSame($after, Cache::get(HomeGraphLayoutCache::CACHE_KEY));
    }

    /** @return array<string, array{0: callable(): void}> */
    public static function neatoFailures(): array
    {
        return [
            '非 0 結束' => [fn () => Process::fake(fn () => Process::result('', 'neato: 模擬的錯誤', 1))],
            '沒有安裝 neato' => [fn () => Process::fake(fn () => throw new ProcessStartFailedException(new SymfonyProcess(['neato']), '模擬：找不到 neato'))],
            '輸出不是 JSON' => [fn () => Process::fake(fn () => Process::result('not json'))],
        ];
    }

    #[DataProvider('neatoFailures')]
    #[TestDox('排不出版面時照常回 200，layout 與座標為 null，不寫進快取：$_dataName')]
    public function test_a_failed_layout_answers_without_coordinates_and_caches_nothing(callable $fake)
    {
        $this->smallGraph();
        $fake();

        $graph = $this->getJson('/api/graph')->assertOk()->json();

        $this->assertNull($graph['layout']);
        $this->assertNotEmpty($graph['nodes']);
        $this->assertNotEmpty($graph['edges']);
        foreach ($graph['nodes'] as $node) {
            $this->assertArrayHasKey('x', $node);
            $this->assertNull($node['x']);
            $this->assertNull($node['y']);
        }
        $this->assertNull(Cache::get(HomeGraphLayoutCache::CACHE_KEY));

        // 修好之後，下一次讀就排得出來
        $this->fakeWorkingNeato();
        $this->assertSame(self::SMALL_GRAPH_LAYOUT, $this->getJson('/api/graph')->assertOk()->json('layout'));
    }

    #[TestDox('排失敗後不記住失敗，下一次讀就再試')]
    public function test_a_failed_layout_is_retried_on_the_next_read()
    {
        $this->smallGraph();
        $this->fakeBrokenNeato();

        $this->getJson('/api/graph')->assertOk();
        $this->getJson('/api/graph')->assertOk();

        $this->assertSame(2, $this->neatoRuns);
    }

    #[TestDox('排失敗時沿用上一份座標，新節點與不再公開的節點沒有座標')]
    public function test_a_failed_layout_falls_back_to_the_last_good_one()
    {
        $ids = $this->smallGraph();
        $this->fakeWorkingNeato();
        $good = $this->getJson('/api/graph')->assertOk()->json();
        $goodCache = Cache::get(HomeGraphLayoutCache::CACHE_KEY);

        $newTechnique = Technique::factory()->create();
        DB::table('documentations')->where('id', (int) explode('-', $ids['published'], 2)[1])->update(['status' => Documentation::STATUS_DRAFT]);
        $this->fakeBrokenNeato();
        $stale = $this->getJson('/api/graph')->assertOk()->json();

        $this->assertSame(1, $this->neatoRuns);
        $this->assertSame($good['layout'], $stale['layout']);
        $coordinates = $this->coordinates($stale);
        $this->assertSame([null, null], $coordinates["technique-{$newTechnique->id}"]);
        $this->assertSame([null, null], $coordinates[$ids['published']]);
        $this->assertSame($this->coordinates($good)[$ids['technique']], $coordinates[$ids['technique']]);
        $this->assertSame($this->coordinates($good)[$ids['visible']], $coordinates[$ids['visible']]);
        // 上一份成功的留著，沒有被失敗蓋掉
        $this->assertSame($goodCache, Cache::get(HomeGraphLayoutCache::CACHE_KEY));
    }

    /** @return array<string, array{0: mixed}> */
    public static function unusableCacheValues(): array
    {
        return [
            'null' => [null],
            '字串' => ['layout'],
            '少了 fingerprint' => [['width' => 1.0, 'height' => 1.0, 'positions' => []]],
            'height 是 null' => [['fingerprint' => 'x', 'width' => 1.0, 'height' => null, 'positions' => []]],
            'width 不是數字' => [['fingerprint' => 'x', 'width' => '1', 'height' => 1.0, 'positions' => []]],
            'positions 不是陣列' => [['fingerprint' => 'x', 'width' => 1.0, 'height' => 1.0, 'positions' => 'x']],
        ];
    }

    #[DataProvider('unusableCacheValues')]
    #[TestDox('快取裡的值形狀不對時當作沒有，重新排版：$_dataName')]
    public function test_an_unusable_cache_value_is_ignored(mixed $value)
    {
        $this->smallGraph();
        Cache::forever(HomeGraphLayoutCache::CACHE_KEY, $value);
        $this->fakeWorkingNeato();

        $layout = $this->getJson('/api/graph')->assertOk()->json('layout');

        $this->assertSame(1, $this->neatoRuns);
        $this->assertSame(self::SMALL_GRAPH_LAYOUT, $layout);
    }

    #[DataProvider('unusableCacheValues')]
    #[TestDox('排版失敗時，形狀不對的快取值不會被當成上一份座標：$_dataName')]
    public function test_an_unusable_cache_value_is_not_used_as_a_fallback(mixed $value)
    {
        $this->smallGraph();
        Cache::forever(HomeGraphLayoutCache::CACHE_KEY, $value);
        $this->fakeBrokenNeato();

        $graph = $this->getJson('/api/graph')->assertOk()->json();

        $this->assertNull($graph['layout']);
        $this->assertSame([], array_filter(array_column($graph['nodes'], 'x'), fn ($x) => $x !== null));
    }

    #[TestDox('沒有任何公開節點時不呼叫 neato，外框是 0×0')]
    public function test_an_empty_graph_has_an_empty_layout()
    {
        Documentation::factory()->create(['status' => Documentation::STATUS_DRAFT]);
        $this->fakeWorkingNeato();

        $graph = $this->getJson('/api/graph')->assertOk()->json();

        $this->assertSame(0, $this->neatoRuns);
        $this->assertEquals(['width' => 0, 'height' => 0], $graph['layout']);
        $this->assertNull($graph['nodes'][0]['x']);
    }
}
