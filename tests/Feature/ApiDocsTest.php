<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * API 文件（Scramble，D-118）：`/docs/api` 是文件頁、`/docs/api.json` 是 OpenAPI 文件，
 * 只在本機開發環境（APP_ENV=local）提供，其他環境由 RestrictedDocsAccess 擋成 403
 * （config/scramble.php）。驗證文件內容的測試先把環境切成 local。
 */
class ApiDocsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // phpunit.xml 的 APP_ENV 是 testing；RestrictedDocsAccess 看的是 app()->environment()
        $this->app['env'] = 'local';
    }

    private function document(): array
    {
        return $this->getJson('/docs/api.json')->assertOk()->json();
    }

    /**
     * 正式環境不提供文件：這兩個路由每次請求都會重新分析程式碼，也會列出完整的路由清單。
     * 登入也一樣擋——RestrictedDocsAccess 在非 local 環境會查 `viewApiDocs` gate，
     * 這個專案沒有定義它，所以沒有人能通過。
     */
    #[DataProvider('nonLocalEnvironmentsProvider')]
    #[TestDox('非 local 環境請求 API 文件回 403')]
    public function test_docs_are_forbidden_outside_local(string $environment)
    {
        $this->app['env'] = $environment;

        $this->get('/docs/api')->assertForbidden();
        $this->getJson('/docs/api.json')->assertForbidden();

        $this->actingAs(User::factory()->create());

        $this->get('/docs/api')->assertForbidden();
        $this->getJson('/docs/api.json')->assertForbidden();
    }

    public static function nonLocalEnvironmentsProvider(): array
    {
        return [
            'production' => ['production'],
            'testing' => ['testing'],
        ];
    }

    #[TestDox('local 環境的 API 文件頁不需登入即可瀏覽')]
    public function test_docs_page_is_public_in_local()
    {
        $this->get('/docs/api')
            ->assertOk()
            ->assertSee('<title>IN / ARCHIVE API</title>', false)
            // 文件頁把 OpenAPI 文件直接嵌在頁面裡交給 Stoplight Elements 渲染
            ->assertSee('<elements-api', false)
            ->assertSee('apiDescriptionDocument', false);
    }

    #[TestDox('OpenAPI 文件列出所有主要端點')]
    public function test_document_lists_the_main_endpoints()
    {
        $paths = $this->document()['paths'];

        foreach ([
            '/scopes', '/scopes/{scope}',
            '/relations', '/relations/{relation}', '/relations/{relation}/edges',
            '/documentations', '/documentations/{documentation}',
            '/techniques', '/techniques/{technique}',
            '/techniques/{technique}/links', '/techniques/{technique}/merge-preview',
            '/techniques/{technique}/broader/{broader}', '/techniques/{technique}/related/{related}',
            '/implementations', '/implementations/{implementation}',
            '/graph', '/graph/path',
            '/user', '/auth/logout', '/auth/refresh', '/auth/session',
            '/article-sources', '/article-sources/import',
            '/articles', '/articles/{article}',
        ] as $path) {
            $this->assertArrayHasKey($path, $paths, "{$path} 應該在 OpenAPI 文件裡。");
        }
    }

    /**
     * email＋密碼登入已停用（email-login.disabled 一律回 404，見 DisableEmailLogin），
     * 打了也只會拿到 404 的端點不列進文件。從路由表找出所有掛著這個別名的 `api/` 路由，
     * 之後再有路由掛上它、卻忘了排除，這裡會失敗。
     */
    #[TestDox('OpenAPI 文件不含已停用的 email 登入')]
    public function test_document_excludes_disabled_email_login()
    {
        $disabled = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'api/')
                && in_array('email-login.disabled', $route->gatherMiddleware(), true))
            ->map(fn ($route) => '/'.substr($route->uri(), strlen('api/')))
            ->values()
            ->all();

        // 確認真的找到了，不是因為路由改名或別名改掉而空跑
        $this->assertSame(['/auth/login'], $disabled);

        $paths = $this->document()['paths'];
        foreach ($disabled as $path) {
            $this->assertArrayNotHasKey($path, $paths, "{$path} 已停用，不該出現在 OpenAPI 文件裡。");
        }

        // 文件說明與 bearer token 的說明也不再提到它
        $document = json_encode($this->document(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString('/auth/login', $document);
    }

    /**
     * OAuth 跳轉端點（routes/web.php 的 /auth/{provider}/*、/auth/token/{provider}/*）
     * 是瀏覽器導向，不是 API，不列進文件。
     */
    #[TestDox('OpenAPI 文件不含 OAuth 導向與網頁路由')]
    public function test_document_excludes_oauth_redirects_and_web_routes()
    {
        $paths = array_keys($this->document()['paths']);

        foreach ($paths as $path) {
            $this->assertStringNotContainsString('{provider}', $path);
        }
    }

    #[TestDox('手寫的圖回應在文件中有欄位說明')]
    public function test_hand_built_graph_response_is_described()
    {
        $schema = $this->document()['paths']['/graph']['get']['responses']['200']['content']['application/json']['schema'];

        $this->assertSame(['nodes', 'edges', 'layout'], array_keys($schema['properties']));
        $node = $schema['properties']['nodes']['items'];
        $this->assertSame(['id', 'type', 'label', 'created_at', 'added_at', 'updated_at', 'subtype', 'url', 'active', 'deprecated', 'replaced_by', 'x', 'y'], array_keys($node['properties']));
        $this->assertSame(
            ['source', 'target', 'predicate', 'label', 'relation_id', 'added_at', 'stale', 'predicate_deprecated', 'predicate_replaced_by'],
            array_keys($schema['properties']['edges']['items']['properties'])
        );
    }

    #[TestDox('技術之間上下位與相關的回應在文件中有欄位說明')]
    public function test_hand_built_semantic_relation_responses_are_described()
    {
        $paths = $this->document()['paths'];

        foreach ([
            ['/techniques/{technique}/broader/{broader}', 'put', '200'],
            ['/techniques/{technique}/broader/{broader}', 'put', '201'],
            ['/techniques/{technique}/broader/{broader}', 'delete', '200'],
            ['/techniques/{technique}/related/{related}', 'put', '200'],
            ['/techniques/{technique}/related/{related}', 'put', '201'],
            ['/techniques/{technique}/related/{related}', 'delete', '200'],
        ] as [$path, $method, $status]) {
            $schema = $paths[$path][$method]['responses'][$status]['content']['application/json']['schema'];
            $this->assertSame(['id', 'broader', 'narrower', 'related'], array_keys($schema['properties']['data']['properties']), "{$method} {$path}");
        }
        $this->assertArrayHasKey('404', $paths['/techniques/{technique}/broader/{broader}']['delete']['responses']);
        $this->assertArrayHasKey('422', $paths['/techniques/{technique}/broader/{broader}']['put']['responses']);
    }

    #[TestDox('技術的連結清單與合併預覽在文件中有欄位說明')]
    public function test_hand_built_technique_link_responses_are_described()
    {
        $paths = $this->document()['paths'];
        $link = ['id', 'source', 'kind', 'subject_type', 'subject_id', 'subject_title', 'object_type', 'object_id', 'object_title', 'relation_id', 'predicate', 'manually_set_at'];

        $links = $paths['/techniques/{technique}/links']['get']['responses']['200']['content']['application/json']['schema'];
        $this->assertSame([...$link, 'skipped_in_reads', 'covered_by_versions'], array_keys($links['properties']['data']['items']['properties']));

        $operation = $paths['/techniques/{technique}/merge-preview']['get'];
        $preview = $operation['responses']['200']['content']['application/json']['schema']['properties']['data']['properties'];
        $this->assertSame(['can_merge', 'moved', 'removed', 'conflicts'], array_keys($preview));
        $this->assertSame([...$link, 'end_deleted', 'after'], array_keys($preview['moved']['items']['properties']));
        $this->assertSame([...$link, 'end_deleted', 'reason'], array_keys($preview['removed']['items']['properties']));
        $this->assertSame(['reason', 'message', 'link', 'existing_links'], array_keys($preview['conflicts']['items']['properties']));
        $this->assertArrayHasKey('422', $operation['responses']);
        $query = collect($operation['parameters'])->firstWhere('in', 'query');
        $this->assertSame(['replaced_by_id', true, 'integer'], [$query['name'], $query['required'], $query['schema']['type']]);
    }

    #[TestDox('文章匯入清單與匯入結果在文件中有欄位說明')]
    public function test_hand_built_article_source_responses_are_described()
    {
        $paths = $this->document()['paths'];

        $listing = $paths['/article-sources']['get']['responses'];
        $item = $listing['200']['content']['application/json']['schema']['properties']['items']['items'];
        $this->assertSame(
            ['key', 'path', 'blob_sha', 'title', 'status', 'site_version', 'documentation_id', 'article_id', 'published', 'reason', 'reason_message', 'warnings', 'change_reason', 'paragraph_summary'],
            array_keys($item['properties'])
        );
        // 兩個欄位都可以是 null；有值時是物件，欄位固定
        foreach (['change_reason' => ['front_matter_fields', 'body_changed'], 'paragraph_summary' => ['changed', 'added', 'removed', 'id_only_changed', 'changed_titles']] as $field => $keys) {
            $this->assertEqualsCanonicalizing(['object', 'null'], $item['properties'][$field]['type'], $field);
            $this->assertSame($keys, array_keys($item['properties'][$field]['properties']), $field);
        }
        $this->assertArrayHasKey('502', $listing);
        $this->assertArrayHasKey('503', $listing);

        $import = $paths['/article-sources/import']['post']['responses'];
        $this->assertSame(
            ['key', 'action', 'documentation_id', 'article_id', 'title', 'published', 'warnings'],
            array_keys($import['200']['content']['application/json']['schema']['properties']['data']['items']['properties'])
        );
        $this->assertArrayHasKey('409', $import);
        $this->assertArrayHasKey('422', $import);
    }

    #[TestDox('文章的兩個讀取端點在文件中有完整的欄位與說明')]
    public function test_article_responses_are_described()
    {
        $document = $this->document();
        $list = $document['paths']['/articles']['get'];
        $show = $document['paths']['/articles/{article}']['get'];

        $this->assertSame([], $list['security']);
        $this->assertSame([], $show['security']);
        $this->assertStringContainsString('兩個編號', $show['description']);
        $this->assertSame('integer', $show['parameters'][0]['schema']['type']);
        $this->assertArrayHasKey('404', $show['responses']);

        $reference = '#/components/schemas/ArticleResource';
        $this->assertSame($reference, $list['responses']['200']['content']['application/json']['schema']['properties']['data']['items']['$ref']);
        $this->assertSame($reference, $show['responses']['200']['content']['application/json']['schema']['$ref']);

        $fields = $document['components']['schemas']['ArticleResource']['properties'];
        $this->assertSame(
            ['id', 'type', 'title', 'url', 'uri', 'body', 'note', 'status', 'creation_date', 'created_at', 'updated_at', 'scope', 'techniques', 'implementations'],
            array_keys($fields)
        );
        $this->assertSame('integer', $fields['id']['type']);
        $this->assertNotEmpty($fields['id']['description']);
        $this->assertSame(['string', 'null'], $fields['body']['type']);
    }

    #[TestDox('文章的寫入端點在文件中有完整的請求、回應與錯誤')]
    public function test_article_writes_are_described()
    {
        $document = $this->document();
        $operations = [
            '201' => $document['paths']['/articles']['post'],
            '200' => $document['paths']['/articles/{article}']['put'],
        ];

        foreach ($operations as $status => $operation) {
            $response = $operation['responses'][$status]['content']['application/json']['schema']['properties'];
            $this->assertSame('#/components/schemas/ArticleResource', $response['data']['$ref']);
            $this->assertArrayHasKey('422', $operation['responses']);
        }
        foreach (['put', 'delete'] as $method) {
            $operation = $document['paths']['/articles/{article}'][$method];
            $this->assertSame('integer', $operation['parameters'][0]['schema']['type']);
            $this->assertArrayHasKey('404', $operation['responses']);
            $this->assertArrayNotHasKey('409', $operation['responses']);
            // 文章也在實作清單裡，但不能從實作的端點寫
            $this->assertArrayHasKey('409', $document['paths']['/implementations/{implementation}'][$method]['responses']);
        }

        // 請求的欄位跟文件端點同一套
        foreach (['Store', 'Update'] as $mode) {
            $this->assertSame(
                $document['components']['schemas']["{$mode}DocumentationRequest"]['properties'],
                $document['components']['schemas']["{$mode}ArticleRequest"]['properties'],
            );
        }
    }

    #[TestDox('文件中的錯誤回應採用 problem details')]
    public function test_error_responses_use_problem_details()
    {
        $document = $this->document();

        $this->assertArrayHasKey('ProblemDetails', $document['components']['schemas']);
        $this->assertContains('errors', $document['components']['schemas']['ValidationProblemDetails']['required']);

        $store = $document['paths']['/scopes']['post']['responses'];
        $this->assertSame('#/components/responses/ValidationException', $store['422']['$ref']);
        $this->assertSame(
            '#/components/schemas/ValidationProblemDetails',
            $document['components']['responses']['ValidationException']['content']['application/problem+json']['schema']['$ref']
        );

        // 每支端點都有 429，帶 Retry-After header
        foreach ($document['paths'] as $operations) {
            foreach ($operations as $operation) {
                $this->assertSame('#/components/responses/TooManyRequests', $operation['responses']['429']['$ref']);
            }
        }
        $this->assertArrayHasKey('Retry-After', $document['components']['responses']['TooManyRequests']['headers']);
    }

    #[TestDox('文件的認證方式與路由實際設定一致')]
    public function test_security_schemes_match_the_routes()
    {
        $document = $this->document();

        $this->assertSame('bearer', $document['components']['securitySchemes']['sanctum']['scheme']);
        $this->assertSame('cookie', $document['components']['securitySchemes']['refreshCookie']['in']);

        $paths = $document['paths'];
        // 讀取公開
        $this->assertSame([], $paths['/scopes']['get']['security']);
        $this->assertSame([], $paths['/graph']['get']['security']);
        // 寫入沿用文件層級的 bearer token
        $this->assertArrayNotHasKey('security', $paths['/scopes']['post']);
        $this->assertSame([['sanctum' => []]], $document['security']);
        // refresh 只看 cookie
        $this->assertSame([['refreshCookie' => []]], $paths['/auth/refresh']['post']['security']);
        $this->assertArrayHasKey('403', $paths['/auth/refresh']['post']['responses']);
    }
}
