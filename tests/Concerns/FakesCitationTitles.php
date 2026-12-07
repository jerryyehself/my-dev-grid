<?php

namespace Tests\Concerns;

use App\Services\CitationTitleFetcher;
use Illuminate\Support\Facades\Http;

/**
 * 引文建文件時會去抓被引用那一頁的標題（`CitationTitleFetcher`），測試不能真的連出去。
 *
 * `TestCase` 預設就用 `blockCitationTitleFetchingByDefault()`：每個主機名稱都解析不出位址，抓標題的請求一個都不送，
 * 標題一律走備案（來源節的說明、網址）。不是用 `Http::fake()` 擋：那會排在各測試自己的 `Http::fake()` 前面，
 * 把它們蓋掉（同 `FakesNeato` 的說明）。要測抓標題的測試呼叫 `fakeCitationTitlePages()`。
 */
trait FakesCitationTitles
{
    /** 假的公開位址。不能用 TEST-NET（192.0.2.0/24 這類）：那是保留位址，會被當成不能連的擋掉。 */
    protected const FAKE_PUBLIC_ADDRESS = '93.184.215.14';

    protected function blockCitationTitleFetchingByDefault(): void
    {
        $this->app->instance(CitationTitleFetcher::class, new CitationTitleFetcher(fn (string $host) => []));
    }

    /**
     * 讓抓標題真的送出請求，回應用 `Http::fake($stubs)` 決定。主機名稱預設都解析成同一個公開位址，
     * `$addresses` 可以指定某些主機解析成什麼（測擋內部位址用）。
     *
     * @param  array<string, mixed>|callable  $stubs  `Http::fake()` 的參數
     * @param  array<string, list<string>>  $addresses  主機名稱 => 位址
     */
    protected function fakeCitationTitlePages(array|callable $stubs, array $addresses = []): void
    {
        $this->app->instance(CitationTitleFetcher::class, new CitationTitleFetcher(
            fn (string $host) => $addresses[$host] ?? [self::FAKE_PUBLIC_ADDRESS],
        ));
        Http::fake($stubs);
    }
}
