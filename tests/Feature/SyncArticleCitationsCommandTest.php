<?php

namespace Tests\Feature;

use App\Models\Documentation;
use App\Models\EntityRelation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Scope;
use App\Services\ArticleSourceParser;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestDox;
use RuntimeException;
use Tests\Concerns\CapturesSecurityEvents;
use Tests\Concerns\MovesArticlesToWorks;
use Tests\TestCase;

/**
 * `articles:sync-citations`：替已經在站上的文章回填來源節的引用（`ArticleCitationLinker::sync()`）。
 * 同步規則本身在 `ArticleSourceCitationsTest`；這裡驗指令的外殼：哪些文章會跑、`--dry-run` 不留任何寫入、
 * 重跑 0 變更、印出的筆數、結束碼。文章用 `Documentation::create()` 直接建（不經過後台或匯入，所以還沒有引用邊），
 * 模擬引文功能上線前就在站上的文章。
 */
class SyncArticleCitationsCommandTest extends TestCase
{
    use CapturesSecurityEvents;
    use MovesArticlesToWorks;
    use RefreshDatabase;

    private int $post;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        $this->post = (int) Scope::where('name', 'post')->orderBy('id')->value('id');
    }

    #[TestDox('--dry-run 印出筆數，資料庫一列都沒變，log 帶 dry_run')]
    public function test_dry_run_writes_nothing(): void
    {
        $this->article(['- A：https://example.com/a', '- B：https://example.com/b'], Documentation::STATUS_PUBLISHED);
        $this->article(['- B：https://example.com/b', '- C：https://example.com/c'], Documentation::STATUS_DRAFT);
        $before = $this->dump();
        $this->captureLogs();

        $this->artisan('articles:sync-citations', ['--dry-run' => true])
            ->expectsTable(['項目', '同步前', '同步後', '新增', '移除'], [
                ['引文建立的文件（不含已刪除）', 0, 3, 3, 0],
                ['其中已發布', 0, 2, 2, 0],
                ['引用邊', 0, 4, 4, 0],
            ])
            ->expectsOutputToContain('共 2 篇文章（--dry-run，已回滾，沒有寫入）')
            ->assertSuccessful();

        $this->assertSame($before, $this->dump());
        $synced = array_values(array_filter($this->capturedLogs, fn (MessageLogged $m) => $m->message === '文章引文：已同步。'));
        $this->assertCount(2, $synced);
        foreach ($synced as $log) {
            $this->assertTrue($log->context['dry_run']);
        }
        // 指令結束後 dry_run 不再帶在之後的 log 上
        $this->captureLogs();
        logger()->info('之後的 log');
        $this->assertArrayNotHasKey('dry_run', collect($this->capturedLogs)->firstWhere('message', '之後的 log')->context);
    }

    #[TestDox('實際執行：建文件與引用邊、重算狀態；重跑 0 變更，資料列完全相同')]
    public function test_real_run_is_idempotent(): void
    {
        $published = $this->article(['- A：https://example.com/a', '- B：https://example.com/b'], Documentation::STATUS_PUBLISHED);
        $draft = $this->article(['- B：https://example.com/b', '- C：https://example.com/c'], Documentation::STATUS_DRAFT);

        $this->artisan('articles:sync-citations')
            ->expectsTable(['項目', '同步前', '同步後', '新增', '移除'], [
                ['引文建立的文件（不含已刪除）', 0, 3, 3, 0],
                ['其中已發布', 0, 2, 2, 0],
                ['引用邊', 0, 4, 4, 0],
            ])
            ->assertSuccessful();

        $statuses = Documentation::whereNotNull('citation_key')->orderBy('citation_key')->pluck('status', 'citation_key')->map(fn ($s) => (int) $s)->all();
        $this->assertSame(['example.com/a' => 1, 'example.com/b' => 1, 'example.com/c' => 0], $statuses);
        $this->assertSame(2, EntityRelation::where('subject_id', $published->id)->count());
        $this->assertSame(2, EntityRelation::where('subject_id', $draft->id)->count());

        $after = $this->dump();
        $this->travel(5)->minutes();
        $this->artisan('articles:sync-citations')
            ->expectsTable(['項目', '同步前', '同步後', '新增', '移除'], [
                ['引文建立的文件（不含已刪除）', 3, 3, 0, 0],
                ['其中已發布', 2, 2, 0, 0],
                ['引用邊', 4, 4, 0, 0],
            ])
            ->assertSuccessful();
        $this->assertSame($after, $this->dump());
    }

    #[TestDox('只跑沒刪除的文章：已刪除的文章、不是文章的文件都不讀')]
    public function test_only_live_articles_are_synced(): void
    {
        $this->article(['- A：https://example.com/a'], Documentation::STATUS_PUBLISHED);
        $this->article(['- 已刪除：https://example.com/deleted'], Documentation::STATUS_PUBLISHED)->delete();
        Documentation::create(['type' => Scope::where('name', 'document')->value('id'), 'title' => '一般文件', 'body' => self::body(['- 文件：https://example.com/document']), 'status' => Documentation::STATUS_PUBLISHED]);

        $this->artisan('articles:sync-citations')->expectsOutputToContain('共 1 篇文章')->assertSuccessful();

        $this->assertSame(['example.com/a'], Documentation::whereNotNull('citation_key')->pluck('citation_key')->all());
    }

    #[TestDox('兩種存法的文章都會同步，引用邊合計；重跑不變')]
    public function test_works_and_documents_are_both_synced(): void
    {
        $document = $this->article(['- A：https://example.com/a'], Documentation::STATUS_DRAFT);
        $works = [];
        foreach (['已發布' => true, '草稿' => false, '已刪除' => true] as $title => $visible) {
            $works[$title] = Implementation::create(['type' => Scope::where('name', 'work')->value('id'), 'title' => $title, 'is_visible' => $visible]);
            $works[$title]->articleContent()->create(['body' => self::body(['- A：https://example.com/a', "- {$title}：https://example.com/{$works[$title]->id}"])]);
        }
        $works['已刪除']->delete();

        $this->artisan('articles:sync-citations')
            ->expectsTable(['項目', '同步前', '同步後', '新增', '移除'], [
                ['引文建立的文件（不含已刪除）', 0, 3, 3, 0],
                ['其中已發布', 0, 2, 2, 0],
                ['引用邊', 0, 5, 5, 0],
            ])
            ->expectsOutputToContain('共 3 篇文章')
            ->assertSuccessful();

        $this->assertSame(1, EntityRelation::where('subject_id', $document->id)->count());
        $this->assertSame([2, 2, 0], array_map(fn (Implementation $work) => $work->documentations()->count(), array_values($works)));

        $before = [$this->dump(), DB::table('documentation_implementation')->get()->all()];
        $this->travel(5)->minutes();
        $this->artisan('articles:sync-citations')->assertSuccessful();
        $this->assertEquals($before, [$this->dump(), DB::table('documentation_implementation')->get()->all()]);
    }

    #[TestDox('引用邊只算沒刪除的文章：搬成作品後，舊的那一列留著的邊不會重複算')]
    public function test_edges_of_moved_documents_are_not_counted_twice(): void
    {
        $article = $this->article(['- A：https://example.com/a', '- B：https://example.com/b'], Documentation::STATUS_PUBLISHED);
        $this->artisan('articles:sync-citations')->assertSuccessful();
        $work = $this->moveArticleToWork($article);
        // 已刪除的作品、只是用同一個述詞連過來的專案，也都不算
        $cited = Documentation::where('citation_key', 'example.com/a')->sole();
        $deleted = Implementation::factory()->create();
        $deleted->articleContent()->create(['body' => '']);
        foreach ([$deleted, Implementation::factory()->create()] as $implementation) {
            $implementation->documentations()->attach($cited, ['relation_id' => Relation::where('name', 'documentReferencedBy')->value('id')]);
        }
        $deleted->delete();
        $this->assertSame([2, 4], [EntityRelation::count(), DB::table('documentation_implementation')->count()]);

        $this->artisan('articles:sync-citations')
            ->expectsTable(['項目', '同步前', '同步後', '新增', '移除'], [
                ['引文建立的文件（不含已刪除）', 2, 2, 0, 0],
                ['其中已發布', 2, 2, 0, 0],
                ['引用邊', 2, 2, 0, 0],
            ])
            ->assertSuccessful();
        $this->assertSame(2, $work->documentations()->count());
    }

    #[TestDox('抓標題的期間才被刪除的文章跳過，其他的照常同步')]
    public function test_an_article_deleted_while_running_is_skipped(): void
    {
        $gone = $this->article(['- A：https://example.com/a'], Documentation::STATUS_PUBLISHED);
        $this->article(['- B：https://example.com/b'], Documentation::STATUS_PUBLISHED);
        $this->fakeCitationTitlePages(['example.com/*' => function () use ($gone) {
            DB::table('documentations')->where('id', $gone->id)->update(['deleted_at' => now()]);

            return Http::response('', 404);
        }]);

        $this->artisan('articles:sync-citations')->expectsOutputToContain('共 1 篇文章')->assertSuccessful();

        $this->assertSame(['example.com/b'], Documentation::whereNotNull('citation_key')->pluck('citation_key')->all());
    }

    #[TestDox('網址對到已刪除的文件：印出警告碼與文章 id，結束碼照樣成功')]
    public function test_per_item_warnings_are_listed(): void
    {
        $article = $this->article(['- A：https://example.com/a', '- B：https://example.com/b'], Documentation::STATUS_PUBLISHED);
        $this->artisan('articles:sync-citations')->assertSuccessful();
        Documentation::where('citation_key', 'example.com/a')->firstOrFail()->delete();

        $this->artisan('articles:sync-citations')
            ->expectsOutputToContain("警告 citation_document_deleted：1 筆，文章 id {$article->id}")
            ->assertSuccessful();
    }

    #[TestDox('找不到 references 述詞：每篇都沒建邊，結束碼是失敗，什麼都不寫')]
    public function test_missing_predicate_fails(): void
    {
        $article = $this->article(['- A：https://example.com/a'], Documentation::STATUS_PUBLISHED);
        Relation::where('name', 'references')->update(['name' => 'referencesRenamed']);
        $before = $this->dump();

        $this->artisan('articles:sync-citations')
            ->expectsOutputToContain("警告 citation_predicate_missing：1 筆，文章 id {$article->id}")
            ->assertFailed();

        $this->assertSame($before, $this->dump());
    }

    #[TestDox('引用述詞已棄用而沒有改用對象：結束碼是失敗')]
    public function test_deprecated_predicate_fails(): void
    {
        $this->article(['- A：https://example.com/a'], Documentation::STATUS_PUBLISHED);
        $references = Relation::where('name', 'references')->firstOrFail();
        DB::table('relations')->whereIn('id', [$references->id, $references->reverse_id])->update(['deprecated_at' => now()]);

        $this->artisan('articles:sync-citations')
            ->expectsOutputToContain('警告 citation_predicate_deprecated')
            ->assertFailed();
        $this->assertSame(0, EntityRelation::count());
    }

    #[TestDox('找不到 post 分類：結束碼是失敗，不跑')]
    public function test_missing_post_scope_fails(): void
    {
        Scope::where('name', 'post')->firstOrFail()->delete();

        $this->artisan('articles:sync-citations')
            ->expectsOutputToContain('找不到 post 分類')
            ->assertFailed();
    }

    #[TestDox('同步途中丟錯：--dry-run 整批回滾；實際執行留下已完成的文章，重跑補齊')]
    public function test_failure_midway(): void
    {
        $first = $this->article(['- A：https://example.com/a'], Documentation::STATUS_PUBLISHED);
        $second = $this->article(['- B：https://example.com/b'], Documentation::STATUS_PUBLISHED);
        // 第二篇補邊時資料庫出錯
        $fail = true;
        $inserts = 0;
        DB::listen(function (QueryExecuted $query) use (&$fail, &$inserts) {
            if ($fail && str_starts_with(strtolower($query->sql), 'insert into') && str_contains($query->sql, 'entity_relations') && ++$inserts % 2 === 0) {
                throw new RuntimeException('模擬的資料庫錯誤');
            }
        });
        $before = $this->dump();

        $this->assertThrowsWithMessage(fn () => $this->artisan('articles:sync-citations', ['--dry-run' => true])->run(), '模擬的資料庫錯誤');
        $this->assertSame($before, $this->dump());

        $this->assertThrowsWithMessage(fn () => $this->artisan('articles:sync-citations')->run(), '模擬的資料庫錯誤');
        $this->assertSame(1, EntityRelation::where('subject_id', $first->id)->count());
        $this->assertSame(0, EntityRelation::where('subject_id', $second->id)->count());

        $fail = false;
        $this->artisan('articles:sync-citations')->assertSuccessful();
        $this->assertSame(1, EntityRelation::where('subject_id', $second->id)->count());
    }

    #[TestDox('專案附帶的 10 篇已發布文章：回填 139 個文件、142 條邊，全部公開；重跑不變')]
    public function test_published_article_fixtures(): void
    {
        $parser = new ArticleSourceParser;
        $files = glob(base_path('tests/Unit/fixtures/articles/*.md'));
        $this->assertCount(10, $files);
        foreach ($files as $path) {
            $parsed = $parser->parse((string) file_get_contents($path));
            Documentation::create(['type' => $this->post, 'title' => $parsed['title'], 'body' => $parsed['body'], 'status' => Documentation::STATUS_PUBLISHED]);
        }

        $this->artisan('articles:sync-citations', ['--dry-run' => true])
            ->expectsTable(['項目', '同步前', '同步後', '新增', '移除'], [
                ['引文建立的文件（不含已刪除）', 0, 139, 139, 0],
                ['其中已發布', 0, 139, 139, 0],
                ['引用邊', 0, 142, 142, 0],
            ])
            ->assertSuccessful();
        $this->assertSame(0, EntityRelation::count());

        $this->artisan('articles:sync-citations')->assertSuccessful();
        $this->assertSame(139, Documentation::whereNotNull('citation_key')->count());
        $this->assertSame(142, EntityRelation::count());

        $this->artisan('articles:sync-citations')
            ->expectsTable(['項目', '同步前', '同步後', '新增', '移除'], [
                ['引文建立的文件（不含已刪除）', 139, 139, 0, 0],
                ['其中已發布', 139, 139, 0, 0],
                ['引用邊', 142, 142, 0, 0],
            ])
            ->assertSuccessful();
    }

    #[TestDox('--refresh-titles：備案標題換成官方標題，--dry-run 只印不寫，後台改過與作者指定的不抓')]
    public function test_refresh_titles(): void
    {
        $first = $this->article([
            '- A：https://example.com/a',
            '- B：https://example.com/b',
            '- https://example.com/c',
            '- [D](https://example.com/d "作者的 D")',
            '- E：https://example.com/e',
            '- F：https://example.com/f',
            '- G：https://example.com/g',
        ], Documentation::STATUS_PUBLISHED);
        $this->article(['- F 的另一種說法：https://www.example.com/f/'], Documentation::STATUS_DRAFT);
        // 引文功能剛上線時的樣子：建文件時沒抓標題（測試預設不送請求），標題是說明或網址
        $this->artisan('articles:sync-citations')->assertSuccessful();
        $ids = Documentation::whereNotNull('citation_key')->pluck('id', 'citation_key');
        Documentation::findOrFail($ids['example.com/e'])->update(['title' => '後台改的 E']);
        Documentation::findOrFail($ids['example.com/g'])->delete();
        // 標題剛好是另一篇文章的說明：也算備案
        Documentation::findOrFail($ids['example.com/f'])->update(['title' => 'F 的另一種說法']);

        $page = fn (string $title) => Http::response("<title>{$title}</title>", 200, ['Content-Type' => 'text/html']);
        $this->fakeCitationTitlePages([
            'example.com/a' => $page('官方 A'),
            'example.com/b' => Http::response('', 404),
            'example.com/c' => $page('官方 C'),
            'example.com/d' => $page('不該抓 D'),
            'example.com/e' => $page('不該抓 E'),
            'example.com/f' => $page('官方 F'),
            'example.com/g' => $page('不該抓 G'),
        ]);
        $expected = [
            [$ids['example.com/a'], 'A', '官方 A'],
            [$ids['example.com/c'], 'https://example.com/c', '官方 C'],
            [$ids['example.com/f'], 'F 的另一種說法', '官方 F'],
        ];
        $before = $this->dump();

        $this->artisan('articles:sync-citations', ['--dry-run' => true, '--refresh-titles' => true])
            ->expectsTable(['文件 id', '原本的標題', '新的標題'], $expected)
            ->expectsOutputToContain('改了 3 個文件的標題')
            ->assertSuccessful();
        $this->assertSame($before, $this->dump());

        $this->artisan('articles:sync-citations', ['--refresh-titles' => true])
            ->expectsTable(['文件 id', '原本的標題', '新的標題'], $expected)
            ->assertSuccessful();

        $titles = Documentation::withTrashed()->whereNotNull('citation_key')->orderBy('citation_key')->pluck('title', 'citation_key')->all();
        $this->assertSame([
            'example.com/a' => '官方 A',
            'example.com/b' => 'B',
            'example.com/c' => '官方 C',
            'example.com/d' => '作者的 D',
            'example.com/e' => '後台改的 E',
            'example.com/f' => '官方 F',
            'example.com/g' => 'G',
        ], $titles);
        $fetched = collect(Http::recorded())->map(fn (array $pair) => $pair[0]->url())->unique()->sort()->values()->all();
        $this->assertSame(['https://example.com/a', 'https://example.com/b', 'https://example.com/c', 'https://example.com/f'], $fetched);
        $this->assertSame(1, $first->fresh()->status);

        // --dry-run 與實際執行各抓一次那 4 頁
        $this->assertCount(8, Http::recorded());

        // 重跑：已經是官方標題的不再抓，只剩抓不到的 B 再試一次
        $this->artisan('articles:sync-citations', ['--refresh-titles' => true])
            ->expectsOutputToContain('改了 0 個文件的標題')
            ->assertSuccessful();
        $this->assertSame('https://example.com/b', Http::recorded()->last()[0]->url());
        $this->assertCount(9, Http::recorded());
    }

    #[TestDox('回填新建文件時，標題在每篇文章的 transaction 外面先抓好')]
    public function test_backfill_fetches_titles_outside_the_transaction(): void
    {
        $this->article(['- A：https://example.com/a'], Documentation::STATUS_PUBLISHED);
        $base = DB::transactionLevel();
        $levels = [];
        $this->fakeCitationTitlePages(function () use (&$levels) {
            $levels[] = DB::transactionLevel();

            return Http::response('<title>官方 A</title>', 200, ['Content-Type' => 'text/html']);
        });

        $this->artisan('articles:sync-citations')->assertSuccessful();

        $this->assertSame([$base], $levels);
        $this->assertSame('官方 A', Documentation::where('citation_key', 'example.com/a')->value('title'));
    }

    private function assertThrowsWithMessage(callable $run, string $message): void
    {
        try {
            $run();
            $this->fail('沒有丟錯');
        } catch (RuntimeException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    /** @param  list<string>  $sources */
    private static function body(array $sources): string
    {
        return "導言。\n\n## 來源\n\n".implode("\n", $sources)."\n";
    }

    /** @param  list<string>  $sources */
    private function article(array $sources, int $status): Documentation
    {
        return Documentation::create(['type' => $this->post, 'title' => '文章 '.bin2hex(random_bytes(3)), 'body' => self::body($sources), 'status' => $status]);
    }

    /**
     * 這支指令會寫的三張表的全部內容（含已刪除的列、時間戳），比對前後是否一列都沒變。
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function dump(): array
    {
        return [
            'documentations' => DB::table('documentations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'entity_relations' => DB::table('entity_relations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'scopes' => DB::table('scopes')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ];
    }
}
