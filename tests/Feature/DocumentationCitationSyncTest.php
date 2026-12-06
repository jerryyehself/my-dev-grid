<?php

namespace Tests\Feature;

use App\Models\Documentation;
use App\Models\EntityRelation;
use App\Models\Relation;
use App\Models\Scope;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use LogicException;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * 後台新增、修改、刪除文章（`/api/documentations`）與還原文章時，引用的文件跟著重算發布狀態（`ArticleCitationLinker`）：
 * 至少一篇已發布、沒刪除的文章引用它才公開。後台改了內文也跟匯入一樣重新同步來源節的引用。
 * 用 `$this->seed()` 種出真正的分類與 `references` 述詞。補邊撞唯一索引的退路在 sqlite 與 pgsql 都要過。
 */
class DocumentationCitationSyncTest extends TestCase
{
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

    #[TestDox('後台新增已發布的文章：引用的文件一建立就公開')]
    public function test_creating_a_published_article_publishes_its_cited_documents(): void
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

        $response = $this->postJson('/api/documentations', [
            'type' => $this->post, 'title' => '撞邊的文章', 'status' => Documentation::STATUS_PUBLISHED,
            'body' => self::body(['- 搶先的：https://example.com/race', '- 之後的：https://example.com/after']),
        ])->assertCreated();

        $this->assertGreaterThan(0, $inserted);
        $id = (int) $response->json('data.id');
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
            $this->postJson('/api/documentations', [
                'type' => $this->post, 'title' => '撞邊的文章', 'status' => Documentation::STATUS_PUBLISHED,
                'body' => self::body(['- 搶先的：https://example.com/race']),
            ]);
            $this->fail('沒有丟錯');
        } catch (LogicException $e) {
            $this->assertStringContainsString('重查不到同一條邊', $e->getMessage());
        }

        $this->assertSame($count, Documentation::count());
    }

    /** @param  list<string>  $sources */
    private static function body(array $sources): string
    {
        return "導言。\n\n## 來源\n\n".implode("\n", $sources)."\n";
    }

    /** @param  list<string>  $sources */
    private function createArticle(array $sources, int $status): int
    {
        return (int) $this->postJson('/api/documentations', [
            'type' => $this->post, 'title' => '文章 '.bin2hex(random_bytes(3)), 'body' => self::body($sources), 'status' => $status,
        ])->assertCreated()->json('data.id');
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
