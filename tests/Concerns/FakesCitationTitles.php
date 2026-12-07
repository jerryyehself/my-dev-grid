<?php

namespace Tests\Concerns;

use App\Services\CitationTitleFetcher;
use Illuminate\Support\Facades\Http;

/**
 * 引文建文件時會去抓被引用那一頁的標題（`CitationTitleFetcher`），測試不能真的連出去。
 *
 * `TestCase` 預設就用 `blockCitationTitleFetchingByDefault()`：抓取器關掉，一個請求都不送，
 * 標題一律走備案（來源節的說明、網址）。不是用 `Http::fake()` 擋：`setUp()` 註冊的假回應排在各測試自己的
 * `Http::fake()` 前面，同一個網址會先比對到它，把測試自己的回應蓋掉。要測抓標題的測試呼叫 `fakeCitationTitlePages()`。
 */
trait FakesCitationTitles
{
    protected function blockCitationTitleFetchingByDefault(): void
    {
        $this->app->instance(CitationTitleFetcher::class, new CitationTitleFetcher(enabled: false));
    }

    /**
     * 讓抓標題真的送出請求，回應用 `Http::fake($stubs)` 決定（假的回應不經過 cURL，連線後的位址檢查不會跑）。
     *
     * @param  array<string, mixed>|callable  $stubs  `Http::fake()` 的參數
     */
    protected function fakeCitationTitlePages(array|callable $stubs): void
    {
        $this->app->instance(CitationTitleFetcher::class, new CitationTitleFetcher);
        Http::fake($stubs);
    }
}
