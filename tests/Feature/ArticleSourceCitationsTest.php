<?php

namespace Tests\Feature;

use App\Http\Controllers\GraphController;
use App\Models\Documentation;
use App\Models\DocumentationImplementationLink;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Scope;
use App\Services\ArticleCitationLinker;
use App\Services\CitationTitleFetcher;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\Concerns\CapturesSecurityEvents;
use Tests\Concerns\FakesArticleSourceRepo;
use Tests\TestCase;

/**
 * 匯入文章時，來源節列的外部來源建成文件，跟文章連起來（`ArticleCitationLinker`）。
 *
 * 匯入的新文章存成作品，引用存在 `documentation_implementation`，述詞是主詞為文件的 `documentReferencedBy`。
 * 還存成文件的文章走 `entity_relations` 的 `references`，在 `DocumentationCitationSyncTest` 測。
 *
 * 規則：重複匯入不多出文件與邊、兩篇文章引用同一頁共用一筆、對到手建的文件就共用而且不改它、
 * 原稿拿掉一項來源只刪那條邊、只被草稿引用的文件訪客看不到、撞唯一索引時重查（sqlite 與 pgsql 都要過）。
 * 用 `$this->seed()` 種出真正的分類與述詞。
 */
class ArticleSourceCitationsTest extends TestCase
{
    use CapturesSecurityEvents;
    use FakesArticleSourceRepo;
    use RefreshDatabase;

    /** @var list<int> 每個抓標題的請求送出時的 transaction 層數（`fakeCitedPages()`） */
    private array $fetchLevels = [];

    private int $baseLevel = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        $this->configureArticleSource();
        $this->fakeGitHub();
    }

    #[TestDox('新增文章：來源節的每個網址建成一筆文件，並連到文章')]
    public function test_create_builds_documents_and_edges(): void
    {
        $content = self::article('post-a', '文章', self::sources([
            '- Chroma〈Context Rot〉：https://www.example.com/research/context-rot/',
            '- [Devicon](https://github.com/devicons/devicon)',
            '- [Simple Icons 免責聲明](https://github.com/simple-icons/simple-icons/blob/master/DISCLAIMER.md)',
            '- https://example.org/no-label',
        ]));
        $commit = $this->publishSourceFiles(['a.md' => $content]);
        $this->actingAsOwner();
        $before = Documentation::count();

        $response = $this->import([$this->item('post-a', $content, 'create')], $commit)->assertOk();

        $this->assertSame([], $response->json('data.0.warnings'));
        $articleId = $response->json('data.0.article_id');
        $this->assertSame($before + 4, Documentation::count());

        $cited = $this->citedDocuments($articleId);
        $this->assertSame([
            ['Chroma〈Context Rot〉', 'https://www.example.com/research/context-rot/', 'example.com/research/context-rot', 'document'],
            ['Devicon', 'https://github.com/devicons/devicon', 'github.com/devicons/devicon', 'repository'],
            ['Simple Icons 免責聲明', 'https://github.com/simple-icons/simple-icons/blob/master/DISCLAIMER.md', 'github.com/simple-icons/simple-icons/blob/master/DISCLAIMER.md', 'document'],
            ['https://example.org/no-label', 'https://example.org/no-label', 'example.org/no-label', 'document'],
        ], $cited->map(fn (Documentation $d) => [$d->title, $d->url, $d->citation_key, $d->scope->name])->values()->all());
        // 只存主詞是文件的那個方向
        $this->assertSame(['documentReferencedBy'], $this->edges($articleId)->pluck('relation.name')->unique()->values()->all());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function githubProvider(): array
    {
        return [
            '程式庫首頁' => ['https://github.com/vuejs/art', 'repository'],
            '結尾斜線' => ['https://github.com/voodootikigod/logo.js/', 'repository'],
            '程式庫裡的檔案' => ['https://github.com/flutter/flutter/blob/master/README.md', 'document'],
            '程式庫裡的資料夾' => ['https://github.com/microsoft/fluentui/tree/master/packages', 'document'],
            '帶查詢字串' => ['https://github.com/vuejs/art?tab=readme', 'document'],
            '帳號頁' => ['https://github.com/vuejs', 'document'],
            '站內頁面不是程式庫' => ['https://github.com/features/actions', 'document'],
            '站內頁面不分大小寫' => ['https://github.com/Marketplace/actions', 'document'],
            '只有網域尾部相同' => ['https://notgithub.com/vuejs/art', 'document'],
            'GitHub Pages 不是程式庫' => ['https://vuejs.github.io/art', 'document'],
        ];
    }

    #[DataProvider('githubProvider')]
    #[TestDox('GitHub 程式庫首頁的分類是 repository，其他是 document')]
    public function test_github_repositories_get_the_repository_scope(string $url, string $scope): void
    {
        $articleId = $this->importArticle('post-a', ['- 說明：'.$url]);

        $this->assertSame([$scope], $this->citedDocuments($articleId)->map(fn (Documentation $d) => $d->scope->name)->all());
    }

    #[TestDox('重複匯入（更新）不多出文件，也不多出或重建邊')]
    public function test_reimport_is_idempotent(): void
    {
        $sources = ['- A：https://example.com/a', '- [B](https://example.com/b)'];
        $articleId = $this->importArticle('post-a', $sources);
        $citedDocuments = fn () => Documentation::orderBy('id')->get(['id', 'title', 'url', 'status', 'citation_key', 'updated_at'])->toArray();
        $documents = $citedDocuments();
        $this->assertCount(2, $documents);
        $edges = DocumentationImplementationLink::orderBy('id')->get()->toArray();
        $this->assertCount(2, $edges);

        // 時間往後推，文件或邊被重寫過的話 updated_at 一定看得出來，不看測試剛好跑在同一秒內
        $this->travel(2)->seconds();

        foreach (['第二版。', '第三版。'] as $lead) {
            $this->importArticle('post-a', $sources, $lead, 'update');
        }

        $this->assertSame($documents, $citedDocuments());
        $this->assertSame($edges, DocumentationImplementationLink::orderBy('id')->get()->toArray());

        // 直接再跑一次同步也一樣：沒有新文件、沒有新邊、沒有刪邊
        $this->captureLogs();
        $this->assertSame([], app(ArticleCitationLinker::class)->sync(Implementation::findOrFail($articleId)));
        $this->assertSame($edges, DocumentationImplementationLink::orderBy('id')->get()->toArray());
        $this->assertSame([], $this->citationSyncLogs());
    }

    #[TestDox('兩篇文章引用同一頁（寫法不同、正規化後相同）共用一筆文件，標題用第一次建立時的')]
    public function test_two_articles_share_one_document(): void
    {
        $first = $this->importArticle('post-a', ['- 第一種說法：https://www.Example.com/shared/?utm_source=feed']);
        $second = $this->importArticle('post-b', ['- [第二種說法](http://example.com/shared#section)']);

        $shared = $this->citedDocuments($first)->sole();
        $this->assertSame([$shared->id], $this->citedDocuments($second)->pluck('id')->all());
        $this->assertSame('第一種說法', $shared->fresh()->title);
        $this->assertSame('https://www.Example.com/shared/?utm_source=feed', $shared->fresh()->url);
        $this->assertSame(1, Documentation::where('citation_key', 'example.com/shared')->count());
    }

    #[TestDox('網址正規化後跟沒有 citation_key 的既有文件相同時共用它，而且不改它的任何欄位')]
    public function test_existing_unkeyed_document_is_reused_unchanged(): void
    {
        $sourcesite = Scope::where('name', 'sourcesite')->value('id');
        $react = Documentation::create(['type' => $sourcesite, 'title' => 'react 官方文件', 'url' => 'https://react.dev/', 'status' => Documentation::STATUS_PUBLISHED]);
        // url 是 NULL 的、正規化之後對不上的，都不會被拿來共用
        Documentation::create(['type' => $sourcesite, 'title' => '沒有網址', 'url' => null, 'status' => Documentation::STATUS_PUBLISHED]);
        $before = DB::table('documentations')->where('id', $react->id)->first();
        $count = Documentation::count();
        $this->travel(5)->minutes();

        $articleId = $this->importArticle('post-a', ['- React：https://www.react.dev', '- React 新手入門：https://react.dev/learn']);

        $cited = $this->citedDocuments($articleId);
        $this->assertSame($react->id, $cited->first()->id);
        $this->assertEquals($before, DB::table('documentations')->where('id', $react->id)->first());
        $this->assertNull($react->fresh()->citation_key);
        // 只為 react.dev/learn 新建一筆
        $this->assertSame($count + 1, Documentation::count());
        $this->assertSame('react.dev/learn', $cited->last()->citation_key);
    }

    #[TestDox('既有文件的標題與網址不被覆蓋；後台改過網址，下次匯入仍用 citation_key 對回同一筆')]
    public function test_existing_title_and_url_are_never_overwritten(): void
    {
        $articleId = $this->importArticle('post-a', ['- 原本的說明：https://example.com/a']);
        $document = $this->citedDocuments($articleId)->sole();
        $document->update(['title' => '後台改的標題', 'url' => 'https://mirror.example.net/a']);

        $this->importArticle('post-a', ['- 新的說明：https://example.com/a'], '第二版。', 'update');
        $other = $this->importArticle('post-b', ['- 另一篇的說明：https://example.com/a/']);

        $document->refresh();
        $this->assertSame('後台改的標題', $document->title);
        $this->assertSame('https://mirror.example.net/a', $document->url);
        $this->assertSame([$document->id], $this->citedDocuments($articleId)->pluck('id')->all());
        $this->assertSame([$document->id], $this->citedDocuments($other)->pluck('id')->all());
        $this->assertSame(1, Documentation::where('citation_key', 'example.com/a')->count());
    }

    #[TestDox('原稿拿掉一項來源：只刪那條邊，文件留著，其他邊不動')]
    public function test_dropping_a_source_deletes_only_that_edge(): void
    {
        $articleId = $this->importArticle('post-a', ['- A：https://example.com/a', '- B：https://example.com/b']);
        $otherId = $this->importArticle('post-b', ['- B：https://example.com/b']);
        [$a, $b] = $this->citedDocuments($articleId)->all();
        $keptEdge = $this->edges($articleId)->firstWhere('documentation_id', $a->id);
        // 同一篇文章用其他述詞連出去的邊（例如之後手動加的）不在同步範圍內
        $other = DocumentationImplementationLink::create(['documentation_id' => $b->id, 'implementation_id' => $articleId, 'relation_id' => Relation::where('name', 'documents')->value('id')]);

        $this->importArticle('post-a', ['- A：https://example.com/a'], '第二版。', 'update');

        $this->assertSame([$keptEdge->id], $this->edges($articleId)->pluck('id')->all());
        $this->assertNotNull(DocumentationImplementationLink::find($other->id));
        $this->assertSame([$b->id], $this->citedDocuments($otherId)->pluck('id')->all());
        $this->assertNotNull(Documentation::find($b->id));
    }

    #[TestDox('只被草稿文章引用的文件訪客看不到；有一篇已發布的文章引用它才公開，拿掉之後又變回草稿')]
    public function test_document_cited_only_by_a_draft_is_hidden_from_visitors(): void
    {
        $draftId = $this->importArticle('post-draft', ['- 只被草稿引用：https://example.com/only-draft']);
        $cited = $this->citedDocuments($draftId)->sole();
        $this->assertSame(Documentation::STATUS_DRAFT, (int) $cited->status);

        $this->asGuest(function () use ($cited) {
            $this->getJson("/api/documentations/{$cited->id}")->assertNotFound();
            $this->assertNotContains($cited->id, collect($this->getJson('/api/documentations')->assertOk()->json('data'))->pluck('id')->all());
            $node = collect($this->getJson('/api/graph')->assertOk()->json('nodes'))->firstWhere('id', "documentation-{$cited->id}");
            $this->assertSame(GraphController::UNPUBLISHED_LABEL, $node['label']);
            $this->assertNull($node['url']);
        });

        // 已發布的文章更新時也引用它：公開
        $publishedId = $this->importArticle('post-published', ['- 別的說明：https://example.com/only-draft']);
        Implementation::whereKey($publishedId)->update(['is_visible' => true]);
        $this->importArticle('post-published', ['- 別的說明：https://example.com/only-draft'], '第二版。', 'update');
        $this->assertSame(Documentation::STATUS_PUBLISHED, (int) $cited->fresh()->status);
        $this->asGuest(fn () => $this->getJson("/api/documentations/{$cited->id}")->assertOk());

        // 已發布的那篇拿掉這項來源：剩下草稿引用它，變回草稿
        $this->importArticle('post-published', ['- 換成別的來源：https://example.com/other'], '第三版。', 'update');
        $this->assertSame(Documentation::STATUS_DRAFT, (int) $cited->fresh()->status);
        $this->asGuest(fn () => $this->getJson("/api/documentations/{$cited->id}")->assertNotFound());
    }

    #[TestDox('引用已刪除文章的不算：引用它的已發布文章被軟刪除後，重算時視為沒有已發布的文章引用')]
    public function test_soft_deleted_citing_article_does_not_publish(): void
    {
        $publishedId = $this->importArticle('post-published', ['- 說明：https://example.com/a']);
        Implementation::whereKey($publishedId)->update(['is_visible' => true]);
        Implementation::findOrFail($publishedId)->delete();

        $draftId = $this->importArticle('post-draft', ['- 說明：https://example.com/a']);

        $this->assertSame(Documentation::STATUS_DRAFT, (int) $this->citedDocuments($draftId)->sole()->status);
    }

    #[TestDox('共用的既有文件不重算發布狀態：只被草稿引用也維持原本的已發布')]
    public function test_shared_unkeyed_document_keeps_its_status(): void
    {
        $react = Documentation::create(['type' => Scope::where('name', 'sourcesite')->value('id'), 'title' => 'react 官方文件', 'url' => 'https://react.dev/', 'status' => Documentation::STATUS_PUBLISHED]);

        $this->importArticle('post-draft', ['- React：https://react.dev']);

        $this->assertSame(Documentation::STATUS_PUBLISHED, (int) $react->fresh()->status);
    }

    #[TestDox('同時有另一個請求建了同一個鍵（撞唯一索引）：回到 savepoint 重查，連到那一筆，匯入照常完成')]
    public function test_unique_conflict_falls_back_to_the_existing_row(): void
    {
        $content = self::article('post-a', '文章', self::sources(['- 說明：https://example.com/race', '- 之後的：https://example.com/after']));
        $commit = $this->publishSourceFiles(['a.md' => $content]);
        $this->actingAsOwner();
        $documentScope = Scope::where('name', 'document')->value('id');

        // 在「用 citation_key 查不到」之後、新建之前，另一個連線搶先建好同一個鍵：用查詢事件在第一次查這個鍵之後插入
        $inserted = null;
        $fired = false;
        DB::listen(function (QueryExecuted $query) use (&$inserted, &$fired, $documentScope) {
            if (! $fired && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'citation_key') && in_array('example.com/race', $query->bindings, true)) {
                // 先立旗子：下面的 insert 也會觸發這個事件
                $fired = true;
                $inserted = DB::table('documentations')->insertGetId([
                    'type' => $documentScope, 'title' => '另一個請求建的', 'url' => 'https://example.com/race',
                    'status' => Documentation::STATUS_DRAFT, 'citation_key' => 'example.com/race',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        $response = $this->import([$this->item('post-a', $content, 'create')], $commit)->assertOk();

        $this->assertNotNull($inserted);
        $this->assertSame([], $response->json('data.0.warnings'));
        $articleId = $response->json('data.0.article_id');
        $this->assertSame([(int) $inserted, Documentation::where('citation_key', 'example.com/after')->value('id')], $this->citedDocuments($articleId)->pluck('id')->all());
        $this->assertSame(1, Documentation::withTrashed()->where('citation_key', 'example.com/race')->count());
        $this->assertSame('另一個請求建的', Documentation::find($inserted)->title);
        // 撞到之後的寫入（後面那一項、段落單位、來源欄位）都在：外層的 transaction 沒有被弄壞
        $this->assertSame('example-owner/example-articles', Implementation::findOrFail($articleId)->articleContent->source_repo);
        $this->assertTrue(Implementation::findOrFail($articleId)->units()->exists());
    }

    #[TestDox('引用的文件已在後台刪除：不復活、不另建，回警告，不連')]
    public function test_trashed_cited_document_is_not_revived(): void
    {
        $articleId = $this->importArticle('post-a', ['- 說明：https://example.com/a', '- 留著：https://example.com/b']);
        [$a, $b] = $this->citedDocuments($articleId)->all();
        $a->delete();
        $count = Documentation::withTrashed()->count();

        $response = $this->importResponse('post-a', ['- 說明：https://example.com/a', '- 留著：https://example.com/b'], '第二版。', 'update');

        $response->assertJsonPath('data.0.warnings.0.code', 'citation_document_deleted')
            ->assertJsonPath('data.0.warnings.0.line', 11);
        $this->assertSame($count, Documentation::withTrashed()->count());
        $this->assertTrue($a->fresh()->trashed());
        $this->assertSame([$b->id], $this->edges($articleId)->pluck('documentation_id')->map(fn ($id) => (int) $id)->all());
    }

    #[TestDox('去重鍵超過 255 字的網址不建文件，回警告（原稿的行號）並記 log；同一篇其他網址照常')]
    public function test_overlong_key_is_skipped_and_logged(): void
    {
        $long = 'https://example.com/'.str_repeat('長', 250);
        $this->assertGreaterThan(255, mb_strlen('example.com/'.str_repeat('長', 250)));
        $this->captureLogs();

        $response = $this->importResponse('post-a', ['- 很長：'.$long, '- 正常：https://example.com/ok']);

        // front matter 4 行、標題、空行、導言、空行、來源標題、空行，第 11 行是第一項
        $response->assertJsonPath('data.0.warnings.0.code', 'citation_key_too_long')
            ->assertJsonPath('data.0.warnings.0.line', 11);
        $this->assertSame(['example.com/ok'], $this->citedDocuments($response->json('data.0.article_id'))->pluck('citation_key')->all());
        $logged = array_values(array_filter($this->capturedLogs, fn (MessageLogged $m) => $m->level === 'warning' && str_contains($m->message, '文章引文')));
        $this->assertCount(1, $logged);
        $this->assertSame(11, $logged[0]->context['line']);
        $this->assertStringNotContainsString('長長', json_encode($logged[0]->context, JSON_UNESCAPED_UNICODE));
    }

    #[TestDox('剛好 255 字的鍵照常建立；超過 255 字的說明截斷成標題')]
    public function test_length_boundaries(): void
    {
        $key = 'example.com/'.str_repeat('a', 255 - mb_strlen('example.com/'));
        $label = str_repeat('說', 300);

        $articleId = $this->importArticle('post-a', ["- {$label}：https://{$key}"]);

        $document = $this->citedDocuments($articleId)->sole();
        $this->assertSame($key, $document->citation_key);
        $this->assertSame(str_repeat('說', 255), $document->title);
    }

    #[TestDox('新建的文件用那一頁的官方標題；連不上、非 200 的用說明，匯入照常成功')]
    public function test_new_documents_get_the_official_title(): void
    {
        $this->baseLevel = DB::transactionLevel();
        $this->fakeCitedPages([
            'https://example.com/ok' => fn () => Http::response('<title>頁面 | 網站</title><meta property="og:title" content="頁面的官方標題">', 200, ['Content-Type' => 'text/html']),
            'https://example.com/down' => fn () => Http::failedConnection('cURL error 28: Operation timed out'),
            'https://example.com/missing' => fn () => Http::response('<title>404</title>', 404, ['Content-Type' => 'text/html']),
            'https://export.arxiv.org/api/query?id_list=2307.03172&max_results=1' => fn () => Http::response('<feed xmlns="http://www.w3.org/2005/Atom"><entry><id>http://arxiv.org/abs/2307.03172v3</id><title>Lost in the Middle</title></entry></feed>', 200, ['Content-Type' => 'application/atom+xml']),
            'https://doi.org/10.1145/800049.801816' => fn () => Http::response(['title' => 'Analogy considered harmful'], 200, ['Content-Type' => 'application/vnd.citationstyles.csl+json']),
        ]);

        $response = $this->importResponse('post-a', [
            '- 自己寫的說明：https://example.com/ok',
            '- 連不上的：https://example.com/down',
            '- [不見了的](https://example.com/missing)',
            '- https://example.com/no-label-and-down',
            '- Liu等〈Lost in the Middle〉：https://arxiv.org/abs/2307.03172',
            '- [Halasz & Moran (1982)](https://doi.org/10.1145/800049.801816)',
        ]);

        $response->assertJsonPath('data.0.warnings', []);
        // 在寫入的 transaction 外面抓：層數跟測試本身（RefreshDatabase 包的那一層）一樣，沒有多一層
        $this->assertNotEmpty($this->fetchLevels);
        $this->assertSame([$this->baseLevel], array_values(array_unique($this->fetchLevels)));
        $this->assertSame(
            ['頁面的官方標題', '連不上的', '不見了的', 'https://example.com/no-label-and-down', 'Lost in the Middle', 'Analogy considered harmful'],
            $this->citedDocuments($response->json('data.0.article_id'))->pluck('title')->all(),
        );
    }

    #[TestDox('匯入抓標題的期間，要更新或連結的文章被刪除：回 409 或 422，什麼都不寫')]
    public function test_an_article_deleted_while_titles_are_fetched_is_not_written(): void
    {
        $articleId = $this->importArticle('post-a', ['- A：https://example.com/a']);
        $linked = $this->importArticle('post-b', ['- A：https://example.com/a']);
        DB::table('article_contents')->where('implementation_id', $linked)->update(['source_repo' => null, 'source_key' => null]);
        $update = self::article('post-a', '不會寫入', self::sources(['- 晚到：https://example.com/late']));
        $link = self::article('post-c', '要連結的');
        $create = self::article('post-d', '同一批的新文章', self::sources(['- 晚到：https://example.com/late']));
        $commit = $this->publishSourceFiles(['post-a.md' => $update, 'post-c.md' => $link, 'post-d.md' => $create]);
        $deleted = null;
        $this->fakeCitedPages(['https://example.com/late' => function () use (&$deleted) {
            DB::table('implementations')->where('id', $deleted)->update(['deleted_at' => now()]);

            return Http::response('', 404);
        }]);
        $count = Implementation::withTrashed()->count();

        $deleted = $articleId;
        $this->import([$this->item('post-a', $update, 'update')], $commit)->assertConflict();
        $deleted = $linked;
        $this->import([$this->item('post-c', $link, 'link', ['article_id' => $linked]), $this->item('post-d', $create, 'create')], $commit)
            ->assertUnprocessable()->assertJsonValidationErrors(['items.0.article_id']);

        $this->assertSame($count, Implementation::withTrashed()->count());
        $this->assertSame(0, Implementation::withTrashed()->where('title', '不會寫入')->count());
        $this->assertSame(0, Documentation::where('citation_key', 'example.com/late')->count());
        $this->assertNull(DB::table('article_contents')->where('implementation_id', $linked)->value('source_key'));
    }

    #[TestDox('作者在來源節指定的標題優先，那一頁不去抓')]
    public function test_author_title_wins_and_is_not_fetched(): void
    {
        $this->fakeCitedPages([
            'https://example.com/a' => fn () => Http::response('<title>抓到的標題</title>', 200, ['Content-Type' => 'text/html']),
            'https://example.com/b' => fn () => Http::response('<title>B 抓到的標題</title>', 200, ['Content-Type' => 'text/html']),
        ]);

        $articleId = $this->importArticle('post-a', ['- [說明](https://example.com/a "作者指定的標題")', '- [說明](https://example.com/b)']);

        $this->assertSame(['作者指定的標題', 'B 抓到的標題'], $this->citedDocuments($articleId)->pluck('title')->all());
        $this->assertSame([], $this->titleRequests('example.com/a'));
        $this->assertCount(1, $this->titleRequests('example.com/b'));
    }

    #[TestDox('既有文件：重新匯入不重抓標題；作者後來指定標題就換上，共用的既有文件不換並回警告')]
    public function test_existing_documents_and_author_titles(): void
    {
        $react = Documentation::create(['type' => Scope::where('name', 'sourcesite')->value('id'), 'title' => 'React', 'url' => 'https://react.dev/', 'status' => Documentation::STATUS_PUBLISHED]);
        $this->fakeCitedPages([
            'https://example.com/a' => fn () => Http::response('<title>抓到的 A</title>', 200, ['Content-Type' => 'text/html']),
        ]);
        $articleId = $this->importArticle('post-a', ['- A：https://example.com/a', '- React：https://react.dev/']);
        $a = $this->citedDocuments($articleId)->first();
        $this->assertSame('抓到的 A', $a->title);
        $this->assertSame(['https://example.com/a'], $this->titleRequests());

        // 原稿沒指定標題：既有文件不重抓、不改
        $this->importArticle('post-a', ['- A 換了說明：https://example.com/a', '- React：https://react.dev/'], '第二版。', 'update');
        $this->assertSame('抓到的 A', $a->fresh()->title);
        $this->assertSame(['https://example.com/a'], $this->titleRequests());

        // 作者指定標題：引文建的文件換上；共用的既有文件（官方文件站）不換，回警告
        $response = $this->importResponse('post-a', ['- [A](https://example.com/a "作者指定的 A")', '- [React](https://react.dev/ "作者指定的 React")'], '第三版。', 'update');
        $response->assertJsonCount(1, 'data.0.warnings')
            ->assertJsonPath('data.0.warnings.0.code', 'citation_title_not_applied')
            ->assertJsonPath('data.0.warnings.0.line', 12);
        $this->assertSame('作者指定的 A', $a->fresh()->title);
        $this->assertSame('React', $react->fresh()->title);

        // 另一篇文章指定不同的標題：最後同步的那篇算數
        $this->importArticle('post-b', ['- [A](https://example.com/a "另一篇指定的")']);
        $this->assertSame('另一篇指定的', $a->fresh()->title);
    }

    #[TestDox('找不到引用述詞時整篇不動：不建、不刪，回警告')]
    public function test_missing_predicate_changes_nothing(): void
    {
        $articleId = $this->importArticle('post-a', ['- A：https://example.com/a']);
        $edges = DocumentationImplementationLink::orderBy('id')->get()->toArray();
        Relation::where('name', 'documentReferencedBy')->update(['name' => 'renamed']);
        $count = Documentation::count();

        $response = $this->importResponse('post-a', ['- B：https://example.com/b'], '第二版。', 'update');

        $response->assertJsonCount(1, 'data.0.warnings')->assertJsonPath('data.0.warnings.0.code', 'citation_predicate_missing');
        $this->assertSame($edges, DocumentationImplementationLink::orderBy('id')->get()->toArray());
        $this->assertSame($count, Documentation::count());
        $this->assertSame($articleId, $response->json('data.0.article_id'));
    }

    #[TestDox('引用述詞棄用而沒有改用對象時不建邊，回警告；有改用對象時用改用對象，舊述詞的邊算同一件事')]
    public function test_deprecated_predicate(): void
    {
        $articleId = $this->importArticle('post-a', ['- A：https://example.com/a']);
        $old = $this->edges($articleId)->sole();
        $references = Relation::where('name', 'documentReferencedBy')->firstOrFail();
        DB::table('relations')->whereIn('id', [$references->id, $references->reverse_id])->update(['deprecated_at' => now()]);

        $this->importResponse('post-a', ['- A：https://example.com/a', '- B：https://example.com/b'], '第二版。', 'update')
            ->assertJsonPath('data.0.warnings.0.code', 'citation_predicate_deprecated');
        $this->assertSame([$old->id], $this->edges($articleId)->pluck('id')->all());

        // 指定改用對象：沿用舊邊，不重建；新的一項用改用對象
        $next = Relation::create(['subject_id' => $references->subject_id, 'object_id' => $references->object_id, 'class_number' => '32', 'call_number' => '99', 'name' => 'documentReferencedByNext']);
        DB::table('relations')->where('id', $references->id)->update(['replaced_by_id' => $next->id]);

        $this->importResponse('post-a', ['- A：https://example.com/a', '- B：https://example.com/b'], '第三版。', 'update')
            ->assertJsonPath('data.0.warnings', []);
        $edges = $this->edges($articleId);
        $this->assertSame($old->id, $edges->first()->id);
        $this->assertSame([$references->id, $next->id], $edges->pluck('relation_id')->map(fn ($id) => (int) $id)->all());
    }

    #[TestDox('文章的編號跟被引用文件的編號相同時照樣建立引用：那是兩張表，不是引用自己')]
    public function test_a_cited_document_may_have_the_same_number_as_the_article(): void
    {
        $id = 5001;
        $cited = Documentation::factory()->create(['id' => $id, 'type' => Scope::where('name', 'document')->value('id'), 'url' => 'https://example.com/same', 'status' => Documentation::STATUS_DRAFT]);
        Implementation::factory()->create(['id' => $id - 1]);
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SELECT setval(pg_get_serial_sequence('implementations', 'id'), ".($id - 1).')');
        }

        $articleId = $this->importArticle('post-a', ['- 同編號：https://example.com/same']);

        $this->assertSame($id, $articleId);
        $this->assertSame([$cited->id], $this->citedDocuments($articleId)->pluck('id')->all());
    }

    #[TestDox('找不到 document 分類時丟 LogicException（不是唯一約束的例外），整批匯入不寫')]
    public function test_missing_scope_fails_loudly(): void
    {
        Scope::where('name', 'document')->firstOrFail()->delete();
        $count = Documentation::count();

        $this->importResponse('post-a', ['- A：https://example.com/a'], assertOk: false)->assertServerError();

        $this->assertSame($count, Documentation::count());
        $this->assertSame(0, DocumentationImplementationLink::count());
    }

    #[TestDox('連結（link）不讀內容，不同步引文')]
    public function test_link_action_does_not_sync_citations(): void
    {
        $existing = Documentation::create(['type' => Scope::where('name', 'post')->value('id'), 'title' => '站上的文章', 'body' => self::sources(['- A：https://example.com/a']), 'status' => Documentation::STATUS_PUBLISHED]);
        $content = self::article('post-a', '站上的文章', self::sources(['- A：https://example.com/a']));
        $commit = $this->publishSourceFiles(['a.md' => $content]);
        $this->actingAsOwner();

        $this->import([$this->item('post-a', $content, 'link', ['documentation_id' => $existing->id])], $commit)->assertOk();

        $this->assertSame(0, DocumentationImplementationLink::count());
        $this->assertSame(0, Documentation::whereNotNull('citation_key')->count());
    }

    #[TestDox('實際的 10 篇已發布文章：建出 139 個文件、142 條引用邊；再匯入一次不變')]
    public function test_published_article_fixtures(): void
    {
        $files = [];
        foreach (glob(base_path('tests/Unit/fixtures/articles/*.md')) as $path) {
            $files[basename($path)] = (string) file_get_contents($path);
        }
        $this->assertCount(10, $files);
        $commit = $this->publishSourceFiles($files);
        $this->actingAsOwner();
        $documents = Documentation::count();

        $items = [];
        foreach ($files as $name => $content) {
            $items[] = $this->item(basename($name, '.md'), $content, 'create');
        }
        $response = $this->import($items, $commit)->assertOk();

        $codes = collect($response->json('data'))->flatMap(fn (array $item) => array_column($item['warnings'], 'code'))->filter(fn (string $code) => str_starts_with($code, 'citation_'));
        $this->assertSame([], $codes->values()->all());
        $this->assertSame($documents + 139, Documentation::count());
        $this->assertSame(139, Documentation::whereNotNull('citation_key')->count());
        $this->assertSame(142, DocumentationImplementationLink::where('relation_id', Relation::where('name', 'documentReferencedBy')->value('id'))->count());
        $this->assertSame(['document' => 132, 'repository' => 7], Documentation::whereNotNull('citation_key')->with('scope')->get()->countBy('scope.name')->sortKeys()->all());
        // 匯入的文章一律是草稿，被引用的文件也都是草稿
        $this->assertSame(0, Documentation::whereNotNull('citation_key')->where('status', Documentation::STATUS_PUBLISHED)->count());

        // 文章發布後再更新一次：文件與邊不變，被引用的文件跟著公開
        Implementation::articles()->update(['is_visible' => true]);
        $edges = DocumentationImplementationLink::orderBy('id')->pluck('id')->all();
        $updated = [];
        foreach ($files as $name => $content) {
            $updated[$name] = $content."\n補一行。\n";
        }
        $commit = $this->publishSourceFiles($updated);
        $items = [];
        foreach ($updated as $name => $content) {
            $items[] = $this->item(basename($name, '.md'), $content, 'update');
        }
        $this->import($items, $commit)->assertOk();

        $this->assertSame($documents + 139, Documentation::count());
        $this->assertSame($edges, DocumentationImplementationLink::orderBy('id')->pluck('id')->all());
        $this->assertSame(139, Documentation::whereNotNull('citation_key')->where('status', Documentation::STATUS_PUBLISHED)->count());
    }

    /**
     * 來源節：導言一段、`## 來源`、清單。
     *
     * @param  list<string>  $lines
     */
    private static function sources(array $lines, string $lead = '導言。'): string
    {
        return $lead."\n\n## 來源\n\n".implode("\n", $lines)."\n";
    }

    /**
     * @param  list<string>  $sources
     */
    private function importResponse(string $slug, array $sources, string $lead = '導言。', string $action = 'create', bool $assertOk = true): TestResponse
    {
        $content = self::article($slug, '文章 '.$slug, self::sources($sources, $lead));
        $commit = $this->publishSourceFiles([$slug.'.md' => $content]);
        if (! Auth::check()) {
            $this->actingAsOwner();
        }

        $response = $this->import([$this->item($slug, $content, $action)], $commit);

        return $assertOk ? $response->assertOk() : $response;
    }

    /**
     * 匯入一篇文章，回傳文章 id。每次只放這一篇進 repo：其他文章不在清單上，狀態是 `removed`，不影響這次匯入。
     *
     * @param  list<string>  $sources
     */
    private function importArticle(string $slug, array $sources, string $lead = '導言。', string $action = 'create'): int
    {
        return (int) $this->importResponse($slug, $sources, $lead, $action)->json('data.0.article_id');
    }

    /**
     * 這篇文章的引用邊（述詞含沿改用解析到 `documentReferencedBy` 的），依 id 排序。
     *
     * @return Collection<int, DocumentationImplementationLink>
     */
    private function edges(int $articleId)
    {
        return DocumentationImplementationLink::with('relation')
            ->where('implementation_id', $articleId)
            ->whereIn('relation_id', Relation::withTrashed()->whereIn('name', ['documentReferencedBy', 'documentReferencedByNext'])->pluck('id'))
            ->orderBy('id')
            ->get();
    }

    /**
     * 這篇文章引用的文件，照邊建立的順序。
     *
     * @return Collection<int, Documentation>
     */
    private function citedDocuments(int $articleId)
    {
        $ids = $this->edges($articleId)->pluck('documentation_id')->map(fn ($id) => (int) $id)->all();
        $documents = Documentation::withTrashed()->with('scope')->whereIn('id', $ids)->get()->keyBy('id');

        return collect($ids)->map(fn (int $id) => $documents[$id])->values();
    }

    /**
     * 被引用的網頁：完整網址 => 回應（用 closure，每次請求各建一個）。其他請求照常交給假的 GitHub。
     * 每個抓標題的請求送出時的 transaction 層數記在 `$fetchLevels`：要在寫入的 transaction 外面抓。
     *
     * @param  array<string, Closure(): PromiseInterface>  $pages
     */
    private function fakeCitedPages(array $pages): void
    {
        $this->app->instance(CitationTitleFetcher::class, new CitationTitleFetcher);
        $this->overrideGitHub(function (Request $request) use ($pages) {
            if (isset($pages[$request->url()])) {
                $this->fetchLevels[] = DB::transactionLevel();

                return $pages[$request->url()]();
            }

            return str_contains($request->url(), 'api.github.com') ? null : Http::response('', 404);
        });
    }

    /** @return list<string> 抓標題的請求（不是打 GitHub 的），網址含 `$contains` 的 */
    private function titleRequests(string $contains = ''): array
    {
        return array_values(array_filter(
            array_map(fn (array $pair) => $pair[0]->url(), Http::recorded()->all()),
            fn (string $url) => ! str_contains($url, 'api.github.com') && str_contains($url, $contains),
        ));
    }

    /** 以訪客身分做請求，做完換回原本登入的使用者。 */
    private function asGuest(callable $requests): void
    {
        $user = Auth::user();
        Auth::forgetGuards();
        $requests();
        $this->actingAs($user);
    }

    /** @return list<MessageLogged> */
    private function citationSyncLogs(): array
    {
        return array_values(array_filter($this->capturedLogs, fn (MessageLogged $m) => str_contains($m->message, '文章引文')));
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function item(string $key, string $content, string $action, array $extra = []): array
    {
        return ['key' => $key, 'expected_blob_sha' => self::blobSha($content), 'action' => $action] + $extra;
    }

    /** @param  list<array<string, mixed>>  $items */
    private function import(array $items, string $commit): TestResponse
    {
        return $this->postJson('/api/article-sources/import', ['commit_sha' => $commit, 'items' => $items]);
    }
}
