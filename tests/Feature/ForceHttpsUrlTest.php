<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\InvalidStateException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * Cloud Run 轉給容器的是 http 請求；APP_URL 是 https 時，產生的網址（特別是
 * OAuth 的 redirect_uri）要是 https，否則跟 Google／LINE 後台登記的網址對不上。
 *
 * API 前面再加一層轉發（例如自己的網域轉給 run.app）時，請求的 Host 是 run.app，
 * 產生的網址仍要用 APP_URL 的主機：OAuth 導向時存在 session 的 state 與 PKCE
 * verifier 屬於瀏覽器當下連的主機，回呼網址換成另一個主機就讀不到。
 */
class ForceHttpsUrlTest extends TestCase
{
    /** 轉發後後端實際收到的 Host，跟 APP_URL 不同 */
    private const UPSTREAM_HOST = 'my-service-abc123.a.run.app';

    protected function tearDown(): void
    {
        URL::forceScheme(null);
        URL::useOrigin(null);

        parent::tearDown();
    }

    #[TestDox('APP_URL 是 https 時，OAuth 回呼網址也用 https')]
    public function test_oauth_redirect_uri_uses_https_when_app_url_is_https()
    {
        config(['app.url' => 'https://api.example.test', 'services.google.client_id' => 'test-client']);
        (new AppServiceProvider($this->app))->boot();

        // 模擬 Cloud Run：請求本身是 http
        $response = $this->get('http://api.example.test/auth/token/google/redirect');

        $response->assertRedirect();
        $this->assertStringContainsString(
            'redirect_uri='.urlencode('https://api.example.test/auth/token/google/callback'),
            $response->headers->get('Location'),
        );
    }

    #[TestDox('APP_URL 是 http 時，產生的網址維持 http')]
    public function test_urls_stay_http_when_app_url_is_http()
    {
        config(['app.url' => 'http://localhost']);
        (new AppServiceProvider($this->app))->boot();

        $this->assertStringStartsWith('http://', route('auth.token.social.callback', 'google'));
    }

    #[TestDox('請求的 Host 跟 APP_URL 不同時，$provider 的 redirect_uri 仍用 APP_URL 的主機')]
    #[DataProvider('providers')]
    public function test_oauth_redirect_uri_uses_app_url_host_when_request_host_differs(string $provider)
    {
        config([
            'app.url' => 'https://api.example.test',
            "services.{$provider}.client_id" => 'test-client',
        ]);
        (new AppServiceProvider($this->app))->boot();

        $response = $this->get('http://'.self::UPSTREAM_HOST."/auth/token/{$provider}/redirect");

        $response->assertRedirect();
        $this->assertStringContainsString(
            'redirect_uri='.urlencode("https://api.example.test/auth/token/{$provider}/callback"),
            $response->headers->get('Location'),
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function providers(): array
    {
        return ['google' => ['google'], 'line' => ['line']];
    }

    /**
     * 回呼拿授權碼換 token 時送的 redirect_uri 必須跟導向時一字不差，否則 provider 拒絕。
     */
    #[TestDox('請求的 Host 跟 APP_URL 不同時，回呼換 token 用的 redirect_uri 也用 APP_URL 的主機')]
    public function test_callback_exchanges_the_code_with_app_url_host()
    {
        config(['app.url' => 'https://api.example.test']);
        (new AppServiceProvider($this->app))->boot();

        $driver = Mockery::mock(AbstractProvider::class);
        $driver->shouldReceive('enablePKCE')->andReturnSelf();
        $driver->shouldReceive('redirectUrl')->once()->with('https://api.example.test/auth/token/google/callback')->andReturnSelf();
        $driver->shouldReceive('user')->andThrow(new InvalidStateException);
        Socialite::shouldReceive('driver')->with('google')->andReturn($driver);

        $response = $this->get('http://'.self::UPSTREAM_HOST.'/auth/token/google/callback?code=c&state=s');

        $response->assertRedirect(config('app.frontend_url').'/?auth_error=state_expired');
    }

    /**
     * 清單從路由表取，不是手寫：之後新增的 OAuth 路由也會被涵蓋到。
     */
    #[TestDox('請求的 Host 跟 APP_URL 不同時，所有 OAuth 路由的網址都用 APP_URL 的主機')]
    public function test_every_oauth_route_url_uses_app_url_host_when_request_host_differs()
    {
        config(['app.url' => 'https://api.example.test']);
        (new AppServiceProvider($this->app))->boot();
        URL::setRequest(Request::create('http://'.self::UPSTREAM_HOST.'/'));

        $names = collect(Route::getRoutes()->getRoutes())
            ->map(fn ($route) => $route->getName())
            ->filter(fn ($name) => is_string($name) && preg_match('/^auth\.(token\.)?social\./', $name) === 1)
            ->sort()
            ->values()
            ->all();

        $this->assertSame([
            'auth.social.callback',
            'auth.social.redirect',
            'auth.token.social.callback',
            'auth.token.social.redirect',
        ], $names);

        foreach ($names as $name) {
            foreach (array_keys(self::providers()) as $provider) {
                $this->assertStringStartsWith('https://api.example.test/auth/', route($name, $provider), "{$name}（{$provider}）");
            }
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function appUrlsWithExtraParts(): array
    {
        return [
            '尾端斜線' => ['https://api.example.test/', 'https://api.example.test'],
            '帶路徑' => ['https://api.example.test/some/path/', 'https://api.example.test'],
            '帶 query 與 fragment' => ['https://api.example.test/?a=1#x', 'https://api.example.test'],
            '帶帳號密碼' => ['https://user:secret@api.example.test', 'https://api.example.test'],
            '帶 port' => ['https://api.example.test:8443/', 'https://api.example.test:8443'],
        ];
    }

    #[TestDox('APP_URL 帶尾端斜線、路徑等其他部分時，只取 scheme、主機與 port（$appUrl）')]
    #[DataProvider('appUrlsWithExtraParts')]
    public function test_only_scheme_host_and_port_of_app_url_are_used(string $appUrl, string $expectedRoot)
    {
        config(['app.url' => $appUrl]);
        (new AppServiceProvider($this->app))->boot();
        URL::setRequest(Request::create('http://'.self::UPSTREAM_HOST.'/'));

        $this->assertSame($expectedRoot.'/auth/token/google/callback', route('auth.token.social.callback', 'google'));
    }

    #[TestDox('APP_URL 跟請求的 Host 相同時，網址跟只強制 https 時一字不差')]
    public function test_url_is_unchanged_when_request_host_matches_app_url()
    {
        config(['app.url' => 'https://'.self::UPSTREAM_HOST]);
        (new AppServiceProvider($this->app))->boot();

        $response = $this->get('http://'.self::UPSTREAM_HOST.'/auth/token/google/redirect');

        $this->assertStringContainsString(
            'redirect_uri='.urlencode('https://'.self::UPSTREAM_HOST.'/auth/token/google/callback'),
            $response->headers->get('Location'),
        );
    }

    #[TestDox('APP_URL 是 http 時，網址的主機跟著請求走（本機開發不受影響）')]
    public function test_http_app_url_does_not_pin_the_host()
    {
        config(['app.url' => 'http://localhost']);
        (new AppServiceProvider($this->app))->boot();
        URL::setRequest(Request::create('http://127.0.0.1:8000/'));

        $this->assertSame('http://127.0.0.1:8000/auth/token/google/callback', route('auth.token.social.callback', 'google'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function appUrlsWithoutHost(): array
    {
        return [
            '只有 scheme' => ['https://'],
            '三條斜線' => ['https:///path'],
        ];
    }

    #[TestDox('APP_URL 是 https 但取不出主機（$appUrl）時，主機跟著請求走、仍強制 https')]
    #[DataProvider('appUrlsWithoutHost')]
    public function test_app_url_without_host_falls_back_to_request_host(string $appUrl)
    {
        config(['app.url' => $appUrl]);
        (new AppServiceProvider($this->app))->boot();
        URL::setRequest(Request::create('http://'.self::UPSTREAM_HOST.'/'));

        $this->assertSame('https://'.self::UPSTREAM_HOST.'/auth/token/google/callback', route('auth.token.social.callback', 'google'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function appUrlsThatAreNotHttps(): array
    {
        return [
            '空字串' => [''],
            '少一條斜線' => ['https:/api.example.test'],
            '沒有 scheme' => ['api.example.test'],
        ];
    }

    #[TestDox('APP_URL 不是 https:// 開頭（$appUrl）時，不改主機也不強制 https')]
    #[DataProvider('appUrlsThatAreNotHttps')]
    public function test_app_url_that_is_not_https_changes_nothing(string $appUrl)
    {
        config(['app.url' => $appUrl]);
        (new AppServiceProvider($this->app))->boot();
        URL::setRequest(Request::create('http://'.self::UPSTREAM_HOST.'/'));

        $this->assertSame('http://'.self::UPSTREAM_HOST.'/auth/token/google/callback', route('auth.token.social.callback', 'google'));
    }
}
