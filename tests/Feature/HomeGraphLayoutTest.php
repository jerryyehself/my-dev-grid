<?php

namespace Tests\Feature;

use App\Models\Documentation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Technique;
use App\Services\HomeGraphLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\TestCase;

class HomeGraphLayoutTest extends TestCase
{
    use RefreshDatabase;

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
     * 假的 `neato -Tjson0` 輸出：每個節點一筆，座標是 Graphviz 的（原點左下、y 向上）。
     *
     * @param  array<string, string>  $pos  節點 id => "x,y"
     */
    private function neatoOutput(array $pos, string $bb = '0,0,200,100'): string
    {
        return json_encode([
            'name' => 'G',
            'bb' => $bb,
            'objects' => collect($pos)->map(fn (string $p, string $id) => ['_gvid' => 0, 'name' => $id, 'pos' => $p])->values()->all(),
        ]);
    }

    /** @var list<PendingProcess> 假的 `neato` 依序收到的呼叫 */
    private array $ran = [];

    /** 讓每次呼叫 `neato` 都回這個輸出，並記下收到的呼叫（Process 假物件只留得住第一筆的內容）。 */
    private function fakeNeato(string $output): void
    {
        $this->ran = [];
        Process::fake(function (PendingProcess $process) use ($output) {
            $this->ran[] = $process;

            return Process::result($output);
        });
    }

    /** 最後一次 `neato` 收到的 DOT。 */
    private function dotSentToNeato(): string
    {
        $this->assertNotEmpty($this->ran, 'neato 沒有被呼叫');

        return end($this->ran)->input;
    }

    #[TestDox('座標平移到原點、y 翻成向下，外框離最外圈的節點中心各一個半徑，每個節點都有一筆')]
    public function test_it_translates_graphviz_coordinates_to_svg_coordinates()
    {
        // 節點中心散佈 151.2×71.2，加上兩邊各 14.4 的外框是 180×100，剛好 1.8：不用拉伸，只看平移與翻轉。
        // 外框由節點中心算，不看 bb
        $this->fakeNeato($this->neatoOutput([
            'technique-1' => '10,20',
            'technique-2' => '161.2,91.2',
            'documentation-3' => '50,50',
        ], '0,0,500,500'));

        $layout = (new HomeGraphLayout)->layout(
            [$this->node('technique-1'), $this->node('technique-2'), $this->node('documentation-3')],
            [$this->edge('technique-1', 'technique-2'), $this->edge('technique-2', 'documentation-3')],
        );

        $this->assertSame([
            'width' => 180.0,
            'height' => 100.0,
            'positions' => [
                'technique-1' => [14.4, 85.6],
                'technique-2' => [165.6, 14.4],
                'documentation-3' => [54.4, 55.6],
            ],
        ], $layout);
    }

    /** @return array<string, array{0: array<string, string>, 1: array{width: float, height: float, positions: array<string, array{0: float, 1: float}>}}> */
    public static function stretches(): array
    {
        return [
            // 外框 178.8×128.8（1.39）：橫向放大 (1.8 × 128.8 − 28.8) ÷ 150 = 1.3536 倍
            '太窄：拉寬到 1.8' => [['a' => '0,0', 'b' => '150,100'], [
                'width' => 231.84, 'height' => 128.8, 'positions' => ['a' => [14.4, 114.4], 'b' => [217.44, 14.4]],
            ]],
            // 外框 228.8×108.8（2.10）：縱向放大 (228.8 ÷ 1.8 − 28.8) ÷ 80 = 1.228889 倍
            '太扁：拉高到 1.8' => [['a' => '0,0', 'b' => '200,80'], [
                'width' => 228.8, 'height' => 127.11, 'positions' => ['a' => [14.4, 112.71], 'b' => [214.4, 14.4]],
            ]],
            // 要放大 3.08 倍才到 1.8，只放大 2 倍
            '太扁而且超過上限：最多放大 2 倍' => [['a' => '0,0', 'b' => '300,50'], [
                'width' => 328.8, 'height' => 128.8, 'positions' => ['a' => [14.4, 114.4], 'b' => [314.4, 14.4]],
            ]],
            '正方形：最多放大 2 倍' => [['a' => '0,0', 'b' => '100,100'], [
                'width' => 228.8, 'height' => 128.8, 'positions' => ['a' => [14.4, 114.4], 'b' => [214.4, 14.4]],
            ]],
            // 節點中心排成一條水平線，縱向沒有東西可以拉
            '一條水平線：不拉高' => [['a' => '0,0', 'b' => '300,0'], [
                'width' => 328.8, 'height' => 28.8, 'positions' => ['a' => [14.4, 14.4], 'b' => [314.4, 14.4]],
            ]],
            '一條垂直線：不拉寬' => [['a' => '0,0', 'b' => '0,300'], [
                'width' => 28.8, 'height' => 328.8, 'positions' => ['a' => [14.4, 314.4], 'b' => [14.4, 14.4]],
            ]],
        ];
    }

    /** @param  array<string, string>  $pos */
    #[DataProvider('stretches')]
    #[TestDox('外框拉成 1.8：$_dataName')]
    public function test_it_stretches_the_layout_towards_the_target_aspect_ratio(array $pos, array $expected)
    {
        $this->fakeNeato($this->neatoOutput($pos));

        $layout = (new HomeGraphLayout)->layout([$this->node('a'), $this->node('b')], [$this->edge('a', 'b')]);

        $this->assertSame($expected, $layout);
    }

    #[TestDox('孤立節點不送進 neato，在主圖右邊排成一欄、上下置中，寬高比把這一欄算進去')]
    public function test_isolated_nodes_are_placed_in_a_column_on_the_right()
    {
        $this->fakeNeato($this->neatoOutput(['a' => '0,0', 'b' => '150,100']));

        $layout = (new HomeGraphLayout)->layout(
            [$this->node('z'), $this->node('a'), $this->node('y'), $this->node('b'), $this->node('x')],
            [$this->edge('a', 'b')],
        );

        $dot = $this->dotSentToNeato();
        foreach (['x', 'y', 'z'] as $id) {
            $this->assertStringNotContainsString("\"{$id}\"", $dot);
        }
        // 主圖外框 178.8×128.8，一欄放得下 2 個（128.8 ÷ 57.6），3 個要兩欄、寬 115.2；
        // 合起來 294×128.8 太扁，縱向放大到 294 ÷ 1.8 = 163.33。
        // 欄依 id 排序，第一欄 x、y 置中（上緣 (163.33 − 115.2) ÷ 2），第二欄只有 z、在正中間
        $this->assertSame([
            'width' => 294.0,
            'height' => 163.33,
            'positions' => [
                'a' => [14.4, 148.93],
                'b' => [164.4, 14.4],
                'x' => [207.6, 52.87],
                'y' => [207.6, 110.47],
                'z' => [265.2, 81.67],
            ],
        ], $layout);
    }

    #[TestDox('主圖太窄又有孤立節點欄時，拉寬主圖時扣掉欄寬，整個外框剛好 1.8')]
    public function test_a_narrow_main_graph_is_stretched_wider_leaving_room_for_the_isolated_column()
    {
        $this->fakeNeato($this->neatoOutput(['a' => '0,0', 'b' => '100,100']));

        $layout = (new HomeGraphLayout)->layout(
            [$this->node('a'), $this->node('b'), $this->node('x')],
            [$this->edge('a', 'b')],
        );

        // 主圖 128.8×128.8，加上一欄（57.6）是 186.4×128.8（1.45），太窄：
        // 主圖橫向放大 (1.8 × 128.8 − 57.6 − 28.8) ÷ 100 = 1.4544 倍，主圖寬 174.24，加上欄寬是 231.84 = 1.8 × 128.8。
        // 沒扣欄寬的話要放大 2.03 倍、被上限壓在 2 倍，外框會變成 286.4 寬
        $this->assertSame([
            'width' => 231.84,
            'height' => 128.8,
            'positions' => [
                'a' => [14.4, 114.4],
                'b' => [159.84, 14.4],
                'x' => [203.04, 64.4],
            ],
        ], $layout);
        $this->assertEqualsWithDelta(1.8, $layout['width'] / $layout['height'], 0.0001);
    }

    #[TestDox('孤立節點很多時往右再開幾欄，每欄一樣多，都在外框裡')]
    public function test_many_isolated_nodes_wrap_into_more_columns()
    {
        $this->fakeNeato($this->neatoOutput(['a' => '0,0', 'b' => '0,300']));
        $isolated = array_map(fn (int $i) => sprintf('i%02d', $i), range(1, 20));

        $layout = (new HomeGraphLayout)->layout(
            [$this->node('a'), $this->node('b'), ...array_map(fn (string $id) => $this->node($id), $isolated)],
            [$this->edge('a', 'b')],
        );

        // 主圖高 328.8，一欄放 5 個（328.8 ÷ 57.6），20 個排成 4 欄
        $columns = [];
        foreach ($isolated as $i => $id) {
            [$x, $y] = $layout['positions'][$id];
            $columns[(string) $x][] = $y;
            $this->assertGreaterThanOrEqual(14.4, $y, $id);
            $this->assertLessThanOrEqual($layout['height'] - 14.4, $y, $id);
            $this->assertLessThanOrEqual($layout['width'] - 14.4, $x, $id);
        }
        $this->assertCount(4, $columns);
        foreach ($columns as $ys) {
            $this->assertCount(5, $ys);
        }
        // 欄與欄、同一欄上下兩個節點都相隔 57.6
        $xs = array_map('floatval', array_keys($columns));
        $this->assertEqualsWithDelta([0.0, 57.6, 115.2, 172.8], array_map(fn (float $x) => $x - $xs[0], $xs), 0.011);
        $this->assertEqualsWithDelta(57.6, $columns[array_key_first($columns)][1] - $columns[array_key_first($columns)][0], 0.011);
        // 主圖是一條垂直線拉不寬，再加 4 欄：28.8 + 230.4
        $this->assertSame(259.2, $layout['width']);
        $this->assertSame(328.8, $layout['height']);
    }

    #[TestDox('主圖很矮、孤立節點很多時，孤立節點排成格子不排成一長列，主圖上下置中')]
    public function test_many_isolated_nodes_next_to_a_short_main_graph_form_a_grid()
    {
        $this->fakeNeato($this->neatoOutput(['a' => '0,0', 'b' => '100,0']));
        $isolated = array_map(fn (int $i) => sprintf('i%02d', $i), range(1, 10));

        $layout = (new HomeGraphLayout)->layout(
            [$this->node('a'), $this->node('b'), ...array_map(fn (string $id) => $this->node($id), $isolated)],
            [$this->edge('a', 'b')],
        );

        // 主圖只有 28.8 高。10 個孤立節點自己排成接近 1.8 要 ceil(√(10 ÷ 1.8)) = 3 列，所以 4 欄、每欄最多 3 個，
        // 外框高 3 × 57.6 = 172.8，主圖在中間（上緣 72）。主圖是一條水平線，拉不高
        $this->assertSame(359.2, $layout['width']);
        $this->assertSame(172.8, $layout['height']);
        $this->assertSame([14.4, 86.4], $layout['positions']['a']);
        $this->assertSame([114.4, 86.4], $layout['positions']['b']);
        $this->assertSame([157.6, 28.8], $layout['positions']['i01']);
        $this->assertSame([157.6, 144.0], $layout['positions']['i03']);
        $this->assertSame([215.2, 28.8], $layout['positions']['i04']);
        $this->assertSame([272.8, 144.0], $layout['positions']['i09']);
        // 最後一欄只有一個，在正中間
        $this->assertSame([330.4, 86.4], $layout['positions']['i10']);
    }

    #[TestDox('整張圖都沒有邊時不啟動 neato，孤立節點排成接近 1.8 的格子')]
    public function test_a_graph_without_edges_is_laid_out_as_a_grid_without_neato()
    {
        Process::fake();

        $layout = (new HomeGraphLayout)->layout(
            array_map(fn (string $id) => $this->node($id), ['f', 'e', 'd', 'c', 'b', 'a']),
            [$this->edge('a', 'a'), $this->edge('a', 'missing')],
        );

        Process::assertNothingRan();
        // 6 個：ceil(√(6 ÷ 1.8)) = 2 列、ceil(6 ÷ 2) = 3 欄，依 id 排序、一列一列放
        $this->assertSame([
            'width' => 172.8,
            'height' => 115.2,
            'positions' => [
                'a' => [28.8, 28.8],
                'b' => [86.4, 28.8],
                'c' => [144.0, 28.8],
                'd' => [28.8, 86.4],
                'e' => [86.4, 86.4],
                'f' => [144.0, 86.4],
            ],
        ], $layout);
    }

    #[TestDox('只有一個節點、沒有邊時，外框是一格')]
    public function test_a_single_node_without_edges_gets_one_cell()
    {
        Process::fake();

        $layout = (new HomeGraphLayout)->layout([$this->node('a')], []);

        Process::assertNothingRan();
        $this->assertSame(['width' => 57.6, 'height' => 57.6, 'positions' => ['a' => [28.8, 28.8]]], $layout);
    }

    #[TestDox('自己連自己的邊不進 DOT，只有這種邊的節點算孤立節點')]
    public function test_self_loops_are_left_out_and_do_not_connect_a_node()
    {
        $this->fakeNeato($this->neatoOutput(['a' => '0,0', 'b' => '150,100']));

        $layout = (new HomeGraphLayout)->layout(
            [$this->node('a'), $this->node('b'), $this->node('c')],
            [$this->edge('a', 'b'), $this->edge('a', 'a'), $this->edge('c', 'c')],
        );

        $dot = $this->dotSentToNeato();
        $this->assertSame(1, substr_count($dot, ' -- '));
        $this->assertStringNotContainsString('"c"', $dot);
        // c 在主圖右邊那一欄
        $this->assertGreaterThan($layout['positions']['b'][0], $layout['positions']['c'][0]);
    }

    #[TestDox('連到葉節點的邊收短成 0.7，兩端都是樞紐（5 條邊以上）的拉長成 1.6，其他用預設')]
    public function test_edge_lengths_depend_on_the_degree_of_both_ends()
    {
        // h1、h2 各 5 條邊；p、q、r 各 2 條；d、e 各 1 條；f–g 兩端都是葉節點
        $edges = [
            ['h1', 'h2'], ['h1', 'p'], ['h1', 'q'], ['h1', 'r'], ['h1', 'd'],
            ['h2', 'p'], ['h2', 'q'], ['h2', 'r'], ['h2', 'e'],
            ['f', 'g'],
        ];
        $ids = ['d', 'e', 'f', 'g', 'h1', 'h2', 'p', 'q', 'r'];
        $this->fakeNeato($this->neatoOutput(array_combine($ids, array_map(fn (int $i) => "{$i},".($i * 2), range(1, count($ids))))));

        (new HomeGraphLayout)->layout(
            array_map(fn (string $id) => $this->node($id), $ids),
            array_map(fn (array $pair) => $this->edge(...$pair), $edges),
        );

        $dot = $this->dotSentToNeato();
        $this->assertStringContainsString('"h1" -- "h2" [len=1.6];', $dot);
        $this->assertStringContainsString('"d" -- "h1" [len=0.7];', $dot);
        $this->assertStringContainsString('"e" -- "h2" [len=0.7];', $dot);
        $this->assertStringContainsString('"f" -- "g" [len=0.7];', $dot);
        foreach (['"h1" -- "p";', '"h1" -- "q";', '"h1" -- "r";', '"h2" -- "p";', '"h2" -- "q";', '"h2" -- "r";'] as $line) {
            $this->assertStringContainsString($line, $dot);
        }
        $this->assertSame(4, substr_count($dot, '[len='));
    }

    #[TestDox('用 neato -Tjson0、固定參數與 5 秒時限，DOT 由 stdin 送入')]
    public function test_it_runs_neato_with_fixed_parameters_and_a_timeout()
    {
        $this->fakeNeato($this->neatoOutput(['a' => '1,1', 'b' => '2,2']));

        (new HomeGraphLayout)->layout([$this->node('a'), $this->node('b')], [$this->edge('a', 'b')]);

        $this->assertCount(1, $this->ran);
        $this->assertSame(['neato', '-Tjson0'], $this->ran[0]->command);
        $this->assertSame(5, $this->ran[0]->timeout);
        $dot = $this->dotSentToNeato();
        $this->assertStringContainsString('overlap=vpsc', $dot);
        $this->assertStringContainsString('start=157', $dot);
        $this->assertStringContainsString('fixedsize=true', $dot);
        $this->assertStringContainsString('"a" -- "b" [len=0.7];', $dot);
    }

    #[TestDox('節點 id 裡的引號在 DOT 裡跳脫，不會跑出字串')]
    public function test_it_escapes_node_ids_in_dot()
    {
        $this->fakeNeato($this->neatoOutput(['a"b' => '1,1', 'c' => '2,2']));

        $layout = (new HomeGraphLayout)->layout([$this->node('a"b'), $this->node('c')], [$this->edge('a"b', 'c')]);

        $this->assertStringContainsString('"a\\"b";', $this->dotSentToNeato());
        $this->assertStringContainsString('"a\\"b" -- "c" [len=0.7];', $this->dotSentToNeato());
        $this->assertSame(['a"b', 'c'], array_keys($layout['positions']));
    }

    #[TestDox('未公開的節點與連到它們的邊不進 DOT，連到不存在的節點的邊也不進')]
    public function test_it_leaves_unpublished_nodes_and_their_edges_out_of_the_dot()
    {
        $this->fakeNeato($this->neatoOutput(['technique-1' => '1,1', 'documentation-1' => '2,2']));

        $layout = (new HomeGraphLayout)->layout(
            [
                $this->node('technique-1'),
                $this->node('documentation-1'),
                $this->node('documentation-2', active: false),
                ['id' => 'documentation-3'], // 沒有 active 欄位：當作不公開
            ],
            [
                $this->edge('technique-1', 'documentation-1'),
                $this->edge('documentation-2', 'technique-1'),
                $this->edge('technique-1', 'documentation-2'),
                $this->edge('technique-1', 'documentation-3'),
                $this->edge('technique-1', 'technique-99'),
            ],
        );

        $dot = $this->dotSentToNeato();
        $this->assertStringNotContainsString('documentation-2', $dot);
        $this->assertStringNotContainsString('documentation-3', $dot);
        $this->assertStringNotContainsString('technique-99', $dot);
        $this->assertSame(1, substr_count($dot, ' -- '));
        $this->assertSame(['technique-1', 'documentation-1'], array_keys($layout['positions']));
    }

    #[TestDox('輸入順序、邊的方向與重複的邊不影響送給 neato 的 DOT')]
    public function test_the_dot_does_not_depend_on_input_order()
    {
        $nodes = [$this->node('c'), $this->node('a'), $this->node('b'), $this->node('a')];
        $edges = [$this->edge('c', 'a'), $this->edge('a', 'b')];
        $shuffledNodes = [$this->node('b'), $this->node('a'), $this->node('c')];
        $shuffledEdges = [$this->edge('b', 'a'), $this->edge('a', 'c'), $this->edge('c', 'a')];
        $output = $this->neatoOutput(['a' => '1,1', 'b' => '2,2', 'c' => '3,3']);

        $this->fakeNeato($output);
        $first = (new HomeGraphLayout)->layout($nodes, $edges);
        $firstDot = $this->dotSentToNeato();

        $this->fakeNeato($output);
        $second = (new HomeGraphLayout)->layout($shuffledNodes, $shuffledEdges);

        $this->assertSame($firstDot, $this->dotSentToNeato());
        $this->assertSame($first, $second);
    }

    #[TestDox('沒有任何公開節點時不啟動 neato，回空的版面')]
    public function test_it_does_not_run_neato_for_an_empty_graph()
    {
        Process::fake();

        $layout = (new HomeGraphLayout)->layout([$this->node('documentation-1', active: false)], []);

        $this->assertSame(['width' => 0.0, 'height' => 0.0, 'positions' => []], $layout);
        Process::assertNothingRan();
    }

    /** @return array<string, array{0: callable(): mixed}> */
    public static function failures(): array
    {
        $ok = fn (array $overrides = []) => json_encode(array_merge([
            'bb' => '0,0,200,100',
            'objects' => [['name' => 'a', 'pos' => '1,1'], ['name' => 'b', 'pos' => '2,2']],
        ], $overrides));

        return [
            '非 0 結束' => [fn () => Process::result('', 'neato: syntax error', 1)],
            '找不到程式（shell 回 127）' => [fn () => Process::result('', 'sh: 1: exec: neato: not found', 127)],
            '被訊號終止（結束碼 137）' => [fn () => Process::result('', '', 137)],
            '超過時限' => [fn () => throw new ProcessTimedOutException(
                new \Symfony\Component\Process\Exception\ProcessTimedOutException(new SymfonyProcess(['neato']), 1),
                Process::result(),
            )],
            '程式啟動不了' => [fn () => throw new ProcessStartFailedException(new SymfonyProcess(['neato']), 'proc_open failed')],
            '輸出是空的' => [fn () => Process::result('')],
            '輸出不是 JSON' => [fn () => Process::result('graph G {}')],
            '輸出是 JSON 但不是物件' => [fn () => Process::result('"x"')],
            '沒有 bb' => [fn () => Process::result(json_encode(['objects' => [['name' => 'a', 'pos' => '1,1']]]))],
            'bb 少一個數字' => [fn () => Process::result($ok(['bb' => '0,0,200']))],
            'bb 不是數字' => [fn () => Process::result($ok(['bb' => '0,0,wide,100']))],
            'bb 是 NAN' => [fn () => Process::result($ok(['bb' => '0,0,NAN,100']))],
            'bb 寬度是 0' => [fn () => Process::result($ok(['bb' => '0,0,0,100']))],
            'bb 高度是負的' => [fn () => Process::result($ok(['bb' => '0,100,200,0']))],
            '沒有 objects' => [fn () => Process::result(json_encode(['bb' => '0,0,200,100']))],
            '少一個節點' => [fn () => Process::result($ok(['objects' => [['name' => 'a', 'pos' => '1,1']]]))],
            '多一個節點' => [fn () => Process::result($ok(['objects' => [['name' => 'a', 'pos' => '1,1'], ['name' => 'b', 'pos' => '2,2'], ['name' => 'z', 'pos' => '3,3']]]))],
            '節點名稱重複' => [fn () => Process::result($ok(['objects' => [['name' => 'a', 'pos' => '1,1'], ['name' => 'a', 'pos' => '2,2']]]))],
            '節點沒有 pos' => [fn () => Process::result($ok(['objects' => [['name' => 'a'], ['name' => 'b', 'pos' => '2,2']]]))],
            '節點 pos 不是兩個數字' => [fn () => Process::result($ok(['objects' => [['name' => 'a', 'pos' => '1,1,1'], ['name' => 'b', 'pos' => '2,2']]]))],
            '節點 pos 不是數字' => [fn () => Process::result($ok(['objects' => [['name' => 'a', 'pos' => 'x,1'], ['name' => 'b', 'pos' => '2,2']]]))],
        ];
    }

    #[DataProvider('failures')]
    #[TestDox('失敗時記一筆 error log 並回 null：$_dataName')]
    public function test_it_returns_null_and_logs_an_error_on_failure(callable $fake)
    {
        Process::fake($fake);
        Log::spy();

        $layout = (new HomeGraphLayout)->layout([$this->node('a'), $this->node('b')], [$this->edge('a', 'b')]);

        $this->assertNull($layout);
        Log::shouldHaveReceived('error')->once();
    }

    #[TestDox('失敗的 log 帶結束碼與 stderr 的前段')]
    public function test_the_failure_log_carries_exit_code_and_stderr()
    {
        Process::fake(fn () => Process::result('', str_repeat('e', 600), 3));
        Log::spy();

        (new HomeGraphLayout)->layout([$this->node('a'), $this->node('b')], [$this->edge('a', 'b')]);

        Log::shouldHaveReceived('error')->once()->withArgs(
            fn (string $message, array $context) => str_contains($message, '非 0 結束')
                && $context['exit_code'] === 3
                && $context['stderr'] === str_repeat('e', 500),
        );
    }

    #[TestDox('只用 /api/graph（沒登入）的回應：未公開文件、不公開實作、已刪除的列與它們的邊都不進 DOT')]
    public function test_the_guest_graph_response_keeps_hidden_and_deleted_rows_out_of_the_dot()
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
        $this->fakeNeato($this->neatoOutput(
            collect($graph['nodes'])->where('active', true)->pluck('id')->mapWithKeys(fn (string $id) => [$id => '1,1'])->all(),
        ));

        $layout = (new HomeGraphLayout)->layout($graph['nodes'], $graph['edges']);

        $dot = $this->dotSentToNeato();
        $kept = ["documentation-{$published->id}", "technique-{$technique->id}", "implementation-{$visibleImplementation->id}"];
        $dropped = [
            "documentation-{$draft->id}",
            "documentation-{$trashedDocumentation->id}",
            "technique-{$trashedTechnique->id}",
            "implementation-{$hiddenImplementation->id}",
            "implementation-{$trashedImplementation->id}",
        ];
        foreach ($kept as $id) {
            $this->assertStringContainsString("\"{$id}\"", $dot);
        }
        foreach ($dropped as $id) {
            $this->assertStringNotContainsString("\"{$id}\"", $dot);
        }
        // 剩下三個節點：文件–技術、文件–實作、技術–實作各一條
        $this->assertSame(3, substr_count($dot, ' -- '));
        $this->assertEqualsCanonicalizing($kept, array_keys($layout['positions']));
    }
}
