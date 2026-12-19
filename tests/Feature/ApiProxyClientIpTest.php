<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * API 前面加一層 Cloudflare Worker 轉發時，連到 Cloud Run 的是 Cloudflare，
 * X-Forwarded-For 最右邊會是 Cloudflare 的 IP。設定了共享密鑰、請求帶的密鑰
 * 相符時，rate limit 改用 Worker 填的用戶端 IP；其他情況維持取最右邊。
 */
class ApiProxyClientIpTest extends TestCase
{
    use RefreshDatabase;

    /** 測試用的密鑰，長度剛好是下限 */
    private const SECRET = 'test-proxy-secret-0123456789abcd';

    /** Google 前端附加在 X-Forwarded-For 最右邊的連線端（走 Worker 時是 Cloudflare） */
    private const EDGE_IP = '198.51.100.7';

    /** Worker 從 CF-Connecting-IP 取得、填進標頭的真實用戶端 IP */
    private const CLIENT_IP = '203.0.113.42';

    /**
     * @param  array<string, string>  $headers
     */
    private function requestWith(array $headers): Request
    {
        $server = [];

        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return Request::create('/api/scopes', 'GET', server: $server);
    }

    /**
     * Worker 轉發過來的請求長的樣子：X-Forwarded-For 最右邊是 Cloudflare。
     *
     * @return array<string, string>
     */
    private function proxiedHeaders(string $secret = self::SECRET, string $clientIp = self::CLIENT_IP): array
    {
        return [
            'X-Forwarded-For' => self::CLIENT_IP.', '.self::EDGE_IP,
            AppServiceProvider::PROXY_SECRET_HEADER => $secret,
            AppServiceProvider::PROXY_CLIENT_IP_HEADER => $clientIp,
        ];
    }

    #[TestDox('沒設定密鑰時，帶了轉發層標頭也照舊取 X-Forwarded-For 最右邊')]
    public function test_without_configured_secret_the_proxy_headers_are_ignored()
    {
        config(['services.api_proxy.secret' => null]);

        $this->assertSame(self::EDGE_IP, AppServiceProvider::clientIp($this->requestWith($this->proxiedHeaders())));
    }

    #[TestDox('密鑰不符時照舊取 X-Forwarded-For 最右邊')]
    public function test_mismatched_secret_falls_back_to_the_rightmost_forwarded_ip()
    {
        config(['services.api_proxy.secret' => self::SECRET]);

        $this->assertSame(
            self::EDGE_IP,
            AppServiceProvider::clientIp($this->requestWith($this->proxiedHeaders('wrong-secret-0123456789abcdefghij'))),
        );
    }

    #[TestDox('密鑰相符、IP 合法時，用轉發層填的用戶端 IP')]
    public function test_matching_secret_with_valid_ip_uses_the_proxy_client_ip()
    {
        config(['services.api_proxy.secret' => self::SECRET]);

        $this->assertSame(self::CLIENT_IP, AppServiceProvider::clientIp($this->requestWith($this->proxiedHeaders())));
    }

    #[TestDox('密鑰相符、IP 是 IPv6 時也採用')]
    public function test_matching_secret_accepts_ipv6_client_ip()
    {
        config(['services.api_proxy.secret' => self::SECRET]);

        $this->assertSame(
            '2001:db8::42',
            AppServiceProvider::clientIp($this->requestWith($this->proxiedHeaders(clientIp: '2001:db8::42'))),
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidClientIps(): array
    {
        return [
            '不是 IP' => ['not-an-ip'],
            '空字串' => [''],
            '超出範圍' => ['999.1.1.1'],
            '兩個 IP 用逗號串起來' => ['203.0.113.42, 198.51.100.1'],
            'IP 帶 port' => ['203.0.113.42:443'],
        ];
    }

    #[DataProvider('invalidClientIps')]
    #[TestDox('密鑰相符但用戶端 IP 標頭不合法（$ip）時，照舊取 X-Forwarded-For 最右邊')]
    public function test_matching_secret_with_invalid_ip_falls_back(string $ip)
    {
        config(['services.api_proxy.secret' => self::SECRET]);

        $this->assertSame(
            self::EDGE_IP,
            AppServiceProvider::clientIp($this->requestWith($this->proxiedHeaders(clientIp: $ip))),
        );
    }

    #[TestDox('密鑰相符但沒有用戶端 IP 標頭時，照舊取 X-Forwarded-For 最右邊')]
    public function test_matching_secret_without_client_ip_header_falls_back()
    {
        config(['services.api_proxy.secret' => self::SECRET]);

        $headers = $this->proxiedHeaders();
        unset($headers[AppServiceProvider::PROXY_CLIENT_IP_HEADER]);

        $this->assertSame(self::EDGE_IP, AppServiceProvider::clientIp($this->requestWith($headers)));
    }

    /**
     * 跟正確密鑰只差一點的值：不能因為前綴相同或大小寫不同就通過。
     *
     * @return array<string, array{0: string|null}>
     */
    public static function nearMissSecrets(): array
    {
        return [
            '沒帶密鑰標頭' => [null],
            '空字串' => [''],
            '少最後一個字' => [substr(self::SECRET, 0, -1)],
            '多一個字' => [self::SECRET.'x'],
            '大小寫不同' => [strtoupper(self::SECRET)],
            '前後多空白' => [' '.self::SECRET.' '],
        ];
    }

    #[DataProvider('nearMissSecrets')]
    #[TestDox('密鑰只差一點（$given）也不採用轉發層的 IP')]
    public function test_near_miss_secret_is_rejected(?string $given)
    {
        config(['services.api_proxy.secret' => self::SECRET]);

        $headers = $this->proxiedHeaders();

        if ($given === null) {
            unset($headers[AppServiceProvider::PROXY_SECRET_HEADER]);
        } else {
            $headers[AppServiceProvider::PROXY_SECRET_HEADER] = $given;
        }

        $this->assertSame(self::EDGE_IP, AppServiceProvider::clientIp($this->requestWith($headers)));
    }

    /**
     * 設定值本身不能用的情況：太短可能被猜中；env() 會把 "true" 轉成 bool。
     *
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function unusableConfiguredSecrets(): array
    {
        return [
            '短於 32 字元' => ['short-secret', 'short-secret'],
            '空字串' => ['', ''],
            'env() 轉出來的 true' => [true, '1'],
        ];
    }

    #[DataProvider('unusableConfiguredSecrets')]
    #[TestDox('設定的密鑰不能用時，就算請求帶相同的值也不採用')]
    public function test_unusable_configured_secret_counts_as_not_configured(mixed $configured, string $given)
    {
        config(['services.api_proxy.secret' => $configured]);

        $this->assertSame(
            self::EDGE_IP,
            AppServiceProvider::clientIp($this->requestWith($this->proxiedHeaders($given))),
        );
    }

    #[TestDox('經過 Worker 時，不同用戶端各用各的 rate limit 桶子')]
    public function test_rate_limit_buckets_follow_the_proxy_client_ip()
    {
        config(['services.api_proxy.secret' => self::SECRET]);

        // 60 次是 'api' limiter 的上限；全部從同一個 Cloudflare IP 進來
        for ($i = 1; $i <= 60; $i++) {
            $this->getJson('/api/scopes', $this->proxiedHeaders())->assertOk();
        }

        $this->getJson('/api/scopes', $this->proxiedHeaders())->assertStatus(429);

        // 另一個用戶端經同一個 Cloudflare IP 進來，不受前一個人的影響
        $this->getJson('/api/scopes', $this->proxiedHeaders(clientIp: '203.0.113.99'))->assertOk();
    }

    #[TestDox('直接打 run.app、偽造轉發層標頭換 IP，也拿不到新的桶子')]
    public function test_forged_proxy_headers_cannot_change_the_rate_limit_key()
    {
        config(['services.api_proxy.secret' => self::SECRET]);

        // 直連的人：Google 前端把他的真實 IP 附加在最右邊；他每次換一個偽造的用戶端 IP
        for ($i = 1; $i <= 60; $i++) {
            $this->getJson('/api/scopes', [
                'X-Forwarded-For' => '192.0.2.'.$i.', '.self::CLIENT_IP,
                AppServiceProvider::PROXY_SECRET_HEADER => 'guessed-secret-0123456789abcdefg',
                AppServiceProvider::PROXY_CLIENT_IP_HEADER => '192.0.2.'.$i,
            ])->assertOk();
        }

        $this->getJson('/api/scopes', [
            'X-Forwarded-For' => '192.0.2.200, '.self::CLIENT_IP,
            AppServiceProvider::PROXY_SECRET_HEADER => 'guessed-secret-0123456789abcdefg',
            AppServiceProvider::PROXY_CLIENT_IP_HEADER => '192.0.2.200',
        ])->assertStatus(429);
    }
}
