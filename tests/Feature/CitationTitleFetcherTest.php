<?php

namespace Tests\Feature;

use App\Services\CitationTitleFetcher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * 抓被引用那一頁的官方標題（`CitationTitleFetcher`）：網頁、arXiv、DOI 三條路、抓不到時不丟錯，
 * 以及只連公開網路上的主機（每個不能連的目的地都驗證「一個請求都沒送」）。HTTP 全部用 `Http::fake()`，
 * 主機名稱的解析用假的（`fakeCitationTitlePages()`），不碰真的網路與 DNS。
 */
class CitationTitleFetcherTest extends TestCase
{
    private function fetcher(): CitationTitleFetcher
    {
        return app(CitationTitleFetcher::class);
    }

    private static function html(string $head, string $contentType = 'text/html; charset=utf-8'): array
    {
        return [
            'body' => "<!doctype html><html><head>{$head}</head><body><h1>內文標題不算</h1></body></html>",
            'status' => 200,
            'headers' => ['Content-Type' => $contentType],
        ];
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function htmlProvider(): array
    {
        return [
            'og:title 優先' => ['<title>頁面標題 | 網站</title><meta property="og:title" content="頁面標題">', '頁面標題'],
            'og:title 在 title 後面也優先' => ['<meta charset="utf-8"><title>T</title><meta content="O" property="og:title" />', 'O'],
            'og:title 用 name 寫' => ['<meta name="og:title" content="用 name 的"><title>T</title>', '用 name 的'],
            '沒有 og:title 用 title' => ["<title>  只有 title\n  換行 </title>", '只有 title 換行'],
            'og:title 是空的用 title' => ['<meta property="og:title" content="  "><title>T</title>', 'T'],
            '實體字元還原' => ['<title>A &amp; B &#8212; C</title>', 'A & B — C'],
            '標籤拿掉' => ['<meta property="og:title" content="&lt;i&gt;斜體&lt;/i&gt;標題">', '<i>斜體</i>標題'],
            '都沒有' => ['<meta name="description" content="說明">', null],
            '空的 title' => ['<title></title>', null],
        ];
    }

    #[DataProvider('htmlProvider')]
    #[TestDox('網頁：og:title 優先，沒有才用 title')]
    public function test_html_titles(string $head, ?string $expected): void
    {
        $this->fakeCitationTitlePages(['example.com/*' => Http::response(...array_values(self::html($head)))]);

        $titles = $this->fetcher()->fetch(['https://example.com/page']);

        $this->assertSame($expected === null ? [] : ['https://example.com/page' => $expected], $titles);
    }

    #[TestDox('網頁：照 Content-Type 或 meta 的編碼轉成 UTF-8')]
    public function test_html_charset_is_converted(): void
    {
        $big5 = mb_convert_encoding('<title>中文標題</title>', 'BIG-5', 'UTF-8');
        $latin1 = mb_convert_encoding('<meta charset="iso-8859-1"><title>Café</title>', 'ISO-8859-1', 'UTF-8');
        $this->fakeCitationTitlePages([
            'example.com/big5' => Http::response($big5, 200, ['Content-Type' => 'text/html; charset=big5']),
            'example.com/latin1' => Http::response($latin1, 200, ['Content-Type' => 'text/html']),
            'example.com/unknown' => Http::response('<title>x</title>', 200, ['Content-Type' => 'text/html; charset=no-such-charset']),
        ]);

        $this->assertSame(
            ['https://example.com/big5' => '中文標題', 'https://example.com/latin1' => 'Café'],
            $this->fetcher()->fetch(['https://example.com/big5', 'https://example.com/latin1', 'https://example.com/unknown']),
        );
    }

    #[TestDox('標題最長 255 字')]
    public function test_long_titles_are_truncated(): void
    {
        $this->fakeCitationTitlePages(['example.com/*' => Http::response('<title>'.str_repeat('長', 300).'</title>', 200, ['Content-Type' => 'text/html'])]);

        $this->assertSame(str_repeat('長', 255), $this->fetcher()->fetch(['https://example.com/a'])['https://example.com/a']);
    }

    #[TestDox('arXiv：同一批的論文合成一個 API 請求，取書目資料的標題')]
    public function test_arxiv_uses_the_api_in_one_request(): void
    {
        $feed = <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <feed xmlns="http://www.w3.org/2005/Atom">
              <entry><id>http://arxiv.org/abs/2307.03172v3</id><title>Lost in the Middle:
                How Language Models Use Long Contexts</title></entry>
              <entry><id>http://arxiv.org/abs/hep-th/9901001v1</id><title>Old &amp; Style</title></entry>
              <entry><id>http://arxiv.org/api/errors#incorrect_id_format_for_9999.99999</id><title>Error</title></entry>
            </feed>
            XML;
        $this->fakeCitationTitlePages(['export.arxiv.org/*' => Http::response($feed, 200, ['Content-Type' => 'application/atom+xml'])]);

        $titles = $this->fetcher()->fetch([
            'https://arxiv.org/abs/2307.03172',
            'https://arxiv.org/pdf/2307.03172v2.pdf',
            'http://arxiv.org/abs/hep-th/9901001',
            'https://arxiv.org/abs/9999.99999',
        ]);

        $this->assertSame([
            'https://arxiv.org/abs/2307.03172' => 'Lost in the Middle: How Language Models Use Long Contexts',
            'https://arxiv.org/pdf/2307.03172v2.pdf' => 'Lost in the Middle: How Language Models Use Long Contexts',
            'http://arxiv.org/abs/hep-th/9901001' => 'Old & Style',
        ], $titles);
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_starts_with($request->url(), 'https://export.arxiv.org/api/query?')
                && $query['id_list'] === '2307.03172,hep-th/9901001,9999.99999';
        });
    }

    #[TestDox('DOI：跟 doi.org 要 CSL JSON，跟著轉址，取 title')]
    public function test_doi_uses_csl_json(): void
    {
        $this->fakeCitationTitlePages([
            'doi.org/10.1109/*' => Http::response('', 302, ['Location' => 'https://api.crossref.org/v1/works/10.1109%2FTVCG.2013.234/transform']),
            'api.crossref.org/*' => Http::response(['title' => 'What Makes a <i>Visualization</i> Memorable?'], 200, ['Content-Type' => 'application/vnd.citationstyles.csl+json']),
            'doi.org/10.5555/*' => Http::response(['title' => ['清單裡的第一個', '第二個']], 200, ['Content-Type' => 'application/json']),
            'doi.org/10.9999/*' => Http::response(['author' => []], 200, ['Content-Type' => 'application/json']),
        ]);

        $titles = $this->fetcher()->fetch([
            'https://doi.org/10.1109/TVCG.2013.234',
            'https://dx.doi.org/10.5555/abc',
            'https://doi.org/10.9999/no-title',
        ]);

        $this->assertSame([
            'https://doi.org/10.1109/TVCG.2013.234' => 'What Makes a Visualization Memorable?',
            'https://dx.doi.org/10.5555/abc' => '清單裡的第一個',
        ], $titles);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://doi.org/10.5555/abc'
            && $request->header('Accept') === ['application/vnd.citationstyles.csl+json']);
    }

    #[TestDox('請求帶逾時、不自動轉址、不解壓縮，連線後檢查位址')]
    public function test_request_options(): void
    {
        $options = [];
        $this->fakeCitationTitlePages(function (Request $request, array $sent) use (&$options) {
            $options[$request->url()] = [$sent, $request->header('Accept-Encoding')];

            return Http::response('<title>t</title>', 200, ['Content-Type' => 'text/html']);
        });

        $this->fetcher()->fetch(['https://example.com/a']);

        [$sent, $acceptEncoding] = $options['https://example.com/a'];
        $this->assertSame([CitationTitleFetcher::CONNECT_TIMEOUT, CitationTitleFetcher::TIMEOUT, false], [$sent['connect_timeout'], $sent['timeout'], $sent['allow_redirects']]);
        $this->assertFalse($sent['decode_content']);
        $this->assertSame(['identity'], $acceptEncoding);
        $this->assertSame(CitationTitleFetcher::MAX_BYTES, $sent['curl'][CURLOPT_MAXFILESIZE_LARGE]);
        $this->assertIsCallable($sent['curl'][CURLOPT_PREREQFUNCTION]);
    }

    /**
     * 連線後的位址檢查：實際連到的位址。
     *
     * @return array<string, array{string, bool}>
     */
    public static function connectedAddressProvider(): array
    {
        return [
            '公開 IPv4' => ['93.184.215.14', true],
            '公開 IPv6' => ['2606:2800:21f:cb07:6820:80da:af6b:8b2c', true],
            '迴環' => ['127.0.0.1', false],
            '雲端中繼資料位址' => ['169.254.169.254', false],
            '私有' => ['10.0.0.5', false],
            'CGNAT' => ['100.64.0.1', false],
            '6to4 relay anycast' => ['192.88.99.1', false],
            '迴環 IPv6' => ['::1', false],
            'IPv4 對應' => ['::ffff:127.0.0.1', false],
            'IPv4 相容' => ['::7f00:1', false],
            'IPv4 轉譯' => ['::ffff:0:7f00:1', false],
            'NAT64' => ['64:ff9b::7f00:1', false],
            'NAT64 local-use' => ['64:ff9b:1::a00:1', false],
            'site-local' => ['fec0::1', false],
            'multicast' => ['ff02::1', false],
            'ULA' => ['fd00::1', false],
            '鏈路本地 IPv6' => ['fe80::1', false],
            '不是位址' => ['', false],
        ];
    }

    #[DataProvider('connectedAddressProvider')]
    #[TestDox('連上之後：實際連到的位址不是公開位址就中止')]
    public function test_connected_address_check(string $ip, bool $allowed): void
    {
        $this->withoutProxy(function () use ($ip, $allowed) {
            $check = CitationTitleFetcher::requestOptions('https://example.com/')['curl'][CURLOPT_PREREQFUNCTION];

            $this->assertSame($allowed ? CURL_PREREQFUNC_OK : CURL_PREREQFUNC_ABORT, $check(null, $ip, '', 443, 0));
        });
    }

    #[TestDox('經過 proxy 時只放行 proxy 本身的位址')]
    public function test_connected_address_check_through_a_proxy(): void
    {
        $this->withoutProxy(function () {
            putenv('HTTPS_PROXY=http://10.9.9.9:3128');
            $https = CitationTitleFetcher::requestOptions('https://example.com/')['curl'][CURLOPT_PREREQFUNCTION];
            $http = CitationTitleFetcher::requestOptions('http://example.com/')['curl'][CURLOPT_PREREQFUNCTION];

            $this->assertSame(CURL_PREREQFUNC_OK, $https(null, '10.9.9.9', '', 3128, 0));
            $this->assertSame(CURL_PREREQFUNC_ABORT, $https(null, '10.0.0.1', '', 443, 0));
            // http 沒有設 proxy：proxy 的位址也不放行
            $this->assertSame(CURL_PREREQFUNC_ABORT, $http(null, '10.9.9.9', '', 80, 0));
        });
    }

    /** 清掉 proxy 的環境變數執行，結束後還原（這個沙盒與 CI 的環境不同）。 */
    private function withoutProxy(callable $run): void
    {
        $names = ['HTTPS_PROXY', 'https_proxy', 'HTTP_PROXY', 'http_proxy'];
        $saved = array_combine($names, array_map(fn (string $name) => getenv($name), $names));
        foreach ($names as $name) {
            putenv($name);
        }
        try {
            $run();
        } finally {
            foreach ($saved as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        }
    }

    /**
     * 用 closure 包起來：data provider 在 Laravel 啟動前執行，那時還不能用 `Http`。
     *
     * @return array<string, array{callable(): mixed}>
     */
    public static function failureProvider(): array
    {
        return [
            '404' => [fn () => Http::response('<title>Not Found</title>', 404, ['Content-Type' => 'text/html'])],
            '500' => [fn () => Http::response('<title>Error</title>', 500, ['Content-Type' => 'text/html'])],
            '203 驗證頁' => [fn () => Http::response('<title>Please wait</title>', 203, ['Content-Type' => 'text/html'])],
            '連不上' => [fn () => Http::failedConnection()],
            '逾時' => [fn () => Http::failedConnection('cURL error 28: Operation timed out after 5001 milliseconds')],
            'PDF' => [fn () => Http::response('%PDF-1.7 <title>x</title>', 200, ['Content-Type' => 'application/pdf'])],
            '太大' => [fn () => Http::response('<title>大</title>'.str_repeat(' ', CitationTitleFetcher::MAX_BYTES), 200, ['Content-Type' => 'text/html'])],
            '轉址沒有 Location' => [fn () => Http::response('', 301)],
            '有壓縮' => [fn () => Http::response(gzencode('<title>壓縮的</title>'), 200, ['Content-Type' => 'text/html', 'Content-Encoding' => 'gzip'])],
            // 標頭說有壓縮就不用：內文看起來是明文也一樣（大小上限只對沒壓縮的算得準）
            '標頭說有壓縮' => [fn () => Http::response('<title>標頭說有壓縮</title>', 200, ['Content-Type' => 'text/html', 'Content-Encoding' => 'br'])],
            'Content-Length 超過上限' => [fn () => Http::response('<title>x</title>', 200, ['Content-Type' => 'text/html', 'Content-Length' => (string) (CitationTitleFetcher::MAX_BYTES + 1)])],
            'Location 沒有主機' => [fn () => Http::response('', 302, ['Location' => 'http://:80/'])],
            'Location 只有兩條斜線' => [fn () => Http::response('', 302, ['Location' => '//'])],
            'Location 主機有空白' => [fn () => Http::response('', 302, ['Location' => 'https://exa mple.com/'])],
            'Location port 超出範圍' => [fn () => Http::response('', 302, ['Location' => 'http://a.com:99999/'])],
            'Location IPv6 沒收尾' => [fn () => Http::response('', 302, ['Location' => 'http://[::1'])],
        ];
    }

    /**
     * @param  callable(): mixed  $response
     */
    #[DataProvider('failureProvider')]
    #[TestDox('抓不到時不在結果裡、不丟錯')]
    public function test_failures_are_skipped(callable $response): void
    {
        $this->fakeCitationTitlePages([
            'example.com/broken' => $response(),
            'example.com/ok' => Http::response('<title>正常</title>', 200, ['Content-Type' => 'text/html']),
        ]);

        $this->assertSame(['https://example.com/ok' => '正常'], $this->fetcher()->fetch(['https://example.com/broken', 'https://example.com/ok']));
    }

    #[TestDox('arXiv、DOI 的回應格式不對：抓不到，不丟錯')]
    public function test_malformed_metadata_is_skipped(): void
    {
        $this->fakeCitationTitlePages([
            'export.arxiv.org/*' => Http::response('<feed><entry>沒收尾', 200, ['Content-Type' => 'application/atom+xml']),
            'doi.org/*' => Http::response('{不是 JSON', 200, ['Content-Type' => 'application/json']),
        ]);

        $this->assertSame([], $this->fetcher()->fetch(['https://arxiv.org/abs/2307.03172', 'https://doi.org/10.1109/x']));
    }

    #[TestDox('轉址：相對路徑照原網址解析，超過次數上限就放棄')]
    public function test_redirects(): void
    {
        $this->fakeCitationTitlePages([
            'example.com/old' => Http::response('', 301, ['Location' => '/new']),
            'example.com/new' => Http::response('<title>新的</title>', 200, ['Content-Type' => 'text/html']),
            // 一直轉址；轉了 20 次還在要就給一頁：上限壞掉時測試會失敗，不會卡在無限轉址裡
            'example.org/*' => function (Request $request) {
                return strlen((string) parse_url($request->url(), PHP_URL_PATH)) > strlen('/loop') + 20
                    ? Http::response('<title>無限轉址</title>', 200, ['Content-Type' => 'text/html'])
                    : Http::response('', 302, ['Location' => $request->url().'x']);
            },
        ]);

        $this->assertSame(['https://example.com/old' => '新的'], $this->fetcher()->fetch(['https://example.com/old', 'https://example.org/loop']));
        Http::assertSentCount(2 + CitationTitleFetcher::MAX_REDIRECTS + 1);
    }

    /**
     * 送出之前就擋掉的目的地（不查 DNS 就看得出來的）。名稱解析到內部位址的，由連上之後的檢查擋（`test_connected_address_check`）。
     *
     * @return array<string, array{string}>
     */
    public static function blockedProvider(): array
    {
        return [
            '迴環 IPv4' => ['http://127.0.0.1/'],
            '迴環 IPv6' => ['http://[::1]/'],
            '雲端中繼資料位址' => ['http://169.254.169.254/latest/meta-data/'],
            '私有位址' => ['http://10.0.0.5/'],
            'CGNAT' => ['http://100.64.0.1/'],
            '0.0.0.0' => ['http://0.0.0.0/'],
            'IPv4 對應的 IPv6' => ['http://[::ffff:127.0.0.1]/'],
            'IPv4 相容的 IPv6' => ['http://[::7f00:1]/'],
            'IPv4 轉譯的 IPv6' => ['http://[::ffff:0:7f00:1]/'],
            'NAT64 包著迴環' => ['http://[64:ff9b::7f00:1]/'],
            'site-local' => ['http://[fec0::1]/'],
            'multicast' => ['http://[ff02::1]/'],
            'localhost' => ['http://localhost/'],
            '.localhost 結尾' => ['http://app.localhost/'],
            '.internal 結尾' => ['http://metadata.google.internal/computeMetadata/v1/'],
            '.local 結尾' => ['http://printer.local/'],
            '沒有點的主機名稱' => ['http://intranet/'],
            '結尾有點的完整網域' => ['https://example.com./'],
            '非預設 port' => ['https://example.com:8443/'],
            'https 用 80 port' => ['https://example.com:80/'],
            '帶帳號密碼' => ['https://user:pass@example.com/'],
            '不是 http(s)' => ['ftp://example.com/file'],
            '網址解析不出來' => ['http:///nohost'],
        ];
    }

    #[DataProvider('blockedProvider')]
    #[TestDox('送出前就擋掉的目的地一個請求都不送')]
    public function test_blocked_targets_are_never_requested(string $url): void
    {
        $this->fakeCitationTitlePages(['*' => Http::response('<title>不該抓到</title>', 200, ['Content-Type' => 'text/html'])]);

        $this->assertSame([], $this->fetcher()->fetch([$url]));
        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function allowedProvider(): array
    {
        return [
            '名稱開頭是 localhost' => ['https://localhost.example.com/'],
            '名稱裡有 internal' => ['https://internal.example.com/'],
            '寫明預設 port' => ['https://example.com:443/'],
            'http 的預設 port' => ['http://example.com:80/'],
            '公開的 IP' => ['http://93.184.215.14/'],
            '公開的 IPv6' => ['http://[2606:2800:21f:cb07:6820:80da:af6b:8b2c]/'],
        ];
    }

    #[DataProvider('allowedProvider')]
    #[TestDox('跟擋掉的目的地很像、但是公開的照常抓')]
    public function test_lookalikes_of_blocked_targets_are_fetched(string $url): void
    {
        $this->fakeCitationTitlePages(['*' => Http::response('<title>抓到</title>', 200, ['Content-Type' => 'text/html'])]);

        $this->assertSame([$url => '抓到'], $this->fetcher()->fetch([$url]));
    }

    #[TestDox('轉址到內部位址：不跟過去')]
    public function test_redirect_to_a_blocked_target_is_not_followed(): void
    {
        $this->fakeCitationTitlePages([
            'example.com/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
            '*' => Http::response('<title>不該抓到</title>', 200, ['Content-Type' => 'text/html']),
        ]);

        $this->assertSame([], $this->fetcher()->fetch(['https://example.com/redirect']));
        Http::assertSentCount(1);
    }

    #[TestDox('測試預設不送任何請求（抓標題一律走備案）')]
    public function test_default_test_binding_sends_nothing(): void
    {
        Http::fake();

        $this->assertSame([], $this->fetcher()->fetch(['https://example.com/a', 'https://arxiv.org/abs/2307.03172', 'https://doi.org/10.1/x']));
        Http::assertNothingSent();
    }
}
