<?php

namespace App\Jobs;

use App\Services\HomeGraphLayoutCache;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * 確認首頁網路圖的座標跟公開圖一致，不一致就重算。由 `HomeGraphLayoutCache::refreshAfterResponse()` 在回應送出後執行。
 *
 * 刻意不實作 `ShouldQueue`：正式環境沒有 queue worker，排進 queue 就永遠不會跑。
 * 不排進 queue 的 job 用 `dispatch()->afterResponse()` 送出時，會在同一個程序、回應送出之後直接執行；
 * 少了 `afterResponse()` 也只是當下同步執行，不會卡在 queue 裡。
 */
final class RefreshHomeGraphLayout
{
    use Dispatchable;

    public function handle(HomeGraphLayoutCache $layouts): void
    {
        $layouts->refresh();
    }
}
