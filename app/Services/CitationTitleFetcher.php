<?php

namespace App\Services;

use Closure;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use SimpleXMLElement;
use Throwable;
use ValueError;

/**
 * 抓文章引用的那一頁的官方標題，給 `ArticleCitationLinker` 建文件時當 `documentations.title`。
 *
 * 標題從哪裡來：
 * - arXiv（`arxiv.org/abs/<id>`、`arxiv.org/pdf/<id>`）：arXiv API 的書目資料（Atom 的 `entry/title`），
 *   同一次的 arXiv 網址合成一個請求（`id_list` 用逗號分隔）。
 * - DOI（`doi.org/<doi>`、`dx.doi.org/<doi>`）：向 doi.org 要 CSL JSON（content negotiation），取 `title`。
 *   Crossref、DataCite 的 DOI 都支援這個格式。
 * - 其他網頁：HTML 的 `og:title`，沒有才用 `<title>`。`<title>` 常帶網站名稱的尾巴（「… \ Anthropic」），
 *   `og:title` 通常是那一頁本身的標題。不是 HTML（PDF、圖片）的抓不到。
 * 抓到的文字還原實體字元、拿掉標籤、空白收成一格，最長 `ArticleCitationLinker::MAX_LENGTH` 字。
 *
 * 抓不到（連不上、逾時、不是 200、內容太大、格式不對、找不到標題）的網址不在回傳裡，呼叫端用自己的備案，
 * 這裡不丟錯：被引用的網站掛了不能讓文章匯入失敗。
 *
 * 時間：每個請求連線 `CONNECT_TIMEOUT` 秒、整個 `TIMEOUT` 秒，轉址最多跟 `MAX_REDIRECTS` 次。
 * 網頁與 arXiv 一起送（最多 `CONCURRENCY` 個同時），最多大約 (`MAX_REDIRECTS` + 1) × `TIMEOUT` 秒
 * （網址多於 `CONCURRENCY` 個時再乘上輪數）；DOI 之後一個一個送（Crossref 不接同時的請求），每個再加同樣的上限。
 *
 * 只連公開網路上的主機（伺服器替使用者發請求，不能被拿來打內部服務）：
 * - 只收 `http`、`https`，port 只能是預設的 80、443，網址不能帶帳號密碼。
 * - 主機名稱要有 `.`，`localhost`、`.localhost`、`.internal`、`.local` 結尾的不連。
 * - 主機名稱解析出來的每一個位址都要是公開位址（`FILTER_FLAG_GLOBAL_RANGE`，另外擋 NAT64 前綴），
 *   有一個不是就整個不連；解析不出來也不連。連線時把位址固定成檢查過的那幾個（cURL 的 `CURLOPT_RESOLVE`），
 *   檢查完到連線之間 DNS 換了答案也不會連到別處。經過 proxy 時由 proxy 解析，這一步沒有作用。
 * - 轉址不交給 HTTP client 自動跟：每一次轉址的目的地都重新檢查一次。
 * - 回應超過 `MAX_BYTES` 就放棄。
 */
final class CitationTitleFetcher
{
    public const CONNECT_TIMEOUT = 3;

    public const TIMEOUT = 5;

    public const MAX_REDIRECTS = 3;

    public const MAX_BYTES = 2 * 1024 * 1024;

    public const CONCURRENCY = 8;

    /** 一個 arXiv API 請求最多帶幾個 id。 */
    private const ARXIV_BATCH = 50;

    private const ARXIV_API = 'https://export.arxiv.org/api/query';

    /** 不帶專案名稱與聯絡方式：通用的 client 名稱就好。 */
    private const USER_AGENT = 'Mozilla/5.0 (compatible; citation-title-fetcher/1.0)';

    /** 各種請求要的格式。 */
    private const ACCEPT = [
        'html' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.1',
        'arxiv' => 'application/atom+xml,application/xml;q=0.9',
        'doi' => 'application/vnd.citationstyles.csl+json',
    ];

    /** 新式（`2307.03172`）與舊式（`hep-th/9901001`）的 arXiv id，可以帶版本（`v2`）。 */
    private const ARXIV_PATTERN = '~^https?://(?:www\.|export\.)?arxiv\.org/(?:abs|pdf)/((?:\d{4}\.\d{4,5}|[a-z][a-z.\-]*/\d{7})(?:v\d+)?)(?:\.pdf)?/?(?:[?#].*)?$~i';

    private const DOI_PATTERN = '~^https?://(?:dx\.)?doi\.org/(10\.\d{4,9}/[^?#\s]+)(?:[?#].*)?$~i';

    /**
     * @param  (Closure(string): list<string>)|null  $resolveHost  主機名稱 => 位址；沒給就用系統的 DNS（測試換成假的）
     */
    public function __construct(private readonly ?Closure $resolveHost = null) {}

    /**
     * @param  list<string>  $urls
     * @return array<string, string> 網址 => 標題，只有抓到的
     */
    public function fetch(array $urls): array
    {
        $urls = array_values(array_unique($urls));
        if ($urls === []) {
            return [];
        }

        $jobs = [];
        $dois = [];
        $arxiv = [];
        foreach ($urls as $url) {
            if (preg_match(self::ARXIV_PATTERN, $url, $match) === 1) {
                $arxiv[$url] = self::arxivBaseId($match[1]);
            } elseif (preg_match(self::DOI_PATTERN, $url, $match) === 1) {
                $dois[] = ['kind' => 'doi', 'url' => 'https://doi.org/'.$match[1], 'for' => [$url => true]];
            } else {
                $jobs[] = ['kind' => 'html', 'url' => $url, 'for' => [$url => true]];
            }
        }
        foreach (array_chunk($arxiv, self::ARXIV_BATCH, true) as $batch) {
            $ids = array_values(array_unique($batch));
            $jobs[] = [
                'kind' => 'arxiv',
                'url' => self::ARXIV_API.'?'.http_build_query(['id_list' => implode(',', $ids), 'max_results' => count($ids)]),
                'for' => $batch,
            ];
        }

        $titles = $this->run($jobs, self::CONCURRENCY);
        // DOI 大多轉到 Crossref，它的公開 API 同時只接一個請求，同時送的會回 429：一個一個送
        foreach ($dois as $job) {
            $titles += $this->run([$job], 1);
        }

        // 不記網址與標題：只要知道抓到幾成
        Log::info('文章引文：已抓取被引用頁面的標題。', ['requested' => count($urls), 'found' => count($titles)]);

        return $titles;
    }

    /**
     * 送出請求、跟著轉址（每次重新檢查目的地），解析 200 的回應。
     *
     * @param  list<array{kind: string, url: string, for: array<string, mixed>}>  $jobs
     * @return array<string, string>
     */
    private function run(array $jobs, int $concurrency): array
    {
        $titles = [];
        for ($hop = 0; $jobs !== []; $hop++) {
            $responses = $this->send($jobs, $concurrency);
            $redirected = [];
            foreach ($jobs as $id => $job) {
                $response = $responses[$id] ?? null;
                if (! $response instanceof Response) {
                    continue;
                }
                if ($response->redirect()) {
                    $location = $response->header('Location');
                    if ($location !== '' && $hop < self::MAX_REDIRECTS) {
                        $job['url'] = (string) UriResolver::resolve(new Uri($job['url']), new Uri($location));
                        $redirected[$id] = $job;
                    }

                    continue;
                }
                // on_headers 已經擋過一次，這裡再看一次：不是每種 HTTP handler 都會呼叫它，也不是每次都有 Content-Length
                if ($response->status() === 200 && self::isTextual($response->header('Content-Type')) && strlen($response->body()) <= self::MAX_BYTES) {
                    $titles += $this->titlesFrom($job, $response);
                }
            }
            $jobs = $redirected;
        }

        return $titles;
    }

    /**
     * 送出這一輪的請求。目的地沒過檢查的不送，結果裡沒有它。
     *
     * @param  array<int, array{kind: string, url: string, for: array<string, mixed>}>  $jobs
     * @return array<array-key, Response|Throwable>
     */
    private function send(array $jobs, int $concurrency): array
    {
        $pins = [];
        foreach ($jobs as $id => $job) {
            $pin = $this->pin($job['url']);
            if ($pin !== null) {
                $pins[$id] = $pin;
            }
        }
        if ($pins === []) {
            return [];
        }

        return Http::pool(function (Pool $pool) use ($jobs, $pins) {
            foreach ($pins as $id => $pin) {
                $curl = [CURLOPT_MAXFILESIZE_LARGE => self::MAX_BYTES];
                if ($pin !== []) {
                    $curl[CURLOPT_RESOLVE] = $pin;
                }
                $pool->as((string) $id)
                    ->withUserAgent(self::USER_AGENT)
                    ->accept(self::ACCEPT[$jobs[$id]['kind']])
                    ->connectTimeout(self::CONNECT_TIMEOUT)
                    ->timeout(self::TIMEOUT)
                    ->withoutRedirecting()
                    ->withOptions([
                        'curl' => $curl,
                        // 標頭到了就先看：太大、或明顯不是要的格式（PDF、圖片）就不下載內文
                        'on_headers' => function (ResponseInterface $response) {
                            if ((int) $response->getHeaderLine('Content-Length') > self::MAX_BYTES) {
                                throw new RuntimeException('回應太大。');
                            }
                            if ($response->getStatusCode() === 200 && ! self::isTextual($response->getHeaderLine('Content-Type'))) {
                                throw new RuntimeException('回應不是文字。');
                            }
                        },
                    ])
                    ->get($jobs[$id]['url']);
            }
        }, $concurrency);
    }

    private static function isTextual(string $contentType): bool
    {
        $type = strtolower(trim(explode(';', $contentType)[0]));

        return $type === '' || str_starts_with($type, 'text/') || str_ends_with($type, '+xml') || str_ends_with($type, '+json')
            || in_array($type, ['application/xml', 'application/json'], true);
    }

    /**
     * 檢查網址能不能連，回傳連線時要固定的位址（`CURLOPT_RESOLVE` 的格式；主機本身就是 IP 時是空的），
     * 不能連是 null。規則見類別說明。
     *
     * @return list<string>|null
     */
    private function pin(string $url): ?array
    {
        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        $defaultPort = ['http' => 80, 'https' => 443][$scheme] ?? null;
        if ($defaultPort === null || (isset($parts['port']) && $parts['port'] !== $defaultPort)) {
            return null;
        }

        $host = strtolower(rtrim(trim($parts['host'], '[]'), '.'));
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::isPublic($host) ? [] : null;
        }
        if (! str_contains($host, '.') || preg_match('/(^|\.)(localhost|internal|local)$/', $host) === 1) {
            return null;
        }

        $addresses = ($this->resolveHost ?? self::lookup(...))($host);
        if ($addresses === [] || array_filter($addresses, fn (string $ip) => ! self::isPublic($ip)) !== []) {
            return null;
        }

        $list = implode(',', array_map(fn (string $ip) => str_contains($ip, ':') ? "[{$ip}]" : $ip, $addresses));

        return ["{$host}:{$defaultPort}:{$list}"];
    }

    /**
     * 系統 DNS 的 A、AAAA 紀錄，加上系統解析器（含 `/etc/hosts`）的 IPv4：兩邊的聯集都要過檢查。
     * 有些 PHP 建置（musl）沒有 `dns_get_record()`，那時只用系統解析器。
     *
     * @return list<string>
     */
    private static function lookup(string $host): array
    {
        $addresses = [];
        $records = function_exists('dns_get_record') ? @dns_get_record($host, DNS_A | DNS_AAAA) : [];
        foreach ($records ?: [] as $record) {
            $addresses[] = $record['ip'] ?? $record['ipv6'] ?? null;
        }
        foreach (@gethostbynamel($host) ?: [] as $ip) {
            $addresses[] = $ip;
        }

        return array_values(array_unique(array_filter($addresses, 'is_string')));
    }

    /** 公開位址：不是私有、保留、迴環、鏈路本地、CGNAT 這些範圍，也不是把 IPv4 包在裡面的 NAT64 位址。 */
    private static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }
        $packed = inet_pton($ip);

        // 64:ff9b::/96（RFC 6052）與 64:ff9b:1::/48（RFC 8215）
        return ! (strlen($packed) === 16 && (str_starts_with($packed, "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00") || str_starts_with($packed, "\x00\x64\xff\x9b\x00\x01")));
    }

    /**
     * @param  array{kind: string, url: string, for: array<string, mixed>}  $job
     * @return array<string, string>
     */
    private function titlesFrom(array $job, Response $response): array
    {
        if ($job['kind'] === 'arxiv') {
            $byId = self::arxivTitles($response->body());
            $titles = [];
            foreach ($job['for'] as $url => $id) {
                if (isset($byId[$id])) {
                    $titles[$url] = $byId[$id];
                }
            }

            return $titles;
        }

        $title = $job['kind'] === 'doi' ? self::doiTitle($response) : self::htmlTitle($response);

        return $title === null ? [] : array_fill_keys(array_keys($job['for']), $title);
    }

    /** arXiv id 去掉版本，`2307.03172v2` 跟 `2307.03172` 是同一篇。 */
    private static function arxivBaseId(string $id): string
    {
        return strtolower((string) preg_replace('/v\d+$/i', '', $id));
    }

    /**
     * arXiv API 的 Atom 回應：id（去掉版本）=> 標題。查不到的 id 會回一筆 id 是 `arxiv.org/api/errors` 的 entry，
     * 對不上 `abs/` 網址，自然不在裡面。
     *
     * @return array<string, string>
     */
    private static function arxivTitles(string $xml): array
    {
        try {
            $feed = new SimpleXMLElement($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } catch (Throwable) {
            return [];
        }

        $titles = [];
        foreach ($feed->children('http://www.w3.org/2005/Atom')->entry as $entry) {
            if (preg_match('~arxiv\.org/abs/(.+)$~i', (string) $entry->id, $match) !== 1) {
                continue;
            }
            $title = self::clean((string) $entry->title);
            if ($title !== null) {
                $titles[self::arxivBaseId($match[1])] = $title;
            }
        }

        return $titles;
    }

    /** CSL JSON 的 `title`（有的機構給字串清單，取第一個）。 */
    private static function doiTitle(Response $response): ?string
    {
        $title = $response->json('title');
        if (is_array($title)) {
            $title = $title[0] ?? null;
        }

        return is_string($title) ? self::clean($title) : null;
    }

    /** HTML 的 `og:title`，沒有才用第一個 `<title>`。編碼照 Content-Type 或 `<meta charset>`，不是 UTF-8 的先轉換。 */
    private static function htmlTitle(Response $response): ?string
    {
        $html = $response->body();
        $charset = self::charset($response->header('Content-Type'), $html);
        if ($charset !== 'utf-8') {
            try {
                $html = mb_convert_encoding($html, 'UTF-8', $charset);
            } catch (ValueError) {
                return null;
            }
        }

        foreach (self::metaTags($html) as $attributes) {
            $name = strtolower($attributes['property'] ?? $attributes['name'] ?? '');
            if ($name === 'og:title' && isset($attributes['content']) && ($title = self::clean($attributes['content'])) !== null) {
                return $title;
            }
        }

        if (preg_match('~<title\b[^>]*>(.*?)</title\s*>~is', $html, $match) === 1) {
            return self::clean($match[1]);
        }

        return null;
    }

    /** Content-Type 的 charset，沒有就看文件開頭的 `<meta charset>`／`http-equiv`，都沒有當成 UTF-8。 */
    private static function charset(string $contentType, string $html): string
    {
        if (preg_match('/charset\s*=\s*["\']?([\w.:\-]+)/i', $contentType, $match) === 1
            || preg_match('/<meta\b[^>]*charset\s*=\s*["\']?([\w.:\-]+)/i', substr($html, 0, 4096), $match) === 1) {
            $charset = strtolower($match[1]);

            return $charset === 'utf8' ? 'utf-8' : $charset;
        }

        return 'utf-8';
    }

    /**
     * 每個 `<meta>` 標籤的屬性（名稱轉小寫，值還沒還原實體字元）。
     *
     * @return list<array<string, string>>
     */
    private static function metaTags(string $html): array
    {
        preg_match_all('~<meta\b([^>]*)>~i', $html, $tags);
        $result = [];
        foreach ($tags[1] as $raw) {
            preg_match_all('~([a-zA-Z_:.\-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))~', $raw, $pairs, PREG_SET_ORDER);
            $attributes = [];
            foreach ($pairs as $pair) {
                $attributes[strtolower($pair[1])] ??= ($pair[2] ?? '').($pair[3] ?? '').($pair[4] ?? '');
            }
            $result[] = $attributes;
        }

        return $result;
    }

    /**
     * 拿掉標籤（CSL JSON 的標題會帶 `<i>` 這類標籤）、還原實體字元、空白收成一格、截到長度上限；
     * 不是 UTF-8 或空的是 null。先拿標籤再還原：標題本身寫的 `&lt;` 還原成 `<` 之後不會被當成標籤拿掉。
     */
    private static function clean(string $text): ?string
    {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (! mb_check_encoding($text, 'UTF-8')) {
            return null;
        }
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return $text === '' ? null : mb_substr($text, 0, ArticleCitationLinker::MAX_LENGTH);
    }
}
