<?php

namespace Tests\Feature;

use App\Models\ArticleContent;
use App\Models\Documentation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Scope;
use App\Models\Technique;
use App\Services\SaveReposDataService;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\Concerns\CapturesSecurityEvents;
use Tests\Concerns\CreatesArticleDocuments;
use Tests\Concerns\MovesArticlesToWorks;
use Tests\TestCase;

/**
 * 文章存成作品（`implementations` 加 `article_contents`）時的寫入。
 *
 * 前半段是對照：同一串寫入，一次先寫在文件上、再把結果搬成作品，一次先搬、再寫在作品上，兩邊讀起來要一樣。
 * 後半段是只有作品才有的規則：述詞與分類的換算、不收的欄位、跟專案分開、連結不會被別的端點拿掉。
 */
class ArticleWorkWriteTest extends TestCase
{
    use CapturesSecurityEvents;
    use CreatesArticleDocuments;
    use MovesArticlesToWorks;
    use RefreshDatabase;

    private const BODY = "導言。\n\n## 甲 {#a}\n\n第一段。\n\n## 乙 {#b}\n\n第二段。\n\n## 來源\n\n- 一：https://example.com/one\n- 二：https://example.com/two\n";

    private const LINKS = ['techniques', 'implementations'];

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
        foreach (['Site' => true, 'Hidden' => false] as $title => $visible) {
            $this->projects[$title] = Implementation::factory()->create(['title' => $title, 'type' => $this->scope('project'), 'is_visible' => $visible]);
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
     * 述詞與分類照文件的那一套，跟編輯畫面送的一樣。
     *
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
            'implementations' => [['id' => $this->projects['Site']->id, 'relation_id' => $this->relation('aboutProject')], ['id' => $this->projects['Hidden']->id, 'relation_id' => $this->relation('aboutProject')]],
        ];
    }

    /** @param  array<string, mixed>  $fields */
    private function createWork(array $fields = []): Implementation
    {
        return Implementation::findOrFail($this->postJson('/api/articles', $this->payload($fields))->assertCreated()->json('data.id'));
    }

    /** 搬移的測試輔助只搬文章與連結，段落單位在這裡跟著換過去。 */
    private function move(Documentation $article): Implementation
    {
        $work = $this->moveArticleToWork($article->refresh());
        DB::table('article_units')->where('article_id', $article->id)->update(['article_id' => null, 'implementation_id' => $work->id]);

        return $work;
    }

    /**
     * 每個情境是對一篇既有文章做的一連串寫入，每一步是 [方法, 要蓋掉的欄位, 要拿掉的欄位]。
     *
     * @return iterable<string, array{list<array{0: string, 1?: array<string, mixed>, 2?: list<string>}>}>
     */
    public static function writes(): iterable
    {
        yield '修改內文：少一節、換一項來源' => [[['PUT', ['body' => "## 甲 {#a}\n\n改過。\n\n## 來源\n\n- 一：https://example.com/one\n- 三：https://example.com/three\n"]]]];
        yield '內文逐字保存：頭尾空白、CRLF、tab、反斜線、emoji' => [[['PUT', ['body' => "\r\n  導言\t🙂 `C:\\dir`  \r\n\r\n## 甲 {#a}\r\n\r\n「全形」 \n\n\n"]]]];
        yield '清空內文' => [[['PUT', ['body' => null]]]];
        yield '只改標題，不帶連結與內文' => [[['PUT', ['title' => '新標題'], ['body', 'status', 'creation_date', ...self::LINKS]]]];
        yield '拿掉日期' => [[['PUT', ['creation_date' => null]]]];
        yield '清空技術與專案' => [[['PUT', ['techniques' => [], 'implementations' => []]]]];
        yield 'PATCH 跟 PUT 一樣' => [[['PATCH', ['title' => '新標題']]]];
        yield '取消發布' => [[['PUT', ['status' => 0]]]];
        yield 'status 是 null' => [[['PUT', ['status' => null]]]];
        yield 'status 是 1 以外的數字' => [[['PUT', ['status' => 2]]]];
        yield '取消發布後再發布' => [[['PUT', ['status' => 0]], ['PUT', ['status' => 1]]]];
        yield '刪除' => [[['DELETE']]];
    }

    /** @param  list<array{0: string, 1?: array<string, mixed>, 2?: list<string>}>  $steps */
    #[DataProvider('writes')]
    #[TestDox('同一串修改寫在作品上，跟寫在文件上再搬成作品，資料與讀取結果完全相同')]
    public function test_updating_a_work_reads_the_same_as_updating_a_document(array $steps): void
    {
        $article = Documentation::findOrFail($this->createArticleDocument($this->payload()));
        $deletes = $steps[0][0] === 'DELETE';

        $results = $this->bothWays(
            function () use ($article, $steps, $deletes) {
                $this->write($steps, $article->id);

                return $deletes ? null : $this->move($article)->id;
            },
            function () use ($article, $steps, $deletes) {
                $id = $this->move($article)->id;
                $this->write($steps, $id);

                return $deletes ? null : $id;
            },
        );

        $this->assertSame($results[0], $results[1]);
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function creations(): iterable
    {
        yield '已發布' => [[], []];
        yield '草稿' => [['status' => 0], []];
        yield '只有必填欄位' => [[], ['body', 'status', 'creation_date', ...self::LINKS]];
        yield '內文是 null' => [['body' => null], []];
        yield '內文頭尾有空白與 CRLF' => [['body' => "\r\n  導言 \r\n\n"], []];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  list<string>  $without
     */
    #[DataProvider('creations')]
    #[TestDox('新增的文章直接存成作品，跟先建成文件再搬成作品，資料與讀取結果完全相同')]
    public function test_a_new_article_reads_the_same_as_a_moved_document(array $fields, array $without): void
    {
        $payload = Arr::except($this->payload($fields), $without);

        $results = $this->bothWays(
            fn () => $this->move(Documentation::findOrFail($this->createArticleDocument($payload)))->id,
            function () use ($payload) {
                // 用掉一個文件的編號，被引用文件的編號才會跟另一邊相同
                Documentation::factory()->create()->forceDelete();

                return $this->postJson('/api/articles', $payload)->assertCreated()->json('data.id');
            },
        );

        $this->assertSame($results[0], $results[1]);
        $this->assertSame([], array_diff_key(['work' => 1, 'content' => 1], $results[1]));
    }

    /** @param  list<array{0: string, 1?: array<string, mixed>, 2?: list<string>}>  $steps */
    private function write(array $steps, int $id): void
    {
        foreach ($steps as $step) {
            [$method, $overrides, $without] = $step + [1 => [], 2 => []];
            $this->json($method, "/api/articles/{$id}", $method === 'DELETE' ? [] : Arr::except($this->payload($overrides), $without))->assertOk();
        }
    }

    /**
     * 兩種做法各從同一個起點跑一次，回傳各自的結果。每個做法回傳作品的編號，文章已經刪除時是 null。
     *
     * @return list<array<string, mixed>>
     */
    private function bothWays(callable ...$ways): array
    {
        $results = [];
        foreach ($ways as $way) {
            DB::beginTransaction();
            $this->restartIds();
            $results[] = $this->readEverything($way());
            DB::rollBack();
        }

        return $results;
    }

    /** PostgreSQL 的流水號不會跟著 rollback 回到原位；重設之後，兩次拿到的編號才會一樣。 */
    private function restartIds(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        foreach (['documentations', 'implementations'] as $table) {
            DB::statement("SELECT setval(pg_get_serial_sequence('{$table}', 'id'), (SELECT coalesce(max(id), 0) + 1 FROM {$table}), false)");
        }
    }

    /** @return array<string, mixed> 資料庫裡這篇文章的資料，加上登入後與訪客各自讀到的回應 */
    private function readEverything(?int $id): array
    {
        $result = ['cited' => Documentation::whereNotNull('citation_key')->orderBy('id')->get(['id', 'title', 'url', 'status', 'citation_key'])->toArray()];
        if ($id !== null) {
            $rows = fn (string $table, string $column, array $columns) => DB::table($table)->where($column, $id)->orderBy($columns[0])->get($columns)->map(fn (object $row) => (array) $row)->all();
            $result += [
                'work' => $rows('implementations', 'id', ['id', 'type', 'title', 'is_visible', 'git_repo_id', 'description', 'url', 'deleted_at']),
                'content' => $rows('article_contents', 'implementation_id', ['body', 'creation_date', 'source_key']),
                'techniques' => $rows('technique_implementation', 'implementation_id', ['technique_id', 'relation_id', 'manually_set_at']),
                'projects' => $rows('entity_relations', 'subject_id', ['object_id', 'entity_type', 'relation_id']),
                'citations' => $rows('documentation_implementation', 'implementation_id', ['documentation_id', 'relation_id']),
                'units' => $rows('article_units', 'implementation_id', ['unit_id', 'heading', 'level', 'role', 'content', 'content_hash', 'removed_at']),
            ];
        }
        foreach (['owner', 'guest'] as $viewer) {
            $user = Auth::user();
            if ($viewer === 'guest') {
                Auth::forgetGuards();
            }
            foreach ([
                '/api/articles', ...($id === null ? [] : ["/api/articles/{$id}"]), '/api/graph', '/api/techniques', "/api/techniques/{$this->techniques['Alpha']->id}",
                '/api/implementations', "/api/implementations/{$this->projects['Site']->id}", '/api/documentations',
            ] as $url) {
                $response = $this->getJson($url);
                $this->assertContains($response->getStatusCode(), [200, 404], $url);
                $body = $response->json();
                if ($url === '/api/graph') {
                    // 關係圖的節點與邊沒有固定順序（PostgreSQL 每次可能不同），排過再比
                    $body = ['nodes' => collect($body['nodes'])->sortBy('id')->values()->all(), 'edges' => collect($body['edges'])->sortBy(fn (array $edge) => json_encode($edge))->values()->all()] + $body;
                }
                $result["{$viewer} {$url}"] = [$response->getStatusCode(), $body];
            }
            $this->actingAs($user);
        }

        return $result;
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function statuses(): iterable
    {
        yield '1' => [['status' => 1], true];
        yield '字串 1' => [['status' => '1'], true];
        yield '0' => [['status' => 0], false];
        yield '2' => [['status' => 2], false];
        yield '-1' => [['status' => -1], false];
        yield 'null' => [['status' => null], false];
        // 跟文件一樣：資料庫的預設值是已發布
        yield '沒帶' => [[], true];
    }

    /** @param  array<string, mixed>  $status */
    #[DataProvider('statuses')]
    #[TestDox('status 是 1 或沒帶才公開；其他都是草稿，訪客從任何讀取端點都看不到標題與內文')]
    public function test_drafts_never_leak_to_guests(array $status, bool $published): void
    {
        $id = $this->postJson('/api/articles', $status + Arr::except($this->payload(['title' => 'draft-title-marker', 'body' => 'draft-body-marker']), ['status']))
            ->assertCreated()->assertJsonPath('data.status', $published ? 1 : 0)->json('data.id');
        $this->assertSame($published, Implementation::findOrFail($id)->is_visible);

        Auth::forgetGuards();
        $this->getJson("/api/articles/{$id}")->assertStatus($published ? 200 : 404);
        foreach (['/api/articles', '/api/graph', '/api/techniques', "/api/techniques/{$this->techniques['Alpha']->id}", '/api/implementations', "/api/implementations/{$this->projects['Site']->id}"] as $url) {
            $response = $this->getJson($url)->assertOk();
            if (! $published) {
                $this->assertStringNotContainsString('draft-title-marker', $response->getContent(), $url);
                $this->assertStringNotContainsString('draft-body-marker', $response->getContent(), $url);
            }
        }
        if ($published) {
            $this->getJson('/api/articles')->assertSee('draft-title-marker');
        }
    }

    #[TestDox('修改時沒帶 status 不會改變公開狀態')]
    public function test_status_is_unchanged_when_omitted(): void
    {
        foreach ([1, 0] as $status) {
            $work = $this->createWork(['status' => $status]);
            $this->putJson("/api/articles/{$work->id}", ['type' => $this->post, 'title' => '新標題'])->assertOk()->assertJsonPath('data.status', $status);
        }
    }

    #[TestDox('type 送 post 或 work 都收，存下的是 work；別的分類回 422')]
    public function test_the_article_type_is_translated(): void
    {
        $work = $this->createWork();
        foreach (['post', 'work'] as $name) {
            $created = $this->postJson('/api/articles', $this->payload(['type' => $this->scope($name)]))->assertCreated()->json('data.id');
            $this->putJson("/api/articles/{$work->id}", $this->payload(['type' => $this->scope($name)]))->assertOk();
            $this->assertSame([$this->scope('work')], Implementation::whereKey([$created, $work->id])->pluck('type')->map(fn ($type) => (int) $type)->unique()->all());
        }

        foreach ([$this->scope('project'), $this->scope('document'), 999999, $this->post.'abc', null, [$this->post]] as $type) {
            foreach ([['POST', '/api/articles'], ['PUT', "/api/articles/{$work->id}"]] as [$method, $url]) {
                $this->assertSame(['type'], array_keys($this->json($method, $url, $this->payload(['type' => $type, 'title' => '不會寫入', 'techniques' => [], 'implementations' => []]))->assertUnprocessable()->json('errors')));
            }
        }
        $this->assertSame(0, Implementation::where('title', '不會寫入')->count());
    }

    #[TestDox('還存成文件的文章，type 送 work 時存的仍是 post')]
    public function test_a_document_keeps_its_own_type(): void
    {
        $id = $this->createArticleDocument($this->payload());

        $this->putJson("/api/articles/{$id}", $this->payload(['type' => $this->scope('work')]))->assertOk()->assertJsonPath('data.type', $this->post);

        $this->assertSame($this->post, (int) Documentation::findOrFail($id)->type);
    }

    #[TestDox('找不到 work 分類時不能新增文章：回 422，不會改存成文件')]
    public function test_a_missing_work_scope_blocks_creation(): void
    {
        Scope::where('name', 'work')->sole()->delete();
        $counts = [Documentation::count(), Implementation::count()];

        $this->postJson('/api/articles', Arr::except($this->payload(), self::LINKS))->assertUnprocessable()->assertJsonValidationErrors(['type']);

        $this->assertSame($counts, [Documentation::count(), Implementation::count()]);
    }

    #[TestDox('述詞照文件的那一套送，存成作品用的那一條；把讀到的述詞原樣送回也一樣')]
    public function test_predicates_are_translated(): void
    {
        $work = $this->createWork();
        $stored = fn () => [
            DB::table('technique_implementation')->where('implementation_id', $work->id)->pluck('relation_id', 'technique_id')->map(fn ($id) => (int) $id)->sortKeys()->all(),
            DB::table('entity_relations')->where('subject_id', $work->id)->pluck('relation_id', 'object_id')->map(fn ($id) => (int) $id)->sortKeys()->all(),
        ];
        $expected = [
            [$this->techniques['Alpha']->id => $this->relation('techniqueDiscussedBy'), $this->techniques['Beta']->id => $this->relation('techniqueDiscussedBy')],
            [$this->projects['Site']->id => $this->relation('discussesProject'), $this->projects['Hidden']->id => $this->relation('discussesProject')],
        ];
        $this->assertSame($expected, $stored());

        $read = $this->getJson("/api/articles/{$work->id}")->json();
        $echo = fn (string $field) => array_map(fn (array $item) => Arr::only($item, ['id', 'relation_id']), $read[$field]);
        $this->putJson("/api/articles/{$work->id}", ['type' => $read['type'], 'title' => $read['title'], 'body' => $read['body'], 'status' => $read['status'], 'techniques' => $echo('techniques'), 'implementations' => $echo('implementations')])->assertOk();
        $this->assertSame($expected, $stored());

        // influences 對到 influencesProject
        $this->putJson("/api/articles/{$work->id}", $this->payload(['implementations' => [['id' => $this->projects['Site']->id, 'relation_id' => $this->relation('influences')]]]))->assertOk();
        $this->assertSame([$this->projects['Site']->id => $this->relation('influencesProject')], $stored()[1]);
        $this->assertSame(0, DB::table('technique_implementation')->where('implementation_id', $work->id)->whereNotNull('manually_set_at')->count());
    }

    #[TestDox('不適合文章的述詞回 422')]
    public function test_predicates_that_do_not_fit_are_rejected(): void
    {
        $work = $this->createWork();

        foreach ([['techniques', $this->techniques['Alpha']->id, 'discussesProject'], ['techniques', $this->techniques['Alpha']->id, 'uses'], ['implementations', $this->projects['Site']->id, 'techniqueDiscussedBy'], ['implementations', $this->projects['Site']->id, 'documentReferencedBy']] as [$field, $id, $predicate]) {
            foreach ([['POST', '/api/articles'], ['PUT', "/api/articles/{$work->id}"]] as [$method, $url]) {
                $response = $this->json($method, $url, $this->payload([$field => [['id' => $id, 'relation_id' => $this->relation($predicate)]]]))->assertUnprocessable();
                $this->assertSame(["{$field}.0.relation_id"], array_keys($response->json('errors')), $predicate);
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function deprecatedPredicates(): iterable
    {
        yield '文件的述詞棄用' => ['about'];
        yield '作品的述詞棄用' => ['techniqueDiscussedBy'];
    }

    #[DataProvider('deprecatedPredicates')]
    #[TestDox('述詞棄用之後，既有的連結照舊可以存檔；新的連結不行')]
    public function test_deprecated_predicates_only_keep_existing_links(string $deprecated): void
    {
        $about = $this->relation('about');
        $links = fn (string ...$names) => ['techniques' => array_map(fn (string $name) => ['id' => $this->techniques[$name]->id, 'relation_id' => $about], $names)];
        $work = $this->createWork($links('Alpha'));
        Relation::where('name', $deprecated)->update(['deprecated_at' => now()]);

        $this->putJson("/api/articles/{$work->id}", $this->payload($links('Alpha')))->assertOk();
        $this->putJson("/api/articles/{$work->id}", $this->payload($links('Alpha', 'Beta')))->assertUnprocessable()->assertJsonValidationErrors(['techniques.1.relation_id']);
        $this->postJson('/api/articles', $this->payload($links('Alpha')))->assertUnprocessable()->assertJsonValidationErrors(['techniques.0.relation_id']);

        $this->assertSame([$this->techniques['Alpha']->id], $work->techniques()->pluck('techniques.id')->all());
    }

    #[TestDox('文章不能當成專案連：兩種存法都回 422')]
    public function test_an_article_cannot_be_linked_as_a_project(): void
    {
        $target = $this->createWork();
        $work = $this->createWork();
        $document = $this->createArticleDocument($this->payload());
        $payload = $this->payload(['implementations' => [['id' => $target->id, 'relation_id' => $this->relation('aboutProject')]]]);

        foreach ([['POST', '/api/articles'], ['PUT', "/api/articles/{$work->id}"], ['PUT', "/api/articles/{$document}"]] as [$method, $url]) {
            $this->assertSame(['implementations.0.id'], array_keys($this->json($method, $url, $payload)->assertUnprocessable()->json('errors')));
        }
    }

    #[TestDox('作品沒有地方放的 url、uri、note：有值就回 422，空的照收')]
    public function test_fields_without_a_column_must_be_empty(): void
    {
        $work = $this->createWork();

        foreach (['url' => 'https://example.com/', 'uri' => 'https://example.com/', 'note' => '備註'] as $field => $value) {
            foreach ([['POST', '/api/articles'], ['PUT', "/api/articles/{$work->id}"]] as [$method, $url]) {
                $this->assertSame([$field], array_keys($this->json($method, $url, $this->payload([$field => $value]))->assertUnprocessable()->json('errors')));
                $this->json($method, $url, $this->payload([$field => null]))->assertSuccessful();
            }
        }
    }

    #[TestDox('修改、刪除作品時，段落 ID 重複或授權不放行都不會寫入')]
    public function test_refused_writes_change_nothing(): void
    {
        $work = $this->createWork();
        $state = fn () => array_map(fn (string $table) => DB::table($table)->orderBy($table === 'article_contents' ? 'implementation_id' : 'id')->get()->all(), ['implementations', 'article_contents', 'article_units', 'technique_implementation', 'entity_relations', 'documentation_implementation', 'documentations']);
        $before = $state();
        $duplicated = $this->payload(['title' => '不會寫入', 'body' => "## 甲 {#a}\n\n一\n\n## 乙 {#a}\n\n二\n"]);

        $this->postJson('/api/articles', $duplicated)->assertUnprocessable()->assertJsonValidationErrors(['body']);
        $this->putJson("/api/articles/{$work->id}", $duplicated)->assertUnprocessable()->assertJsonValidationErrors(['body']);
        Gate::before(fn () => false);
        $this->postJson('/api/articles', $this->payload(['title' => '不會寫入']))->assertForbidden();
        $this->putJson("/api/articles/{$work->id}", $this->payload(['title' => '不會寫入']))->assertForbidden();
        $this->deleteJson("/api/articles/{$work->id}")->assertForbidden();
        Auth::forgetGuards();
        $this->putJson("/api/articles/{$work->id}", $this->payload(['title' => '不會寫入']))->assertUnauthorized();
        $this->deleteJson("/api/articles/{$work->id}")->assertUnauthorized();

        $this->assertEquals($before, $state());
    }

    /** @return iterable<string, array{bool}> */
    public static function storages(): iterable
    {
        yield '存成作品' => [true];
        yield '存成文件' => [false];
    }

    #[DataProvider('storages')]
    #[TestDox('抓引用標題的期間文章被刪除：回 404，什麼都不寫，不是 500')]
    public function test_an_article_deleted_while_titles_are_fetched_returns_404(bool $asWork): void
    {
        $id = $asWork ? $this->createWork()->id : $this->createArticleDocument($this->payload());
        $documents = Documentation::count();
        $fetched = 0;
        $this->fakeCitationTitlePages(['example.com/*' => function () use ($id, $asWork, &$fetched) {
            $fetched++;
            // 另一個請求在這段時間把它刪了
            DB::table($asWork ? 'implementations' : 'documentations')->where('id', $id)->update(['deleted_at' => now()]);

            return Http::response('<title>標題</title>', 200, ['Content-Type' => 'text/html']);
        }]);

        $this->putJson("/api/articles/{$id}", $this->payload(['title' => '不會寫入', 'body' => "## 來源\n\n- https://example.com/late\n"]))->assertNotFound();

        $this->assertSame(1, $fetched);
        $this->assertSame(0, Documentation::withTrashed()->where('citation_key', 'example.com/late')->count());
        $this->assertSame(0, DB::table($asWork ? 'implementations' : 'documentations')->where('title', '不會寫入')->count());
        $this->assertSame($documents - ($asWork ? 0 : 1), Documentation::count());
    }

    #[DataProvider('storages')]
    #[TestDox('要刪除時文章剛被別的請求刪掉：回 404')]
    public function test_deleting_an_article_that_was_just_deleted_returns_404(bool $asWork): void
    {
        $id = $asWork ? $this->createWork()->id : $this->createArticleDocument($this->payload());
        $table = $asWork ? 'implementations' : 'documentations';
        Gate::before(function () use ($id, $table) {
            DB::table($table)->where('id', $id)->update(['deleted_at' => '2026-01-01 00:00:00']);

            return true;
        });

        $this->deleteJson("/api/articles/{$id}")->assertNotFound();

        $this->assertStringStartsWith('2026-01-01', (string) DB::table($table)->where('id', $id)->value('deleted_at'));
    }

    #[TestDox('被引用的文件跟著文章公開：取消發布、刪除、還原、永久刪除都會重算')]
    public function test_cited_documents_follow_the_publish_state(): void
    {
        $work = $this->createWork();
        $published = fn () => Documentation::whereNotNull('citation_key')->where('status', Documentation::STATUS_PUBLISHED)->count();
        $this->assertSame(2, $published());

        $this->putJson("/api/articles/{$work->id}", ['type' => $this->post, 'title' => '文章', 'status' => 0])->assertOk();
        $this->assertSame(0, $published());
        $this->putJson("/api/articles/{$work->id}", ['type' => $this->post, 'title' => '文章', 'status' => 1])->assertOk();
        $this->assertSame(2, $published());
        $this->deleteJson("/api/articles/{$work->id}")->assertOk();
        $this->assertSame(0, $published());
        $work->refresh()->restore();
        $this->assertSame(2, $published());
        $work->forceDelete();
        $this->assertSame(0, $published());
    }

    #[TestDox('同一份文件被兩種存法的文章引用時，任何一篇還公開它就公開')]
    public function test_a_document_cited_from_both_storages_stays_public(): void
    {
        $document = $this->createArticleDocument($this->payload());
        $work = $this->createWork();
        $published = fn () => Documentation::whereNotNull('citation_key')->where('status', Documentation::STATUS_PUBLISHED)->count();
        $this->assertSame(2, Documentation::whereNotNull('citation_key')->count());

        $this->deleteJson("/api/articles/{$work->id}")->assertOk();
        $this->assertSame(2, $published());
        $work->refresh()->restore();
        $this->deleteJson("/api/articles/{$document}")->assertOk();
        $this->assertSame(2, $published());
        $this->putJson("/api/articles/{$work->id}", ['type' => $this->post, 'title' => '文章', 'status' => 0])->assertOk();
        $this->assertSame(0, $published());
    }

    #[TestDox('還有文章存成文件時，新文章不會拿到它們的編號，也不會讓之後的專案撞號')]
    public function test_a_new_article_never_takes_the_number_of_a_document(): void
    {
        $this->restartIds();
        $next = (int) Implementation::max('id') + 1;
        foreach ([$next, $next + 1] as $id) {
            Documentation::factory()->create(['id' => $id, 'type' => $this->post, 'title' => "文章 {$id}"]);
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SELECT setval(pg_get_serial_sequence('documentations', 'id'), (SELECT max(id) FROM documentations))");
        }

        $id = $this->createWork()->id;

        $this->assertSame($next + 2, $id);
        $this->getJson("/api/articles/{$next}")->assertOk()->assertJsonPath('title', "文章 {$next}");
        $this->assertGreaterThan($id, Implementation::factory()->create()->id);
        $this->assertSame(0, Implementation::withTrashed()->whereKey([$next, $next + 1])->count());
    }

    #[TestDox('專案用引用的述詞連到文件，不會讓只被草稿引用的文件公開')]
    public function test_a_project_link_does_not_publish_a_cited_document(): void
    {
        $work = $this->createWork(['status' => 0]);
        $cited = Documentation::where('citation_key', 'example.com/one')->sole();
        $this->projects['Site']->documentations()->attach($cited, ['relation_id' => $this->relation('documentReferencedBy')]);

        // 內文有改才會重算
        $this->putJson("/api/articles/{$work->id}", $this->payload(['status' => 0, 'body' => self::BODY."\n"]))->assertOk();

        $this->assertFalse($cited->refresh()->isPublished());
        $this->projects['Site']->delete();
        $this->putJson("/api/articles/{$work->id}", $this->payload(['status' => 1, 'implementations' => []]))->assertOk();
        $this->assertTrue($cited->refresh()->isPublished());
    }

    #[TestDox('從技術那一端改文章的連結，不標成手動指定；專案的照舊會標')]
    public function test_article_links_set_from_a_technique_are_not_marked_manual(): void
    {
        $work = $this->createWork();
        $technique = $this->techniques['Alpha'];
        $links = array_map(fn (int $id) => ['id' => $id, 'relation_id' => $this->relation('usedBy')], [$work->id, $this->projects['Site']->id]);

        $this->putJson("/api/techniques/{$technique->id}", ['type' => $technique->type, 'title' => 'Alpha', 'implementations' => $links])->assertOk();

        $rows = DB::table('technique_implementation')->where('technique_id', $technique->id)->get()->keyBy('implementation_id');
        // 兩條的述詞都真的改了，差別只在標記
        $this->assertSame([$this->relation('usedBy'), $this->relation('usedBy')], [(int) $rows[$work->id]->relation_id, (int) $rows[$this->projects['Site']->id]->relation_id]);
        $this->assertNull($rows[$work->id]->manually_set_at);
        $this->assertNotNull($rows[$this->projects['Site']->id]->manually_set_at);
    }

    #[TestDox('技術或文件把讀到的實作原樣送回時，文章的連結與引用都還在；專案的連結照舊整份覆蓋')]
    public function test_other_editors_never_remove_article_links(): void
    {
        $work = $this->createWork();
        $trashed = $this->createWork();
        $trashed->delete();
        $technique = $this->techniques['Alpha'];
        $technique->implementations()->attach($this->projects['Site'], ['relation_id' => $this->relation('usedBy')]);
        $cited = Documentation::where('citation_key', 'example.com/one')->sole();
        $articleLinks = fn () => [
            DB::table('technique_implementation')->whereIn('implementation_id', [$work->id, $trashed->id])->orderBy('id')->get()->all(),
            DB::table('documentation_implementation')->whereIn('implementation_id', [$work->id, $trashed->id])->orderBy('id')->get()->all(),
        ];
        $before = $articleLinks();
        $this->assertSame([4, 4], array_map('count', $before));

        $read = $this->getJson("/api/techniques/{$technique->id}")->assertOk()->json();
        $echo = array_map(fn (array $item) => Arr::only($item, ['id', 'relation_id']), $read['implementations']);
        $this->assertNotContains($work->id, array_column($echo, 'id'));
        foreach ([$echo, []] as $implementations) {
            $this->putJson("/api/techniques/{$technique->id}", ['type' => $read['type'], 'title' => $read['title'], 'implementations' => $implementations])->assertOk();
            $this->putJson("/api/documentations/{$cited->id}", ['type' => $cited->type, 'title' => $cited->title, 'implementations' => []])->assertOk();
            $this->assertEquals($before, $articleLinks());
            $this->assertSame(count($implementations), $technique->implementations()->whereKey($this->projects['Site']->id)->count());
        }
    }

    #[TestDox('文章改專案清單時，不會拿掉它跟別的文章之間的引用')]
    public function test_editing_projects_keeps_links_between_articles(): void
    {
        $work = $this->createWork();
        $other = $this->createWork();
        $link = ['entity_type' => 'implementation', 'subject_id' => $work->id, 'object_id' => $other->id, 'relation_id' => $this->relation('referencesWork')];
        DB::table('entity_relations')->insert($link);

        $this->putJson("/api/articles/{$work->id}", $this->payload(['implementations' => []]))->assertOk()->assertJsonPath('data.implementations', []);

        $this->assertDatabaseHas('entity_relations', $link);
        $this->assertSame(1, DB::table('entity_relations')->where('subject_id', $work->id)->count());
    }

    #[TestDox('文章不能從專案的端點改或刪：都回 409，資料不動')]
    public function test_implementation_endpoints_refuse_articles(): void
    {
        $work = $this->createWork();
        $technique = $this->techniques['Alpha']->id;
        $tables = ['implementations', 'article_contents', 'technique_implementation', 'documentation_implementation', 'documentations'];
        $state = fn () => array_map(fn (string $table) => DB::table($table)->orderBy($table === 'article_contents' ? 'implementation_id' : 'id')->get()->all(), $tables);
        $before = $state();

        $this->putJson("/api/implementations/{$work->id}", ['type' => $this->scope('project'), 'title' => '變成專案', 'git_repo_id' => '123', 'documentations' => []])->assertConflict();
        $this->patchJson("/api/implementations/{$work->id}", ['type' => $this->scope('work'), 'title' => '改標題'])->assertConflict();
        $this->deleteJson("/api/implementations/{$work->id}")->assertConflict();
        $this->patchJson("/api/implementations/{$work->id}/techniques/{$technique}", ['relation_id' => $this->relation('usedBy')])->assertConflict();
        $this->deleteJson("/api/implementations/{$work->id}/techniques/{$technique}/manual")->assertConflict();

        $this->assertEquals($before, $state());
    }

    #[TestDox('專案不能從文章的端點改或刪；從專案的端點把分類改成 work 也不會變成文章')]
    public function test_a_project_never_becomes_an_article(): void
    {
        $project = $this->projects['Site'];
        $before = DB::table('implementations')->find($project->id);

        $this->putJson("/api/articles/{$project->id}", $this->payload(['title' => '不會寫入']))->assertNotFound();
        $this->deleteJson("/api/articles/{$project->id}")->assertNotFound();
        $this->assertEquals($before, DB::table('implementations')->find($project->id));

        $this->putJson("/api/implementations/{$project->id}", ['type' => $this->scope('work'), 'title' => 'Site', 'body' => '內文'])->assertOk();
        $this->assertFalse($project->fresh()->isArticle());
        $this->getJson("/api/articles/{$project->id}")->assertNotFound();
    }

    #[TestDox('GitHub 同步不會改寫文章：就算文章帶著同一個 git_repo_id，也是另外建專案')]
    public function test_github_sync_never_touches_an_article(): void
    {
        $work = $this->createWork();
        DB::table('implementations')->where('id', $work->id)->update(['git_repo_id' => 4242]);
        $before = [DB::table('implementations')->find($work->id), DB::table('technique_implementation')->where('implementation_id', $work->id)->orderBy('id')->get()->all()];

        (new SaveReposDataService(collect([['id' => 4242, 'title' => 'repo', 'languages' => ['Alpha'], 'topics' => []]])))->save_repos_data();

        $this->assertEquals($before, [DB::table('implementations')->find($work->id), DB::table('technique_implementation')->where('implementation_id', $work->id)->orderBy('id')->get()->all()]);
        $this->assertSame('repo', Implementation::exceptArticles()->where('git_repo_id', 4242)->sole()->title);
    }

    #[TestDox('後台修改文章內文會留下稽核紀錄，紀錄裡沒有內文')]
    public function test_body_edits_are_audited_without_the_body(): void
    {
        $work = $this->createWork();
        $this->captureLogs();

        $this->putJson("/api/articles/{$work->id}", ['type' => $this->post, 'title' => '文章', 'body' => 'audit-body-marker'])->assertOk();

        $this->assertContains('article_content', array_column(array_column($this->securityEvents('authz_admin'), 'context'), 'object'));
        $this->assertNotLogged('audit-body-marker');
    }

    #[TestDox('沒有內文的文章存空字串')]
    public function test_an_article_without_a_body_stores_an_empty_string(): void
    {
        foreach ([$this->payload(['body' => null]), Arr::except($this->payload(), ['body'])] as $payload) {
            $id = $this->postJson('/api/articles', $payload)->assertCreated()->json('data.id');
            $this->assertSame('', ArticleContent::where('implementation_id', $id)->sole()->body);
        }
        $work = $this->createWork();
        $this->putJson("/api/articles/{$work->id}", $this->payload(['body' => null]))->assertOk();
        $this->assertSame('', $work->articleContent()->sole()->body);
    }
}
