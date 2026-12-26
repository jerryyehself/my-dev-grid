<?php

namespace Tests\Feature;

use App\Services\ArticleIdMap;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use RuntimeException;
use Tests\Concerns\BuildsArticlesToMove;
use Tests\TestCase;

/**
 * `database/standby_migrations/move_articles_back_to_documentations.php`：把文章從作品搬回文件，平常的部署不會跑。
 *
 * 守四件事：沒有任何修改時退回到跟搬之前完全相同；搬完之後的修改與新增的文章都留得下來；退回之後可以再搬一次，
 * 編號不變；放不回去的資料會讓它停下來，不會默默不見。
 */
class MoveArticlesBackToDocumentationsMigrationTest extends TestCase
{
    use BuildsArticlesToMove, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->restoreSequencesAfterTest();
    }

    private function buildMovedArticles(): void
    {
        $this->buildArticles();
        $this->moveMigration()->up();
    }

    private function assertStops(string $expected, string $case = ''): void
    {
        $before = $this->snapshot();

        // 不在 try 裡呼叫 fail()：它丟的也是 RuntimeException，會被下面接住，沒停下來也變成通過
        $message = null;
        try {
            $this->reverseMigration()->up();
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }

        $this->assertNotNull($message, "應該停下來：{$case} {$expected}");
        $this->assertStringContainsString($expected, $message, $case);
        $this->assertSame($before, $this->snapshot(), $case);
    }

    /** 搬完之後才新增的文章，跟匯入程式寫的一樣 */
    private function addNewArticle(int $id, bool $visible = true): void
    {
        DB::table('implementations')->insert(['id' => $id, 'type' => $this->scopes['work'], 'title' => "new-{$id}", 'is_visible' => $visible, 'created_at' => '2027-01-02 00:00:00', 'updated_at' => '2027-01-03 00:00:00']);
        DB::table('article_contents')->insert(['implementation_id' => $id, 'body' => "new body {$id}".self::TRICKY_BODY, 'creation_date' => '2027-01-01 00:00:00', 'source_repo' => 'example/articles', 'source_key' => "new-{$id}", 'created_at' => '2027-01-02 00:00:00', 'updated_at' => '2027-01-03 00:00:00']);
        DB::table('technique_implementation')->insert(['implementation_id' => $id, 'technique_id' => 9003, 'relation_id' => $this->predicates['techniqueDiscussedBy'], 'created_at' => '2027-01-02 00:00:00', 'updated_at' => '2027-01-02 00:00:00']);
        $this->insertUnit(0, 'lead', ['article_id' => null, 'implementation_id' => $id]);
        $this->insertNomen($id, 'technique-3', ['context_type' => 'implementation']);
    }

    private function link(int $subject, int $object, string $predicate): void
    {
        DB::table('entity_relations')->insert(['entity_type' => 'implementation', 'subject_id' => $subject, 'object_id' => $object, 'relation_id' => $this->predicates[$predicate], 'created_at' => '2027-01-05 00:00:00', 'updated_at' => '2027-01-05 00:00:00']);
    }

    /** 只看資料夾，不看檔名：真的要退回時，這支會照說明複製進 `database/migrations/`，測試不能因此失敗 */
    #[TestDox('平常的 migrate 不會讀備用的資料夾')]
    public function test_a_normal_migrate_never_reads_the_standby_directory(): void
    {
        $migrator = app('migrator');
        $files = $migrator->getMigrationFiles([database_path('migrations'), ...$migrator->paths()]);

        $this->assertContains($this->movePath(), $files);
        $this->assertSame([], array_filter($files, fn (string $path) => str_contains($path, 'standby')));
        $this->assertFileExists(database_path('standby_migrations/move_articles_back_to_documentations.php'));
    }

    #[TestDox('加上時間戳記放進 migration 資料夾就會跑')]
    public function test_it_runs_once_copied_with_a_timestamp(): void
    {
        $this->buildArticles();
        $before = $this->snapshot(withMoves: false);
        $this->moveMigration()->up();
        $directory = storage_path('framework/testing/'.uniqid('migrations_'));
        File::ensureDirectoryExists($directory);

        try {
            // 用不會有人真的用到的時間：跟 database/migrations/ 裡的同名就會被當成已經跑過
            File::copy(database_path('standby_migrations/move_articles_back_to_documentations.php'), "{$directory}/9999_12_31_000000_move_articles_back_to_documentations.php");
            $this->artisan('migrate', ['--path' => $directory, '--realpath' => true, '--force' => true])->assertSuccessful();
        } finally {
            File::deleteDirectory($directory);
        }

        $this->assertSame($before, $this->snapshot(withMoves: false));
    }

    #[TestDox('搬完直接退回，每張表跟搬之前完全相同')]
    public function test_reversing_without_edits_restores_every_row(): void
    {
        $this->buildArticles();
        DB::table('documentations')->where('id', 21)->update(['status' => null]); // 草稿也可能是 NULL，退回後不能變成 0
        $before = $this->snapshot(withMoves: false);

        $this->moveMigration()->up();
        $this->reverseMigration()->up();

        $this->assertSame($before, $this->snapshot(withMoves: false));
    }

    #[TestDox('搬、退回、再搬：仍是 23–33，內文、連結、段落單位逐字相同')]
    public function test_the_move_can_run_again_with_the_same_ids(): void
    {
        $this->buildMovedArticles();
        $first = $this->worksSnapshot();

        $this->reverseMigration()->up();
        $this->assertSame(0, DB::table('implementations')->where('id', '>', 21)->count());
        $this->moveMigration()->up();

        $this->assertSame($first, $this->worksSnapshot());
        // 已刪除的兩篇也沿用第一次的 34、35，不再往後拿
        $this->assertSame([...$this->newIds(), 34, 35], DB::table('article_contents')->orderBy('implementation_id')->pluck('implementation_id')->all());
        $this->assertSame(0, DB::table('article_moves')->whereNotNull('reverted_at')->count());
    }

    #[TestDox('刪掉之前，把作品、內容與連結整列存起來')]
    public function test_the_deleted_rows_are_saved_first(): void
    {
        $this->buildMovedArticles();
        DB::table('implementations')->where('id', 25)->update(['description' => '作品才有的欄位']);
        $work = (array) DB::table('implementations')->find(25);
        $content = (array) DB::table('article_contents')->where('implementation_id', 25)->first();
        $documents = DB::table('documentation_implementation')->where('implementation_id', 25)->orderBy('id')->get();

        $this->reverseMigration()->up();

        $saved = json_decode(DB::table('article_moves')->where('documentation_id', 14)->value('reverted'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertEquals($work, $saved['implementations']);
        $this->assertSame($content, $saved['article_contents']);
        $this->assertSame($documents->map(fn (object $row) => (array) $row)->all(), $saved['documentation_implementation']);
        $this->assertCount(1, $saved['technique_implementation']);
        $this->assertCount(1, $saved['entity_relations']);
    }

    #[TestDox('搬完之後的修改退回後都還在：內容、公開狀態、刪除')]
    public function test_later_edits_are_kept(): void
    {
        $this->buildMovedArticles();
        DB::table('implementations')->where('id', 25)->update(['title' => '改過的標題', 'updated_at' => '2027-01-05 00:00:00']);
        DB::table('article_contents')->where('implementation_id', 25)->update(['body' => '改過的內文'.self::TRICKY_BODY, 'creation_date' => null, 'source_blob_sha' => str_repeat('e', 40)]);
        DB::table('implementations')->where('id', 26)->update(['is_visible' => false]);
        DB::table('implementations')->where('id', 32)->update(['is_visible' => true]);
        DB::table('implementations')->where('id', 27)->update(['deleted_at' => '2027-01-06 00:00:00']);
        DB::table('implementations')->where('id', 34)->update(['deleted_at' => null]);

        $this->reverseMigration()->up();

        $row = fn (int $id) => DB::table('documentations')->find($id);
        $this->assertSame('改過的標題', $row(14)->title);
        $this->assertSame('改過的內文'.self::TRICKY_BODY, $row(14)->body);
        $this->assertNull($row(14)->creation_date);
        $this->assertSame(str_repeat('e', 40), $row(14)->source_blob_sha);
        $this->assertSame('2027-01-05 00:00:00', $row(14)->updated_at);
        $this->assertSame([0, 1, 1], [$row(15)->status, $row(21)->status, $row(16)->status]);
        $this->assertSame('2027-01-06 00:00:00', $row(16)->deleted_at);
        $this->assertNull($row(6)->deleted_at);
        $this->assertSame('2026-11-08 08:00:07', $row(7)->deleted_at);
    }

    #[TestDox('搬完之後新增與取消的連結，退回後也一樣')]
    public function test_later_link_changes_are_kept(): void
    {
        $this->buildMovedArticles();
        $kept = DB::table('documentation_technique')->where('documentation_id', 13)->orderBy('id')->get();
        DB::table('technique_implementation')->where(['implementation_id' => 24, 'technique_id' => 9001])->delete();
        DB::table('technique_implementation')->insert(['implementation_id' => 26, 'technique_id' => 9002, 'relation_id' => $this->predicates['techniqueDiscussedBy'], 'created_at' => '2027-01-04 00:00:00']);
        DB::table('documentation_implementation')->where('implementation_id', 25)->delete();
        DB::table('entity_relations')->where(['entity_type' => 'implementation', 'subject_id' => 25])->delete();
        $this->link(23, 24, 'referencesWork');
        $this->link(23, 3, 'influencesProject');

        $this->reverseMigration()->up();

        $this->assertEquals($kept->slice(1)->values(), DB::table('documentation_technique')->where('documentation_id', 13)->orderBy('id')->get());
        $this->assertSame(['2027-01-04 00:00:00'], DB::table('documentation_technique')->where(['documentation_id' => 15, 'relation_id' => $this->predicates['about']])->pluck('created_at')->all());
        $this->assertSame(0, DB::table('entity_relations')->where(['entity_type' => 'documentation', 'subject_id' => 14])->count());
        $this->assertSame(0, DB::table('documentation_implementation')->where('documentation_id', 14)->count());
        $this->assertSame([13], DB::table('entity_relations')->where(['entity_type' => 'documentation', 'subject_id' => 12, 'relation_id' => $this->predicates['references']])->pluck('object_id')->all());
        $this->assertSame(
            [1 => $this->predicates['aboutProject'], 3 => $this->predicates['influences']],
            DB::table('documentation_implementation')->where('documentation_id', 12)->orderBy('implementation_id')->pluck('relation_id', 'implementation_id')->all(),
        );
        $this->assertSame(0, DB::table('entity_relations')->where('entity_type', 'implementation')->count());
    }

    #[TestDox('搬完後新增的文章沿用同一個編號退回，再搬一次編號也不變')]
    public function test_articles_added_after_the_move_keep_their_ids(): void
    {
        $this->buildMovedArticles();
        $this->addNewArticle(36);
        $this->addNewArticle(320, visible: false);
        $this->setSequence('implementations', 320);
        $first = $this->worksSnapshot();

        $this->reverseMigration()->up();

        $new = (array) DB::table('documentations')->find(36);
        $this->assertSame(['new-36', 'new body 36'.self::TRICKY_BODY, 1, '2027-01-02 00:00:00', '2027-01-03 00:00:00', 'new-36'], [$new['title'], $new['body'], $new['status'], $new['created_at'], $new['updated_at'], $new['source_key']]);
        $this->assertSame(0, DB::table('documentations')->where('id', 320)->value('status'));
        $this->assertSame([9003], DB::table('documentation_technique')->where('documentation_id', 36)->pluck('technique_id')->all());
        $this->assertSame(1, DB::table('article_units')->where('article_id', 36)->count());
        $this->assertSame(1, DB::table('nomens')->where(['context_type' => 'documentation', 'context_id' => 36])->count());
        $this->getJson('/api/articles/36')->assertOk()->assertJsonPath('id', 36);
        $this->getJson('/api/articles/320')->assertNotFound();
        // 下一份新文件不會撞到退回來的 320
        $this->assertSame(321, DB::table('documentations')->insertGetId(['type' => $this->scopes['document'], 'title' => 'next']));

        $this->moveMigration()->up();
        $this->assertSame($first, $this->worksSnapshot());
    }

    #[TestDox('搬過之後刪掉的文章，退回再搬仍是原本的編號，也仍是已刪除')]
    public function test_an_article_deleted_in_between_can_move_again(): void
    {
        $this->buildMovedArticles();
        DB::table('implementations')->where('id', 27)->update(['deleted_at' => '2027-01-06 00:00:00']);
        $this->reverseMigration()->up();
        DB::table('documentations')->where('id', 18)->update(['deleted_at' => '2027-01-07 00:00:00']);

        $this->moveMigration()->up();

        $this->assertSame(
            [27 => '2027-01-06 00:00:00', 29 => '2027-01-07 00:00:00'],
            DB::table('implementations')->whereBetween('id', [23, 33])->whereNotNull('deleted_at')->orderBy('id')->pluck('deleted_at', 'id')->all(),
        );
    }

    #[TestDox('搬完後加的三種連結，退回再搬都還在，述詞與時間相同')]
    public function test_every_link_the_api_can_add_survives_the_second_move(): void
    {
        $this->buildMovedArticles();
        DB::table('technique_implementation')->insert(['implementation_id' => 26, 'technique_id' => 9002, 'relation_id' => $this->predicates['techniqueDiscussedBy'], 'created_at' => '2027-01-04 00:00:00', 'updated_at' => '2027-01-05 00:00:00']);
        $this->link(26, 3, 'discussesProject');
        $this->link(25, 3, 'influencesProject');
        $this->link(23, 1, 'influencesProject'); // 這篇已經用 discussesProject 連到同一個專案
        $first = $this->worksSnapshot();
        $this->reverseMigration()->up();
        $this->assertSame(
            [[12, 1], [14, 3]],
            DB::table('documentation_implementation')->where('relation_id', $this->predicates['influences'])->orderBy('documentation_id')->get()->map(fn (object $row) => [$row->documentation_id, $row->implementation_id])->all(),
        );

        $migration = $this->moveMigration();
        $migration->expectedLinks = ['about' => 18, 'aboutProject' => 3, 'influences' => 2, 'references' => 148];
        $migration->up();

        $this->assertSame($first, $this->worksSnapshot());
    }

    #[TestDox('文章引用文章的連結，照說明處理之後可以再搬，結果相同')]
    public function test_links_between_articles_survive_the_documented_second_move(): void
    {
        $this->buildMovedArticles();
        $this->link(23, 24, 'referencesWork');
        $first = $this->worksSnapshot();
        $this->reverseMigration()->up();
        try {
            $this->moveMigration()->up();
            $this->fail('應該停下來');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('有別的文件連到這幾篇文章：13', $e->getMessage());
        }

        DB::table('entity_relations')->where(['entity_type' => 'documentation', 'subject_id' => 12, 'object_id' => 13])->delete();
        $this->moveMigration()->up();
        foreach (DB::table('article_moves')->pluck('reverted') as $reverted) {
            foreach (json_decode($reverted, true)['entity_relations'] as $row) {
                if ($row['relation_id'] === $this->predicates['referencesWork']) {
                    DB::table('entity_relations')->insert(array_diff_key($row, ['id' => true]));
                }
            }
        }

        $this->assertSame($first, $this->worksSnapshot());
    }

    #[TestDox('退回後，新舊編號都讀得到同一篇，回應是舊編號')]
    public function test_the_current_code_serves_the_articles_after_the_reverse(): void
    {
        $this->buildMovedArticles();

        $this->reverseMigration()->up();

        foreach (ArticleIdMap::NEW_BY_OLD as $old => $new) {
            foreach ([$old, $new] as $id) {
                $response = $this->getJson("/api/articles/{$id}");
                $old === 21 ? $response->assertNotFound() : $response->assertOk()->assertJsonPath('id', $old);
            }
        }
        $this->assertCount(10, $this->getJson('/api/articles')->json('data'));
    }

    /** @return iterable<string, array{0: Closure, 1: string}> */
    public static function thingsThatCannotGoBack(): iterable
    {
        yield '搬過去的作品不見了' => [function () {
            DB::table('article_units')->where('implementation_id', 25)->delete();
            DB::table('implementations')->where('id', 25)->delete();
        }, '內容已經不在：25'];
        yield '搬過去的內容不見了' => [fn () => DB::table('article_contents')->where('implementation_id', 25)->delete(), '內容已經不在：25'];
        yield '舊文章不見了' => [fn () => DB::table('documentations')->where('id', 14)->delete(), '不再是文章：14'];
        yield '舊文章被還原' => [fn () => DB::table('documentations')->where('id', 14)->update(['deleted_at' => null]), '不再是文章：14'];
        yield '舊文章換了分類' => [fn (self $test) => DB::table('documentations')->where('id', 14)->update(['type' => $test->scopes['document']]), '不再是文章：14'];
        yield '內容全部不見了' => [fn () => DB::table('article_contents')->delete(), '內容已經不在：23、24、25'];
        yield '舊文章搬完又被修改' => [fn () => DB::table('documentations')->where('id', 14)->update(['title' => 'x', 'updated_at' => '2026-12-27 00:00:00']), '又被寫入過（部署期間有人存檔），作品沒有這次修改，處理方式見這支的說明：14'];
        yield '舊文章搬完又切了段落' => [fn (self $test) => $test->insertUnit(14, 'lead'), '處理方式見這支的說明：14'];
        yield '舊文章搬完又記了 nomens' => [fn (self $test) => $test->insertNomen(14, 'technique-1'), '處理方式見這支的說明：14'];
        yield '找不到分類 post' => [fn () => DB::table('scopes')->where('name', 'post')->update(['name' => 'renamed']), '找不到分類 post'];
        yield '新文章的編號已經有文件' => [function (self $test) {
            $test->addNewArticle(36);
            $test->insertDocumentation(36, 'document');
        }, 'documentations 的這幾號已經有資料，搬完之後新增的文章放不回去：36'];
        yield '新文章的編號有已刪除的文件' => [function (self $test) {
            $test->addNewArticle(36);
            $test->insertDocumentation(36, 'document', ['deleted_at' => '2026-12-01 00:00:00']);
        }, '搬完之後新增的文章放不回去：36'];
        foreach (['about', 'aboutProject', 'references', 'influences', 'techniqueDiscussedBy', 'documentReferencedBy', 'referencesWork', 'discussesProject', 'influencesProject'] as $name) {
            yield "找不到述詞 {$name}" => [fn () => DB::table('relations')->where('name', $name)->update(['deleted_at' => '2027-01-01 00:00:00']), "找不到述詞：{$name}"];
        }
        yield '用別的述詞連到技術' => [fn (self $test) => DB::table('technique_implementation')->insert(['implementation_id' => 25, 'technique_id' => 9002, 'relation_id' => $test->predicates['usedBy']]), 'technique_implementation 有放不回去的連結，文章：25'];
        yield '用別的述詞連到文件' => [fn (self $test) => DB::table('documentation_implementation')->insert(['implementation_id' => 25, 'documentation_id' => 1, 'relation_id' => $test->predicates['documents']]), 'documentation_implementation 有放不回去的連結，文章：25'];
        yield '用別的述詞連到作品' => [fn (self $test) => $test->link(25, 1, 'workReferencedBy'), 'entity_relations 有放不回去的連結，文章：25'];
        yield '述詞放錯連結表' => [fn (self $test) => DB::table('technique_implementation')->insert(['implementation_id' => 25, 'technique_id' => 9002, 'relation_id' => $test->predicates['discussesProject']]), 'technique_implementation 有放不回去的連結，文章：25'];
        yield '談到專案的另一端是文章' => [fn (self $test) => $test->link(25, 26, 'discussesProject'), 'entity_relations 有放不回去的連結，文章：25'];
        yield '引用作品的另一端不是文章' => [fn (self $test) => $test->link(25, 1, 'referencesWork'), 'entity_relations 有放不回去的連結，文章：25'];
        yield '專案連到文章' => [fn (self $test) => $test->link(1, 25, 'referencesWork'), '別的作品連到存成作品的文章'];
        yield 'nomens 對到文章' => [fn (self $test) => $test->insertNomen(1, 'x', ['context_type' => 'implementation', 'res_type' => 'implementation', 'res_id' => 25]), 'nomens 對上存成作品的文章'];
        yield '文章有別名' => [fn () => DB::table('res_labels')->insert(['res_type' => 'implementation', 'res_id' => 25, 'label' => 'x', 'normalized' => 'x', 'label_type' => 'alt']), 'res_labels 指到存成作品的文章'];
    }

    #[TestDox('有資料放不回去就停下來，資料庫一個字都不變')]
    public function test_data_that_cannot_go_back_stops_it(): void
    {
        $this->buildMovedArticles();

        $this->eachInSavepoint(self::thingsThatCannotGoBack(), $this->assertStops(...));
    }

    #[TestDox('述詞停用不擋退回')]
    public function test_a_deprecated_predicate_does_not_block_it(): void
    {
        $this->buildMovedArticles();
        DB::table('relations')->whereIn('name', ['about', 'techniqueDiscussedBy'])->update(['deprecated_at' => '2027-01-01 00:00:00']);

        $this->reverseMigration()->up();

        $this->assertSame(0, DB::table('article_contents')->count());
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string, 3: string}> */
    public static function sabotages(): iterable
    {
        yield '內文不同' => ['documentations', 'UPDATE', "UPDATE documentations SET body = '' WHERE id = 14 AND NEW.id = 14 AND body <> ''", '文章 14 退回的 body 跟作品不同'];
        yield '草稿變成已發布' => ['documentations', 'UPDATE', 'UPDATE documentations SET status = 1 WHERE id = 21 AND NEW.id = 21 AND status = 0', '文章 21 退回的公開狀態不對'];
        yield '單位兩欄都空' => ['nomens', 'UPDATE', 'UPDATE article_units SET article_id = NULL WHERE article_id = 14', '有段落單位不屬於任何文章'];
        yield '單位又掛回作品' => ['nomens', 'UPDATE', 'UPDATE article_units SET implementation_id = 25 WHERE article_id = 14', '還有段落單位掛在作品底下'];
        yield '連結少刪一條' => ['nomens', 'UPDATE', 'DELETE FROM documentation_implementation WHERE implementation_id = 25', 'documentation_implementation 的作品連結預期 148 列，實際 139 列'];
        yield '內容先被刪掉一筆' => ['nomens', 'UPDATE', 'DELETE FROM article_contents WHERE implementation_id = 25', '作品的內容預期 13 列，實際 12 列'];
        yield '作品先被刪掉一筆' => ['article_contents', 'DELETE', 'DELETE FROM implementations WHERE id = 25 AND NOT EXISTS (SELECT 1 FROM article_contents)', '：作品預期 13 列，實際 12 列'];
    }

    #[DataProvider('sabotages')]
    #[TestDox('寫回去的跟作品不同就全部取消')]
    public function test_the_final_check_rolls_everything_back(string $table, string $event, string $sql, string $message): void
    {
        $this->buildMovedArticles();
        $this->sabotage($table, $event, $sql);

        $this->assertStops($message);
    }

    #[TestDox('沒有存成作品的文章時什麼都不做，跑第二次也一樣')]
    public function test_nothing_to_reverse_is_skipped(): void
    {
        $this->buildArticles();
        $before = $this->snapshot();
        $this->reverseMigration()->up();
        $this->assertSame($before, $this->snapshot());

        $this->moveMigration()->up();
        $this->reverseMigration()->up();
        $before = $this->snapshot();
        $this->reverseMigration()->up();
        $this->assertSame($before, $this->snapshot());
    }

    #[TestDox('文章一開始就存成作品的資料庫也退得回來')]
    public function test_works_that_were_never_moved_go_back_too(): void
    {
        $this->seedReferenceData();
        DB::table('techniques')->insert(['id' => 9001, 'type' => $this->scopes['language'], 'title' => 'a']);
        DB::table('techniques')->insert(['id' => 9003, 'type' => $this->scopes['language'], 'title' => 'c']);
        $this->addNewArticle(36);
        $this->assertFalse(Schema::hasTable('article_moves'));

        $this->reverseMigration()->up();

        $this->assertSame('new-36', DB::table('documentations')->where('id', 36)->value('title'));
        $this->assertSame([36], DB::table('article_moves')->pluck('implementation_id')->all());
    }

    #[TestDox('PostgreSQL：退回時鎖住每張表的寫入，等鎖有 5 秒時限')]
    public function test_postgres_holds_write_locks_with_a_timeout(): void
    {
        if (! $this->onPostgres()) {
            $this->markTestSkipped('SQLite 沒有 LOCK TABLE。');
        }
        // 不先搬：搬家那支在同一個 transaction 裡，拿的鎖跟設的時限會留著，看不出是誰設的
        $this->seedReferenceData();
        foreach ([9001, 9003] as $id) {
            DB::table('techniques')->insert(['id' => $id, 'type' => $this->scopes['language'], 'title' => "technique-{$id}"]);
        }
        $this->addNewArticle(36);

        $this->reverseMigration()->up();

        $this->assertSame('5s', DB::selectOne('SHOW lock_timeout')->lock_timeout);
        $this->assertSame(10, (int) DB::scalar("SELECT count(*) FROM pg_locks WHERE pid = pg_backend_pid() AND mode = 'ShareRowExclusiveLock' AND granted"));
    }
}
