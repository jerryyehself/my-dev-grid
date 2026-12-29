<?php

namespace Tests\Feature;

use App\Models\Documentation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Scope;
use App\Models\Technique;
use App\Services\NomenRecorder;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\Concerns\CapturesSecurityEvents;
use Tests\Concerns\CreatesArticleDocuments;
use Tests\TestCase;

/**
 * 文章的寫入端點（`/api/articles`），文章還存在 `documentations` 時：同一個修改從 `/api/documentations` 做，
 * 資料庫要變成完全一樣，前半段每個情境各走一次兩個端點，比對整個資料庫的結果。
 *
 * 後半段是不能寫的：另一個編號、專案、不是文章的文件、已刪除的，每一種都確認資料庫沒有動。
 * 新增的文章，以及已經存成作品的文章，在 `ArticleWorkWriteTest` 測。
 */
class ArticleWriteTest extends TestCase
{
    use CapturesSecurityEvents;
    use CreatesArticleDocuments;
    use RefreshDatabase;

    /** 寫文章會動到、或不該動到的資料表 */
    private const TABLES = [
        'documentations', 'documentation_technique', 'documentation_implementation', 'entity_relations', 'article_units', 'nomens',
        'implementations', 'article_contents', 'techniques', 'technique_implementation',
    ];

    private const BODY = "導言。\n\n## 甲 {#a}\n\n第一段。\n\n## 乙 {#b}\n\n第二段。\n\n## 來源\n\n- 一：https://example.com/one\n- 二：https://example.com/two\n";

    private int $post;

    /** @var array<string, Technique> */
    private array $techniques = [];

    /** @var array<string, Implementation> */
    private array $projects = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ReferenceDataSeeder::class);
        $this->post = Documentation::articleTypeId();
        $this->freezeSecond();
        foreach (['Alpha', 'Beta'] as $title) {
            $this->techniques[$title] = Technique::factory()->create(['title' => $title, 'version' => null, 'type' => $this->scope('framework')]);
        }
        foreach (['Site', 'Tool'] as $title) {
            $this->projects[$title] = Implementation::factory()->create(['title' => $title, 'type' => $this->scope('project')]);
        }
        $this->actingAsOwner();
    }

    private function scope(string $name): int
    {
        return Scope::where('name', $name)->sole()->id;
    }

    private function relation(string $name): int
    {
        return Relation::where('name', $name)->sole()->id;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function payload(array $fields = []): array
    {
        return $fields + [
            'type' => $this->post,
            'title' => '文章',
            'body' => self::BODY,
            'status' => 1,
            'creation_date' => '2026-10-01',
            'techniques' => [['id' => $this->techniques['Beta']->id, 'relation_id' => $this->relation('about')], ['id' => $this->techniques['Alpha']->id, 'relation_id' => $this->relation('about')]],
            'implementations' => [['id' => $this->projects['Site']->id, 'relation_id' => $this->relation('aboutProject')]],
        ];
    }

    /** 一篇已經連好技術、專案、引用、段落單位，也記過匯入名稱的文章。 */
    private function existingArticle(): Documentation
    {
        $id = $this->createArticleDocument($this->payload(['title' => '既有文章', 'note' => '備註']));
        $article = Documentation::findOrFail($id);
        app(NomenRecorder::class)->recordArticle($article, ['techniques' => ['Alpha'], 'projects' => ['Site']]);

        return $article;
    }

    /**
     * 每個情境：對一篇既有文章做的一連串寫入，每一步是 [方法, 要蓋掉的欄位, 要拿掉的欄位]。
     *
     * @return iterable<string, array{0: list<array{0: string, 1?: array<string, mixed>, 2?: list<string>}>, 1: int}>
     */
    public static function writes(): iterable
    {
        yield '修改內文：少一節、換一項來源' => [[['PUT', ['body' => "## 甲 {#a}\n\n改過。\n\n## 來源\n\n- 一：https://example.com/one\n- 三：https://example.com/three\n"]]], 200];
        yield '清空內文' => [[['PUT', ['body' => null]]], 200];
        yield '只改標題，不帶連結與內文' => [[['PUT', ['title' => '新標題'], ['body', 'status', 'creation_date', 'techniques', 'implementations']]], 200];
        yield '清空技術與專案' => [[['PUT', ['techniques' => [], 'implementations' => []]]], 200];
        yield 'PATCH 跟 PUT 一樣' => [[['PATCH', ['title' => '新標題']]], 200];
        yield '取消發布' => [[['PUT', ['status' => 0]]], 200];
        yield '取消發布後再發布' => [[['PUT', ['status' => 0]], ['PUT', ['status' => 1]]], 200];
        yield '改備註與網址' => [[['PUT', ['note' => '新的備註', 'url' => 'https://example.com/x', 'uri' => 'https://example.com/y']]], 200];
        yield '刪除' => [[['DELETE']], 200];
        yield '修改時段落 ID 重複' => [[['PUT', ['title' => '不會寫入', 'body' => "## 甲 {#a}\n\n一\n\n## 乙 {#a}\n\n二\n"]]], 422];
        yield '沒有標題' => [[['PUT', [], ['title']]], 422];
        yield '修改時沒有分類' => [[['PUT', [], ['type']]], 422];
        yield '分類不存在' => [[['PUT', ['type' => 999999]]], 422];
        yield '網址不是 http' => [[['PUT', ['url' => 'javascript:alert(1)']]], 422];
        yield '日期看不懂' => [[['PUT', ['creation_date' => 'not a date']]], 422];
        yield '技術不存在' => [[['PUT', ['techniques' => [['id' => 999999, 'relation_id' => 1]]]]], 422];
    }

    /**
     * @param  list<array{0: string, 1?: array<string, mixed>, 2?: list<string>}>  $steps
     */
    #[DataProvider('writes')]
    #[TestDox('文章還存成文件時，從文章端點修改跟從文件端點修改，資料庫與稽核紀錄完全相同')]
    public function test_a_write_has_the_same_result_as_through_documentations(array $steps, int $status): void
    {
        $article = $this->existingArticle();
        $before = $this->database();

        $results = [];
        foreach (['documentations', 'articles'] as $resource) {
            DB::beginTransaction();
            $this->captureLogs();
            foreach ($steps as $step) {
                [$method, $overrides, $without] = $step + [1 => [], 2 => []];
                $response = $this->json($method, "/api/{$resource}/{$article->id}", $method === 'DELETE' ? [] : Arr::except($this->payload($overrides), $without));
            }
            $results[$resource] = [
                'status' => $response->getStatusCode(),
                'errors' => $response->json('errors'),
                'database' => $this->database(),
                'audit' => $this->audit(),
            ];
            DB::rollBack();
        }

        $this->assertSame($status, $results['documentations']['status']);
        $this->assertSame($results['documentations'], $results['articles']);
        // 對照組：成功的真的有寫，失敗的什麼都沒寫
        $status === 422
            ? $this->assertSame($before, $results['articles']['database'])
            : $this->assertNotSame($before, $results['articles']['database']);
        foreach (['implementations', 'article_contents', 'techniques', 'technique_implementation', 'nomens'] as $table) {
            $this->assertSame($before[$table], $results['articles']['database'][$table], "{$table} 不該有變動");
        }
    }

    #[TestDox('既有的連結用了棄用的述詞時，照舊可以存檔；新的連結不行')]
    public function test_deprecated_predicates_follow_the_same_rule_as_documentations(): void
    {
        $article = $this->existingArticle();
        Relation::where('name', 'about')->update(['deprecated_at' => now()]);

        foreach (['documentations', 'articles'] as $resource) {
            $this->putJson("/api/{$resource}/{$article->id}", $this->payload(['title' => $resource]))->assertOk();
        }
        $this->postJson('/api/articles', $this->payload())->assertUnprocessable()->assertJsonValidationErrors(['techniques.0.relation_id']);
    }

    #[TestDox('新增與修改的回應，data 跟讀取那篇文章的回應逐字相同')]
    public function test_write_responses_have_the_same_shape_as_the_read_endpoint(): void
    {
        $hidden = Implementation::factory()->create(['type' => $this->scope('project'), 'is_visible' => false]);
        $links = ['implementations' => [
            ['id' => $hidden->id, 'relation_id' => $this->relation('aboutProject')],
            ['id' => $this->projects['Site']->id, 'relation_id' => $this->relation('aboutProject')],
        ]];

        $created = $this->postJson('/api/articles', $this->payload($links))->assertCreated()->assertJsonPath('message', 'Article created.');
        $id = $created->json('data.id');
        $this->assertSame(['data', 'message'], array_keys($created->json()));
        $this->assertSame($this->getJson("/api/articles/{$id}")->assertOk()->json(), $created->json('data'));
        // 技術與專案照 id 排，不照送來的順序；不公開的專案登入後看得到
        $this->assertSame([$this->techniques['Alpha']->id, $this->techniques['Beta']->id], $created->json('data.techniques.*.id'));
        $this->assertSame([$this->projects['Site']->id, $hidden->id], $created->json('data.implementations.*.id'));

        // 剛新增的存成作品，另一篇還存成文件
        foreach ([$id, $this->existingArticle()->id] as $id) {
            $updated = $this->putJson("/api/articles/{$id}", $this->payload(['title' => '新標題', 'techniques' => []]))->assertOk()->assertJsonPath('message', 'Article updated.');
            $this->assertSame(['data', 'message'], array_keys($updated->json()));
            $this->assertSame($this->getJson("/api/articles/{$id}")->json(), $updated->json('data'));
            $this->assertSame(['新標題', []], [$updated->json('data.title'), $updated->json('data.techniques')]);

            $this->assertSame(['message' => '新標題 was deleted.'], $this->deleteJson("/api/articles/{$id}")->assertOk()->json());
            $this->getJson("/api/articles/{$id}")->assertNotFound();
        }
    }

    #[TestDox('被引用的那一頁的標題，從文章端點新增、修改時一樣會去抓')]
    public function test_citation_titles_are_fetched(): void
    {
        $this->fakeCitationTitlePages(['example.com/*' => Http::response('<title>官方標題</title>', 200, ['Content-Type' => 'text/html'])]);

        $id = $this->postJson('/api/articles', $this->payload(['body' => "## 來源\n\n- https://example.com/one\n"]))->assertCreated()->json('data.id');
        $this->assertSame('官方標題', Documentation::where('citation_key', 'example.com/one')->sole()->title);

        $this->putJson("/api/articles/{$id}", $this->payload(['body' => "## 來源\n\n- https://example.com/two\n"]))->assertOk();
        $this->assertSame('官方標題', Documentation::where('citation_key', 'example.com/two')->sole()->title);
    }

    #[TestDox('分類不是文章時回 422：不能建出別種文件，也不能把文章改成別種文件')]
    public function test_only_the_article_scope_is_accepted(): void
    {
        $article = $this->existingArticle();
        $before = $this->database();

        foreach (['document', 'sourcesite', 'project'] as $name) {
            foreach ([['POST', '/api/articles'], ['PUT', "/api/articles/{$article->id}"], ['PATCH', "/api/articles/{$article->id}"]] as [$method, $url]) {
                $response = $this->json($method, $url, $this->payload(['type' => $this->scope($name), 'techniques' => [], 'implementations' => []]));
                $response->assertUnprocessable();
                $this->assertSame(['type'], array_keys($response->json('errors')), "{$method} {$name}");
            }
        }

        $this->assertSame($before, $this->database());
    }

    #[TestDox('文件的端點不能建出文章，也不能把別種文件改成文章：回 422 並指到文章的端點，什麼都不寫')]
    public function test_documentation_endpoints_never_make_an_article(): void
    {
        $document = Documentation::factory()->create(['type' => $this->scope('document'), 'body' => self::BODY]);
        $before = $this->database(raw: true);

        foreach ([['POST', '/api/documentations'], ['PUT', "/api/documentations/{$document->id}"], ['PATCH', "/api/documentations/{$document->id}"]] as [$method, $url]) {
            foreach ([$this->post, (string) $this->post] as $type) {
                $errors = $this->json($method, $url, $this->payload(['type' => $type]))->assertUnprocessable()->json('errors');
                $this->assertSame(['type'], array_keys($errors), $method);
                $this->assertStringContainsString('/api/articles', $errors['type'][0]);
            }
        }
        $this->assertSame($before, $this->database(raw: true));

        // 別的分類照常
        $this->putJson("/api/documentations/{$document->id}", ['type' => $this->scope('sourcesite'), 'title' => '改過'])->assertOk();
        $this->postJson('/api/documentations', ['type' => $this->scope('document'), 'title' => '新文件'])->assertCreated();
    }

    #[TestDox('授權規則不放行時，新增、修改、刪除都回 403，什麼都不寫')]
    public function test_every_write_asks_the_policy(): void
    {
        $article = $this->existingArticle();
        $before = $this->database();
        Gate::before(fn () => false);

        $this->postJson('/api/articles', $this->payload())->assertForbidden();
        $this->putJson("/api/articles/{$article->id}", $this->payload(['title' => '不會寫入']))->assertForbidden();
        $this->deleteJson("/api/articles/{$article->id}")->assertForbidden();

        $this->assertSame($before, $this->database());
    }

    #[TestDox('沒登入時，新增、修改、刪除都回 401，什麼都不寫')]
    public function test_guests_cannot_write(): void
    {
        $article = $this->existingArticle();
        $before = $this->database();
        auth()->forgetGuards();

        $this->postJson('/api/articles', $this->payload())->assertUnauthorized();
        $this->putJson("/api/articles/{$article->id}", $this->payload(['title' => '不會寫入']))->assertUnauthorized();
        $this->deleteJson("/api/articles/{$article->id}")->assertUnauthorized();
        // 沒登入時不透露編號存不存在
        $this->deleteJson('/api/articles/999999')->assertUnauthorized();

        $this->assertSame($before, $this->database());
    }

    /**
     * 編號固定的夾具：文章 14（草稿）與 22（已刪除）、文件 23（參考資料，跟文章 12 的新編號同號）、專案 5 與 14。
     * 用到它的測試都不新增文件，不會跟 PostgreSQL 的流水號相撞。
     */
    private function fixedIds(): void
    {
        Implementation::factory()->create(['id' => 5000005, 'type' => $this->scope('project')]);
        Implementation::factory()->create(['id' => 14, 'type' => $this->scope('project'), 'title' => '專案 14']);
        foreach ([12, 14, 22] as $id) {
            Documentation::factory()->create(['id' => $id, 'type' => $this->post, 'title' => "文章 {$id}", 'body' => '內文', 'status' => $id === 14 ? 0 : 1]);
        }
        Documentation::findOrFail(22)->delete();
        Documentation::factory()->create(['id' => 23, 'type' => $this->scope('sourcesite'), 'title' => '參考資料']);
    }

    /** @return iterable<string, array{int|string}> */
    public static function idsThatAreNotACurrentArticle(): iterable
    {
        yield '另一個編號（沒有別的東西用）' => [25];
        yield '另一個編號，剛好是別種文件' => [23];
        yield '專案' => [5000005];
        yield '已刪除的文章' => [22];
        yield '已刪除文章的另一個編號' => [33];
        yield '不存在' => [9999999];
        yield '前導零' => ['014'];
        yield '數字後面接字母' => ['14abc'];
        yield '小數' => ['14.0'];
        yield '超出 bigint 範圍' => ['99999999999999999999'];
    }

    #[DataProvider('idsThatAreNotACurrentArticle')]
    #[TestDox('不是文章目前的編號時，修改與刪除都回 404，什麼都不寫')]
    public function test_only_the_current_article_id_can_be_written(int|string $id): void
    {
        $this->fixedIds();
        $before = $this->database(raw: true);

        $this->assertNotFound($this->putJson("/api/articles/{$id}", $this->payload(['title' => '不會寫入'])));
        $this->assertNotFound($this->patchJson("/api/articles/{$id}", $this->payload(['title' => '不會寫入'])));
        $this->assertNotFound($this->deleteJson("/api/articles/{$id}"));
        // 先看編號、再驗證欄位，跟文件端點一樣
        $this->assertNotFound($this->putJson("/api/articles/{$id}"));

        $this->assertSame($before, $this->database(raw: true));
    }

    private function assertNotFound(TestResponse $response): void
    {
        $response->assertNotFound()->assertJsonMissingPath('errors');
    }

    #[TestDox('專案與文章同號時，寫到的是文章，專案不動；草稿也能寫')]
    public function test_a_project_with_the_same_number_is_never_written(): void
    {
        $this->fixedIds();
        $before = $this->database(raw: true);

        $this->putJson('/api/articles/14', ['type' => $this->post, 'title' => '改過'])->assertOk()->assertJsonPath('data.id', 14);
        $this->assertSame('改過', Documentation::findOrFail(14)->title);
        $this->assertSame($before['implementations'], $this->database(raw: true)['implementations']);

        $this->deleteJson('/api/articles/14')->assertOk();
        $this->assertSoftDeleted(Documentation::withTrashed()->findOrFail(14));
        $this->assertSame($before['implementations'], $this->database(raw: true)['implementations']);
    }

    #[TestDox('已經存成作品的文章：目前的編號可以寫，舊編號回 404；舊的那一列不動')]
    public function test_only_the_current_id_of_a_moved_article_can_be_written(): void
    {
        $this->fixedIds();
        Implementation::factory()->create(['id' => 25, 'type' => $this->scope('work'), 'title' => '文章 14']);
        DB::table('article_contents')->insert(['implementation_id' => 25, 'body' => '內文']);
        DB::table('documentations')->where('id', 14)->update(['deleted_at' => now()]);
        $before = $this->database(raw: true);

        $this->getJson('/api/articles/14')->assertOk()->assertJsonPath('id', 25);
        $this->assertNotFound($this->putJson('/api/articles/14', $this->payload(['title' => '不會寫入'])));
        $this->assertNotFound($this->deleteJson('/api/articles/14'));
        $this->assertSame($before, $this->database(raw: true));

        $this->putJson('/api/articles/25', ['type' => $this->post, 'title' => '改過'])->assertOk()->assertJsonPath('data.id', 25);
        $this->deleteJson('/api/articles/25')->assertOk();
        $after = $this->database(raw: true);
        $this->assertSame($before['documentations'], $after['documentations']);
        // 專案 14 也沒有動，只有文章那一列變了
        $this->assertSame(['改過'], array_values(array_diff(array_column($after['implementations'], 'title'), array_column($before['implementations'], 'title'))));
    }

    /**
     * 整個資料庫的內容，每一欄都在。新增的列在兩次寫入會拿到不同的流水號，所以預設把 id 換成看得懂的名稱
     * （文件用標題），並拿掉連結自己的 id。
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function database(bool $raw = false): array
    {
        $titles = DB::table('documentations')->pluck('title', 'id')->all();
        $units = DB::table('article_units')->pluck('unit_id', 'id')->all();

        $database = [];
        foreach (self::TABLES as $table) {
            $rows = DB::table($table)->get()->map(function (object $row) use ($table, $titles, $units, $raw): array {
                $row = (array) $row;
                if ($raw) {
                    return $row;
                }
                foreach (['documentation_id', 'article_id'] as $column) {
                    if (isset($row[$column])) {
                        $row[$column] = $titles[$row[$column]];
                    }
                }
                if ($table === 'entity_relations' && $row['entity_type'] === 'documentation') {
                    $row = ['subject_id' => $titles[$row['subject_id']], 'object_id' => $titles[$row['object_id']]] + $row;
                }
                if ($table === 'article_units') {
                    $row['parent_id'] = $units[$row['parent_id']] ?? null;
                }

                return in_array($table, ['implementations', 'techniques', 'nomens'], true) ? $row : Arr::except($row, ['id']);
            })->all();
            usort($rows, fn (array $a, array $b) => strcmp(json_encode($a), json_encode($b)));
            $database[$table] = $rows;
        }

        return $database;
    }

    /** @return list<array<string, mixed>> 這次請求留下的後台稽核紀錄，文件的 id 換成先後順序 */
    private function audit(): array
    {
        $order = [];

        return array_map(function (MessageLogged $event) use (&$order): array {
            $context = $event->context;
            if ($context['object'] === 'documentation') {
                $context['object_id'] = $order[$context['object_id']] ??= count($order);
            }

            return $context;
        }, $this->securityEvents('authz_admin'));
    }
}
