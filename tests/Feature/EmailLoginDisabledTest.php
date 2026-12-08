<?php

namespace Tests\Feature;

use App\Http\Middleware\DisableEmailLogin;
use App\Http\RefreshTokenCookie;
use App\Models\OauthIdentity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/**
 * email＋密碼登入停用（DisableEmailLogin，路由別名 email-login.disabled）。
 *
 * - 兩支 email 登入（`POST /api/auth/login`、`POST /auth/login`）一律 404，跟路由不存在時
 *   丟同一種例外、回同一份內容，帳密正確也一樣；連打也拿不到 429。
 * - Google／LINE OAuth 登入（token 模式與 session 模式）跟兩種登出照常。
 *
 * 這裡刻意不用 BypassesDisabledEmailLogin：要測的就是路由層實際的行為。
 */
class EmailLoginDisabledTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct-password';

    /**
     * 同 RefreshTokenCookieTest::send：直接帶不加密的 refresh cookie，每次請求前清掉 guard。
     *
     * @param  array<string, string>  $cookies
     * @param  array<string, string>  $headers
     */
    private function send(string $method, string $uri, array $cookies = [], array $headers = [], array $body = []): TestResponse
    {
        Auth::forgetGuards();

        $headers = array_merge([
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'Origin' => config('app.frontend_url'),
        ], $headers);

        return $this->call($method, $uri, [], $cookies, [], $this->transformHeadersToServerVars($headers), $body ? json_encode($body) : null);
    }

    private function createUser(): User
    {
        return User::factory()->create([
            'email' => 'owner@example.com',
            'password' => self::PASSWORD,
        ]);
    }

    private function refreshCookie(TestResponse $response): ?Cookie
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === RefreshTokenCookie::NAME) {
                return $cookie;
            }
        }

        return null;
    }

    public static function emailLoginRoutesProvider(): array
    {
        return [
            'token 模式 POST /api/auth/login' => ['/api/auth/login', '/api/auth/no-such-route'],
            'session 模式 POST /auth/login' => ['/auth/login', '/auth/no-such-route'],
        ];
    }

    #[DataProvider('emailLoginRoutesProvider')]
    #[TestDox('email 登入帳密正確也回 404，不發 token、不建立登入狀態')]
    public function test_email_login_is_not_found_even_with_correct_credentials(string $uri)
    {
        $this->createUser();

        $response = $this->send('POST', $uri, body: ['email' => 'owner@example.com', 'password' => self::PASSWORD]);

        $response->assertNotFound();
        $this->assertArrayNotHasKey('token', $response->json());
        $this->assertNull($this->refreshCookie($response));
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertDatabaseCount('personal_refresh_tokens', 0);
        $this->assertGuest('web');
    }

    /**
     * 從外面看跟路由不存在一樣：同一種例外、同一句訊息，JSON 內容只差在路徑。
     */
    #[DataProvider('emailLoginRoutesProvider')]
    #[TestDox('email 登入的 404 跟路由不存在時一模一樣')]
    public function test_email_login_looks_exactly_like_a_missing_route(string $uri, string $missingUri)
    {
        // 照正式環境比：APP_DEBUG 開著時回應會多帶 stack trace，丟出的位置本來就不同
        config(['app.debug' => false]);

        $blocked = $this->send('POST', $uri, body: ['email' => 'owner@example.com', 'password' => 'x']);
        $missing = $this->send('POST', $missingUri, body: ['email' => 'owner@example.com', 'password' => 'x']);

        $missing->assertNotFound();
        $blocked->assertNotFound();
        $this->assertSame($missing->headers->get('Content-Type'), $blocked->headers->get('Content-Type'));

        $expected = json_decode(str_replace(
            ltrim($missingUri, '/'),
            ltrim($uri, '/'),
            (string) $missing->getContent(),
        ), true);
        $this->assertSame($expected, $blocked->json());
        $this->assertSame('The route '.ltrim($uri, '/').' could not be found.', $blocked->json('message'));

        // 例外本身也一樣（withoutExceptionHandling 會把 404 包起來再丟，原本的在最裡層）
        $this->withoutExceptionHandling();
        foreach ([$uri, $missingUri] as $target) {
            try {
                $this->send('POST', $target, body: ['email' => 'owner@example.com', 'password' => 'x']);
                $this->fail("{$target} 應該丟 NotFoundHttpException。");
            } catch (NotFoundHttpException $e) {
                $original = $e;
                while ($original->getPrevious() !== null) {
                    $original = $original->getPrevious();
                }
                $this->assertInstanceOf(NotFoundHttpException::class, $original, $target);
                $this->assertSame(NotFoundHttpException::class, $original::class, $target);
                $this->assertSame('The route '.ltrim($target, '/').' could not be found.', $original->getMessage());
            }
        }
    }

    /**
     * 擋在 throttle 前面：login limiter 是每分鐘 5 次，整組 api 是 60 次，打 61 次都還是 404。
     * 如果 throttle 先跑，第 6 次就會是 429。
     */
    #[DataProvider('emailLoginRoutesProvider')]
    #[TestDox('連打 email 登入拿到的都是 404，不是 429')]
    public function test_repeated_email_login_attempts_never_hit_the_rate_limit(string $uri)
    {
        for ($i = 1; $i <= 61; $i++) {
            $status = $this->send('POST', $uri, body: ['email' => 'nobody@example.com', 'password' => 'wrong'])->getStatusCode();
            $this->assertSame(404, $status, "第 {$i} 次應該是 404。");
        }

        // 也沒有吃掉一般 API 的額度
        $this->getJson('/api/scopes')->assertOk();
    }

    #[TestDox('兩支 email 登入都掛著停用的 middleware，而且排在 throttle 與 session 之前')]
    public function test_disable_middleware_runs_before_throttle_and_session_on_both_routes()
    {
        $router = app('router');

        foreach (['api.auth.login', 'auth.login'] as $name) {
            $route = $router->getRoutes()->getByName($name);
            $this->assertNotNull($route, "{$name} 路由要保留（只擋不刪）。");

            $middleware = $router->gatherRouteMiddleware($route);
            $position = array_search(DisableEmailLogin::class, $middleware, true);
            $this->assertNotFalse($position, "{$name} 沒有掛 email-login.disabled。");

            foreach ($middleware as $index => $other) {
                if (str_starts_with($other, 'Illuminate\\Routing\\Middleware\\ThrottleRequests')
                    || str_starts_with($other, 'Illuminate\\Session\\')
                    || str_starts_with($other, 'Illuminate\\Foundation\\Http\\Middleware\\PreventRequestForgery')) {
                    $this->assertGreaterThan($position, $index, "{$name}：{$other} 跑在 DisableEmailLogin 之前。");
                }
            }
        }
    }

    #[TestDox('只有兩支 email 登入掛著停用的 middleware')]
    public function test_only_the_two_email_login_routes_are_disabled()
    {
        $disabled = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($route) => in_array('email-login.disabled', $route->gatherMiddleware(), true))
            ->map(fn ($route) => $route->getName())
            ->sort()
            ->values()
            ->all();

        $this->assertSame(['api.auth.login', 'auth.login'], $disabled);
    }

    #[TestDox('token 模式的 OAuth 登入照常：回呼、換正式 token、refresh、登出')]
    public function test_token_mode_oauth_login_and_logout_still_work()
    {
        $user = User::factory()->create();
        $identity = OauthIdentity::factory()->create([
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_user_id' => 'google-123',
        ]);
        Socialite::fake('google', SocialiteUser::fake([
            'id' => $identity->provider_user_id,
            'email' => $identity->provider_email,
            'name' => $user->name,
        ]));

        $location = (string) $this->get('/auth/token/google/callback')->headers->get('Location');
        $this->assertStringStartsWith(config('app.frontend_url').'/auth/callback#', $location);
        parse_str((string) parse_url($location, PHP_URL_FRAGMENT), $fragment);
        $this->assertNotEmpty($fragment['token'] ?? null);

        $session = $this->send('POST', '/api/auth/session', headers: ['Authorization' => 'Bearer '.$fragment['token']]);
        $session->assertOk()->assertJsonPath('data.id', $user->id);
        $cookie = $this->refreshCookie($session);
        $this->assertNotNull($cookie);

        $refresh = $this->send('POST', '/api/auth/refresh', [RefreshTokenCookie::NAME => $cookie->getValue()]);
        $refresh->assertOk();
        $accessToken = $refresh->json('token');
        $this->send('GET', '/api/user', headers: ['Authorization' => "Bearer {$accessToken}"])->assertOk();

        $this->send('POST', '/api/auth/logout', [RefreshTokenCookie::NAME => $this->refreshCookie($refresh)->getValue()], ['Authorization' => "Bearer {$accessToken}"])
            ->assertOk();
        $this->send('GET', '/api/user', headers: ['Authorization' => "Bearer {$accessToken}"])->assertUnauthorized();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    #[TestDox('session 模式的 OAuth 登入與登出照常')]
    public function test_session_mode_oauth_login_and_logout_still_work()
    {
        $user = User::factory()->create();
        $identity = OauthIdentity::factory()->create([
            'user_id' => $user->id,
            'provider' => 'google',
            'provider_user_id' => 'google-123',
        ]);
        Socialite::fake('google', SocialiteUser::fake([
            'id' => $identity->provider_user_id,
            'email' => $identity->provider_email,
            'name' => $user->name,
        ]));

        $this->get('/auth/google/callback')->assertRedirect('/');
        $this->assertAuthenticatedAs($user);

        $this->postJson('/auth/logout')->assertOk();
        $this->assertGuest('web');
    }
}
