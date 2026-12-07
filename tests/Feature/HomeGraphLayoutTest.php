<?php

namespace Tests\Feature;

use App\Models\Documentation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Technique;
use App\Services\HomeGraphLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * `HomeGraphLayout` 的同心圓排版：直接餵節點與邊，驗證算出來的座標，不經過快取。
 *
 * 座標都換算回「相對圓心的半徑與角度」再比對，所以測試不依賴外框大小；角度的算法
 * 跟排版一樣：0 在右邊、順時針增加（y 向下），第 0 格在正上方（-π/2）。
 */
class HomeGraphLayoutTest extends TestCase
{
    use RefreshDatabase;

    /** 浮點數比對的容許誤差：座標四捨五入到小數 2 位，換算回角度後的誤差遠小於這個值。 */
    private const DELTA = 0.01;

    /** 座標四捨五入到小數 2 位、邊長最多約 1000 pt，方向判斷（外積）的誤差不會超過這個值。 */
    private const COLLINEAR = 20.0;

    /** @return array{id: string, active: bool} */
    private function node(string $id, bool $active = true): array
    {
        return ['id' => $id, 'active' => $active];
    }

    /** @return array{source: string, target: string} */
    private function edge(string $source, string $target): array
    {
        return ['source' => $source, 'target' => $target];
    }

    /**
     * 每種節點各 n 個：`implementation-1` … `implementation-n`，以此類推。
     *
     * @param  array<string, int>  $counts  種類 => 個數
     * @return list<array{id: string, active: bool}>
     */
    private function nodes(array $counts): array
    {
        $nodes = [];
        foreach ($counts as $type => $count) {
            for ($i = 1; $i <= $count; $i++) {
                $nodes[] = $this->node("{$type}-{$i}");
            }
        }

        return $nodes;
    }

    /**
     * 某一種節點的座標，換算成相對圓心的半徑與角度（弧度，依角度由小到大排序）。
     *
     * @param  array<string, mixed>  $layout
     * @return list<array{id: string, r: float, angle: float}>
     */
    private function polar(array $layout, string $type): array
    {
        $points = [];
        foreach ($layout['positions'] as $id => [$x, $y]) {
            if (str_starts_with($id, "{$type}-")) {
                $dx = $x - $layout['center']['x'];
                $dy = $y - $layout['center']['y'];
                $points[] = ['id' => $id, 'r' => hypot($dx, $dy), 'angle' => atan2($dy, $dx)];
            }
        }
        usort($points, fn (array $a, array $b) => $a['angle'] <=> $b['angle']);

        return $points;
    }

    /** 兩個角度相差多少，0 到 π。 */
    private function angleBetween(float $a, float $b): float
    {
        $diff = abs(fmod($a - $b, 2 * M_PI));

        return $diff > M_PI ? 2 * M_PI - $diff : $diff;
    }

    /**
     * 邊交叉數，獨立於被測程式再算一次：兩條邊沒有共用端點、線段真的穿過彼此才算。
     * 座標只有小數 2 位，剛好共線的情況（一條邊的端點落在另一條邊上）會有誤差，所以方向判斷小於 `COLLINEAR` 的當作共線。
     *
     * @param  array<string, array{0: float, 1: float}>  $positions
     * @param  list<array{source: string, target: string}>  $edges
     */
    private function crossings(array $positions, array $edges): int
    {
        $cross = function (array $p, array $q, array $r) {
            $value = ($q[0] - $p[0]) * ($r[1] - $p[1]) - ($q[1] - $p[1]) * ($r[0] - $p[0]);

            return abs($value) < self::COLLINEAR ? 0 : $value;
        };
        // 同一對節點的重複邊畫出來是同一條線，只算一次
        $unique = [];
        foreach ($edges as $edge) {
            $pair = [$edge['source'], $edge['target']];
            sort($pair);
            $unique[implode("\0", $pair)] = $edge;
        }
        $edges = array_values($unique);
        $count = 0;
        for ($i = 0; $i < count($edges); $i++) {
            for ($j = $i + 1; $j < count($edges); $j++) {
                [$a, $b, $c, $d] = [$edges[$i]['source'], $edges[$i]['target'], $edges[$j]['source'], $edges[$j]['target']];
                if (count(array_unique([$a, $b, $c, $d])) < 4) {
                    continue;
                }
                [$pa, $pb, $pc, $pd] = [$positions[$a], $positions[$b], $positions[$c], $positions[$d]];
                if ($cross($pa, $pb, $pc) * $cross($pa, $pb, $pd) < 0 && $cross($pc, $pd, $pa) * $cross($pc, $pd, $pb) < 0) {
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * 沒有排序優化時的座標：每一圈依 id 的自然順序放進格位。用來比較「排過的結果不比起點差」。
     *
     * @param  array<string, mixed>  $layout
     * @return array<string, array{0: float, 1: float}>
     */
    private function initialPositions(array $layout): array
    {
        $positions = [];
        foreach ($layout['rings'] as $k => $ring) {
            $ids = array_column($this->polar($layout, $ring['type']), 'id');
            natsort($ids);
            $ids = array_values($ids);
            $n = count($ids);
            $step = 2 * M_PI / $n;
            $start = -M_PI / 2 + ($k === 1 ? $step / 2 : 0.0);
            foreach ($ids as $i => $id) {
                $angle = $start + $i * $step;
                $positions[$id] = [$ring['r'] * cos($angle), $ring['r'] * sin($angle)];
            }
        }

        return $positions;
    }

    #[TestDox('三圈由內到外是實作、技術、文件，每個節點落在自己種類的那一圈上')]
    public function test_each_node_type_sits_on_its_own_ring()
    {
        $layout = (new HomeGraphLayout)->layout(
            $this->nodes(['documentation' => 3, 'technique' => 4, 'implementation' => 2]),
            [$this->edge('implementation-1', 'technique-1'), $this->edge('technique-1', 'documentation-1')],
        );

        $this->assertSame(['implementation', 'technique', 'documentation'], array_column($layout['rings'], 'type'));
        $this->assertSame([110.0, 300.0, 470.0], array_column($layout['rings'], 'r'));
        $this->assertCount(9, $layout['positions']);
        foreach ($layout['rings'] as $ring) {
            foreach ($this->polar($layout, $ring['type']) as $point) {
                $this->assertEqualsWithDelta($ring['r'], $point['r'], self::DELTA, $point['id']);
            }
        }
    }

    #[TestDox('外框是正方形、剛好包住最外圈加邊距，圓心在正中央，座標都在外框裡')]
    public function test_the_bounding_box_wraps_the_outer_ring_around_the_centre()
    {
        $layout = (new HomeGraphLayout)->layout($this->nodes(['implementation' => 3, 'technique' => 3, 'documentation' => 3]), []);

        $half = 470 + HomeGraphLayout::PADDING;
        $this->assertSame(2 * $half, $layout['width']);
        $this->assertSame(2 * $half, $layout['height']);
        $this->assertSame(['x' => $half, 'y' => $half], $layout['center']);
        foreach ($layout['positions'] as $id => [$x, $y]) {
            $this->assertGreaterThanOrEqual(HomeGraphLayout::PADDING, $x, $id);
            $this->assertLessThanOrEqual($layout['width'] - HomeGraphLayout::PADDING, $x, $id);
            $this->assertGreaterThanOrEqual(HomeGraphLayout::PADDING, $y, $id);
            $this->assertLessThanOrEqual($layout['height'] - HomeGraphLayout::PADDING, $y, $id);
        }
    }

    /** @return array<string, array{0: array<string, int>}> */
    public static function ringSizes(): array
    {
        return [
            '各一個' => [['implementation' => 1, 'technique' => 1, 'documentation' => 1]],
            '兩個' => [['implementation' => 2, 'technique' => 2, 'documentation' => 2]],
            '三個（奇數）' => [['implementation' => 3, 'technique' => 3, 'documentation' => 3]],
            '約是正式資料的量' => [['implementation' => 15, 'technique' => 35, 'documentation' => 10]],
            '技術特別多' => [['implementation' => 4, 'technique' => 80, 'documentation' => 4]],
        ];
    }

    /** @param  array<string, int>  $counts */
    #[DataProvider('ringSizes')]
    #[TestDox('每一圈的節點角度等距，技術那一圈比實作與文件多轉半格：$_dataName')]
    public function test_nodes_are_equally_spaced_and_the_technique_ring_is_offset_half_a_step(array $counts)
    {
        $layout = (new HomeGraphLayout)->layout($this->nodes($counts), []);

        foreach ($counts as $type => $n) {
            $step = 2 * M_PI / $n;
            $start = -M_PI / 2 + ($type === 'technique' ? $step / 2 : 0.0);
            // 期待的格位角度，兩邊都換到 [-π, π) 比對
            $expected = [];
            for ($i = 0; $i < $n; $i++) {
                $expected[] = atan2(sin($start + $i * $step), cos($start + $i * $step));
            }
            sort($expected);

            $actual = array_column($this->polar($layout, $type), 'angle');
            $this->assertCount($n, $actual, $type);
            foreach ($expected as $i => $angle) {
                $this->assertEqualsWithDelta($angle, $actual[$i], self::DELTA, "{$type} #{$i}");
            }
        }
    }

    /** @return array<string, array{0: array<string, int>}> */
    public static function crowdedRings(): array
    {
        return [
            '正式資料的量：實作 16、技術 35' => [['implementation' => 16, 'technique' => 35, 'documentation' => 10]],
            '實作很多，技術圈被往外推' => [['implementation' => 60, 'technique' => 5, 'documentation' => 5]],
            '三圈都很擠' => [['implementation' => 40, 'technique' => 90, 'documentation' => 120]],
        ];
    }

    /** @param  array<string, int>  $counts */
    #[DataProvider('crowdedRings')]
    #[TestDox('節點多時放大半徑：同圈相鄰節點的距離不小於下限，相鄰兩圈的半徑差不小於下限：$_dataName')]
    public function test_radii_grow_so_neighbours_do_not_overlap(array $counts)
    {
        $layout = (new HomeGraphLayout)->layout($this->nodes($counts), []);

        foreach ($layout['rings'] as $k => $ring) {
            $this->assertGreaterThanOrEqual(HomeGraphLayout::BASE_RADII[$k], $ring['r'], $ring['type']);
            if ($k > 0) {
                $this->assertGreaterThanOrEqual($layout['rings'][$k - 1]['r'] + HomeGraphLayout::MIN_RING_GAP - self::DELTA, $ring['r'], $ring['type']);
            }

            $points = $this->polar($layout, $ring['type']);
            $n = count($points);
            for ($i = 0; $i < $n; $i++) {
                $next = $points[($i + 1) % $n];
                $chord = hypot(
                    $layout['positions'][$points[$i]['id']][0] - $layout['positions'][$next['id']][0],
                    $layout['positions'][$points[$i]['id']][1] - $layout['positions'][$next['id']][1],
                );
                $this->assertGreaterThanOrEqual(HomeGraphLayout::MIN_NODE_PITCH - self::DELTA, $chord, "{$ring['type']} {$points[$i]['id']}");
                $this->assertGreaterThan(HomeGraphLayout::NODE_DIAMETER, $chord);
            }
        }
        // 外框跟著最外圈放大
        $this->assertEqualsWithDelta(2 * (end($layout['rings'])['r'] + HomeGraphLayout::PADDING), $layout['width'], 0.02);
    }

    #[TestDox('少數節點時半徑維持起始值，不會為了擠不下以外的理由放大')]
    public function test_radii_stay_at_the_base_values_when_there_is_room()
    {
        $layout = (new HomeGraphLayout)->layout($this->nodes(['implementation' => 10, 'technique' => 20, 'documentation' => 10]), []);

        // 10 個節點、半徑 110：相鄰距離 2·110·sin(18°) = 68 ≥ 60；20 個、半徑 300：94 ≥ 60
        $this->assertSame([110.0, 300.0, 470.0], array_column($layout['rings'], 'r'));
    }

    #[TestDox('沒有節點的那一圈不排，剩下的圈照順序用起始半徑，錯開半格的是剩下的第二圈')]
    public function test_an_empty_ring_is_skipped()
    {
        $layout = (new HomeGraphLayout)->layout($this->nodes(['implementation' => 4, 'documentation' => 4]), []);

        $this->assertSame([['type' => 'implementation', 'r' => 110.0], ['type' => 'documentation', 'r' => 300.0]], $layout['rings']);
        $this->assertCount(8, $layout['positions']);
        $this->assertSame(2 * (300 + HomeGraphLayout::PADDING), $layout['width']);
        // 剩下的第二圈（文件）錯開半格：第 0 格在 -π/2 + π/4
        $angles = array_column($this->polar($layout, 'documentation'), 'angle');
        $this->assertEqualsWithDelta(-M_PI / 2 + M_PI / 4 - 2 * M_PI / 4, $angles[0], self::DELTA);

        foreach ([['technique'], ['implementation'], ['documentation']] as [$only]) {
            $layout = (new HomeGraphLayout)->layout($this->nodes([$only => 3]), []);
            $this->assertSame([['type' => $only, 'r' => 110.0]], $layout['rings'], $only);
        }
    }

    #[TestDox('沒有任何公開節點時，外框是 0×0、沒有圈、沒有座標')]
    public function test_it_returns_an_empty_layout_when_nothing_is_public()
    {
        $layout = (new HomeGraphLayout)->layout(
            [$this->node('documentation-1', active: false), $this->node('mystery-1')],
            [$this->edge('documentation-1', 'mystery-1')],
        );

        $this->assertSame(['width' => 0.0, 'height' => 0.0, 'center' => ['x' => 0.0, 'y' => 0.0], 'rings' => [], 'positions' => []], $layout);
        $this->assertSame($layout, (new HomeGraphLayout)->layout([], []));
    }

    #[TestDox('未公開的節點、沒有 active 欄位、種類不認得的節點都不排，連到它們的邊也不影響其他節點')]
    public function test_unpublished_and_unknown_nodes_are_left_out()
    {
        $nodes = [
            ...$this->nodes(['implementation' => 2, 'technique' => 2, 'documentation' => 2]),
            $this->node('documentation-7', active: false),
            ['id' => 'documentation-8'], // 沒有 active 欄位：當作不公開
            ['id' => 'documentation-9', 'active' => 1], // 不是 true：當作不公開
            $this->node('topic-1'), // 種類不在三圈裡
            $this->node('nodash'),
            ['id' => 5, 'active' => true],
            ['active' => true],
        ];
        $edges = [
            $this->edge('implementation-1', 'technique-1'),
            $this->edge('documentation-7', 'technique-1'),
            $this->edge('technique-2', 'documentation-8'),
            $this->edge('technique-2', 'topic-1'),
            $this->edge('technique-2', 'technique-99'),
            ['source' => 'technique-1'],
            $this->edge('technique-1', 'technique-1'),
        ];

        $layout = (new HomeGraphLayout)->layout($nodes, $edges);
        $withoutThem = (new HomeGraphLayout)->layout(
            $this->nodes(['implementation' => 2, 'technique' => 2, 'documentation' => 2]),
            [$this->edge('implementation-1', 'technique-1')],
        );

        $this->assertEqualsCanonicalizing(
            ['implementation-1', 'implementation-2', 'technique-1', 'technique-2', 'documentation-1', 'documentation-2'],
            array_keys($layout['positions']),
        );
        $this->assertSame($withoutThem, $layout);
    }

    #[TestDox('輸入順序、邊的方向、重複的節點與邊不影響結果；同一份輸入跑兩次一樣')]
    public function test_the_layout_does_not_depend_on_input_order()
    {
        mt_srand(7);
        $nodes = $this->nodes(['implementation' => 12, 'technique' => 25, 'documentation' => 8]);
        $edges = [];
        for ($i = 0; $i < 70; $i++) {
            $edges[] = $this->edge('technique-'.mt_rand(1, 25), mt_rand(0, 1) ? 'implementation-'.mt_rand(1, 12) : 'documentation-'.mt_rand(1, 8));
        }

        $first = (new HomeGraphLayout)->layout($nodes, $edges);

        $shuffledNodes = $nodes;
        $shuffledEdges = array_map(fn (array $e) => $this->edge($e['target'], $e['source']), $edges);
        for ($round = 0; $round < 3; $round++) {
            mt_srand(100 + $round);
            shuffle($shuffledNodes);
            shuffle($shuffledEdges);
            $second = (new HomeGraphLayout)->layout(
                [...$shuffledNodes, $shuffledNodes[0]],
                [...$shuffledEdges, $shuffledEdges[0]],
            );
            $this->assertSame($first, $second, "洗牌第 {$round} 次");
        }
        $this->assertSame($first, (new HomeGraphLayout)->layout($nodes, $edges));
    }

    /**
     * 固定種子的隨機小圖：實作 4、技術 6、文件 3，12 條邊都從技術連出去。
     * `mt_rand` 的序列在同一個種子下是固定的，所以每次都是同一張圖。
     *
     * @return array{0: list<array{id: string, active: bool}>, 1: list<array{source: string, target: string}>}
     */
    private function randomGraph(int $seed): array
    {
        mt_srand($seed);
        $edges = [];
        for ($i = 0; $i < 12; $i++) {
            $other = mt_rand(0, 2) ? 'implementation-'.mt_rand(1, 4) : 'documentation-'.mt_rand(1, 3);
            $edges[] = $this->edge('technique-'.mt_rand(1, 6), $other);
        }

        return [$this->nodes(['implementation' => 4, 'technique' => 6, 'documentation' => 3]), $edges];
    }

    /**
     * 每一張圖的上限是目前排出來的交叉數；起點的交叉數寫在後面，排完一定不比它多。
     * 這幾張圖分別守住：圓周重心法的結果比起點好（253）、最後一輪比較差時要退回最好的那一輪（83、95、235、381）、
     * 重心法停住後相鄰互換還能再減少交叉（17、95、381）。
     *
     * @return array<string, array{0: int, 1: int}>
     */
    public static function randomGraphs(): array
    {
        return [
            '種子 17（起點 10 條）' => [17, 0],
            '種子 83（起點 3 條，最後一輪 4 條）' => [83, 2],
            '種子 95（起點 1 條，最後一輪 4 條）' => [95, 0],
            '種子 235（起點 8 條，最後一輪 11 條）' => [235, 1],
            '種子 253（起點 6 條）' => [253, 0],
            '種子 381（起點 5 條，最後一輪 7 條）' => [381, 0],
        ];
    }

    #[DataProvider('randomGraphs')]
    #[TestDox('邊交叉數不比起點的排序多，也不超過目前排得出的結果：$_dataName')]
    public function test_the_arrangement_never_has_more_crossings_than_the_initial_sort(int $seed, int $expectedAtMost)
    {
        [$nodes, $edges] = $this->randomGraph($seed);

        $layout = (new HomeGraphLayout)->layout($nodes, $edges);

        $initial = $this->crossings($this->initialPositions($layout), $edges);
        $final = $this->crossings($layout['positions'], $edges);
        $this->assertLessThanOrEqual($initial, $final);
        $this->assertLessThanOrEqual($expectedAtMost, $final);
    }

    #[TestDox('一對一的邊照 id 排會全部交叉，排完一條都不交叉')]
    public function test_a_reversed_matching_is_untangled()
    {
        // 實作 i 連技術 (13-i)
        $nodes = $this->nodes(['implementation' => 12, 'technique' => 12]);
        $edges = array_map(fn (int $i) => $this->edge("implementation-{$i}", 'technique-'.(13 - $i)), range(1, 12));

        $layout = (new HomeGraphLayout)->layout($nodes, $edges);

        $this->assertGreaterThan(0, $this->crossings($this->initialPositions($layout), $edges));
        $this->assertSame(0, $this->crossings($layout['positions'], $edges));
    }

    #[TestDox('連到自己的邊不影響排版：每個節點都加一條，結果跟沒有的一樣')]
    public function test_self_loops_are_ignored()
    {
        [$nodes, $edges] = $this->randomGraph(17);
        $loops = array_map(fn (array $node) => $this->edge($node['id'], $node['id']), $nodes);

        $this->assertSame(
            (new HomeGraphLayout)->layout($nodes, $edges),
            (new HomeGraphLayout)->layout($nodes, [...$edges, ...$loops]),
        );
    }

    #[TestDox('相鄰互換的輪數不超過上限：真實規模（約 200 個節點、240 條邊）的圖也排得出來，每個節點都有座標')]
    public function test_swap_passes_stay_within_the_cap_on_a_realistic_sized_graph()
    {
        // 文件 155、技術 35、實作 16，237 條邊：邊兩端隨機，是這個規模裡最難排的一類（互換很難收斂）
        mt_srand(2);
        $nodes = $this->nodes(['implementation' => 16, 'technique' => 35, 'documentation' => 155]);
        $ids = array_column($nodes, 'id');
        $edges = [];
        for ($i = 0; $i < 237; $i++) {
            $edges[] = $this->edge($ids[mt_rand(0, count($ids) - 1)], $ids[mt_rand(0, count($ids) - 1)]);
        }

        $layoutter = new HomeGraphLayout;
        $layout = $layoutter->layout($nodes, $edges);

        $this->assertGreaterThanOrEqual(1, $layoutter->swapPasses());
        $this->assertLessThanOrEqual(HomeGraphLayout::MAX_SWAP_PASSES, $layoutter->swapPasses());
        $this->assertCount(count($nodes), $layout['positions']);
        // 上限只是讓時間有界，不是讓結果變差：排完的交叉數仍然不比起點多
        $this->assertLessThanOrEqual(
            $this->crossings($this->initialPositions($layout), $edges),
            $this->crossings($layout['positions'], $edges),
        );
    }

    #[TestDox('小圖的相鄰互換在上限之前就收斂，沒有邊的圖只跑一輪')]
    public function test_swapping_converges_before_the_cap_on_small_graphs()
    {
        foreach ([17, 95, 381] as $seed) {
            [$nodes, $edges] = $this->randomGraph($seed);
            $layoutter = new HomeGraphLayout;
            $layoutter->layout($nodes, $edges);
            $this->assertLessThan(HomeGraphLayout::MAX_SWAP_PASSES, $layoutter->swapPasses(), "種子 {$seed}");
        }

        $layoutter = new HomeGraphLayout;
        $layoutter->layout($this->nodes(['technique' => 5]), []);
        $this->assertSame(1, $layoutter->swapPasses());

        $layoutter->layout([], []);
        $this->assertSame(0, $layoutter->swapPasses());
    }

    #[TestDox('快取指紋用到的參數包含版本、互換輪數上限與共線的容許誤差')]
    public function test_the_fingerprint_parameters_cover_every_tunable()
    {
        $parameters = HomeGraphLayout::parameters();

        foreach ([HomeGraphLayout::LAYOUT_VERSION, HomeGraphLayout::MAX_SWAP_PASSES, HomeGraphLayout::ROUNDS, 1e-7] as $value) {
            $this->assertContains($value, $parameters);
        }
    }

    #[TestDox('沒有邊、只有一個節點的圈、兩個節點的圈都排得出來，邊不會讓排版出錯')]
    public function test_degenerate_graphs_are_laid_out()
    {
        $cases = [
            '沒有邊' => [$this->nodes(['implementation' => 5, 'technique' => 5]), []],
            '一圈一個節點' => [$this->nodes(['implementation' => 1, 'technique' => 1, 'documentation' => 1]), [$this->edge('implementation-1', 'technique-1'), $this->edge('technique-1', 'documentation-1')]],
            '兩個節點的圈' => [$this->nodes(['implementation' => 2, 'technique' => 2]), [$this->edge('implementation-1', 'technique-2'), $this->edge('implementation-2', 'technique-1')]],
            '只有同一圈內的邊' => [$this->nodes(['technique' => 6]), [$this->edge('technique-1', 'technique-4'), $this->edge('technique-2', 'technique-5'), $this->edge('technique-3', 'technique-6')]],
        ];

        foreach ($cases as $name => [$nodes, $edges]) {
            $layout = (new HomeGraphLayout)->layout($nodes, $edges);
            $this->assertCount(count($nodes), $layout['positions'], $name);
            foreach ($layout['positions'] as $id => [$x, $y]) {
                $this->assertIsFloat($x);
                $this->assertIsFloat($y);
                $this->assertFalse(is_nan($x) || is_nan($y), "{$name} {$id}");
            }
        }
    }

    #[TestDox('只用 /api/graph（沒登入）的回應：未公開文件、不公開實作、已刪除的列都沒有座標')]
    public function test_the_guest_graph_response_keeps_hidden_and_deleted_rows_out_of_the_layout()
    {
        $published = Documentation::factory()->create(['status' => 1]);
        $draft = Documentation::factory()->create(['status' => 0]);
        $trashedDocumentation = Documentation::factory()->create(['status' => 1]);
        $technique = Technique::factory()->create();
        $trashedTechnique = Technique::factory()->create();
        $visibleImplementation = Implementation::factory()->create(['is_visible' => true]);
        $hiddenImplementation = Implementation::factory()->create(['is_visible' => false]);
        $trashedImplementation = Implementation::factory()->create(['is_visible' => true]);
        $relation = Relation::factory()->create();

        foreach ([$published, $draft, $trashedDocumentation] as $documentation) {
            $documentation->techniques()->attach($technique->id, ['relation_id' => $relation->id]);
            $documentation->techniques()->attach($trashedTechnique->id, ['relation_id' => $relation->id]);
            $documentation->implementations()->attach($visibleImplementation->id, ['relation_id' => $relation->id]);
            $documentation->implementations()->attach($hiddenImplementation->id, ['relation_id' => $relation->id]);
            $documentation->implementations()->attach($trashedImplementation->id, ['relation_id' => $relation->id]);
        }
        $technique->implementations()->attach($hiddenImplementation->id, ['relation_id' => $relation->id]);
        $technique->implementations()->attach($visibleImplementation->id, ['relation_id' => $relation->id]);

        $trashedDocumentation->delete();
        $trashedTechnique->delete();
        $trashedImplementation->delete();

        $graph = $this->getJson('/api/graph')->assertOk()->json();

        $layout = (new HomeGraphLayout)->layout($graph['nodes'], $graph['edges']);

        $kept = ["documentation-{$published->id}", "technique-{$technique->id}", "implementation-{$visibleImplementation->id}"];
        $this->assertEqualsCanonicalizing($kept, array_keys($layout['positions']));
        $this->assertSame(['implementation', 'technique', 'documentation'], array_column($layout['rings'], 'type'));
        // /api/graph 自己回的座標也是同一批節點
        $withCoordinates = collect($graph['nodes'])->whereNotNull('x')->pluck('id')->all();
        $this->assertEqualsCanonicalizing($kept, $withCoordinates);
    }
}
