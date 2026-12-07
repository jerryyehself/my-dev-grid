<?php

namespace Tests\Feature;

use App\Models\Documentation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Scope;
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
 * 節點在哪一圈由直接關係的數量與節點是什麼決定（`hub` 要至少 9 條關係），
 * 要湊出指定大小的三圈用 `ringGraph()`。
 */
class HomeGraphLayoutTest extends TestCase
{
    use RefreshDatabase;

    /** 浮點數比對的容許誤差：座標四捨五入到小數 2 位，換算回角度後的誤差遠小於這個值。 */
    private const DELTA = 0.01;

    /** 座標四捨五入到小數 2 位、邊長最多約 1000 pt，方向判斷（外積）的誤差不會超過這個值。 */
    private const COLLINEAR = 20.0;

    /** @return array{id: string, active: bool, subtype: string|null} */
    private function node(string $id, bool $active = true, ?string $subtype = null): array
    {
        return ['id' => $id, 'active' => $active, 'subtype' => $subtype];
    }

    /** @return array{source: string, target: string} */
    private function edge(string $source, string $target): array
    {
        return ['source' => $source, 'target' => $target];
    }

    /**
     * 每種節點各 n 個：`implementation-1` … `implementation-n`，以此類推；技術沒有分類。
     *
     * @param  array<string, int>  $counts  種類 => 個數
     * @return list<array{id: string, active: bool, subtype: string|null}>
     */
    private function nodes(array $counts): array
    {
        $nodes = [];
        foreach ($counts as $type => $count) {
            foreach ($this->ids($type, $count) as $id) {
                $nodes[] = $this->node($id);
            }
        }

        return $nodes;
    }

    /** @return list<string> `{prefix}-1` … `{prefix}-{n}`，n 是 0 時沒有 */
    private function ids(string $prefix, int $n): array
    {
        return array_map(fn (int $i) => "{$prefix}-{$i}", $n > 0 ? range(1, $n) : []);
    }

    /**
     * 湊出 `hub`、`middle`、`outer` 各有指定個數的圖：`hub` 是實作、`middle` 是分類為 language 的技術、`outer` 是文件。
     * hub 要有至少 9 條關係：10 個以上時彼此連成每個節點 10 條的環；少於 10 個時，每個 hub 連到 9 個 middle／outer 的節點
     * （所以 middle 加 outer 至少 9 個、hub 至多 8 個，這樣 middle 與 outer 的節點關係數才不會到 9）。
     *
     * @return array{0: list<array{id: string, active: bool, subtype: string|null}>, 1: list<array{source: string, target: string}>}
     */
    private function ringGraph(int $hub, int $middle, int $outer): array
    {
        $hubs = $this->ids('implementation', $hub);
        $middles = $this->ids('technique', $middle);
        $outers = $this->ids('documentation', $outer);

        $nodes = [
            ...array_map(fn (string $id) => $this->node($id), $hubs),
            ...array_map(fn (string $id) => $this->node($id, subtype: 'language'), $middles),
            ...array_map(fn (string $id) => $this->node($id), $outers),
        ];

        $edges = [];
        if ($hub >= 11) {
            foreach ($hubs as $i => $id) {
                foreach (range(1, 5) as $step) {
                    $edges[] = $this->edge($id, $hubs[($i + $step) % $hub]);
                }
            }
        } elseif ($hub > 0) {
            $pool = [...$middles, ...$outers];
            $this->assertGreaterThanOrEqual(9, count($pool), 'ringGraph: hub 需要 9 個 middle／outer 的節點可以連');
            $this->assertLessThanOrEqual(8, $hub, 'ringGraph: 10 個以下的 hub 不連彼此，hub 太多會讓 middle／outer 的節點也有 9 條');
            foreach ($hubs as $i => $id) {
                foreach (range(0, 8) as $j) {
                    $edges[] = $this->edge($id, $pool[($i * 9 + $j) % count($pool)]);
                }
            }
        }

        return [$nodes, $edges];
    }

    /**
     * 每一圈有哪些節點：用座標離圓心的距離對回 `rings` 的半徑，每個節點都要剛好落在一圈上。
     * 座標、圓心與半徑都各自四捨五入到小數 2 位，距離的誤差可以到 0.02，所以容許 0.05。
     *
     * @param  array<string, mixed>  $layout
     * @return array<string, list<string>> 圈的名稱 => 排序過的節點 id
     */
    private function idsByRing(array $layout): array
    {
        $byKey = [];
        foreach ($layout['positions'] as $id => [$x, $y]) {
            $r = hypot($x - $layout['center']['x'], $y - $layout['center']['y']);
            $matches = array_filter($layout['rings'], fn (array $ring) => abs($r - $ring['r']) < 0.05);
            $this->assertCount(1, $matches, "{$id} 要剛好落在一圈上");
            $byKey[array_values($matches)[0]['key']][] = $id;
        }
        foreach ($byKey as &$ids) {
            sort($ids, SORT_NATURAL);
        }

        return $byKey;
    }

    /** @return list<string> 圈的名稱，由內到外 */
    private function ringKeys(array $layout): array
    {
        return array_column($layout['rings'], 'key');
    }

    /**
     * 一組節點的座標，換算成相對圓心的半徑與角度（弧度，依角度由小到大排序）。
     *
     * @param  array<string, mixed>  $layout
     * @param  list<string>  $ids
     * @return list<array{id: string, r: float, angle: float}>
     */
    private function polar(array $layout, array $ids): array
    {
        $points = [];
        foreach ($ids as $id) {
            [$x, $y] = $layout['positions'][$id];
            $dx = $x - $layout['center']['x'];
            $dy = $y - $layout['center']['y'];
            $points[] = ['id' => $id, 'r' => hypot($dx, $dy), 'angle' => atan2($dy, $dx)];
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
        $byRing = $this->idsByRing($layout);
        $positions = [];
        foreach ($layout['rings'] as $k => $ring) {
            $ids = $byRing[$ring['key']];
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

    /**
     * 每一種節點與分類各一個，另有三個 hub（各連到 9 個葉節點）：實作、分類是 packagetool 的技術、文件。
     * 葉節點每個最多連到 3 個 hub，所以都不到 9 條關係。
     *
     * @return array{0: list<array{id: string, active: bool, subtype: string|null}>, 1: list<array{source: string, target: string}>, 2: array<string, string>} 節點、邊、每個節點該在的圈
     */
    private function ruleGraph(): array
    {
        $hubs = [
            $this->node('implementation-1'),
            $this->node('technique-1', subtype: 'packagetool'),
            $this->node('documentation-1'),
        ];
        $leaves = [
            $this->node('implementation-2'),
            $this->node('technique-3', subtype: 'language'),
            $this->node('technique-4', subtype: 'framework'),
            $this->node('technique-5', subtype: 'assistant'),
            $this->node('technique-6', subtype: 'environment'),
            $this->node('technique-7'),
            $this->node('technique-8', subtype: 'some-new-category'),
            $this->node('technique-9', subtype: 'PackageTool'),
            $this->node('technique-10', subtype: 'packagetool'),
            $this->node('documentation-2'),
            $this->node('documentation-3'),
            $this->node('documentation-4', subtype: 'post'),
        ];

        $edges = [];
        foreach ($hubs as $h => $hub) {
            for ($j = 0; $j < 9; $j++) {
                $edges[] = $this->edge($hub['id'], $leaves[($h * 4 + $j) % count($leaves)]['id']);
            }
        }

        return [[...$hubs, ...$leaves], $edges, [
            'implementation-1' => 'hub',
            'technique-1' => 'hub',
            'documentation-1' => 'hub',
            'implementation-2' => 'middle',
            'technique-3' => 'middle',
            'technique-4' => 'middle',
            'technique-5' => 'middle',
            'technique-6' => 'middle',
            'technique-7' => 'middle',
            'technique-8' => 'middle',
            'technique-9' => 'middle',
            'technique-10' => 'outer',
            'documentation-2' => 'outer',
            'documentation-3' => 'outer',
            'documentation-4' => 'outer',
        ]];
    }

    /** @param  list<array{source: string, target: string}>  $edges */
    private function degree(array $edges, string $id): int
    {
        return count(array_filter($edges, fn (array $e) => $e['source'] === $id || $e['target'] === $id));
    }

    #[TestDox('三個 hub（實作、套件工具、文件）進中心圈，語言、框架、其他實作與技術進中圈，套件工具與文件進外圈')]
    public function test_each_node_goes_to_the_ring_its_rule_names()
    {
        [$nodes, $edges, $expected] = $this->ruleGraph();
        // 夾具本身：hub 剛好 9 條關係，其他節點都不到 9 條
        foreach ($expected as $id => $key) {
            $key === 'hub'
                ? $this->assertSame(9, $this->degree($edges, $id), $id)
                : $this->assertLessThan(9, $this->degree($edges, $id), $id);
        }

        $layout = (new HomeGraphLayout)->layout($nodes, $edges);

        $this->assertSame(['hub', 'middle', 'outer'], $this->ringKeys($layout));
        $this->assertSame([110.0, 300.0, 470.0], array_column($layout['rings'], 'r'));
        $actual = [];
        foreach ($this->idsByRing($layout) as $key => $ids) {
            foreach ($ids as $id) {
                $actual[$id] = $key;
            }
        }
        $this->assertEquals($expected, $actual);
    }

    /** @return array<string, array{0: string, 1: string|null, 2: string}> 種類、分類、關係不到 9 條時所在的圈 */
    public static function nodeClasses(): array
    {
        return [
            '實作' => ['implementation', null, 'middle'],
            '技術：language' => ['technique', 'language', 'middle'],
            '技術：framework' => ['technique', 'framework', 'middle'],
            '技術：packagetool' => ['technique', 'packagetool', 'outer'],
            '技術：沒有分類' => ['technique', null, 'middle'],
            '文件' => ['documentation', null, 'outer'],
        ];
    }

    #[DataProvider('nodeClasses')]
    #[TestDox('關係 8 條時留在自己的圈，9 條就進 hub，不分種類：$_dataName')]
    public function test_nine_direct_relations_make_a_hub_and_eight_do_not(string $type, ?string $subtype, string $ringBelowThreshold)
    {
        $subject = "{$type}-100";
        $leaves = $this->ids('technique', 9);
        $nodes = [$this->node($subject, subtype: $subtype), ...array_map(fn (string $id) => $this->node($id, subtype: 'language'), $leaves)];
        $edgesTo = fn (array $ids) => array_map(fn (string $id) => $this->edge($subject, $id), $ids);

        $withEight = (new HomeGraphLayout)->layout($nodes, $edgesTo(array_slice($leaves, 0, 8)));
        $withNine = (new HomeGraphLayout)->layout($nodes, $edgesTo($leaves));

        $this->assertContains($subject, $this->idsByRing($withEight)[$ringBelowThreshold]);
        $this->assertSame([$subject], $this->idsByRing($withNine)['hub']);
        // 邊的方向不影響關係數
        $reversed = array_map(fn (array $e) => $this->edge($e['target'], $e['source']), $edgesTo($leaves));
        $this->assertSame([$subject], $this->idsByRing((new HomeGraphLayout)->layout($nodes, $reversed))['hub']);
    }

    /** @return array<string, array{0: mixed}> */
    public static function notPackagetool(): array
    {
        return [
            '大小寫不同' => ['PackageTool'],
            '前面多空白' => [' packagetool'],
            '字尾多一個字' => ['packagetools'],
            '字首相同' => ['package'],
            '空字串' => [''],
            '沒有分類' => [null],
            '數字' => [5],
            '陣列' => [['packagetool']],
        ];
    }

    #[DataProvider('notPackagetool')]
    #[TestDox('技術的分類只有剛好是 packagetool 才進外圈，其他寫法一律當中圈：$_dataName')]
    public function test_only_the_exact_packagetool_subtype_goes_to_the_outer_ring(mixed $subtype)
    {
        $nodes = [['id' => 'technique-1', 'active' => true, 'subtype' => $subtype]];

        $this->assertSame(['middle'], $this->ringKeys((new HomeGraphLayout)->layout($nodes, [])));

        $nodes[0]['subtype'] = 'packagetool';
        $this->assertSame(['outer'], $this->ringKeys((new HomeGraphLayout)->layout($nodes, [])));
    }

    #[TestDox('關係數只算排版用到的邊：重複的、連到自己的、連到不排版或不存在的節點的都不算，9 個不同的公開鄰居才進 hub')]
    public function test_only_laid_out_edges_count_towards_the_degree()
    {
        $subject = 'implementation-1';
        $neighbours = $this->ids('technique', 8);
        $nodes = [
            $this->node($subject),
            ...array_map(fn (string $id) => $this->node($id, subtype: 'language'), $neighbours),
            $this->node('documentation-1', active: false),
            ['id' => 'documentation-3'], // 沒有 active 欄位
            $this->node('topic-1'), // 種類不認得
        ];
        $edges = [
            ...array_map(fn (string $id) => $this->edge($subject, $id), $neighbours),
            // 同一對節點的重複邊（含反向）：只算一條
            $this->edge($subject, 'technique-1'),
            $this->edge('technique-1', $subject),
            // 連到自己
            $this->edge($subject, $subject),
            // 連到不排版的節點：未公開的文件，引文流程建的文件也是這樣（它們根本不在傳進來的節點裡，同 documentation-2）
            $this->edge($subject, 'documentation-1'),
            $this->edge('documentation-2', $subject),
            $this->edge($subject, 'documentation-3'),
            $this->edge($subject, 'topic-1'),
            $this->edge($subject, 'technique-99'),
            ['source' => $subject],
            ['target' => $subject],
        ];

        $layout = (new HomeGraphLayout)->layout($nodes, $edges);

        // 8 個不同的公開鄰居，湊不到 9 條
        $this->assertSame(['middle'], $this->ringKeys($layout));

        // 多一個公開的鄰居（9 個），才進 hub
        $nodes[] = $this->node('technique-9', subtype: 'language');
        $edges[] = $this->edge($subject, 'technique-9');
        $layout = (new HomeGraphLayout)->layout($nodes, $edges);
        $this->assertSame(['hub', 'middle'], $this->ringKeys($layout));
        $this->assertSame([$subject], $this->idsByRing($layout)['hub']);
    }

    #[TestDox('外框是正方形、剛好包住最外圈加邊距，圓心在正中央，座標都在外框裡')]
    public function test_the_bounding_box_wraps_the_outer_ring_around_the_centre()
    {
        [$nodes, $edges] = $this->ringGraph(3, 3, 6);

        $layout = (new HomeGraphLayout)->layout($nodes, $edges);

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

    /** @return array<string, array{0: int, 1: int, 2: int}> hub、middle、outer 的節點數 */
    public static function ringSizes(): array
    {
        return [
            '中心圈只有一個' => [1, 5, 4],
            '兩個' => [2, 4, 5],
            '三個（奇數）' => [3, 3, 6],
            '設計稿的比例（6、24、25）' => [6, 24, 25],
            '中圈特別多' => [4, 80, 4],
        ];
    }

    #[DataProvider('ringSizes')]
    #[TestDox('每一圈的節點角度等距，中圈比中心圈與外圈多轉半格：$_dataName')]
    public function test_nodes_are_equally_spaced_and_the_second_ring_is_offset_half_a_step(int $hub, int $middle, int $outer)
    {
        [$nodes, $edges] = $this->ringGraph($hub, $middle, $outer);

        $layout = (new HomeGraphLayout)->layout($nodes, $edges);

        $byRing = $this->idsByRing($layout);
        $this->assertSame(['hub', 'middle', 'outer'], $this->ringKeys($layout));
        $this->assertSame(['hub' => $hub, 'middle' => $middle, 'outer' => $outer], array_map('count', $byRing));
        foreach ($byRing as $key => $ids) {
            $n = count($ids);
            $step = 2 * M_PI / $n;
            $start = -M_PI / 2 + ($key === 'middle' ? $step / 2 : 0.0);
            // 期待的格位角度，兩邊都換到 [-π, π) 比對
            $expected = [];
            for ($i = 0; $i < $n; $i++) {
                $expected[] = atan2(sin($start + $i * $step), cos($start + $i * $step));
            }
            sort($expected);

            $actual = array_column($this->polar($layout, $ids), 'angle');
            foreach ($expected as $i => $angle) {
                $this->assertEqualsWithDelta($angle, $actual[$i], self::DELTA, "{$key} #{$i}");
            }
        }
    }

    /** @return array<string, array{0: int, 1: int, 2: int}> */
    public static function crowdedRings(): array
    {
        return [
            '設計稿的量再多一些（6、40、35）' => [6, 40, 35],
            '中心圈很多，中圈被往外推' => [40, 5, 5],
            '中圈很多，外圈被往外推' => [5, 60, 5],
            '三圈都很擠' => [12, 90, 120],
        ];
    }

    #[DataProvider('crowdedRings')]
    #[TestDox('節點多時放大半徑：同圈相鄰節點的距離不小於下限，相鄰兩圈的半徑差不小於下限：$_dataName')]
    public function test_radii_grow_so_neighbours_do_not_overlap(int $hub, int $middle, int $outer)
    {
        [$nodes, $edges] = $this->ringGraph($hub, $middle, $outer);

        $layout = (new HomeGraphLayout)->layout($nodes, $edges);

        $byRing = $this->idsByRing($layout);
        $this->assertSame(['hub' => $hub, 'middle' => $middle, 'outer' => $outer], array_map('count', $byRing));
        foreach ($layout['rings'] as $k => $ring) {
            $this->assertGreaterThanOrEqual(HomeGraphLayout::BASE_RADII[$k], $ring['r'], $ring['key']);
            if ($k > 0) {
                $this->assertGreaterThanOrEqual($layout['rings'][$k - 1]['r'] + HomeGraphLayout::MIN_RING_GAP - self::DELTA, $ring['r'], $ring['key']);
            }

            $points = $this->polar($layout, $byRing[$ring['key']]);
            $n = count($points);
            for ($i = 0; $i < $n; $i++) {
                $next = $points[($i + 1) % $n];
                $chord = hypot(
                    $layout['positions'][$points[$i]['id']][0] - $layout['positions'][$next['id']][0],
                    $layout['positions'][$points[$i]['id']][1] - $layout['positions'][$next['id']][1],
                );
                $this->assertGreaterThanOrEqual(HomeGraphLayout::MIN_NODE_PITCH - self::DELTA, $chord, "{$ring['key']} {$points[$i]['id']}");
                $this->assertGreaterThan(HomeGraphLayout::NODE_DIAMETER, $chord);
            }
        }
        // 外框跟著最外圈放大
        $this->assertEqualsWithDelta(2 * (end($layout['rings'])['r'] + HomeGraphLayout::PADDING), $layout['width'], 0.02);
    }

    #[TestDox('少數節點時半徑維持起始值，不會為了擠不下以外的理由放大')]
    public function test_radii_stay_at_the_base_values_when_there_is_room()
    {
        [$nodes, $edges] = $this->ringGraph(3, 20, 10);

        $layout = (new HomeGraphLayout)->layout($nodes, $edges);

        // 3 個節點、半徑 110：相鄰距離 2·110·sin(60°) = 190 ≥ 60；20 個、半徑 300：94 ≥ 60；10 個、半徑 470：290 ≥ 60
        $this->assertSame([110.0, 300.0, 470.0], array_column($layout['rings'], 'r'));
    }

    #[TestDox('沒有節點的那一圈不排，剩下的圈照順序用起始半徑，錯開半格的是剩下的第二圈')]
    public function test_an_empty_ring_is_skipped()
    {
        // 沒有 hub：實作與技術都在中圈，文件在外圈
        $layout = (new HomeGraphLayout)->layout($this->nodes(['implementation' => 2, 'technique' => 2, 'documentation' => 4]), []);

        $this->assertSame([['key' => 'middle', 'r' => 110.0], ['key' => 'outer', 'r' => 300.0]], $layout['rings']);
        $this->assertCount(8, $layout['positions']);
        $this->assertSame(2 * (300 + HomeGraphLayout::PADDING), $layout['width']);
        // 剩下的第二圈（外圈）錯開半格：第 0 格在 -π/2 + π/4
        $angles = array_column($this->polar($layout, $this->idsByRing($layout)['outer']), 'angle');
        $this->assertEqualsWithDelta(-M_PI / 2 + M_PI / 4 - 2 * M_PI / 4, $angles[0], self::DELTA);

        // 沒有中圈：hub 的鄰居都在外圈
        [$nodes, $edges] = $this->ringGraph(2, 0, 9);
        $this->assertSame([['key' => 'hub', 'r' => 110.0], ['key' => 'outer', 'r' => 300.0]], (new HomeGraphLayout)->layout($nodes, $edges)['rings']);

        // 只有一圈
        $this->assertSame([['key' => 'middle', 'r' => 110.0]], (new HomeGraphLayout)->layout($this->nodes(['technique' => 3]), [])['rings']);
        $this->assertSame([['key' => 'middle', 'r' => 110.0]], (new HomeGraphLayout)->layout($this->nodes(['implementation' => 3]), [])['rings']);
        $this->assertSame([['key' => 'outer', 'r' => 110.0]], (new HomeGraphLayout)->layout($this->nodes(['documentation' => 3]), [])['rings']);
        [$nodes, $edges] = $this->ringGraph(11, 0, 0);
        $this->assertSame([['key' => 'hub', 'r' => 110.0]], (new HomeGraphLayout)->layout($nodes, $edges)['rings']);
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
        $nodes = array_map(
            fn (array $node) => str_starts_with($node['id'], 'technique-') && (int) substr($node['id'], 10) % 3 === 0 ? [...$node, 'subtype' => 'packagetool'] : $node,
            $this->nodes(['implementation' => 12, 'technique' => 25, 'documentation' => 8]),
        );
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
     * 固定種子的隨機小圖：實作 4、技術 6（1 到 3 是 packagetool、4 到 6 是 language）、文件 3，12 條邊都從技術連出去。
     * 沒有節點到 9 條關係，所以是兩圈：中圈是實作與 language 技術，外圈是 packagetool 技術與文件。
     * `mt_rand` 的序列在同一個種子下是固定的，所以每次都是同一張圖。
     *
     * @return array{0: list<array{id: string, active: bool, subtype: string|null}>, 1: list<array{source: string, target: string}>}
     */
    private function randomGraph(int $seed): array
    {
        mt_srand($seed);
        $edges = [];
        for ($i = 0; $i < 12; $i++) {
            $other = mt_rand(0, 2) ? 'implementation-'.mt_rand(1, 4) : 'documentation-'.mt_rand(1, 3);
            $edges[] = $this->edge('technique-'.mt_rand(1, 6), $other);
        }

        $nodes = [
            ...array_map(fn (string $id) => $this->node($id), $this->ids('implementation', 4)),
            ...array_map(fn (string $id, int $i) => $this->node($id, subtype: $i < 3 ? 'packagetool' : 'language'), $this->ids('technique', 6), range(0, 5)),
            ...array_map(fn (string $id) => $this->node($id), $this->ids('documentation', 3)),
        ];

        return [$nodes, $edges];
    }

    /**
     * 每一張圖的上限是目前排出來的交叉數；起點的交叉數寫在後面，排完一定不比它多。
     * 這幾張圖分別守住：圓周重心法的結果比起點好（1、5）、最後一輪比較差時要退回最好的那一輪（3、6、7、10）、
     * 重心法停住後相鄰互換還能再減少交叉（5、6、7、10）。
     *
     * @return array<string, array{0: int, 1: int}>
     */
    public static function randomGraphs(): array
    {
        return [
            '種子 1（起點 20 條）' => [1, 1],
            '種子 3（起點 22 條，最後一輪 1 條，最好的是 0 條）' => [3, 0],
            '種子 5（起點 25 條，重心法 2 輪就停）' => [5, 1],
            '種子 6（起點 17 條，最後一輪 8 條，最好的 7 條）' => [6, 2],
            '種子 7（起點 14 條，最後一輪 6 條，最好的 5 條）' => [7, 2],
            '種子 10（起點 14 條，最後一輪 4 條，最好的 2 條）' => [10, 0],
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
        // 實作 i（中圈）連套件工具 (13-i)（外圈）
        $nodes = [
            ...$this->nodes(['implementation' => 12]),
            ...array_map(fn (string $id) => $this->node($id, subtype: 'packagetool'), $this->ids('technique', 12)),
        ];
        $edges = array_map(fn (int $i) => $this->edge("implementation-{$i}", 'technique-'.(13 - $i)), range(1, 12));

        $layout = (new HomeGraphLayout)->layout($nodes, $edges);

        $this->assertSame(['middle', 'outer'], $this->ringKeys($layout));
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
        foreach ([5, 7, 10] as $seed) {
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

    #[TestDox('快取指紋用到的參數包含版本、分圈的規則、互換輪數上限與共線的容許誤差')]
    public function test_the_fingerprint_parameters_cover_every_tunable()
    {
        $parameters = HomeGraphLayout::parameters();

        $tunables = [
            HomeGraphLayout::LAYOUT_VERSION,
            HomeGraphLayout::RING_KEYS,
            HomeGraphLayout::NODE_TYPES,
            HomeGraphLayout::HUB_MIN_DEGREE,
            HomeGraphLayout::OUTER_TECHNIQUE_SUBTYPES,
            HomeGraphLayout::MAX_SWAP_PASSES,
            HomeGraphLayout::ROUNDS,
            1e-7,
        ];
        foreach ($tunables as $value) {
            $this->assertContains($value, $parameters);
        }
    }

    #[TestDox('沒有邊、只有一個節點的圈、兩個節點的圈、只有一個 hub 都排得出來，邊不會讓排版出錯')]
    public function test_degenerate_graphs_are_laid_out()
    {
        $cases = [
            '沒有邊' => [$this->nodes(['implementation' => 5, 'technique' => 5]), []],
            '一圈一個節點' => [$this->nodes(['implementation' => 1, 'documentation' => 1]), [$this->edge('implementation-1', 'documentation-1')]],
            '兩個節點的圈' => [$this->nodes(['implementation' => 2, 'documentation' => 2]), [$this->edge('implementation-1', 'documentation-2'), $this->edge('implementation-2', 'documentation-1')]],
            '中心圈只有一個 hub' => $this->ringGraph(1, 5, 4),
            '只有 hub 一圈' => $this->ringGraph(11, 0, 0),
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
        // 技術的分類要從 /api/graph 的 subtype 傳到排版：packagetool 進外圈
        $technique = Technique::factory()->create(['type' => Scope::factory()->create(['name' => 'packagetool'])->id]);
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
        // 實作在中圈，套件工具與文件在外圈
        $this->assertSame(['middle', 'outer'], $this->ringKeys($layout));
        $this->assertEqualsCanonicalizing(["documentation-{$published->id}", "technique-{$technique->id}"], $this->idsByRing($layout)['outer']);
        // /api/graph 自己回的座標也是同一批節點
        $withCoordinates = collect($graph['nodes'])->whereNotNull('x')->pluck('id')->all();
        $this->assertEqualsCanonicalizing($kept, $withCoordinates);
    }
}
