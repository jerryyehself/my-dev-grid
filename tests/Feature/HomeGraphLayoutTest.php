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
        Process::fake(['*' => function (PendingProcess $process) use ($output) {
            $this->ran[] = $process;

            return Process::result($output);
        }]);
    }

    /** 最後一次 `neato` 收到的 DOT。 */
    private function dotSentToNeato(): string
    {
        $this->assertNotEmpty($this->ran, 'neato 沒有被呼叫');

        return end($this->ran)->input;
    }

    #[TestDox('座標平移到原點、y 翻成向下，每個節點都有一筆')]
    public function test_it_translates_graphviz_coordinates_to_svg_coordinates()
    {
        // 外框不從 0,0 開始，才看得出平移；y 是從 bb 上緣往下量
        $this->fakeNeato($this->neatoOutput([
            'technique-1' => '60,70',
            'technique-2' => '30,110',
            'documentation-3' => '210,20',
        ], '10,20,210,120'));

        $layout = (new HomeGraphLayout)->layout(
            [$this->node('technique-1'), $this->node('technique-2'), $this->node('documentation-3')],
            [$this->edge('technique-1', 'technique-2')],
        );

        $this->assertSame([
            'width' => 200.0,
            'height' => 100.0,
            'positions' => [
                'technique-1' => [50.0, 50.0],
                'technique-2' => [20.0, 10.0],
                'documentation-3' => [200.0, 100.0],
            ],
        ], $layout);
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
        $this->assertStringContainsString('"a" -- "b";', $dot);
    }

    #[TestDox('節點 id 裡的引號與反斜線在 DOT 裡跳脫，不會跑出字串')]
    public function test_it_escapes_node_ids_in_dot()
    {
        $this->fakeNeato($this->neatoOutput(['a"b\\c' => '1,1']));

        $layout = (new HomeGraphLayout)->layout([$this->node('a"b\\c')], []);

        $this->assertStringContainsString('"a\\"b\\\\c";', $this->dotSentToNeato());
        $this->assertSame(['a"b\\c'], array_keys($layout['positions']));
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
        Process::fake(['*' => $fake]);
        Log::spy();

        $layout = (new HomeGraphLayout)->layout([$this->node('a'), $this->node('b')], [$this->edge('a', 'b')]);

        $this->assertNull($layout);
        Log::shouldHaveReceived('error')->once();
    }

    #[TestDox('失敗的 log 帶結束碼與 stderr 的前段')]
    public function test_the_failure_log_carries_exit_code_and_stderr()
    {
        Process::fake(['*' => Process::result('', str_repeat('e', 600), 3)]);
        Log::spy();

        (new HomeGraphLayout)->layout([$this->node('a')], []);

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
