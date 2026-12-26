<?php

namespace Tests\Feature;

use App\Models\Documentation;
use App\Models\Implementation;
use App\Services\ArticleIdMap;
use App\Services\SaveReposDataService;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use RuntimeException;
use Tests\Concerns\BuildsArticlesToMove;
use Tests\TestCase;

/**
 * move_articles_from_documentations_to_implementations：文章搬成作品。
 *
 * 守三件事：搬過去的每一欄、每條連結都跟原本相同；任何一個前提不成立就什麼都不改；搬完之後，目前的程式
 * （還沒改成寫作品的那一版）讀到的跟搬之前一樣。退回的測試在 `MoveArticlesBackToDocumentationsMigrationTest`。
 */
class MoveArticlesFromDocumentationsToImplementationsMigrationTest extends TestCase
{
    use BuildsArticlesToMove, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->restoreSequencesAfterTest();
    }

    /** 預期停下來：訊息含有 `$expected`，而且資料庫一個字都沒變 */
    private function assertStops(string $expected, string $case = ''): void
    {
        $before = $this->snapshot();

        // 不在 try 裡呼叫 fail()：它丟的也是 RuntimeException，會被下面接住，沒停下來也變成通過
        $message = null;
        try {
            $this->moveMigration()->up();
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }

        $this->assertNotNull($message, "應該停下來：{$case} {$expected}");
        $this->assertStringContainsString($expected, $message, $case);
        $this->assertStringNotContainsString('draft-title-marker', $message);
        $this->assertSame($before, $this->snapshot(), $case);
    }

    #[TestDox('對照表跟程式的對照表、保留編號的 migration 一致')]
    public function test_the_id_map_matches_the_code_and_the_reserved_range(): void
    {
        $map = array_map(fn (array $article) => $article[0], $this->moveMigration()::ARTICLES);
        $reserve = require database_path('migrations/2026_12_26_000000_reserve_implementation_ids_for_articles.php');

        $this->assertSame(ArticleIdMap::NEW_BY_OLD, $map);
        $this->assertSame(range(...$reserve::RESERVED_IDS), array_values($map));
        $this->assertSame(range(...$reserve::ARTICLE_IDS), array_keys($map));
    }

    #[TestDox('11 篇搬到 23–33 號，標題、內文、日期、來源與公開狀態都相同')]
    public function test_articles_get_their_fixed_ids_with_identical_content(): void
    {
        $this->buildArticles();
        $old = DB::table('documentations')->whereIn('id', array_keys(ArticleIdMap::NEW_BY_OLD))->get()->keyBy('id');

        $this->moveMigration()->up();

        foreach (ArticleIdMap::NEW_BY_OLD as $oldId => $newId) {
            $work = (array) DB::table('implementations')->find($newId);
            $content = (array) DB::table('article_contents')->where('implementation_id', $newId)->first();
            foreach (['title', 'created_at', 'updated_at', 'deleted_at'] as $column) {
                $this->assertSame($old[$oldId]->$column, $work[$column], "{$oldId} {$column}");
            }
            foreach (['body', 'creation_date', 'source_repo', 'source_key', 'source_path', 'source_blob_sha', 'source_commit_sha', 'source_imported_at', 'source_body_hash', 'created_at', 'updated_at'] as $column) {
                $this->assertSame($old[$oldId]->$column, $content[$column], "{$oldId} {$column}");
            }
            $this->assertSame($this->scopes['work'], $work['type']);
            $this->assertSame($oldId !== 21, (bool) $work['is_visible']);
            foreach (['sub_title', 'description', 'url', 'git_repo_id', 'git_repo_created_at', 'maintain_status'] as $column) {
                $this->assertNull($work[$column], $column);
            }
        }
        $this->assertStringEndsWith(self::TRICKY_BODY, DB::table('article_contents')->where('implementation_id', 23)->value('body'));
    }

    #[TestDox('167 條連結換成新述詞與新連結表，時間照搬，舊的留著')]
    public function test_links_move_to_the_new_predicates_and_tables(): void
    {
        $this->buildArticles();
        $old = $this->snapshot();

        $this->moveMigration()->up();

        $count = fn (string $table, string $predicate) => DB::table($table)->where('relation_id', $this->predicates[$predicate]);
        $this->assertSame(17, $count('technique_implementation', 'techniqueDiscussedBy')->whereIn('implementation_id', $this->newIds())->count());
        $this->assertSame(148, $count('documentation_implementation', 'documentReferencedBy')->count());
        $this->assertSame(
            [[23, 1, '2026-11-13 08:00:12', '2026-11-14 08:00:13'], [25, 2, '2026-11-15 08:00:14', '2026-11-16 08:00:15']],
            $count('entity_relations', 'discussesProject')->where('entity_type', 'implementation')->orderBy('subject_id')->get()
                ->map(fn (object $row) => [$row->subject_id, $row->object_id, $row->created_at, $row->updated_at])->all(),
        );
        $this->assertSame(
            DB::table('documentation_technique')->where('documentation_id', 13)->orderBy('technique_id')->pluck('created_at', 'technique_id')->all(),
            DB::table('technique_implementation')->where('implementation_id', 24)->orderBy('technique_id')->pluck('created_at', 'technique_id')->all(),
        );
        $this->assertSame(0, DB::table('technique_implementation')->where('implementation_id', '>', 21)->whereNotNull('manually_set_at')->count());

        $this->assertSame($old['documentation_technique'], $this->snapshot()['documentation_technique']);
        $this->assertSame(148, $count('entity_relations', 'references')->count());
        $this->assertSame(2, $count('documentation_implementation', 'aboutProject')->count());
    }

    #[TestDox('段落單位與 nomens 改掛到作品，之後真的刪掉舊文章，單位都還在')]
    public function test_units_survive_the_removal_of_the_old_articles(): void
    {
        $this->buildArticles();
        $units = DB::table('article_units')->orderBy('id')->get();

        $this->moveMigration()->up();

        $moved = DB::table('article_units')->orderBy('id')->get();
        $deletedId = DB::table('article_moves')->where('documentation_id', 6)->value('implementation_id');
        $ids = ArticleIdMap::NEW_BY_OLD + [6 => $deletedId];
        $this->assertEquals($units->map(fn (object $unit) => (object) (['article_id' => null, 'implementation_id' => $ids[$unit->article_id]] + (array) $unit))->all(), $moved->all());
        $this->assertSame(0, DB::table('nomens')->where('context_type', 'documentation')->count());
        $this->assertSame([14, ...$this->newIds()], DB::table('nomens')->where('context_type', 'implementation')->orderBy('context_id')->pluck('context_id')->all());

        DB::table('documentations')->whereIn('id', array_keys($ids))->delete();
        $this->assertSame($units->count(), DB::table('article_units')->count());
    }

    #[TestDox('已刪除的文章也搬，仍是已刪除，編號從 34 開始')]
    public function test_deleted_articles_move_too_without_using_the_fixed_ids(): void
    {
        $this->buildArticles();

        $this->moveMigration()->up();

        $moved = DB::table('implementations')->where('id', '>', 33)->orderBy('id')->get();
        $this->assertSame([[34, 'deleted-6'], [35, 'deleted-7']], $moved->map(fn (object $row) => [$row->id, $row->title])->all());
        $this->assertSame(['2026-11-07 08:00:06', '2026-11-08 08:00:07'], $moved->pluck('deleted_at')->all());
        $this->assertSame('deleted body 6', DB::table('article_contents')->where('implementation_id', 34)->value('body'));
        $this->assertSame(1, DB::table('technique_implementation')->where('implementation_id', 34)->count());
        $this->assertSame(['2026-11-07 08:00:06', '2026-11-08 08:00:07'], DB::table('documentations')->whereIn('id', [6, 7])->orderBy('id')->pluck('deleted_at')->all());
    }

    #[TestDox('舊文章只標成已刪除，其他專案、文件與連結都沒變')]
    public function test_everything_else_stays_the_same(): void
    {
        $this->buildArticles();
        $untouched = fn () => [
            DB::table('implementations')->where('id', '<', 23)->orderBy('id')->get()->toJson(),
            DB::table('documentations')->whereNotIn('id', array_keys(ArticleIdMap::NEW_BY_OLD))->orderBy('id')->get()->toJson(),
            DB::table('documentations')->whereIn('id', array_keys(ArticleIdMap::NEW_BY_OLD))->orderBy('id')->get()->map(fn (object $row) => ['deleted_at' => null] + (array) $row)->toJson(),
            DB::table('technique_implementation')->where('implementation_id', '<', 23)->orderBy('id')->get()->toJson(),
            DB::table('nomens')->where('source', 'github_language')->get()->toJson(),
        ];
        $before = $untouched();

        $this->moveMigration()->up();

        $this->assertSame($before, $untouched());
        $this->assertSame(0, DB::table('documentations')->where('type', $this->scopes['post'])->whereNull('deleted_at')->count());
    }

    /**
     * 每一項是一個不成立的前提：[怎麼弄壞, 訊息裡要有的字]。
     *
     * @return iterable<string, array{0: Closure, 1: string}>
     */
    public static function brokenPreconditions(): iterable
    {
        $document = fn (int $id, array $values) => fn () => DB::table('documentations')->where('id', $id)->update($values);
        $project = fn (int $id, array $values = []) => fn (self $test) => DB::table('implementations')->insert($values + ['id' => $id, 'type' => $test->scopes['project'], 'title' => 'x', 'is_visible' => true]);
        $relation = fn (string $name, array $values) => fn () => DB::table('relations')->where('name', $name)->update($values);

        yield '少一篇文章' => [fn () => DB::table('documentations')->where('id', 18)->delete(), '短名不同：18'];
        yield '其中一篇已刪除' => [$document(18, ['deleted_at' => '2026-12-01 00:00:00']), '短名不同：18'];
        yield '其中一篇不再是文章' => [fn (self $test) => DB::table('documentations')->where('id', 18)->update(['type' => $test->scopes['document']]), '短名不同：18'];
        yield '短名不同' => [$document(18, ['source_key' => 'other']), '短名不同：18'];
        yield '短名是空的' => [$document(18, ['source_key' => null]), '短名不同：18'];
        yield '草稿的短名不同' => [$document(21, ['source_key' => 'other']), '短名不同：21'];
        yield '兩篇的短名對調' => [function () {
            DB::table('documentations')->where('id', 13)->update(['source_key' => 'swap']); // 唯一鍵不能直接對調
            DB::table('documentations')->where('id', 12)->update(['source_key' => 'frontend-build-tooling-qa']);
            DB::table('documentations')->where('id', 13)->update(['source_key' => 'cloudflare-workers-spa-deployment-guide']);
        }, '短名不同：12、13'];
        yield '多一篇文章' => [fn (self $test) => $test->insertDocumentation(40, 'post', ['body' => 'x']), '對照表以外的文章：40'];

        yield '內文是 NULL' => [$document(14, ['body' => null]), '內文是 NULL，作品的內文必填，搬過去會變成空字串：14'];
        yield '已刪除的文章內文是 NULL' => [$document(7, ['body' => null]), '變成空字串：7'];
        yield '有 url' => [$document(14, ['url' => 'https://example.com']), '放 url，這幾篇卻有值：14'];
        yield '有 uri' => [$document(14, ['uri' => 'x']), '放 uri，這幾篇卻有值：14'];
        yield '有 note' => [$document(21, ['note' => 'x']), '放 note，這幾篇卻有值：21'];
        yield '有引文鍵' => [$document(14, ['citation_key' => 'x']), '放 citation_key，這幾篇卻有值：14'];

        foreach (['url', 'uri', 'note', 'citation_key'] as $column) {
            yield "已刪除的文章有 {$column}" => [$document(7, [$column => 'x']), "放 {$column}，這幾篇卻有值：7"];
        }

        yield '新編號被公開的專案用掉' => [$project(23), '已經有資料（含不公開與已軟刪除的）：23'];
        yield '新編號被不公開的專案用掉' => [$project(27, ['is_visible' => false]), '已軟刪除的）：27'];
        yield '新編號被已刪除的專案用掉' => [$project(33, ['deleted_at' => '2026-12-01 00:00:00']), '已軟刪除的）：33'];
        yield '流水號還沒推過 33' => [fn (self $test) => $test->setSequence('implementations', 32), '流水號還沒推過 33'];
        yield '新編號有殘留的 nomens' => [fn (self $test) => $test->insertNomen(23, 'x', ['context_type' => 'implementation']), 'nomens.context_id'];
        yield '有 nomens 對到新編號' => [fn (self $test) => $test->insertNomen(1, 'x', ['context_type' => 'implementation', 'res_type' => 'implementation', 'res_id' => 24]), 'nomens.res_id'];
        yield '新編號有殘留的別名' => [fn () => DB::table('res_labels')->insert(['res_type' => 'implementation', 'res_id' => 24, 'label' => 'x', 'normalized' => 'x', 'label_type' => 'alt']), 'res_labels.res_id'];
        yield '有連結從新編號出去' => [fn (self $test) => $test->insertEntityRelation('implementation', 24, 1, 'discussesProject'), 'entity_relations.subject_id'];
        yield '有連結指到新編號' => [fn (self $test) => $test->insertEntityRelation('implementation', 1, 24, 'discussesProject'), 'entity_relations.object_id'];

        yield '已經有作品有文章內容' => [fn () => DB::table('article_contents')->insert(['implementation_id' => 1, 'body' => 'x']), '存在作品底下'];
        yield '已經有段落單位掛在作品底下' => [fn (self $test) => $test->insertUnit(12, 'x', ['implementation_id' => 1]), '存在作品底下'];

        yield '原本就有不屬於任何文章的單位' => [fn (self $test) => $test->insertUnit(12, 'x', ['article_id' => null]), '原本就有段落單位不屬於任何文章'];

        foreach (['about', 'aboutProject', 'references', 'techniqueDiscussedBy', 'discussesProject', 'documentReferencedBy'] as $name) {
            yield "述詞 {$name} 已刪除" => [$relation($name, ['deleted_at' => '2026-12-01 00:00:00']), "已棄用：{$name}"];
        }
        yield '新述詞不存在' => [$relation('discussesProject', ['name' => 'renamed']), '已棄用：discussesProject'];
        yield '新述詞已棄用' => [$relation('discussesProject', ['deprecated_at' => '2026-12-01 00:00:00']), '已棄用：discussesProject'];
        yield '找不到分類 work' => [fn () => DB::table('scopes')->where('name', 'work')->update(['deleted_at' => '2026-12-01 00:00:00']), '找不到分類 work'];

        yield '少一條談到技術的連結' => [fn () => DB::table('documentation_technique')->where(['documentation_id' => 14])->delete(), 'about 預期 17 條，實際 16 條'];
        yield '多一條談到技術的連結' => [fn (self $test) => DB::table('documentation_technique')->insert(['documentation_id' => 16, 'technique_id' => 9001, 'relation_id' => $test->predicates['about']]), 'about 預期 17 條，實際 18 條'];
        yield '少一條談到專案的連結' => [fn () => DB::table('documentation_implementation')->where('documentation_id', 12)->delete(), 'aboutProject 預期 2 條，實際 1 條'];
        yield '多一條專案採用的連結' => [fn (self $test) => DB::table('documentation_implementation')->insert(['documentation_id' => 14, 'implementation_id' => 3, 'relation_id' => $test->predicates['influences']]), 'influences 預期 0 條，實際 1 條'];
        yield '多一條引用' => [fn (self $test) => $test->insertEntityRelation('documentation', 12, 170, 'references'), 'references 預期 148 條，實際 149 條'];

        yield '用別的述詞連到技術' => [fn (self $test) => DB::table('documentation_technique')->insert(['documentation_id' => 14, 'technique_id' => 9002, 'relation_id' => $test->predicates['specs']]), '有 about 以外的連結，沒有對應的新述詞，文章：14'];
        yield '用別的述詞連到專案' => [fn (self $test) => DB::table('documentation_implementation')->insert(['documentation_id' => 14, 'implementation_id' => 3, 'relation_id' => $test->predicates['isBasisFor']]), '有 aboutProject、influences 以外的連結，沒有對應的新述詞，文章：14'];
        yield '用搬過去才用的述詞連到專案' => [fn (self $test) => DB::table('documentation_implementation')->insert(['documentation_id' => 14, 'implementation_id' => 3, 'relation_id' => $test->predicates['documentReferencedBy']]), '有 aboutProject、influences 以外的連結，沒有對應的新述詞，文章：14'];
        yield '用別的述詞連到文件' => [fn (self $test) => $test->insertEntityRelation('documentation', 14, 170, 'isReferencedBy'), '有 references 以外的連結，沒有對應的新述詞，文章：14'];
        yield '已刪除的文章用別的述詞' => [fn (self $test) => DB::table('documentation_technique')->insert(['documentation_id' => 7, 'technique_id' => 9002, 'relation_id' => $test->predicates['specs']]), '沒有對應的新述詞，文章：7'];
        yield '引用的文件已經不在' => [fn (self $test) => $test->insertEntityRelation('documentation', 7, 99999, 'references'), '引用的文件已經不在，文章：7'];
        yield '有別的文件連到文章' => [fn (self $test) => $test->insertEntityRelation('documentation', 170, 14, 'references'), '有別的文件連到這幾篇文章：14'];
    }

    private function insertEntityRelation(string $type, int $subject, int $object, string $predicate): void
    {
        DB::table('entity_relations')->insert(['entity_type' => $type, 'subject_id' => $subject, 'object_id' => $object, 'relation_id' => $this->predicates[$predicate]]);
    }

    #[TestDox('前提不成立就停下來，資料庫一個字都不變')]
    public function test_a_broken_precondition_changes_nothing(): void
    {
        $this->buildArticles();

        $this->eachInSavepoint(self::brokenPreconditions(), $this->assertStops(...));
    }

    #[TestDox('不只一個地方不符時，一次全部列出來')]
    public function test_all_problems_are_reported_at_once(): void
    {
        $this->buildArticles();
        DB::table('documentations')->where('id', 14)->update(['note' => 'x']);
        DB::table('documentations')->where('id', 18)->update(['source_key' => 'other']);

        try {
            $this->moveMigration()->up();
            $this->fail('應該停下來');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('短名不同：18', $e->getMessage());
            $this->assertStringContainsString('卻有值：14', $e->getMessage());
        }
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string, 3: string}> */
    public static function sabotages(): iterable
    {
        yield '內文變成空字串' => ['article_contents', 'INSERT', "UPDATE article_contents SET body = '' WHERE implementation_id = NEW.implementation_id AND implementation_id = 25", '文章 14 搬過去的 body 跟原本不同'];
        yield '內容沒寫進去' => ['article_contents', 'INSERT', 'DELETE FROM article_contents WHERE implementation_id = 25', '文章 14 搬過去的'];
        yield '標題不同' => ['implementations', 'INSERT', "UPDATE implementations SET title = 'x' WHERE id = NEW.id AND id = 25", '文章 14 搬過去的 title 跟原本不同'];
        yield '草稿變成公開' => ['implementations', 'INSERT', 'UPDATE implementations SET is_visible = true WHERE id = NEW.id AND id = 32', '文章 21 搬過去的公開狀態不對'];
        yield '少一條技術連結' => ['technique_implementation', 'INSERT', 'DELETE FROM technique_implementation WHERE implementation_id = 25', 'technique_implementation 的連結搬過去的跟原本不同'];
        yield '專案連結的時間不同' => ['entity_relations', 'INSERT', "UPDATE entity_relations SET created_at = NULL WHERE entity_type = 'implementation'", 'entity_relations 的連結搬過去的跟原本不同'];
        yield '專案連結的述詞不同' => ['entity_relations', 'INSERT', "UPDATE entity_relations SET relation_id = (SELECT id FROM relations WHERE name = 'influencesProject') WHERE entity_type = 'implementation'", 'entity_relations 的連結搬過去的跟原本不同'];
        yield '少一條引用' => ['documentation_implementation', 'INSERT', 'DELETE FROM documentation_implementation WHERE implementation_id = 25', 'documentation_implementation 的連結搬過去的跟原本不同'];
        yield '單位兩欄都空' => ['nomens', 'UPDATE', 'UPDATE article_units SET implementation_id = NULL WHERE implementation_id = 25', '有段落單位不屬於任何文章'];
    }

    #[DataProvider('sabotages')]
    #[TestDox('寫進去的跟原本不同就全部取消')]
    public function test_the_final_check_rolls_everything_back(string $table, string $event, string $sql, string $message): void
    {
        $this->buildArticles();
        $this->sabotage($table, $event, $sql);

        $this->assertStops($message);
    }

    #[TestDox('標成已刪除的筆數不對就全部取消')]
    public function test_an_unexpected_number_of_changed_rows_rolls_everything_back(): void
    {
        $this->buildArticles();
        $this->sabotage('nomens', 'UPDATE', "UPDATE documentations SET deleted_at = '2026-12-01 00:00:00' WHERE id = 14");

        $this->assertStops('標成已刪除的舊文章預期改 11 列，實際 10 列');
    }

    #[TestDox('沒有文章的資料庫跳過，不建任何表')]
    public function test_a_database_without_articles_is_skipped(): void
    {
        $this->seedReferenceData();
        $this->insertDocumentation(14, 'document', ['title' => 'x']);
        $before = $this->snapshot();

        $this->moveMigration()->up();

        $this->assertSame($before, $this->snapshot());
        $this->assertFalse(Schema::hasTable('article_moves'));
    }

    /** @return iterable<string, array{0: Closure}> */
    public static function missingArticles(): iterable
    {
        yield '分類改了名' => [fn () => DB::table('scopes')->where('name', 'post')->update(['name' => 'renamed'])];
        yield '分類已刪除' => [fn () => DB::table('scopes')->where('name', 'post')->update(['deleted_at' => '2026-12-01 00:00:00'])];
        yield '文章都換了分類' => [fn (self $test) => DB::table('documentations')->where('type', $test->scopes['post'])->update(['type' => $test->scopes['document']])];
    }

    #[DataProvider('missingArticles')]
    #[TestDox('正式環境有文件卻找不到文章就停下來，不會當成沒事')]
    public function test_production_never_skips_when_documentations_exist(Closure $break): void
    {
        $this->buildArticles();
        $break($this);
        $this->app['env'] = 'production';

        $this->assertStops('有文件卻找不到任何文章');
    }

    #[TestDox('正式環境的空資料庫照樣跳過')]
    public function test_an_empty_production_database_is_skipped(): void
    {
        $this->seedReferenceData();
        $this->app['env'] = 'production';
        $before = $this->snapshot();

        $this->moveMigration()->up();

        $this->assertSame($before, $this->snapshot());
    }

    #[TestDox('跑第二次沒有任何變化')]
    public function test_running_it_twice_changes_nothing(): void
    {
        $this->buildArticles();
        $this->moveMigration()->up();
        $before = $this->snapshot();

        $this->moveMigration()->up();

        $this->assertSame($before, $this->snapshot());
    }

    /** 本機資料庫：文章編號跟正式站不同，也沒有來源短名 */
    private function buildLocalArticles(): void
    {
        $this->seedReferenceData();
        foreach ([3, 12, 13] as $id) {
            $this->insertDocumentation($id, 'post', ['body' => "local {$id}"]);
        }
        $this->setSequence('documentations', 13);
        $this->setSequence('implementations', 50);
    }

    #[TestDox('本機資料庫的文章對不上對照表，全部照流水號給')]
    public function test_a_local_database_uses_the_sequence(): void
    {
        $this->buildLocalArticles();

        $this->moveMigration()->up();

        $this->assertSame([3 => 51, 12 => 52, 13 => 53], DB::table('article_moves')->orderBy('documentation_id')->pluck('implementation_id', 'documentation_id')->all());
        $this->assertSame([51 => 'local 3', 52 => 'local 12', 53 => 'local 13'], DB::table('article_contents')->orderBy('implementation_id')->pluck('body', 'implementation_id')->all());
    }

    #[TestDox('正式環境一篇都對不上就停下來，不會照流水號給')]
    public function test_production_never_falls_back_to_the_sequence(): void
    {
        $this->buildLocalArticles();
        $this->app['env'] = 'production';

        $this->assertStops('短名不同：12、13、14');
    }

    #[TestDox('不是正式環境，只要有一篇對得上就照正式環境檢查')]
    public function test_a_partial_match_is_never_treated_as_a_local_database(): void
    {
        $this->buildLocalArticles();
        DB::table('documentations')->where('id', 13)->update(['source_key' => 'frontend-build-tooling-qa']);

        $this->assertStops('對照表以外的文章：3');
    }

    #[TestDox('目前的程式搬之前與搬之後，用新舊編號都讀得到同一篇')]
    public function test_the_current_code_serves_the_same_articles_before_and_after(): void
    {
        $this->buildArticles();
        $read = function (int $id) {
            $response = $this->getJson("/api/articles/{$id}");
            if ($response->status() !== 200) {
                return [$response->status(), null, null];
            }
            $data = $response->json();
            $ids = fn (string $key) => array_column($data[$key], 'id');

            return [200, $data['id'], [$data['title'], $data['body'], $data['status'], $data['creation_date'], $data['created_at'], $data['updated_at'], $ids('techniques'), $ids('implementations')]];
        };
        $before = [];
        foreach (ArticleIdMap::NEW_BY_OLD as $old => $new) {
            $before[$old] = $read($old);
            $this->assertSame($old === 21 ? [404, null] : [200, $old], array_slice($before[$old], 0, 2));
            $this->assertSame($before[$old], $read($new));
        }
        $titles = fn () => array_column($this->getJson('/api/articles')->assertOk()->json('data'), 'title');
        $listed = $titles();
        $counts = fn () => [
            count($this->getJson('/api/documentations')->json('data')),
            count($this->getJson('/api/implementations')->json('data')),
            count($this->getJson("/api/implementations?type={$this->scopes['project']}")->json('data')),
        ];
        [$documentations, $implementations, $projects] = $counts();

        $this->moveMigration()->up();

        foreach (ArticleIdMap::NEW_BY_OLD as $old => $new) {
            foreach ([$old, $new] as $id) {
                [$status, $currentId, $content] = $read($id);
                $this->assertSame($old === 21 ? [404, null] : [200, $new], [$status, $currentId]);
                $this->assertSame($before[$old][2], $content);
            }
        }
        $this->assertCount(10, $listed);
        $this->assertSame($listed, $titles());
        $this->assertSame([$documentations - 10, $implementations + 10, $projects], $counts());
        $this->getJson('/api/implementations/14')->assertOk()->assertJsonPath('title', 'project-14');
        $this->getJson('/api/documentations/14')->assertNotFound();
        foreach (['/api/articles', '/api/implementations', '/api/graph', '/api/documentations'] as $url) {
            $this->assertStringNotContainsString('draft-title-marker', $this->getJson($url)->content());
        }
    }

    #[TestDox('圖上只少了草稿與它的邊，已公開的文獻都還在')]
    public function test_the_graph_only_loses_the_draft(): void
    {
        $this->buildArticles();
        $before = $this->getJson('/api/graph')->json();

        $this->moveMigration()->up();

        $after = $this->getJson('/api/graph')->json();
        $this->assertCount(count($before['nodes']) - 1, $after['nodes']);
        $this->assertCount(count($before['edges']) - 9, $after['edges']);
        $documents = fn (array $graph) => collect($graph['nodes'])->where('type', 'documentation')->pluck('active', 'id')
            ->except(array_map(fn (int $id) => "documentation-{$id}", array_keys(ArticleIdMap::NEW_BY_OLD)))->all();
        $this->assertCount(150, $documents($before));
        $this->assertSame($documents($before), $documents($after));
    }

    #[TestDox('搬完後同步進來的新專案不會撞號，文章也不會被改')]
    public function test_the_sync_still_works_afterwards(): void
    {
        $this->buildArticles();
        $this->moveMigration()->up();
        // 同步每次都重算整張 nomens 對到哪個節點，跟搬移無關，不比
        $articles = fn () => array_diff_key($this->worksSnapshot(), ['nomens' => true]);
        $before = $articles();

        (new SaveReposDataService(collect([[
            'id' => 777, 'git_repo_id' => 777, 'title' => 'new-repo', 'html_url' => 'https://github.com/example/new-repo', 'description' => null,
            'topics' => [], 'languages' => [], 'language_bytes' => [], 'packages' => [], 'package_versions' => [],
            'created_at' => '2026-06-15T00:00:00Z', 'archived' => false, 'owner' => 'example',
        ]])))->save_repos_data();

        $new = Implementation::where('git_repo_id', '777')->sole();
        $this->assertGreaterThan(35, $new->id);
        $new->forceDelete();
        $this->assertSame($before, $articles());
    }

    #[TestDox('搬移不觸發 model 事件，引用的文件不會變回草稿')]
    public function test_cited_documents_stay_published(): void
    {
        $this->buildArticles();
        $events = 0;
        Documentation::saved(function () use (&$events) {
            $events++;
        });
        $published = DB::table('documentations')->where('type', $this->scopes['document'])->where('status', 1)->count();

        $this->moveMigration()->up();

        $this->assertSame(0, $events);
        $this->assertSame($published, DB::table('documentations')->where('type', $this->scopes['document'])->where('status', 1)->whereNull('deleted_at')->count());
    }

    #[TestDox('成功時的日誌不寫編號與筆數')]
    public function test_the_success_log_has_no_details(): void
    {
        $this->buildArticles();
        Log::spy();

        $this->moveMigration()->up();

        Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context = []) => $context === [] && preg_match('/\d/', $message) === 0);
    }

    #[TestDox('down() 完全還原，也拿掉 article_moves')]
    public function test_down_restores_everything(): void
    {
        $this->buildArticles();
        $before = $this->snapshot();
        $this->moveMigration()->up();
        $this->assertNotSame($before, $this->snapshot());

        $this->moveMigration()->down();

        $this->assertSame($before, $this->snapshot());
    }

    #[TestDox('PostgreSQL：搬的期間鎖住每張表的寫入，不擋讀取')]
    public function test_postgres_holds_write_locks_only(): void
    {
        $this->skipUnlessPostgres();
        $this->buildArticles();

        $this->moveMigration()->up();

        $locks = fn (string $mode) => DB::table('pg_locks')->whereRaw('pid = pg_backend_pid()')->where(['mode' => $mode, 'granted' => true])
            ->join('pg_class', 'pg_class.oid', '=', 'pg_locks.relation')->where('relkind', 'r')->orderBy('relname')->pluck('relname')->all();
        $this->assertSame(['article_contents', 'article_units', 'documentation_implementation', 'documentation_technique', 'documentations',
            'entity_relations', 'implementations', 'nomens', 'res_labels', 'technique_implementation'], $locks('ShareRowExclusiveLock'));
        $this->assertSame([], array_diff($locks('AccessExclusiveLock'), ['article_moves']));
    }

    #[TestDox('PostgreSQL：有別的寫入沒結束，等 5 秒就放棄')]
    public function test_postgres_gives_up_when_another_write_is_in_progress(): void
    {
        $this->skipUnlessPostgres();
        $this->buildArticles();
        $before = $this->snapshot();
        config(['database.connections.other_writer' => config('database.connections.pgsql')]);
        $other = DB::connection('other_writer');
        $other->beginTransaction();

        try {
            $other->statement('LOCK TABLE nomens IN ROW EXCLUSIVE MODE');
            $this->moveMigration()->up();
            $this->fail('應該等不到鎖');
        } catch (QueryException $e) {
            $this->assertSame('55P03', $e->getCode());
        } finally {
            $other->rollBack();
            DB::purge('other_writer');
        }

        $this->assertSame($before, $this->snapshot());
    }

    #[TestDox('PostgreSQL：流水號停在 33 但還沒用過 33，或找不到流水號，都停下來')]
    public function test_postgres_checks_whether_33_is_really_used(): void
    {
        $this->skipUnlessPostgres();
        $this->buildArticles();
        DB::statement("SELECT setval('implementations_id_seq', 33, false)");
        $this->assertStops('流水號還沒推過 33');

        $this->setSequence('implementations', 33);
        DB::statement('ALTER SEQUENCE implementations_id_seq OWNED BY NONE');
        $this->assertStops('流水號還沒推過 33');
    }

    private function skipUnlessPostgres(): void
    {
        if (! $this->onPostgres()) {
            $this->markTestSkipped('SQLite 沒有 LOCK TABLE，也沒有獨立的 sequence。');
        }
    }
}
