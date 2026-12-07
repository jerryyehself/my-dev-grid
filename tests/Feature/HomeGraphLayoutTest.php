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
 * 節點在哪一圈只看直接關係的數量：由多到少排，切成人數盡量平均的三組，同樣關係數的節點一定同一圈。
 * 要湊出指定人數與關係數的三圈用 `tiers()`／`tierGraph()`。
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
     * 一群節點之間連成每個節點剛好 `$degree` 條關係的規則圖：每個節點連到環上前後各 `$degree / 2` 格；
     * 關係數是奇數時（節點數要是偶數）再連到正對面那一個。群與群之間沒有邊，所以每群的關係數就是 `$degree`。
     *
     * @param  list<string>  $ids
     * @return list<array{source: string, target: string}>
     */
    private function regularEdges(array $ids, int $degree): array
    {
        $n = count($ids);
        $this->assertGreaterThanOrEqual($degree + 1, $n, "regularEdges: {$degree} 條關係至少要 ".($degree + 1).' 個節點');
        $this->assertTrue($degree % 2 === 0 || $n % 2 === 0, 'regularEdges: 關係數是奇數時節點數要是偶數');

        $edges = [];
        foreach ($ids as $i => $id) {
            for ($step = 1; $step <= intdiv($degree, 2); $step++) {
                $edges[] = $this->edge($id, $ids[($i + $step) % $n]);
            }
            if ($degree % 2 === 1 && $i < $n / 2) {
                $edges[] = $this->edge($id, $ids[$i + intdiv($n, 2)]);
            }
        }

        return $edges;
    }

    /**
     * 每一群有指定人數與關係數的圖，群與群之間沒有邊。種類在每群裡輪流（實作、技術、文件），
     * 各群起頭的種類錯開，所以每一群都有各種節點，證明分圈不看種類；技術節點都帶 `packagetool` 的分類，
     * 證明分圈不看分類。
     *
     * @param  list<array{0: int, 1: int}>  $tiers  每一群的 [人數, 關係數]
     * @return array{0: list<array{id: string, active: bool, subtype: string|null}>, 1: list<array{source: string, target: string}>, 2: list<list<string>>} 節點、邊、每一群的 id
     */
    private function tiers(array $tiers): array
    {
        $types = ['implementation', 'technique', 'documentation'];
        $nodes = [];
        $edges = [];
        $members = [];
        $serial = 0;
        foreach ($tiers as $t => [$size, $degree]) {
            $ids = [];
            for ($i = 0; $i < $size; $i++) {
                $serial++;
                $type = $types[($i + $t) % 3];
                $ids[] = "{$type}-{$serial}";
                $nodes[] = [...$this->node("{$type}-{$serial}"), 'subtype' => $type === 'technique' ? 'packagetool' : null];
            }
            array_push($edges, ...$this->regularEdges($ids, $degree));
            $members[] = $ids;
        }

        return [$nodes, $edges, $members];
    }

    /**
     * 湊出人數是 `$hub`、`$middle`、`$outer` 的三群，關係數由多到少是 4、2、0。
     * 關係數 4 的群至少 5 個節點，2 的至少 3 個。三群人數差不多時，`layout()` 切出來的就是這三群。
     *
     * @return array{0: list<array{id: string, active: bool, subtype: string|null}>, 1: list<array{source: string, target: string}>, 2: list<list<string>>}
     */
    private function tierGraph(int $hub, int $middle, int $outer): array
    {
        return $this->tiers([[$hub, 4], [$middle, 2], [$outer, 0]]);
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

    /** @param  list<array{source: string, target: string}>  $edges */
    private function degree(array $edges, string $id): int
    {
        return count(array_filter($edges, fn (array $e) => ($e['source'] ?? null) === $id || ($e['target'] ?? null) === $id));
    }

    #[TestDox('依關係數由多到少分成三圈，不看種類與分類')]
    public function test_the_rings_follow_the_degree_whatever_the_kind()
    {
        [$nodes, $edges, $tiers] = $this->tierGraph(5, 5, 5);
        // 夾具本身：每一群的關係數一致，每一群都有三種節點
        foreach ([4, 2, 0] as $t => $degree) {
            foreach ($tiers[$t] as $id) {
                $this->assertSame($degree, $this->degree($edges, $id), $id);
            }
            $this->assertCount(3, array_unique(array_map(fn (string $id) => strstr($id, '-', true), $tiers[$t])));
        }

        $layout = (new HomeGraphLayout)->layout($nodes, $edges);

        $this->assertSame(['hub', 'middle', 'outer'], $this->ringKeys($layout));
        $this->assertSame([110.0, 300.0, 470.0], array_column($layout['rings'], 'r'));
        $byRing = $this->idsByRing($layout);
        foreach (['hub', 'middle', 'outer'] as $t => $key) {
            $expected = $tiers[$t];
            sort($expected, SORT_NATURAL);
            $this->assertSame($expected, $byRing[$key], $key);
        }
        // 把分類全部拿掉，結果一樣
        $this->assertSame($layout, (new HomeGraphLayout)->layout(array_map(fn (array $n) => $this->node($n['id']), $nodes), $edges));
    }

    /**
     * 階梯圖（半圖）：`u1`…`uk`、`w1`…`wk`，`u_i` 連到 `w_j` 當且僅當 i ≤ j。
     * `u_i` 的關係數是 k-i+1，`w_j` 的是 j，所以每個關係數（1 到 k）剛好兩個節點：一組兩個，共 k 組。
     *
     * @return array{0: list<array{id: string, active: bool}>, 1: list<array{source: string, target: string}>}
     */
    private function halfGraph(int $k): array
    {
        $nodes = [];
        $edges = [];
        for ($i = 1; $i <= $k; $i++) {
            $nodes[] = $this->node("implementation-{$i}");
            $nodes[] = $this->node("documentation-{$i}");
            for ($j = $i; $j <= $k; $j++) {
                $edges[] = $this->edge("implementation-{$i}", "documentation-{$j}");
            }
        }

        return [$nodes, $edges];
    }

    /**
     * 獨立於被測程式驗證分圈：每一圈的人數、同關係數同圈、由內到外關係數嚴格遞減，
     * 以及三圈人數離平均最遠的差距是所有「切在關係數改變處」的切法裡最小的。
     *
     * @param  array<string, mixed>  $layout
     * @param  list<array{id: string, active: bool}>  $nodes
     * @param  list<array{source: string, target: string}>  $edges
     * @return array<string, int> 圈的名稱 => 人數（沒有節點的圈是 0）
     */
    private function assertDegreeSplit(array $layout, array $nodes, array $edges): array
    {
        $degreeOf = [];
        foreach ($nodes as $node) {
            $degreeOf[$node['id']] = $this->degree($edges, $node['id']);
        }
        $byRing = $this->idsByRing($layout);

        // 同關係數同圈、由內到外關係數嚴格遞減
        $ringsOfDegree = [];
        $previousMin = PHP_INT_MAX;
        foreach (HomeGraphLayout::RING_KEYS as $key) {
            $degrees = array_map(fn (string $id) => $degreeOf[$id], $byRing[$key] ?? []);
            foreach ($degrees as $degree) {
                $ringsOfDegree[$degree][$key] = true;
            }
            if ($degrees !== []) {
                $this->assertLessThan($previousMin, max($degrees), "{$key} 的關係數要比內圈少");
                $previousMin = min($degrees);
            }
        }
        foreach ($ringsOfDegree as $degree => $keys) {
            $this->assertCount(1, $keys, "關係數 {$degree} 的節點要在同一圈");
        }

        // 獨立算最佳的切法：三圈差距（|3·人數 - n|）由大到小排好，逐項比較，取最小的。
        // hub 不空；有兩組以上時 outer 也不空（middle 空不空由結果決定，不事先限制）
        $sizes = array_count_values($degreeOf);
        krsort($sizes);
        $sizes = array_values($sizes);
        $n = count($nodes);
        $best = [PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX];
        for ($i = 1; $i <= count($sizes); $i++) {
            for ($j = $i; $j <= max($i, count($sizes) - 1); $j++) {
                $hub = array_sum(array_slice($sizes, 0, $i));
                $middle = array_sum(array_slice($sizes, $i, $j - $i));
                $score = [abs(3 * $hub - $n), abs(3 * $middle - $n), abs(3 * ($n - $hub - $middle) - $n)];
                rsort($score);
                if ($score < $best) {
                    $best = $score;
                }
            }
        }
        $counts = [];
        foreach (HomeGraphLayout::RING_KEYS as $key) {
            $counts[$key] = count($byRing[$key] ?? []);
        }
        $actual = array_map(fn (int $c) => abs(3 * $c - $n), array_values($counts));
        rsort($actual);
        $this->assertSame($best, $actual, '三圈人數離平均的差距，由最遠的一圈比起，要是最小的');
        // hub 不空；兩組以上時 outer 不空；三組以上時 middle 也不空，middle 只在兩組以下是空的
        $this->assertGreaterThan(0, $counts['hub']);
        if (count($sizes) >= 2) {
            $this->assertGreaterThan(0, $counts['outer']);
        }
        if (count($sizes) >= 3) {
            $this->assertGreaterThan(0, $counts['middle']);
        }

        return $counts;
    }

    /**
     * 每一群是 [人數, 關係數]（群與群之間沒有邊，關係數由多到少），以及切出來的三圈人數。
     * 人數是為了湊出各種「一組比三分之一大」「兩組一樣大」的情況，關係數是規則圖要的最小值。
     *
     * @return array<string, array{0: list<array{0: int, 1: int}>, 1: list<int>}>
     */
    public static function degreeGroups(): array
    {
        return [
            '剛好三等分' => [[[7, 4], [7, 2], [7, 0]], [7, 7, 7]],
            '中間一組很大，不從中間切開' => [[[3, 2], [12, 1], [3, 0]], [3, 12, 3]],
            '四組一樣大，平手時 hub 與 middle 取小的' => [[[6, 4], [6, 2], [6, 1], [6, 0]], [6, 6, 12]],
            '最前面一組就超過三分之一' => [[[10, 4], [3, 2], [4, 1], [3, 0]], [10, 3, 7]],
            '最後面一組超過三分之一' => [[[5, 4], [3, 2], [2, 1], [10, 0]], [5, 5, 10]],
            '只有兩組，middle 留空' => [[[6, 4], [6, 0]], [6, 0, 6]],
            '只有一組，全部在 hub' => [[[7, 4]], [7, 0, 0]],
            '兩邊的組都很小，中間一大組' => [[[5, 4], [20, 2], [5, 0]], [5, 20, 5]],
            '關係最多的組很小，仍是 hub' => [[[3, 2], [30, 1], [30, 0]], [3, 30, 30]],
            '最後一組被迫很大，hub 與 middle 仍平均' => [[[6, 4], [6, 3], [6, 2], [6, 1], [44, 0]], [12, 12, 44]],
        ];
    }

    /**
     * @param  list<array{0: int, 1: int}>  $tiers
     * @param  list<int>  $expected
     */
    #[DataProvider('degreeGroups')]
    #[TestDox('依關係數切成人數盡量平均的三圈：$_dataName')]
    public function test_the_nodes_are_cut_into_near_equal_rings_at_degree_boundaries(array $tiers, array $expected)
    {
        [$nodes, $edges] = $this->tiers($tiers);

        $layout = (new HomeGraphLayout)->layout($nodes, $edges);

        $counts = $this->assertDegreeSplit($layout, $nodes, $edges);
        $this->assertSame($expected, array_values($counts));
    }

    #[TestDox('三種關係數時 middle 不留空：[4, 1, 1] 切成 4、1、1')]
    public function test_three_degree_kinds_never_leave_the_middle_ring_empty()
    {
        // 4 個關係數 3、1 個關係數 2（v）、1 個沒有邊（y）：K5 拿掉 v-a、v-b、c-d 三條邊
        $nodes = $this->nodes(['technique' => 6]);
        $edges = [
            $this->edge('technique-1', 'technique-4'), $this->edge('technique-1', 'technique-5'),
            $this->edge('technique-2', 'technique-3'), $this->edge('technique-2', 'technique-4'), $this->edge('technique-2', 'technique-5'),
            $this->edge('technique-3', 'technique-4'), $this->edge('technique-3', 'technique-5'),
        ];
        // 夾具本身：關係數 2 的是 technique-1，關係數 3 的是 2 到 5，technique-6 沒有邊
        $this->assertSame([2, 3, 3, 3, 3, 0], array_map(fn (int $i) => $this->degree($edges, "technique-{$i}"), range(1, 6)));

        $layout = (new HomeGraphLayout)->layout($nodes, $edges);

        $counts = $this->assertDegreeSplit($layout, $nodes, $edges);
        $this->assertSame([4, 1, 1], array_values($counts));
        $this->assertSame(['technique-1'], $this->idsByRing($layout)['middle']);
    }

    /** @return array<string, array{0: int, 1: list<int>}> 組數（每組兩個節點）、切出來的三圈人數 */
    public static function halfGraphs(): array
    {
        return [
            '9 組、18 個，三等分' => [9, [6, 6, 6]],
            '10 組、20 個，不能整除，平手取小的' => [10, [6, 6, 8]],
            '7 組、14 個' => [7, [4, 4, 6]],
            '2 組、4 個，middle 留空' => [2, [2, 0, 2]],
            '1 組、2 個，全部同關係數' => [1, [2, 0, 0]],
        ];
    }

    /** @param  list<int>  $expected */
    #[DataProvider('halfGraphs')]
    #[TestDox('同關係數的節點不拆開：每組兩個，$_dataName')]
    public function test_nodes_with_the_same_degree_are_never_split_across_rings(int $k, array $expected)
    {
        [$nodes, $edges] = $this->halfGraph($k);

        $layout = (new HomeGraphLayout)->layout($nodes, $edges);

        $counts = $this->assertDegreeSplit($layout, $nodes, $edges);
        $this->assertSame($expected, array_values($counts));
    }

    #[TestDox('關係數只算排版用到的邊')]
    public function test_only_laid_out_edges_count_towards_the_degree()
    {
        // 關係數 4、2、1 的三群，各 5、5、6 個
        [$nodes, $edges, $tiers] = $this->tiers([[5, 4], [5, 2], [6, 1]]);
        $clean = (new HomeGraphLayout)->layout($nodes, $edges);
        $subject = $tiers[2][0];
        $partner = $tiers[2][3];
        $this->assertSame(1, $this->degree($edges, $subject));
        $this->assertContains($subject, $this->idsByRing($clean)['outer']);

        $withJunk = [
            ...$nodes,
            $this->node('documentation-901', active: false),
            ['id' => 'documentation-902'], // 沒有 active 欄位
            $this->node('topic-1'), // 種類不認得
        ];
        $junkEdges = [
            ...$edges,
            // 同一對節點的重複邊（含反向）：只算一條
            $this->edge($subject, $partner),
            $this->edge($partner, $subject),
            // 連到自己
            $this->edge($subject, $subject),
            // 連到不排版的節點：未公開的文件，引文流程建的文件也是這樣（它們不在傳進來的節點裡，同 documentation-903）
            $this->edge($subject, 'documentation-901'),
            $this->edge('documentation-903', $subject),
            $this->edge($subject, 'documentation-902'),
            $this->edge($subject, 'topic-1'),
            $this->edge($subject, 'technique-999'),
            ['source' => $subject],
            ['target' => $subject],
        ];
        // 夾具本身：全部算進去的話，這個節點的邊比關係數最多的群還多
        $this->assertGreaterThan(4, $this->degree($junkEdges, $subject));

        $layout = (new HomeGraphLayout)->layout($withJunk, $junkEdges);

        $this->assertSame($clean, $layout);
        $this->assertContains($subject, $this->idsByRing($layout)['outer']);
    }

    #[TestDox('外框是正方形、剛好包住最外圈加邊距，圓心在正中央，座標都在外框裡')]
    public function test_the_bounding_box_wraps_the_outer_ring_around_the_centre()
    {
        [$nodes, $edges] = $this->tierGraph(5, 5, 5);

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
            '三等分，每圈 5 個（奇數）' => [5, 5, 5],
            '不能整除，外圈多一個（6、6、7）' => [6, 6, 7],
            '每圈 8 個' => [8, 8, 8],
            '每圈 30 個' => [30, 30, 30],
        ];
    }

    #[DataProvider('ringSizes')]
    #[TestDox('每圈的節點角度等距，中圈多轉半格：$_dataName')]
    public function test_nodes_are_equally_spaced_and_the_second_ring_is_offset_half_a_step(int $hub, int $middle, int $outer)
    {
        [$nodes, $edges] = $this->tierGraph($hub, $middle, $outer);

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
            '每圈 35 個，內圈被往外推' => [35, 35, 35],
            '每圈 67 個（兩百個節點的規模）' => [67, 67, 66],
            '每圈 120 個' => [120, 120, 120],
        ];
    }

    #[DataProvider('crowdedRings')]
    #[TestDox('節點多時放大半徑，鄰居不重疊：$_dataName')]
    public function test_radii_grow_so_neighbours_do_not_overlap(int $hub, int $middle, int $outer)
    {
        [$nodes, $edges] = $this->tierGraph($hub, $middle, $outer);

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

    #[TestDox('節點少時半徑維持起始值')]
    public function test_radii_stay_at_the_base_values_when_there_is_room()
    {
        [$nodes, $edges] = $this->tierGraph(7, 7, 7);

        $layout = (new HomeGraphLayout)->layout($nodes, $edges);

        // 每圈 7 個：半徑 110 時相鄰距離 2·110·sin(π/7) ≈ 95 ≥ 60，不用放大
        $this->assertSame([110.0, 300.0, 470.0], array_column($layout['rings'], 'r'));
    }

    #[TestDox('沒有節點的圈不排，剩下的圈用起始半徑')]
    public function test_an_empty_ring_is_skipped()
    {
        // 只有兩種關係數：高的在 hub，低的在 outer，middle 留空
        [$nodes, $edges] = $this->tiers([[6, 4], [6, 0]]);
        $layout = (new HomeGraphLayout)->layout($nodes, $edges);

        $this->assertSame([['key' => 'hub', 'r' => 110.0], ['key' => 'outer', 'r' => 300.0]], $layout['rings']);
        $this->assertCount(12, $layout['positions']);
        $this->assertSame(2 * (300 + HomeGraphLayout::PADDING), $layout['width']);
        // 錯開半格的是剩下的第二圈（這裡是 outer，不是名叫 middle 的那一圈）：第 0 格在 -π/2 + π/6
        $angles = array_column($this->polar($layout, $this->idsByRing($layout)['outer']), 'angle');
        $this->assertEqualsWithDelta(-M_PI / 2 + M_PI / 6 - 2 * M_PI / 6, $angles[0], self::DELTA);

        // 所有節點關係數相同：只有一圈，起始半徑，放在 hub
        foreach ([1, 2, 3, 7] as $count) {
            $this->assertSame([['key' => 'hub', 'r' => 110.0]], (new HomeGraphLayout)->layout($this->nodes(['technique' => $count]), [])['rings'], "{$count} 個沒有邊");
        }
        [$nodes, $edges] = $this->tiers([[6, 2]]);
        $this->assertSame([['key' => 'hub', 'r' => 110.0]], (new HomeGraphLayout)->layout($nodes, $edges)['rings']);
    }

    #[TestDox('不到三個節點也排得出來，同圈的不拆開')]
    public function test_fewer_than_three_nodes_are_laid_out()
    {
        // 一個、兩個節點：沒有邊或有一條邊都只有一圈
        $one = (new HomeGraphLayout)->layout($this->nodes(['implementation' => 1]), []);
        $this->assertSame(['hub'], $this->ringKeys($one));
        $this->assertSame([['key' => 'hub', 'r' => 110.0]], $one['rings']);

        $twoApart = (new HomeGraphLayout)->layout($this->nodes(['implementation' => 1, 'documentation' => 1]), []);
        $twoLinked = (new HomeGraphLayout)->layout($this->nodes(['implementation' => 1, 'documentation' => 1]), [$this->edge('implementation-1', 'documentation-1')]);
        foreach ([$twoApart, $twoLinked] as $layout) {
            $this->assertSame(['hub'], $this->ringKeys($layout));
            $this->assertCount(2, $layout['positions']);
        }

        // 三個節點排成一條線：中間的關係數 2、兩端各 1，中間的在 hub，兩端在 outer
        $path = (new HomeGraphLayout)->layout(
            $this->nodes(['technique' => 3]),
            [$this->edge('technique-1', 'technique-2'), $this->edge('technique-2', 'technique-3')],
        );
        $this->assertSame(['hub', 'outer'], $this->ringKeys($path));
        $this->assertSame(['hub' => ['technique-2'], 'outer' => ['technique-1', 'technique-3']], $this->idsByRing($path));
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

    #[TestDox('輸入順序、邊的方向與重複的輸入不影響結果')]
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
     * 固定種子的隨機小圖：實作 4、技術 6、文件 3，12 條邊都從技術連出去，邊多半落在不同的圈之間。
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

        $nodes = [
            ...array_map(fn (string $id) => $this->node($id), $this->ids('implementation', 4)),
            ...array_map(fn (string $id) => $this->node($id), $this->ids('technique', 6)),
            ...array_map(fn (string $id) => $this->node($id), $this->ids('documentation', 3)),
        ];

        return [$nodes, $edges];
    }

    /**
     * 每一張圖的上限是目前排出來的交叉數；起點（每圈照 id 排）的交叉數寫在標籤裡，排完一定不比它多。
     * 這幾張圖的重心法與相鄰互換都把交叉數降了不少。
     *
     * @return array<string, array{0: int, 1: int}>
     */
    public static function randomGraphs(): array
    {
        return [
            '種子 1（起點 6 條）' => [1, 2],
            '種子 3（起點 11 條）' => [3, 1],
            '種子 5（起點 14 條）' => [5, 0],
            '種子 10（起點 22 條）' => [10, 3],
            '種子 17（起點 23 條）' => [17, 3],
            '種子 21（起點 14 條）' => [21, 1],
        ];
    }

    #[DataProvider('randomGraphs')]
    #[TestDox('邊交叉數不比起點多，也不超過目前的結果：$_dataName')]
    public function test_the_arrangement_never_has_more_crossings_than_the_initial_sort(int $seed, int $expectedAtMost)
    {
        [$nodes, $edges] = $this->randomGraph($seed);

        $layout = (new HomeGraphLayout)->layout($nodes, $edges);

        $initial = $this->crossings($this->initialPositions($layout), $edges);
        $final = $this->crossings($layout['positions'], $edges);
        $this->assertLessThanOrEqual($initial, $final);
        $this->assertLessThanOrEqual($expectedAtMost, $final);
    }

    #[TestDox('一對一的邊照 id 排會交叉，排完都不交叉')]
    public function test_a_reversed_matching_is_untangled()
    {
        // 實作 i 連文件 (13-i)；實作之間再連成一圈，關係數 3 比文件的 1 多：實作在 hub，文件在 outer
        $implementations = $this->ids('implementation', 12);
        $nodes = [...$this->nodes(['implementation' => 12]), ...$this->nodes(['documentation' => 12])];
        $edges = [
            ...array_map(fn (int $i) => $this->edge("implementation-{$i}", 'documentation-'.(13 - $i)), range(1, 12)),
            ...$this->regularEdges($implementations, 2),
        ];

        $layout = (new HomeGraphLayout)->layout($nodes, $edges);

        $this->assertSame(['hub', 'outer'], $this->ringKeys($layout));
        $this->assertEqualsCanonicalizing($implementations, $this->idsByRing($layout)['hub']);
        $this->assertGreaterThan(0, $this->crossings($this->initialPositions($layout), $edges));
        $this->assertSame(0, $this->crossings($layout['positions'], $edges));
    }

    #[TestDox('連到自己的邊不影響排版')]
    public function test_self_loops_are_ignored()
    {
        [$nodes, $edges] = $this->randomGraph(17);
        $loops = array_map(fn (array $node) => $this->edge($node['id'], $node['id']), $nodes);

        $this->assertSame(
            (new HomeGraphLayout)->layout($nodes, $edges),
            (new HomeGraphLayout)->layout($nodes, [...$edges, ...$loops]),
        );
    }

    #[TestDox('真實規模的圖，相鄰互換輪數不超過上限')]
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

    #[TestDox('小圖的相鄰互換在上限前收斂，沒有邊只跑一輪')]
    public function test_swapping_converges_before_the_cap_on_small_graphs()
    {
        foreach ([1, 3, 5] as $seed) {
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

    #[TestDox('快取指紋涵蓋版本、互換輪數上限與容許誤差')]
    public function test_the_fingerprint_parameters_cover_every_tunable()
    {
        $parameters = HomeGraphLayout::parameters();

        $tunables = [
            HomeGraphLayout::LAYOUT_VERSION,
            HomeGraphLayout::RING_KEYS,
            HomeGraphLayout::NODE_TYPES,
            HomeGraphLayout::MAX_SWAP_PASSES,
            HomeGraphLayout::ROUNDS,
            1e-7,
        ];
        foreach ($tunables as $value) {
            $this->assertContains($value, $parameters);
        }
    }

    #[TestDox('沒有邊、小圈、只有一圈的圖都排得出來')]
    public function test_degenerate_graphs_are_laid_out()
    {
        $cases = [
            '沒有邊' => [$this->nodes(['implementation' => 5, 'technique' => 5]), []],
            '一圈一個節點' => [$this->nodes(['implementation' => 1, 'documentation' => 1]), [$this->edge('implementation-1', 'documentation-1')]],
            '兩個節點的圈' => [$this->nodes(['implementation' => 2, 'documentation' => 2]), [$this->edge('implementation-1', 'documentation-2'), $this->edge('implementation-2', 'documentation-1')]],
            '三圈，每圈一個群' => $this->tierGraph(5, 3, 2),
            '只有一圈（關係數都一樣）' => $this->tiers([[11, 4]]),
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

    #[TestDox('沒登入的 /api/graph：隱藏與已刪除的列沒座標')]
    public function test_the_guest_graph_response_keeps_hidden_and_deleted_rows_out_of_the_layout()
    {
        $published = Documentation::factory()->create(['status' => 1]);
        $draft = Documentation::factory()->create(['status' => 0]);
        $trashedDocumentation = Documentation::factory()->create(['status' => 1]);
        // 技術帶 packagetool 分類：排版不看分類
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
        // 三個節點彼此都連（各 2 條關係）：不公開的實作與文件、已刪除的技術的邊都不算，所以關係數一樣，同在一圈
        $this->assertSame(['hub'], $this->ringKeys($layout));
        $this->assertEqualsCanonicalizing($kept, $this->idsByRing($layout)['hub']);
        // /api/graph 自己回的座標也是同一批節點
        $withCoordinates = collect($graph['nodes'])->whereNotNull('x')->pluck('id')->all();
        $this->assertEqualsCanonicalizing($kept, $withCoordinates);
    }
}
