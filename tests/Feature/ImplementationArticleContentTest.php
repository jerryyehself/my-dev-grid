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
 * 作品有文章內容（`article_contents`）時，既有的 API 不能把內容帶出來，回應要跟沒有內容時一模一樣。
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

    /** @return array<string, string> 網址 => 回應內容 */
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
                $responses[$url] = $response->getContent();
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
    #[TestDox('作品加上文章內容前後，每個讀取端點的回應都一模一樣')]
    public function test_read_endpoints_are_identical_with_and_without_content(bool $signedIn): void
    {
        Technique::factory()->create();
        if ($signedIn) {
            $this->actingAsOwner();
        }

        $before = $this->readEverything();
        $this->assertArrayHasKey('/api/implementations', $before);
        $this->assertArrayHasKey("/api/implementations/{$this->implementation->id}", $before);
        $this->assertStringContainsString((string) $this->implementation->title, (string) json_encode(json_decode($before['/api/implementations'], true), JSON_UNESCAPED_UNICODE));

        $this->addContent();
        $after = $this->readEverything();

        $this->assertSame($before, $after);
        $this->assertStringNotContainsString(self::MARKER, implode('', $after));
    }

    #[TestDox('修改作品時送 body 或 article_content 都不會寫進文章內容，回應也不帶內容')]
    public function test_writing_an_implementation_neither_changes_nor_returns_the_content(): void
    {
        $this->actingAsOwner();
        $this->addContent();

        $this->putJson("/api/implementations/{$this->implementation->id}", [
            'type' => Scope::factory()->create()->id,
            'title' => '新標題',
            'body' => '蓋掉',
            'article_content' => ['body' => '蓋掉'],
        ])->assertOk()->assertJsonPath('data.title', '新標題')->assertDontSee(self::MARKER)->assertJsonMissingPath('data.article_content');

        $this->assertSame('  '.self::MARKER, $this->implementation->articleContent()->value('body'));
    }
}
