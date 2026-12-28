<?php

namespace Tests\Feature;

use App\Models\EntityRelation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Technique;
use App\Services\HomeGraphLayoutCache;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * 同一個專案同時連到沒有版本的技術和它的版本時，讀取端點只輸出版本那一條（`ImpliedBaseTechniques`），
 * 資料庫的列不動。
 */
class ImpliedBaseTechniquesTest extends TestCase
{
    use RefreshDatabase;

    private Relation $usedBy;

    private Relation $isVersionOf;

    /** @var array<string, Technique> */
    private array $technique = [];

    /** @var array<string, Implementation> */
    private array $project = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->usedBy = Relation::factory()->create(['name' => 'usedBy']);
        $this->isVersionOf = Relation::factory()->create(['name' => 'isVersionOf']);

        $this->technique = [
            'vue' => Technique::factory()->create(['title' => 'Vue']),
            'vue2' => Technique::factory()->create(['title' => 'Vue', 'version' => '2']),
            'vue3' => Technique::factory()->create(['title' => 'Vue', 'version' => '3']),
        ];
        $this->versionOf('vue2', 'vue');
        $this->versionOf('vue3', 'vue');
    }

    private function versionOf(string $version, string $base, ?Relation $relation = null): void
    {
        EntityRelation::create([
            'entity_type' => 'technique',
            'subject_id' => $this->technique[$version]->id,
            'object_id' => $this->technique[$base]->id,
            'relation_id' => ($relation ?? $this->isVersionOf)->id,
        ]);
    }

    /** @param  list<string>  $techniques */
    private function project(string $name, array $techniques): Implementation
    {
        $project = Implementation::factory()->create(['title' => $name, 'is_visible' => true]);
        foreach ($techniques as $technique) {
            $project->techniques()->attach($this->technique[$technique]->id, ['relation_id' => $this->usedBy->id]);
        }

        return $this->project[$name] = $project;
    }

    /** 圖譜裡技術連到專案的邊，寫成「專案:技術」。 */
    private function graphLinks(): array
    {
        $names = [];
        foreach ($this->technique as $key => $technique) {
            $names["technique-{$technique->id}"] = $key;
        }
        foreach ($this->project as $key => $project) {
            $names["implementation-{$project->id}"] = $key;
        }

        return collect($this->getJson('/api/graph')->assertOk()->json('edges'))
            ->filter(fn (array $edge) => str_starts_with($edge['target'], 'implementation-'))
            ->map(fn (array $edge) => $names[$edge['target']].':'.$names[$edge['source']])
            ->sort()
            ->values()
            ->all();
    }

    /** 實作清單裡的同一件事。 */
    private function implementationLinks(): array
    {
        $names = collect($this->technique)->mapWithKeys(fn (Technique $t, string $key) => [$t->id => $key]);

        return collect($this->getJson('/api/implementations')->assertOk()->json('data'))
            ->flatMap(fn (array $project) => array_map(fn (array $t) => $project['title'].':'.$names[$t['id']], $project['techniques']))
            ->sort()
            ->values()
            ->all();
    }

    /** 單一實作回應裡的同一件事。 */
    private function showLinks(string $name): array
    {
        $names = collect($this->technique)->mapWithKeys(fn (Technique $t, string $key) => [$t->id => $key]);

        return collect($this->getJson("/api/implementations/{$this->project[$name]->id}")->assertOk()->json('techniques'))
            ->map(fn (array $t) => $names[$t['id']])
            ->sort()
            ->values()
            ->all();
    }

    private function threeProjects(): void
    {
        $this->project('all', ['vue', 'vue2', 'vue3']);
        $this->project('plain', ['vue']);
        $this->project('two', ['vue2', 'vue']);
    }

    #[TestDox('圖譜只留版本的邊，只連到 Vue 的專案照舊')]
    public function test_graph_drops_the_base_link_only_for_projects_that_also_link_a_version()
    {
        $this->threeProjects();

        $this->assertSame(['all:vue2', 'all:vue3', 'plain:vue', 'two:vue2'], $this->graphLinks());
    }

    #[TestDox('實作清單與單一實作跟圖譜一致，登入後也一樣')]
    public function test_implementation_outputs_agree_with_the_graph()
    {
        $this->threeProjects();
        $expected = ['all:vue2', 'all:vue3', 'plain:vue', 'two:vue2'];

        foreach (['訪客', '登入者'] as $viewer) {
            if ($viewer === '登入者') {
                $this->actingAsOwner();
            }

            $this->assertSame($expected, $this->implementationLinks(), $viewer);
            $this->assertSame(['vue2', 'vue3'], $this->showLinks('all'), $viewer);
            $this->assertSame(['vue'], $this->showLinks('plain'), $viewer);
            $this->assertSame(['vue2'], $this->showLinks('two'), $viewer);
            $this->assertSame($expected, $this->graphLinks(), $viewer);
        }
    }

    #[TestDox('單一技術列出的實作套用同一條規則')]
    public function test_technique_show_lists_only_the_projects_that_keep_the_link()
    {
        $this->threeProjects();
        $implementations = fn (string $technique) => collect($this->getJson("/api/techniques/{$this->technique[$technique]->id}")->assertOk()->json('implementations'))
            ->pluck('title')->sort()->values()->all();

        $this->assertSame(['plain'], $implementations('vue'));
        $this->assertSame(['all', 'two'], $implementations('vue2'));
        $this->assertSame(['all'], $implementations('vue3'));
    }

    #[TestDox('最短路徑不走沒畫出來的邊，改經過版本節點')]
    public function test_path_goes_through_the_version_instead_of_the_dropped_link()
    {
        $this->project('one', ['vue', 'vue3']);

        $path = $this->getJson("/api/graph/path?start=technique-{$this->technique['vue']->id}&end=implementation-{$this->project['one']->id}")
            ->assertOk()->assertJson(['found' => true])->json();

        $this->assertSame(
            ["technique-{$this->technique['vue']->id}", "technique-{$this->technique['vue3']->id}", "implementation-{$this->project['one']->id}"],
            array_column($path['nodes'], 'id'),
        );
    }

    #[TestDox('首頁版面當那條邊不存在：刪掉它不用重算')]
    public function test_home_layout_ignores_the_dropped_link()
    {
        $this->project('one', ['vue', 'vue3']);
        $runs = 0;
        Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$runs) {
            $runs += $event->key === HomeGraphLayoutCache::CACHE_KEY ? 1 : 0;
        });
        $coordinates = fn () => collect($this->getJson('/api/graph')->assertOk()->json('nodes'))->map(fn (array $n) => [$n['id'], $n['x'], $n['y']])->all();
        $before = $coordinates();
        $this->assertSame(1, $runs);

        $this->deleteLink('one', 'vue');
        $this->assertSame($before, $coordinates());
        $this->assertSame(1, $runs, '指紋沒變，代表版面本來就沒把那條邊算進去');

        // 對照組：刪掉有畫出來的邊會重算
        $this->deleteLink('one', 'vue3');
        $coordinates();
        $this->assertSame(2, $runs);
    }

    private function deleteLink(string $project, string $technique): void
    {
        DB::table('technique_implementation')
            ->where(['implementation_id' => $this->project[$project]->id, 'technique_id' => $this->technique[$technique]->id])
            ->delete();
    }

    #[TestDox('讀取不動資料庫的列')]
    public function test_reading_leaves_the_database_rows_unchanged()
    {
        $this->threeProjects();
        $rows = fn () => [
            DB::table('technique_implementation')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            DB::table('entity_relations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ];
        $before = $rows();

        $this->graphLinks();
        $this->implementationLinks();
        $this->showLinks('all');
        $this->getJson("/api/techniques/{$this->technique['vue']->id}")->assertOk();

        $this->assertSame($before, $rows());
        $this->assertCount(6, $before[0]);
    }

    #[TestDox('寫入端點的回應照列資料庫裡的每一條')]
    public function test_write_responses_still_list_every_row()
    {
        $project = $this->project('one', ['vue', 'vue3']);
        $this->actingAsOwner();

        $response = $this->putJson("/api/implementations/{$project->id}", ['type' => $project->type, 'title' => 'one'])->assertOk();

        $this->assertCount(2, $response->json('data.techniques'));
    }

    #[TestDox('版本已軟刪除時，Vue 的邊照舊輸出')]
    public function test_a_soft_deleted_version_does_not_hide_the_base_link()
    {
        $this->project('one', ['vue', 'vue3']);
        $this->technique['vue3']->delete();

        $this->assertSame(['one:vue'], $this->graphLinks());
        $this->assertSame(['one:vue'], $this->implementationLinks());
        $this->assertSame(['vue'], $this->showLinks('one'));
        $this->assertCount(1, $this->getJson("/api/techniques/{$this->technique['vue']->id}")->assertOk()->json('implementations'));
    }

    /** @return array<string, array{0: string}> */
    public static function linksThatAreNotAVersion(): array
    {
        return [
            '同名同版本號但沒有 isVersionOf 邊' => ['no edge'],
            '兩邊都沒有版本' => ['versionless subject'],
            '兩邊都有版本' => ['versioned object'],
            '方向相反' => ['reversed'],
            '別的述詞' => ['other predicate'],
            '沒有 isVersionOf 述詞' => ['no predicate'],
        ];
    }

    #[DataProvider('linksThatAreNotAVersion')]
    #[TestDox('不是「版本指向沒有版本」時，兩條都留')]
    public function test_keeps_both_links_when_it_is_not_a_version_of_the_base(string $case)
    {
        EntityRelation::query()->delete();
        $pair = ['vue', 'vue3'];
        match ($case) {
            'no edge' => null,
            'versionless subject' => [$this->technique['vue3']->update(['version' => null]), $this->versionOf('vue3', 'vue')],
            'versioned object' => [$this->versionOf('vue2', 'vue3'), $pair = ['vue2', 'vue3']],
            'reversed' => $this->versionOf('vue', 'vue3'),
            'other predicate' => $this->versionOf('vue3', 'vue', Relation::factory()->create(['name' => 'requires'])),
            'no predicate' => [$this->versionOf('vue3', 'vue'), $this->isVersionOf->delete()],
        };
        $this->project('one', $pair);

        $this->assertCount(2, $this->graphLinks());
        $this->assertCount(2, $this->implementationLinks());
    }

    #[TestDox('isVersionOf 棄用改用別條後，舊的版本邊一樣算')]
    public function test_edges_of_a_replaced_predicate_still_count()
    {
        $replacement = Relation::factory()->create(['name' => 'versionOf']);
        $this->isVersionOf->deprecate($replacement);
        $this->project('one', ['vue', 'vue3']);

        $this->assertSame(['one:vue3'], $this->graphLinks());
        $this->assertSame(['one:vue3'], $this->implementationLinks());
    }

    /** @return array<string, array{0: string}> */
    public static function readUrls(): array
    {
        return [
            '圖譜' => ['/api/graph'],
            '實作清單' => ['/api/implementations'],
            '單一技術' => ['technique'],
        ];
    }

    #[DataProvider('readUrls')]
    #[TestDox('查詢次數不隨專案數增加')]
    public function test_query_count_does_not_grow_with_the_number_of_projects(string $url)
    {
        $url = $url === 'technique' ? "/api/techniques/{$this->technique['vue']->id}" : $url;
        $this->project('first', ['vue', 'vue3']);
        $this->project('second', ['vue']);
        $count = function () use ($url) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson($url)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        // 先打一次，版面的快取寫入不要算進比較
        $count();
        $before = $count();

        foreach (range(1, 5) as $n) {
            $this->project("more-{$n}", ['vue', 'vue2']);
            $this->project("plain-{$n}", ['vue']);
        }
        $count();

        $this->assertSame($before, $count());
    }
}
