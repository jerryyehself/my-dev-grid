<?php

namespace Tests\Concerns;

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

/**
 * 假的 Graphviz `neato`，讓測試結果不看執行環境有沒有裝 Graphviz。
 *
 * `TestCase` 預設就用它：只攔 `neato`，其他程式（例如 git）照常執行。要自己決定 `neato` 怎麼回的測試，
 * 用 `Process::fake(closure)` 整個換掉；不要用 `Process::fake(['*' => …])`，那會排在這個預設後面，
 * `neato` 還是先對到這裡。
 */
trait FakesNeato
{
    /** `HomeGraphLayout` 呼叫 `neato` 時的指令列（Symfony Process 會把每個參數加上引號）。 */
    protected const NEATO_COMMAND = "'neato' *";

    /** 預設的假 `neato`：依送進來的 DOT 排出一份合法的版面，見 `fakeNeatoOutput()`。 */
    protected function fakeNeatoByDefault(): void
    {
        Process::fake([
            self::NEATO_COMMAND => fn (PendingProcess $process) => Process::result(self::fakeNeatoOutput((string) $process->input)),
        ]);
    }

    /**
     * 假的 `neato -Tjson0` 輸出：DOT 裡第 i 個節點放在 (10i + 0.5, 5i + 0.25)，外框 0,0,1000.5,500.75。
     * `HomeGraphLayout` 依節點中心重算外框、拉成目標寬高比，`bb` 只拿來檢查格式，所以最後的座標與外框不是這裡的數字。
     * 都帶小數，JSON 解回來才會是 float（整數的 float 會被編成整數）。
     */
    protected static function fakeNeatoOutput(string $dot): string
    {
        preg_match_all('/^  "([^"]+)";$/m', $dot, $matches);
        $objects = [];
        foreach ($matches[1] as $i => $id) {
            $objects[] = ['_gvid' => $i, 'name' => $id, 'pos' => (10 * $i + 0.5).','.(5 * $i + 0.25)];
        }

        return json_encode(['name' => 'G', 'bb' => '0,0,1000.5,500.75', 'objects' => $objects]);
    }
}
