<?php

namespace Tests\Feature;

use App\Models\Documentation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Scope;
use App\Models\Technique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * 文章的讀取端點，在文章還是文件時（搬之前）與改成作品之後（搬之後）都要回答正確。
 *
 * 夾具：文章是文件 12 到 22（其中一篇設成草稿），專案是作品 1 到 19，所以 12 到 19 兩張表都有；
 * 文件 23 是一份參考資料，跟文章 12 的新編號同號。`moveArticles()` 照搬家的規則把文章搬成作品 23 到 33。
 *
 * 文件與作品的 id 一律自己給，不用流水號：這裡要測的就是固定的編號，PostgreSQL 的流水號又不會隨 rollback 重設。
 */
class ArticleReadTest extends TestCase
{
    use RefreshDatabase;

    private const DRAFT = 21;

    /** 舊編號 => 新編號。跟程式的常數分開寫，常數被改壞時測試才看得到。 */
    private const IDS = [12 => 23, 13 => 24, 14 => 25, 15 => 26, 16 => 27, 17 => 28, 18 => 29, 19 => 30, 20 => 31, 21 => 32, 22 => 33];

    private Technique $technique;

    /** @var array<string, int> 述詞名稱 => id */
    private array $relations = [];

    protected function setUp(): void
    {
        parent::setUp();

        $post = Scope::factory()->create(['name' => 'post']);
        $project = Scope::factory()->create(['name' => 'project']);
        Scope::factory()->create(['name' => 'work']);
        foreach (['about', 'aboutProject', 'techniqueDiscussedBy', 'discussesProject', 'referencesWork'] as $name) {
            $this->relations[$name] = Relation::factory()->create(['name' => $name])->id;
        }
        $this->technique = Technique::factory()->create(['title' => 'Vue', 'version' => '3']);

        foreach (range(1, 19) as $id) {
            Implementation::factory()->create(['id' => $id, 'type' => $project->id, 'title' => "專案 {$id}"]);
        }
        Documentation::factory()->create(['id' => 23, 'type' => Scope::factory()->create(['name' => 'sourcesite'])->id, 'title' => '參考資料']);
        foreach (array_keys(self::IDS) as $id) {
            $this->article($id, $post->id)->techniques()->attach($this->technique, ['relation_id' => $this->relations['about']]);
        }
        Documentation::findOrFail(14)->implementations()->attach(5, ['relation_id' => $this->relations['aboutProject']]);
    }

    private function article(int $id, int $type): Documentation
    {
        return Documentation::factory()->create([
            'id' => $id,
            'type' => $type,
            'title' => "文章 {$id}",
            'url' => null,
            'uri' => null,
            'note' => null,
            // 開頭結尾的空白、CRLF、反斜線、全形字與 emoji：任何一處被整理過都會跟原文不同
            'body' => "\n  ## 第 {$id} 篇\r\n\r\n`C:\\dir`，「引號」\t🙂\n\n",
            'status' => $id === self::DRAFT ? Documentation::STATUS_DRAFT : Documentation::STATUS_PUBLISHED,
            'creation_date' => "2026-10-{$id} 00:00:00",
        ]);
    }

    /** 模擬搬家：建作品與內容、搬連線、舊文章標成已刪除。用 query builder，跟搬家的 migration 一樣不觸發 model 事件。 */
    private function moveArticles(): void
    {
        $workType = Scope::where('name', 'work')->value('id');

        foreach (DB::table('documentations')->whereIn('id', array_keys(self::IDS))->whereNull('deleted_at')->get() as $old) {
            $id = self::IDS[$old->id];
            DB::table('implementations')->insert([
                'id' => $id, 'type' => $workType, 'title' => $old->title, 'is_visible' => (int) $old->status === 1,
                'created_at' => $old->created_at, 'updated_at' => $old->updated_at,
            ]);
            DB::table('article_contents')->insert([
                'implementation_id' => $id, 'body' => (string) $old->body, 'creation_date' => $old->creation_date,
                'created_at' => $old->created_at, 'updated_at' => $old->updated_at,
            ]);
            foreach (DB::table('documentation_technique')->where('documentation_id', $old->id)->get() as $link) {
                DB::table('technique_implementation')->insert([
                    'implementation_id' => $id, 'technique_id' => $link->technique_id, 'relation_id' => $this->relations['techniqueDiscussedBy'],
                ]);
            }
            foreach (DB::table('documentation_implementation')->where('documentation_id', $old->id)->get() as $link) {
                $this->linkWorks($id, $link->implementation_id, 'discussesProject');
            }
        }
        DB::table('documentations')->whereIn('id', array_keys(self::IDS))->update(['deleted_at' => now()]);
    }

    private function linkWorks(int $subject, int $object, string $predicate): void
    {
        DB::table('entity_relations')->insert([
            'entity_type' => 'implementation', 'subject_id' => $subject, 'object_id' => $object, 'relation_id' => $this->relations[$predicate],
        ]);
    }

    /** @return iterable<string, array{bool}> */
    public static function states(): iterable
    {
        yield '搬之前' => [false];
        yield '搬之後' => [true];
    }

    /** 每個請求換一個來源 IP，免得一個測試打超過每分鐘 60 次被 429 擋下。 */
    private function read(string $url): TestResponse
    {
        static $requests = 0;

        return $this->getJson($url, ['X-Forwarded-For' => long2ip(ip2long('198.18.0.0') + ++$requests)]);
    }

    /** 22 個編號各打一次，回傳「請求的編號 => 回應的 id，404 是 null」。 */
    private function resolvedIds(): array
    {
        $resolved = [];
        foreach ([...array_keys(self::IDS), ...self::IDS] as $id) {
            $response = $this->read("/api/articles/{$id}");
            $this->assertContains($response->getStatusCode(), [200, 404], "/api/articles/{$id}");
            $resolved[$id] = $response->getStatusCode() === 200 ? $response->json('id') : null;
        }

        return $resolved;
    }

    #[TestDox('搬之前，新舊編號都回舊編號那一篇，草稿的兩個編號訪客都是 404')]
    public function test_every_old_and_new_id_before_the_move(): void
    {
        $this->assertSame([
            12 => 12, 13 => 13, 14 => 14, 15 => 15, 16 => 16, 17 => 17, 18 => 18, 19 => 19, 20 => 20, 21 => null, 22 => 22,
            23 => 12, 24 => 13, 25 => 14, 26 => 15, 27 => 16, 28 => 17, 29 => 18, 30 => 19, 31 => 20, 32 => null, 33 => 22,
        ], $this->resolvedIds());

        $this->read('/api/articles/5')->assertNotFound();
        $this->read('/api/articles/34')->assertNotFound();
        $this->read('/api/documentations/14')->assertOk()->assertJsonPath('id', 14);
        $this->read('/api/implementations/14')->assertOk()->assertJsonPath('title', '專案 14');
    }

    #[TestDox('搬之後，新舊編號都回新編號那一篇，草稿的兩個編號訪客都是 404')]
    public function test_every_old_and_new_id_after_the_move(): void
    {
        $this->moveArticles();

        $this->assertSame([
            12 => 23, 13 => 24, 14 => 25, 15 => 26, 16 => 27, 17 => 28, 18 => 29, 19 => 30, 20 => 31, 21 => null, 22 => 33,
            23 => 23, 24 => 24, 25 => 25, 26 => 26, 27 => 27, 28 => 28, 29 => 29, 30 => 30, 31 => 31, 32 => null, 33 => 33,
        ], $this->resolvedIds());

        $this->read('/api/articles/5')->assertNotFound();
        $this->read('/api/articles/34')->assertNotFound();
        $this->read('/api/documentations/14')->assertNotFound();
        $this->read('/api/implementations/14')->assertOk()->assertJsonPath('title', '專案 14');
    }

    #[DataProvider('states')]
    #[TestDox('專案也是 12 到 19 號時，文章端點回的是文章')]
    public function test_a_project_with_the_same_number_never_shadows_the_article(bool $moved): void
    {
        if ($moved) {
            $this->moveArticles();
        }

        foreach (range(12, 19) as $id) {
            $this->assertNotNull(Implementation::find($id), "夾具要有專案 {$id}");
            $this->read("/api/articles/{$id}")->assertOk()->assertJsonPath('title', "文章 {$id}");
        }
    }

    #[DataProvider('states')]
    #[TestDox('登入後，草稿的兩個編號都打得開，狀態是草稿')]
    public function test_signed_in_owner_reads_the_draft_by_either_id(bool $moved): void
    {
        $this->actingAsOwner();
        if ($moved) {
            $this->moveArticles();
        }

        foreach ([self::DRAFT, self::IDS[self::DRAFT]] as $id) {
            $this->read("/api/articles/{$id}")->assertOk()
                ->assertJsonPath('id', $moved ? 32 : 21)
                ->assertJsonPath('title', '文章 21')
                ->assertJsonPath('status', 0);
        }
        $this->assertContains('文章 21', $this->read('/api/articles')->json('data.*.title'));
    }

    #[TestDox('搬之前，單篇與清單的每一欄都跟文件端點相同')]
    public function test_before_the_move_every_field_equals_the_documentation_endpoint(): void
    {
        foreach ([12, 14, 22] as $id) {
            $this->assertSame($this->read("/api/documentations/{$id}")->getContent(), $this->read("/api/articles/{$id}")->getContent());
        }

        $list = $this->read('/api/articles')->assertOk();
        $post = Scope::where('name', 'post')->value('id');
        $this->assertSame('articles', $list->json('type'));
        $this->assertCount(10, $list->json('data'));
        $this->assertSame(
            array_values(array_filter($this->read('/api/documentations')->json('data'), fn (array $item) => $item['type'] === $post)),
            $list->json('data'),
        );
    }

    #[DataProvider('viewers')]
    #[TestDox('搬的前後，回應只有編號、分類與述詞不同，其他欄位逐字相同')]
    public function test_the_move_changes_only_ids_scope_and_predicates(bool $signedIn): void
    {
        if ($signedIn) {
            $this->actingAsOwner();
        }
        $before = $this->read('/api/articles')->assertOk()->json('data');
        $this->moveArticles();
        $after = $this->read('/api/articles')->assertOk()->json('data');

        $this->assertCount($signedIn ? 11 : 10, $before);
        $expected = array_map(function (array $article): array {
            $article['id'] = self::IDS[$article['id']];
            $article['type'] = Scope::where('name', 'work')->value('id');
            $article['scope'] = null;
            foreach (['techniques' => 'techniqueDiscussedBy', 'implementations' => 'discussesProject'] as $field => $predicate) {
                foreach (array_keys($article[$field]) as $index) {
                    $article[$field][$index]['relation_id'] = $this->relations[$predicate];
                }
            }

            return $article;
        }, $before);

        $this->assertSame(['work'], array_values(array_unique(array_column(array_column($after, 'scope'), 'name'))));
        $this->assertSame($expected, array_map(fn (array $article) => [...$article, 'scope' => null], $after));
        // 單篇跟清單的那一筆是同一份輸出
        $this->assertSame(collect($after)->firstWhere('id', 25), $this->read('/api/articles/14')->json());
    }

    /** @return iterable<string, array{bool}> */
    public static function viewers(): iterable
    {
        yield '訪客' => [false];
        yield '登入後' => [true];
    }

    #[DataProvider('states')]
    #[TestDox('內文逐字輸出，跟資料庫存的原文與現在的文件端點都相同')]
    public function test_body_is_byte_identical(bool $moved): void
    {
        $original = Documentation::findOrFail(14)->body;
        $today = $this->read('/api/documentations/14')->json('body');
        if ($moved) {
            $this->moveArticles();
        }

        $this->assertStringStartsWith("\n  ## 第 14 篇\r\n", $original);
        $this->assertSame($original, $today);
        $this->assertSame($original, $this->read('/api/articles/14')->json('body'));
        $this->assertSame($original, collect($this->read('/api/articles')->json('data'))->firstWhere('title', '文章 14')['body']);
    }

    #[DataProvider('states')]
    #[TestDox('訪客看不到草稿、沒有狀態與已刪除的文章，登入後看得到前兩種')]
    public function test_guests_never_see_hidden_articles(bool $moved): void
    {
        // 照正式環境的設定，錯誤回應不帶 stack trace，才能整份比對
        config(['app.debug' => false]);
        Documentation::findOrFail(20)->update(['status' => null]);
        if ($moved) {
            $this->moveArticles();
            Implementation::findOrFail(33)->delete();
        } else {
            Documentation::findOrFail(22)->delete();
        }

        $titles = $this->read('/api/articles')->assertOk()->json('data.*.title');
        $this->assertSame([], array_intersect(['文章 20', '文章 21', '文章 22'], $titles));
        $this->assertCount(8, $titles);
        foreach ([20, 31, 21, 32, 22, 33] as $id) {
            // 跟不存在的編號長得一樣，只有回報的路徑不同
            $missing = $this->read('/api/articles/9999')->assertNotFound()->json();
            $this->assertSame([...$missing, 'instance' => "/api/articles/{$id}"], $this->read("/api/articles/{$id}")->assertNotFound()->json());
        }

        $this->actingAsOwner();
        $this->assertCount(10, $this->read('/api/articles')->json('data'));
        $this->read('/api/articles/20')->assertOk();
        $this->read('/api/articles/22')->assertNotFound();
        $this->read('/api/articles/33')->assertNotFound();
    }

    #[DataProvider('states')]
    #[TestDox('連到的不公開專案不給訪客，已刪除的專案與技術誰都看不到')]
    public function test_linked_rows_follow_their_own_visibility(bool $moved): void
    {
        // 標記用 ASCII：回應裡的中文是跳脫過的，拿中文去找永遠找不到
        Implementation::findOrFail(6)->update(['title' => 'marker-hidden-project', 'is_visible' => false]);
        Implementation::findOrFail(7)->update(['title' => 'marker-deleted-project']);
        foreach ([6, 7] as $project) {
            Documentation::findOrFail(14)->implementations()->attach($project, ['relation_id' => $this->relations['aboutProject']]);
        }
        $deleted = Technique::factory()->create(['title' => 'marker-deleted-technique']);
        Documentation::findOrFail(14)->techniques()->attach($deleted, ['relation_id' => $this->relations['about']]);
        if ($moved) {
            $this->moveArticles();
        }
        Implementation::findOrFail(7)->delete();
        $deleted->delete();

        foreach (['/api/articles/14', '/api/articles'] as $url) {
            $this->read($url)->assertOk()->assertDontSee('marker-');
        }
        $this->assertSame([5], $this->read('/api/articles/14')->json('implementations.*.id'));

        $this->actingAsOwner();
        $article = $this->read('/api/articles/14')->assertOk()->assertSee('marker-hidden-project')->assertDontSee('marker-deleted');
        $this->assertEqualsCanonicalizing([5, 6], $article->json('implementations.*.id'));
        $this->assertSame([$this->technique->id], $article->json('techniques.*.id'));
    }

    #[DataProvider('states')]
    #[TestDox('技術與專案照 id 排，搬的前後順序一樣')]
    public function test_linked_rows_keep_the_same_order(bool $moved): void
    {
        $techniques = Technique::factory()->count(3)->create();
        $article = Documentation::findOrFail(14);
        // 故意從大的 id 開始連
        foreach ($techniques->reverse() as $technique) {
            $article->techniques()->attach($technique, ['relation_id' => $this->relations['about']]);
        }
        foreach ([9, 2] as $project) {
            $article->implementations()->attach($project, ['relation_id' => $this->relations['aboutProject']]);
        }
        if ($moved) {
            $this->moveArticles();
        }

        foreach ([$this->read('/api/articles/14')->json(), collect($this->read('/api/articles')->json('data'))->firstWhere('title', '文章 14')] as $item) {
            $this->assertSame([$this->technique->id, ...$techniques->modelKeys()], array_column($item['techniques'], 'id'));
            $this->assertSame([2, 5, 9], array_column($item['implementations'], 'id'));
        }
    }

    #[TestDox('文章引用別的文章時，被引用的文章不會出現在專案欄位，草稿也不會外流')]
    public function test_a_cited_article_is_not_listed_as_a_project(): void
    {
        $this->moveArticles();
        $this->linkWorks(25, 24, 'referencesWork');
        $this->linkWorks(25, 32, 'referencesWork');
        // 反方向：別的作品指到這篇文章，也不算這篇文章的專案
        $this->linkWorks(8, 25, 'discussesProject');
        // 同一張表也放技術之間的邊，編號剛好相同時不能混進來
        DB::table('entity_relations')->insert([
            'entity_type' => 'technique', 'subject_id' => 25, 'object_id' => 9, 'relation_id' => $this->relations['referencesWork'],
        ]);

        $this->actingAsOwner();
        $this->assertSame([5], $this->read('/api/articles/25')->json('implementations.*.id'));
        $this->assertSame([[5]], array_values(array_filter(array_map(
            fn (array $article) => array_column($article['implementations'], 'id'),
            $this->read('/api/articles')->json('data'),
        ))));
    }

    #[TestDox('同一篇文章兩張表都讀到時，清單只列一次，用新的編號')]
    public function test_an_article_read_from_both_tables_is_listed_once(): void
    {
        $this->moveArticles();
        DB::table('documentations')->whereIn('id', [12, 14])->update(['deleted_at' => null]);

        $this->assertEqualsCanonicalizing([23, 24, 25, 26, 27, 28, 29, 30, 31, 33], $this->read('/api/articles')->json('data.*.id'));
    }

    #[TestDox('兩張表都有文章時合起來照標題排，順序跟只有一張表時一樣')]
    public function test_the_list_is_sorted_by_title_across_both_tables(): void
    {
        // 大小寫、像數字的字串、全形字：PHP 與資料庫排出來的順序可能不同
        $titles = [12 => '10', 13 => '9', 14 => 'b', 15 => 'A', 16 => 'a', 17 => 'B', 18 => '文章', 19 => 'ａ', 20 => '-z', 21 => 'É', 22 => '乙'];
        foreach ($titles as $id => $title) {
            Documentation::findOrFail($id)->update(['title' => $title]);
        }
        $this->actingAsOwner();
        $sorted = $this->read('/api/articles')->json('data.*.title');
        $this->assertCount(11, $sorted);

        $this->moveArticles();
        $this->assertSame($sorted, $this->read('/api/articles')->json('data.*.title'));

        // 一半是作品，另一半換成文件表裡的文章（用對照表以外的編號，不然會被當成同一篇）
        foreach ([12, 14, 16, 18, 20, 22] as $id) {
            DB::table('implementations')->where('id', self::IDS[$id])->update(['deleted_at' => now()]);
            Documentation::factory()->create(['id' => 100000 + $id, 'type' => Documentation::articleTypeId(), 'title' => $titles[$id]]);
        }
        $mixed = $this->read('/api/articles');
        $this->assertSame($sorted, $mixed->json('data.*.title'));
        $this->assertEqualsCanonicalizing([100012, 100014, 100016, 100018, 100020, 100022, 24, 26, 28, 30, 32], $mixed->json('data.*.id'));
        $this->assertTrue(array_is_list($mixed->json('data')));
    }

    #[TestDox('清單讀到一半剛好搬家，仍然是完整的 10 篇')]
    public function test_a_list_request_that_straddles_the_move_is_not_empty(): void
    {
        $moved = false;
        // 讀完其中一張表的那一刻搬家：順序寫反的話，兩張表都會讀到空的
        DB::listen(function ($query) use (&$moved): void {
            if (! $moved && preg_match('/^select \* from "(documentations|implementations)"/', $query->sql) === 1) {
                $moved = true;
                $this->moveArticles();
            }
        });

        $titles = $this->read('/api/articles')->assertOk()->json('data.*.title');

        $this->assertTrue($moved, '搬家沒有在請求中間發生');
        $this->assertCount(10, $titles);
        $this->assertCount(10, array_unique($titles));
    }

    #[DataProvider('states')]
    #[TestDox('清單的查詢次數不隨文章數增加')]
    public function test_the_list_does_not_query_per_article(bool $moved): void
    {
        // 先只留兩篇（一篇有連到專案），再放回其他的
        $rest = array_diff(array_keys(self::IDS), [14, 15]);
        if ($moved) {
            $this->moveArticles();
        }
        $table = $moved ? 'implementations' : 'documentations';
        $ids = $moved ? array_map(fn (int $id) => self::IDS[$id], $rest) : $rest;
        DB::table($table)->whereIn('id', $ids)->update(['deleted_at' => now()]);

        DB::enableQueryLog();
        $this->assertCount(2, $this->read('/api/articles')->json('data'));
        $few = count(DB::getQueryLog());

        DB::table($table)->whereIn('id', $ids)->update(['deleted_at' => null]);
        DB::flushQueryLog();
        $this->assertCount(10, $this->read('/api/articles')->json('data'));
        $many = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($few, $many, "2 篇時 {$few} 次，10 篇時 {$many} 次");
    }

    /** @return iterable<string, array{string}> */
    public static function nearMissIds(): iterable
    {
        yield '前導零' => ['023'];
        yield '正號' => ['+23'];
        yield '數字後面接字母' => ['14abc'];
        yield '小數' => ['14.0'];
        yield '超出 bigint 範圍' => ['99999999999999999999'];
        yield '前後有空白' => ['%2014'];
    }

    #[DataProvider('nearMissIds')]
    #[TestDox('跟文章編號只差一點的網址回 404，不會被當成那個編號')]
    public function test_near_miss_ids_are_not_found(string $id): void
    {
        $this->read("/api/articles/{$id}")->assertNotFound();
    }

    #[TestDox('用另一個編號查到的回應不能被瀏覽器存起來')]
    public function test_the_answer_for_the_other_id_is_not_cacheable(): void
    {
        $response = $this->read('/api/articles/25')->assertOk();

        $this->assertTrue($response->baseResponse->headers->hasCacheControlDirective('no-cache'));
        $this->assertFalse($response->baseResponse->headers->has('Location'));
    }

    #[TestDox('資料庫沒有 post 分類時，清單是空的，單篇是 404')]
    public function test_without_the_post_scope_there_are_no_articles(): void
    {
        Scope::where('name', 'post')->delete();

        $this->assertSame([], $this->read('/api/articles')->assertOk()->json('data'));
        $this->read('/api/articles/14')->assertNotFound();
    }
}
