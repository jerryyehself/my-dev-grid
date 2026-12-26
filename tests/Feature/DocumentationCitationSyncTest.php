<?php

namespace Tests\Feature;

use App\Models\Documentation;
use App\Models\EntityRelation;
use App\Models\Relation;
use App\Models\Scope;
use App\Services\CitationTitleFetcher;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use LogicException;
use PHPUnit\Framework\Attributes\TestDox;
use RuntimeException;
use Tests\Concerns\CapturesSecurityEvents;
use Tests\Concerns\CreatesArticleDocuments;
use Tests\TestCase;

/**
 * 後台新增、修改、刪除文章（`/api/documentations`）與還原文章時，引用的文件跟著重算發布狀態（`ArticleCitationLinker`）：
 * 至少一篇已發布、沒刪除的文章引用它才公開。後台改了內文也跟匯入一樣重新同步來源節的引用。
 * 用 `$this->seed()` 種出真正的分類與 `references` 述詞。補邊撞唯一索引的退路在 sqlite 與 pgsql 都要過。
 */
class DocumentationCitationSyncTest extends TestCase
{
    use CapturesSecurityEvents;
    use CreatesArticleDocuments;
    use RefreshDatabase;

    private int $post;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        $this->post = (int) Scope::where('name', 'post')->orderBy('id')->value('id');
        $this->actingAsOwner();
    }

    #[TestDox('後台把草稿文章改成已發布：它引用的文件跟著公開')]
    public function test_publishing_a_draft_article_publishes_its_cited_documents(): void
    {
        $id = $this->createArticle(['- A：https://example.com/a', '- B：https://example.com/b'], Documentation::STATUS_DRAFT);
        $cited = $this->citedDocuments($id);
        $this->assertCount(2, $cited);
        $this->assertSame([Documentation::STATUS_DRAFT, Documentation::STATUS_DRAFT], $this->statuses($cited));
        $this->asGuest(fn () => $this->getJson("/api/documentations/{$cited[0]}")->assertNotFound());

        $this->updateArticle($id, ['status' => Documentation::STATUS_PUBLISHED]);

        $this->assertSame([Documentation::STATUS_PUBLISHED, Documentation::STATUS_PUBLISHED], $this->statuses($cited));
        $this->asGuest(fn () => $this->getJson("/api/documentations/{$cited[0]}")->assertOk());
    }

    #[TestDox('已發布的文章加上來源：引用的文件一建立就公開')]
    public function test_a_published_article_publishes_new_its_cited_documents(): void
    {
        $id = $this->createArticle(['- A：https://example.com/a'], Documentation::STATUS_PUBLISHED);

        $this->assertSame([Documentation::STATUS_PUBLISHED], $this->statuses($this->citedDocuments($id)));
    }

    #[TestDox('取消發布、刪除文章：只被它引用的文件變回草稿；還原後又公開')]
    public function test_unpublish_delete_and_restore(): void
    {
        $id = $this->createArticle(['- A：https://example.com/a'], Documentation::STATUS_PUBLISHED);
        $cited = $this->citedDocuments($id);

        $this->updateArticle($id, ['status' => Documentation::STATUS_DRAFT]);
        $this->assertSame([Documentation::STATUS_DRAFT], $this->statuses($cited));

        $this->updateArticle($id, ['status' => Documentation::STATUS_PUBLISHED]);
        $this->assertSame([Documentation::STATUS_PUBLISHED], $this->statuses($cited));

        $this->deleteJson("/api/documentations/{$id}")->assertOk();
        $this->assertSame([Documentation::STATUS_DRAFT], $this->statuses($cited));
        // 邊留著（文章是軟刪除），還原時才重算得回來
        $this->assertSame($cited, $this->citedDocuments($id));

        // 後台沒有還原的端點；還原寫在 model 事件，從哪裡還原都會重算
        Documentation::withTrashed()->findOrFail($id)->restore();
        $this->assertSame([Documentation::STATUS_PUBLISHED], $this->statuses($cited));
    }

    #[TestDox('還原的是草稿文章：引用的文件維持草稿')]
    public function test_restoring_a_draft_article_keeps_documents_draft(): void
    {
        $id = $this->createArticle(['- A：https://example.com/a'], Documentation::STATUS_DRAFT);
        $cited = $this->citedDocuments($id);
        $this->deleteJson("/api/documentations/{$id}")->assertOk();

        Documentation::withTrashed()->findOrFail($id)->restore();

        $this->assertSame([Documentation::STATUS_DRAFT], $this->statuses($cited));
    }

    #[TestDox('強制刪除已發布的文章：引用的文件變回草稿')]
    public function test_force_delete_sends_documents_back_to_draft(): void
    {
        $id = $this->createArticle(['- A：https://example.com/a'], Documentation::STATUS_PUBLISHED);
        $cited = $this->citedDocuments($id);

        Documentation::findOrFail($id)->forceDelete();

        $this->assertSame([Documentation::STATUS_DRAFT], $this->statuses($cited));
    }

    #[TestDox('另一篇已發布的文章也引用時，取消發布或刪除其中一篇，文件仍公開')]
    public function test_document_cited_by_another_published_article_stays_public(): void
    {
        $first = $this->createArticle(['- 共用：https://example.com/shared', '- 只有第一篇：https://example.com/only-first'], Documentation::STATUS_PUBLISHED);
        $second = $this->createArticle(['- 共用的另一種寫法：https://www.example.com/shared/'], Documentation::STATUS_PUBLISHED);
        [$shared, $onlyFirst] = $this->citedDocuments($first);
        $this->assertSame([$shared], $this->citedDocuments($second));

        $this->updateArticle($first, ['status' => Documentation::STATUS_DRAFT]);
        $this->assertSame([Documentation::STATUS_PUBLISHED, Documentation::STATUS_DRAFT], $this->statuses([$shared, $onlyFirst]));

        $this->deleteJson("/api/documentations/{$first}")->assertOk();
        $this->assertSame([Documentation::STATUS_PUBLISHED, Documentation::STATUS_DRAFT], $this->statuses([$shared, $onlyFirst]));

        // 最後一篇已發布的也取消發布：沒有已發布的文章引用了
        $this->updateArticle($second, ['status' => Documentation::STATUS_DRAFT]);
        $this->assertSame([Documentation::STATUS_DRAFT], $this->statuses([$shared]));
    }

    #[TestDox('後台改內文：拿掉的來源刪邊、新的來源建文件並連上，狀態跟著重算')]
    public function test_editing_the_body_resyncs_citations(): void
    {
        $id = $this->createArticle(['- A：https://example.com/a', '- B：https://example.com/b'], Documentation::STATUS_PUBLISHED);
        [$a, $b] = $this->citedDocuments($id);

        $this->updateArticle($id, ['body' => self::body(['- A：https://example.com/a', '- C：https://example.com/c'])]);

        $cited = $this->citedDocuments($id);
        $this->assertSame($a, $cited[0]);
        $this->assertCount(2, $cited);
        $c = Documentation::findOrFail($cited[1]);
        $this->assertSame(['C', 'example.com/c'], [$c->title, $c->citation_key]);
        // B 已經沒有文章引用：文件留著，變回草稿
        $this->assertSame([Documentation::STATUS_PUBLISHED, Documentation::STATUS_DRAFT, Documentation::STATUS_PUBLISHED], $this->statuses([$a, $b, $c->id]));
    }

    #[TestDox('只改標題不重新同步引用；不是文章的文件不讀來源節')]
    public function test_title_only_edits_and_non_articles_do_not_sync(): void
    {
        $id = $this->createArticle(['- A：https://example.com/a'], Documentation::STATUS_PUBLISHED);
        $edges = EntityRelation::orderBy('id')->get()->toArray();
        $listened = $this->countEdgeSelects($id);

        $this->updateArticle($id, ['title' => '改過的標題']);

        $this->assertSame(0, $listened());
        $this->assertSame($edges, EntityRelation::orderBy('id')->get()->toArray());

        $documentScope = (int) Scope::where('name', 'document')->value('id');
        $this->postJson('/api/documentations', ['type' => $documentScope, 'title' => '一般文件', 'body' => self::body(['- X：https://example.com/x']), 'status' => Documentation::STATUS_PUBLISHED])->assertCreated();
        $this->assertSame(0, Documentation::where('citation_key', 'example.com/x')->count());
    }

    #[TestDox('補邊時另一次同步搶先建了同一條邊：重查後照常完成，外層 transaction 沒壞')]
    public function test_edge_unique_conflict_falls_back_without_aborting_the_transaction(): void
    {
        $id = $this->createArticleDocument(['type' => $this->post, 'title' => '撞邊的文章', 'status' => Documentation::STATUS_PUBLISHED]);
        $relationId = (int) Relation::where('name', 'references')->value('id');
        $inserted = null;
        // 在「查這篇文章已有哪些邊」之後、補邊之前，搶先插入第一條邊：用查詢事件在那個 select 之後插入
        DB::listen(function (QueryExecuted $query) use (&$inserted, $relationId) {
            if ($inserted === null && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'entity_relations') && str_contains($query->sql, 'subject_id')) {
                $articleId = (int) DB::table('documentations')->where('title', '撞邊的文章')->value('id');
                $documentId = (int) DB::table('documentations')->where('citation_key', 'example.com/race')->value('id');
                // 先佔位：下面的 insert 也會觸發這個事件
                $inserted = 0;
                $inserted = DB::table('entity_relations')->insertGetId([
                    'entity_type' => 'documentation', 'subject_id' => $articleId, 'object_id' => $documentId, 'relation_id' => $relationId,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        $this->putJson("/api/documentations/{$id}", [
            'type' => $this->post, 'title' => '撞邊的文章', 'status' => Documentation::STATUS_PUBLISHED,
            'body' => self::body(['- 搶先的：https://example.com/race', '- 之後的：https://example.com/after']),
        ])->assertOk();

        $this->assertGreaterThan(0, $inserted);
        $edges = EntityRelation::where('subject_id', $id)->orderBy('id')->get();
        $this->assertSame([(int) $inserted], $edges->take(1)->pluck('id')->map(fn ($v) => (int) $v)->all());
        $this->assertCount(2, $edges);
        // 撞到之後的寫入（後面那條邊、狀態重算、段落單位）都在：外層的 transaction 沒有被弄壞
        $this->assertSame([Documentation::STATUS_PUBLISHED, Documentation::STATUS_PUBLISHED], $this->statuses($this->citedDocuments($id)));
        $this->assertTrue(Documentation::findOrFail($id)->units()->exists());
    }

    #[TestDox('撞唯一索引但重查不到那條邊：丟錯、整筆不寫，不當成已經有了')]
    public function test_edge_conflict_without_a_row_fails_loudly(): void
    {
        $id = $this->createArticleDocument(['type' => $this->post, 'title' => '撞邊的文章', 'status' => Documentation::STATUS_PUBLISHED]);
        $relationId = (int) Relation::where('name', 'references')->value('id');
        $inserted = null;
        DB::listen(function (QueryExecuted $query) use (&$inserted, $relationId) {
            if ($inserted === null && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'entity_relations') && str_contains($query->sql, 'subject_id')) {
                $inserted = 0;
                $inserted = DB::table('entity_relations')->insertGetId([
                    'entity_type' => 'documentation',
                    'subject_id' => (int) DB::table('documentations')->where('title', '撞邊的文章')->value('id'),
                    'object_id' => (int) DB::table('documentations')->where('citation_key', 'example.com/race')->value('id'),
                    'relation_id' => $relationId, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
        // 撞到、退回 savepoint 之後，重查之前那條邊消失（例如搶先的那一方後來刪掉了）
        Event::listen(TransactionRolledBack::class, function () use (&$inserted) {
            if ($inserted > 0) {
                DB::table('entity_relations')->where('id', $inserted)->delete();
            }
        });
        $count = Documentation::count();

        $this->withoutExceptionHandling();
        try {
            $this->putJson("/api/documentations/{$id}", [
                'type' => $this->post, 'title' => '撞邊的文章', 'status' => Documentation::STATUS_PUBLISHED,
                'body' => self::body(['- 搶先的：https://example.com/race']),
            ]);
            $this->fail('沒有丟錯');
        } catch (LogicException $e) {
            $this->assertStringContainsString('重查不到同一條邊', $e->getMessage());
        }

        $this->assertSame($count, Documentation::count());
        $this->assertNull(Documentation::findOrFail($id)->body);
    }

    #[TestDox('文章改成其他分類：引用邊刪掉、被引用的文件變回草稿，之後發布也不公開；不能再改回文章')]
    public function test_leaving_the_post_scope_unlinks_citations(): void
    {
        $id = $this->createArticle(['- A：https://example.com/a', '- 共用：https://example.com/shared'], Documentation::STATUS_PUBLISHED);
        $other = $this->createArticle(['- 共用：https://example.com/shared'], Documentation::STATUS_PUBLISHED);
        [$a, $shared] = $this->citedDocuments($id);
        $documentScope = (int) Scope::where('name', 'document')->value('id');
        $this->captureLogs();

        $this->updateArticle($id, ['type' => $documentScope]);

        $this->assertSame([], $this->citedDocuments($id));
        // 另一篇已發布的文章還引用「共用」：維持公開
        $this->assertSame([Documentation::STATUS_DRAFT, Documentation::STATUS_PUBLISHED], $this->statuses([$a, $shared]));
        $this->assertSame([$shared], $this->citedDocuments($other));
        $log = collect($this->capturedLogs)->firstWhere('message', '文章引文：文章改成其他分類，已刪除它的引用邊。');
        $this->assertSame(['documentation_id' => $id, 'detached' => 2], $log->context);

        // 不是文章了：取消發布再發布，引用的文件不會跟著公開（審查實測的情境）
        $this->updateArticle($id, ['status' => Documentation::STATUS_DRAFT]);
        $this->updateArticle($id, ['status' => Documentation::STATUS_PUBLISHED]);
        $this->assertSame([Documentation::STATUS_DRAFT], $this->statuses([$a]));

        // 文件不能改成文章，要從文章的端點新增
        $this->putJson("/api/documentations/{$id}", ['type' => $this->post, 'title' => '改回文章'])->assertUnprocessable()->assertJsonValidationErrors(['type']);
        $this->assertSame([], $this->citedDocuments($id));
    }

    #[TestDox('分類改變的不是文章、或只改了別的欄位：不動引用邊')]
    public function test_other_type_changes_keep_edges(): void
    {
        $id = $this->createArticle(['- A：https://example.com/a'], Documentation::STATUS_PUBLISHED);
        $cited = $this->citedDocuments($id);
        $documentScope = (int) Scope::where('name', 'document')->value('id');
        $sourcesite = (int) Scope::where('name', 'sourcesite')->value('id');

        // 不是文章的文件在兩種分類之間改，原本就沒有引用邊，什麼都不刪；直接用 model 改，不經過後台
        $plain = Documentation::create(['type' => $documentScope, 'title' => '一般文件', 'status' => Documentation::STATUS_PUBLISHED]);
        EntityRelation::create(['entity_type' => 'documentation', 'subject_id' => $plain->id, 'object_id' => $cited[0], 'relation_id' => Relation::where('name', 'references')->value('id')]);
        $plain->update(['type' => $sourcesite]);
        $this->assertSame([$cited[0]], $this->citedDocuments($plain->id));

        // 文章只改標題：不刪
        Documentation::findOrFail($id)->update(['title' => '新標題']);
        $this->assertSame($cited, $this->citedDocuments($id));

        // 用 model 直接改分類（不經過後台）也會刪
        Documentation::findOrFail($id)->update(['type' => $sourcesite]);
        $this->assertSame([], $this->citedDocuments($id));
    }

    #[TestDox('沒有測試替身時，後台存文章也會真的去抓被引用頁面的標題')]
    public function test_the_real_fetcher_is_wired_in(): void
    {
        // 拿掉 TestCase 預設綁的假抓取器，走正式環境的解析：容器用建構子的預設值。網址用 IP，不用查 DNS
        $this->app->offsetUnset(CitationTitleFetcher::class);
        Http::fake(['93.184.215.14/*' => Http::response('<title>抓到的官方標題</title>', 200, ['Content-Type' => 'text/html'])]);

        $id = $this->createArticle(['- 說明：http://93.184.215.14/page'], Documentation::STATUS_DRAFT);

        $this->assertSame('抓到的官方標題', Documentation::findOrFail($this->citedDocuments($id)[0])->title);
        Http::assertSentCount(1);
    }

    #[TestDox('後台改內文時，被引用頁面的標題在寫入的 transaction 外面先抓好')]
    public function test_titles_are_fetched_outside_the_write_transaction(): void
    {
        $base = DB::transactionLevel();
        $levels = [];
        $this->fakeCitationTitlePages(function (Request $request) use (&$levels) {
            $levels[] = DB::transactionLevel();

            return Http::response('<title>官方 '.basename((string) parse_url($request->url(), PHP_URL_PATH)).'</title>', 200, ['Content-Type' => 'text/html']);
        });

        $id = $this->createArticle(['- A：https://example.com/a'], Documentation::STATUS_DRAFT);
        $this->updateArticle($id, ['body' => self::body(['- A：https://example.com/a', '- B：https://example.com/b'])]);
        // 只改標題：不抓
        $this->updateArticle($id, ['title' => '只改標題']);

        $this->assertSame([$base, $base], $levels);
        $this->assertSame(['官方 a', '官方 b'], Documentation::whereIn('id', $this->citedDocuments($id))->orderBy('id')->pluck('title')->all());
    }

    #[TestDox('刪除文章時重算丟錯：刪除一起回滾，文章與被引用文件都不變')]
    public function test_destroy_rolls_back_when_the_recompute_fails(): void
    {
        $id = $this->createArticle(['- A：https://example.com/a'], Documentation::STATUS_PUBLISHED);
        [$a] = $this->citedDocuments($id);
        Documentation::saving(function (Documentation $document) use ($a) {
            if ($document->id === $a) {
                throw new RuntimeException('模擬的重算錯誤');
            }
        });

        $this->deleteJson("/api/documentations/{$id}")->assertServerError();

        $this->assertNull(Documentation::withTrashed()->findOrFail($id)->deleted_at);
        $this->assertSame([Documentation::STATUS_PUBLISHED], $this->statuses([$a]));
        $this->assertSame([$a], $this->citedDocuments($id));
    }

    #[TestDox('同步的 log：attached 是這次真的新建的邊數，撞到別人建好的不算')]
    public function test_log_counts_only_edges_actually_attached(): void
    {
        $id = $this->createArticleDocument(['type' => $this->post, 'title' => '撞邊的文章', 'status' => Documentation::STATUS_PUBLISHED]);
        $relationId = (int) Relation::where('name', 'references')->value('id');
        $inserted = null;
        DB::listen(function (QueryExecuted $query) use (&$inserted, $relationId) {
            if ($inserted === null && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'entity_relations') && str_contains($query->sql, 'subject_id')) {
                $inserted = 0;
                $inserted = DB::table('entity_relations')->insertGetId([
                    'entity_type' => 'documentation',
                    'subject_id' => (int) DB::table('documentations')->where('title', '撞邊的文章')->value('id'),
                    'object_id' => (int) DB::table('documentations')->where('citation_key', 'example.com/race')->value('id'),
                    'relation_id' => $relationId, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
        $this->captureLogs();

        $this->putJson("/api/documentations/{$id}", [
            'type' => $this->post, 'title' => '撞邊的文章', 'status' => Documentation::STATUS_PUBLISHED,
            'body' => self::body(['- 搶先的：https://example.com/race', '- 之後的：https://example.com/after']),
        ])->assertOk();

        $log = collect($this->capturedLogs)->firstWhere('message', '文章引文：已同步。');
        $this->assertSame(['created_documents' => 2, 'attached' => 1, 'detached' => 0], Arr::only($log->context, ['created_documents', 'attached', 'detached']));
    }

    #[TestDox('重算時找不到引用述詞：不動任何文件的狀態')]
    public function test_refresh_without_the_predicate_changes_nothing(): void
    {
        $id = $this->createArticle(['- A：https://example.com/a'], Documentation::STATUS_DRAFT);
        $cited = $this->citedDocuments($id);
        Relation::where('name', 'references')->update(['name' => 'referencesRenamed']);

        Documentation::findOrFail($id)->update(['status' => Documentation::STATUS_PUBLISHED]);

        $this->assertSame([Documentation::STATUS_DRAFT], $this->statuses($cited));
    }

    #[TestDox('引用述詞已棄用：邊還在，狀態照樣重算')]
    public function test_refresh_with_a_deprecated_predicate_still_recomputes(): void
    {
        $id = $this->createArticle(['- A：https://example.com/a'], Documentation::STATUS_PUBLISHED);
        $cited = $this->citedDocuments($id);
        $references = Relation::where('name', 'references')->firstOrFail();
        DB::table('relations')->whereIn('id', [$references->id, $references->reverse_id])->update(['deprecated_at' => now()]);

        Documentation::findOrFail($id)->update(['status' => Documentation::STATUS_DRAFT]);

        $this->assertSame([Documentation::STATUS_DRAFT], $this->statuses($cited));
    }

    #[TestDox('重算只看引用述詞的邊：其他述詞連過去的文件不動')]
    public function test_refresh_ignores_edges_with_other_predicates(): void
    {
        $id = $this->createArticle(['- A：https://example.com/a'], Documentation::STATUS_PUBLISHED);
        $cited = $this->citedDocuments($id);
        // 引文建的文件，但只用其他述詞連過來；狀態刻意是已發布，用其他述詞的邊重算的話會被改成草稿
        $other = Documentation::create(['type' => Scope::where('name', 'document')->value('id'), 'title' => '其他述詞連的', 'status' => Documentation::STATUS_PUBLISHED]);
        $other->forceFill(['citation_key' => 'example.com/other'])->save();
        EntityRelation::create(['entity_type' => 'documentation', 'subject_id' => $id, 'object_id' => $other->id, 'relation_id' => Relation::where('name', 'isReferencedBy')->value('id')]);

        Documentation::findOrFail($id)->update(['status' => Documentation::STATUS_DRAFT]);

        $this->assertSame([Documentation::STATUS_DRAFT, Documentation::STATUS_PUBLISHED], $this->statuses([...$cited, $other->id]));
    }

    /** @param  list<string>  $sources */
    private static function body(array $sources): string
    {
        return "導言。\n\n## 來源\n\n".implode("\n", $sources)."\n";
    }

    /** @param  list<string>  $sources */
    private function createArticle(array $sources, int $status): int
    {
        return $this->createArticleDocument([
            'type' => $this->post, 'title' => '文章 '.bin2hex(random_bytes(3)), 'body' => self::body($sources), 'status' => $status,
        ]);
    }

    /**
     * 後台更新：送整份表單（更新的驗證要 type、title），只換掉 `$changes` 的欄位。
     *
     * @param  array<string, mixed>  $changes
     */
    private function updateArticle(int $id, array $changes): void
    {
        $article = Documentation::findOrFail($id);
        $this->putJson("/api/documentations/{$id}", $changes + [
            'type' => $article->type, 'title' => $article->title, 'body' => $article->body, 'status' => (int) $article->status,
        ])->assertOk();
    }

    /**
     * 這篇文章用 references 連過去的文件 id，照邊建立的順序。
     *
     * @return list<int>
     */
    private function citedDocuments(int $articleId): array
    {
        return EntityRelation::where('entity_type', 'documentation')
            ->where('subject_id', $articleId)
            ->where('relation_id', Relation::where('name', 'references')->value('id'))
            ->orderBy('id')
            ->pluck('object_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function statuses(array $ids): array
    {
        $statuses = Documentation::withTrashed()->whereIn('id', $ids)->pluck('status', 'id');

        return array_map(fn (int $id) => (int) $statuses[$id], $ids);
    }

    /** 之後查這篇文章連出去的邊的次數（同步會先查一次）。 */
    private function countEdgeSelects(int $articleId): Closure
    {
        $count = 0;
        DB::listen(function (QueryExecuted $query) use (&$count, $articleId) {
            if (str_contains($query->sql, 'entity_relations') && str_contains($query->sql, 'subject_id') && in_array($articleId, $query->bindings, false)) {
                $count++;
            }
        });

        return function () use (&$count) {
            return $count;
        };
    }

    /** 以訪客身分做請求，做完換回原本登入的使用者。 */
    private function asGuest(callable $requests): void
    {
        $user = Auth::user();
        Auth::forgetGuards();
        $requests();
        $this->actingAs($user);
    }
}
