<?php

namespace Tests\Feature;

use App\Models\Documentation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Scope;
use App\Models\Technique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * 作品有文章內容（`article_contents`）時，既有的 API 不能把內容帶出來。
 *
 * 有內容的作品就是文章，所以圖與技術的端點會把它跟專案分開（`TREATS_ARTICLES_APART`，分得對不對由
 * `ArticleStoredAsWorkTest` 檢查）；其他讀取端點的回應要跟沒有內容時一模一樣。
 *
 * 讀取端點從路由表列出來，不是手寫清單：之後新增的 GET 端點會自動掃到。專門輸出文章內容的端點上線時，
 * 在 SKIPPED 寫明理由。
 */
class ImplementationArticleContentTest extends TestCase
{
    use RefreshDatabase;

    private const MARKER = 'article-content-marker';

    /** 不掃的 GET 路由與理由。 */
    private const SKIPPED = [
        'api/article-sources' => '會去讀 GitHub，內容來自文章來源 repo，不讀作品',
        'api/user' => '只回登入者自己的資料',
        'api/articles' => '專門輸出文章內容的端點，由 ArticleReadTest 測',
        'api/articles/{article}' => '同上',
    ];

    /** 看作品是不是文章的 GET 路由：加上內容後，回應本來就該變。 */
    private const TREATS_ARTICLES_APART = [
        'api/graph',
        'api/techniques',
        'api/techniques/{technique}',
        'api/techniques/{technique}/links',
        'api/techniques/{technique}/merge-preview',
    ];

    private Implementation $implementation;

    private Documentation $documentation;

    private Technique $technique;

    private Relation $relation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->implementation = Implementation::factory()->create();
        $this->documentation = Documentation::factory()->create(['status' => Documentation::STATUS_PUBLISHED]);
        $this->technique = Technique::factory()->create();
        $this->relation = Relation::factory()->create();
        $this->implementation->techniques()->attach($this->technique, ['relation_id' => $this->relation->id]);
        $this->implementation->documentations()->attach($this->documentation, ['relation_id' => $this->relation->id]);
    }

    private function addContent(): void
    {
        $this->implementation->articleContent()->create(['body' => '  '.self::MARKER])
            ->forceFill(['source_repo' => self::MARKER, 'source_key' => self::MARKER, 'source_path' => self::MARKER])->save();
    }

    /** @return array<string, array<string, string>> 路由 => 網址 => 回應內容 */
    private function readEverything(): array
    {
        $ids = [
            '{implementation}' => $this->implementation->id,
            '{documentation}' => $this->documentation->id,
            '{technique}' => $this->technique->id,
            '{relation}' => $this->relation->id,
            '{scope}' => $this->implementation->type,
        ];
        $queries = [
            'api/implementations' => ['', "?type={$this->implementation->type}"],
            'api/graph/path' => ["?start=technique-{$this->technique->id}&end=implementation-{$this->implementation->id}"],
            'api/techniques/{technique}/merge-preview' => ['?replaced_by_id='.Technique::where('id', '!=', $this->technique->id)->value('id')],
        ];

        $responses = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/') || ! in_array('GET', $route->methods(), true) || isset(self::SKIPPED[$uri])) {
                continue;
            }
            foreach ($queries[$uri] ?? [''] as $query) {
                $url = '/'.strtr($uri, $ids).$query;
                $this->assertStringNotContainsString('{', $url, "{$uri} 有還沒準備 id 的路由參數");
                $response = $this->getJson($url);
                // 需要登入的路由，訪客得到 401；其餘都要真的讀到資料，不然比對只是空轉
                $this->assertContains($response->getStatusCode(), $this->isAuthenticated() ? [200] : [200, 401], $url);
                $responses[$uri][$url] = $response->getContent();
            }
        }

        return $responses;
    }

    /** @return iterable<string, array{bool}> */
    public static function viewers(): iterable
    {
        yield '訪客' => [false];
        yield '登入' => [true];
    }

    #[DataProvider('viewers')]
    #[TestDox('作品加上文章內容後，讀取端點都不帶出內容，不分文章與專案的端點一字不差')]
    public function test_read_endpoints_never_return_the_content(bool $signedIn): void
    {
        // 加上文章內容會更新作品的 updated_at；時間固定，前後比對才只看內容
        $this->freezeSecond();
        $this->implementation->touch();
        Technique::factory()->create();
        if ($signedIn) {
            $this->actingAsOwner();
        }

        $before = $this->readEverything();
        $this->assertArrayHasKey('api/implementations', $before);
        $this->assertArrayHasKey('api/implementations/{implementation}', $before);
        $this->assertStringContainsString((string) $this->implementation->title, (string) json_encode(json_decode($before['api/implementations']['/api/implementations'], true), JSON_UNESCAPED_UNICODE));

        $this->addContent();
        $after = $this->readEverything();

        $this->assertStringNotContainsString(self::MARKER, implode('', array_merge(...array_values($after))));
        foreach (self::TREATS_ARTICLES_APART as $uri) {
            // 訪客讀不到的兩條（links、merge-preview）前後都是 401，沒有變是對的
            $signedIn || ! str_contains($uri, '}/') ? $this->assertNotSame($before[$uri], $after[$uri], $uri) : null;
            unset($before[$uri], $after[$uri]);
        }
        $this->assertSame($before, $after);
    }

    #[TestDox('文章不能從作品的端點修改：回 409，文章內容不變，回應也不帶內容')]
    public function test_writing_an_implementation_neither_changes_nor_returns_the_content(): void
    {
        $this->actingAsOwner();
        $this->addContent();

        $this->putJson("/api/implementations/{$this->implementation->id}", [
            'type' => Scope::factory()->create()->id,
            'title' => '新標題',
            'body' => '蓋掉',
            'article_content' => ['body' => '蓋掉'],
        ])->assertConflict()->assertDontSee(self::MARKER)->assertJsonMissingPath('data');

        $this->assertSame('  '.self::MARKER, $this->implementation->articleContent()->value('body'));
    }
}
