<?php

namespace Tests\Feature;

use App\Models\Documentation;
use App\Models\Relation;
use App\Models\Technique;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * 分頁回應裡的連結（first_page_url、next_page_url、links[].url、path）是回給用戶端的網址。
 *
 * Laravel 預設用 $request->url() 產生，那個取的是請求本身的 scheme 與主機，不受
 * URL::useOrigin 影響。API 前面再加一層轉發時，容器收到的 Host 是 run.app，連結
 * 就會把用戶端導回 run.app，所以分頁的根網址要跟 route()／url() 一樣依 APP_URL 決定。
 */
class PaginationUrlTest extends TestCase
{
    use RefreshDatabase;

    /** 轉發後後端實際收到的 Host，跟 APP_URL 不同 */
    private const UPSTREAM_HOST = 'my-service-abc123.a.run.app';

    protected function tearDown(): void
    {
        URL::forceScheme(null);
        URL::useOrigin(null);

        parent::tearDown();
    }

    /**
     * 用 /api/relations/{id}/edges 這個分頁端點，造 3 頁（每頁 10 筆）的資料。
     */
    private function relationWithThreePages(): Relation
    {
        $relation = Relation::factory()->create();
        $documentation = Documentation::factory()->create();

        collect(range(1, 25))->each(fn () => $documentation->techniques()
            ->attach(Technique::factory()->create()->id, ['relation_id' => $relation->id]));

        return $relation;
    }

    /**
     * 回應裡所有分頁連結，含 links 陣列裡的（上一頁／下一頁／頁碼）。
     *
     * @param  array<string, mixed>  $body
     * @return list<string>
     */
    private function paginationUrls(array $body): array
    {
        $urls = array_filter([
            $body['path'],
            $body['first_page_url'],
            $body['last_page_url'],
            $body['next_page_url'],
            $body['prev_page_url'],
            ...array_column($body['links'], 'url'),
        ]);

        $this->assertNotEmpty($urls);

        return array_values($urls);
    }

    #[TestDox('請求的 Host 跟 APP_URL 不同時，分頁連結用 APP_URL 的 https 與主機，且保留查詢字串')]
    public function test_pagination_links_use_app_url_origin_when_request_host_differs()
    {
        $relation = $this->relationWithThreePages();
        config(['app.url' => 'https://api.example.test']);
        (new AppServiceProvider($this->app))->boot();

        $body = $this->getJson('http://'.self::UPSTREAM_HOST."/api/relations/{$relation->id}/edges?per_page=10&page=2")
            ->assertOk()->json();

        $base = "https://api.example.test/api/relations/{$relation->id}/edges";
        $this->assertSame($base, $body['path']);

        foreach ($this->paginationUrls($body) as $url) {
            $this->assertStringStartsWith($base, $url, '分頁連結的 scheme 與主機要用 APP_URL 的。');
            $this->assertStringNotContainsString(self::UPSTREAM_HOST, $url);
        }

        // 既有行為：連結只帶 page（RelationEdgeQuery 沒呼叫 withQueryString），path 不含查詢字串
        $this->assertSame("{$base}?page=3", $body['next_page_url']);
        $this->assertSame("{$base}?page=1", $body['prev_page_url']);
    }

    #[TestDox('APP_URL 是 https 且跟請求主機相同時，分頁連結主機不變，scheme 也是 https（Cloud Run 轉進來的是 http 請求）')]
    public function test_pagination_links_unchanged_when_request_host_matches_https_app_url()
    {
        $relation = $this->relationWithThreePages();
        config(['app.url' => 'https://api.example.test']);
        (new AppServiceProvider($this->app))->boot();

        $body = $this->getJson("http://api.example.test/api/relations/{$relation->id}/edges?per_page=10")
            ->assertOk()->json();

        $base = "https://api.example.test/api/relations/{$relation->id}/edges";
        $this->assertSame("{$base}?page=2", $body['next_page_url']);
        $this->assertSame("{$base}?page=1", $body['first_page_url']);
    }

    #[TestDox('APP_URL 是 http（本機）時，分頁連結照舊跟著請求走')]
    public function test_pagination_links_follow_the_request_when_app_url_is_http()
    {
        $relation = $this->relationWithThreePages();
        config(['app.url' => 'http://localhost']);
        (new AppServiceProvider($this->app))->boot();

        $body = $this->getJson("http://localhost/api/relations/{$relation->id}/edges?per_page=10")
            ->assertOk()->json();

        $this->assertSame("http://localhost/api/relations/{$relation->id}/edges?page=2", $body['next_page_url']);

        // APP_URL 不是 https 就不改產生網址的規則：請求打到別的主機，連結也跟著那個主機
        $other = $this->getJson('http://'.self::UPSTREAM_HOST."/api/relations/{$relation->id}/edges?per_page=10")
            ->assertOk()->json();

        $this->assertSame('http://'.self::UPSTREAM_HOST."/api/relations/{$relation->id}/edges?page=2", $other['next_page_url']);
    }
}
