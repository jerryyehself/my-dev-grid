<?php

namespace Tests\Feature;

use App\Models\Documentation;
use App\Models\Implementation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\Concerns\FakesArticleSourceRepo;
use Tests\Concerns\StoresArticlesEitherWay;
use Tests\TestCase;

/**
 * 寫文章之前先鎖住那一列（`DocumentationWriter::lockCurrent()`、`ArticleSourceService::sourceRows()`）。
 *
 * 少了鎖，修改與刪除同時進來時，修改可能重讀到還沒刪除的內容，等刪除完成之後又寫進已刪除的那一篇。
 * SQLite 沒有列鎖，沒辦法真的讓兩個 transaction 互等，所以這裡看實際送出的查詢：重讀那一列在第一次寫入之前、
 * 在 transaction 裡，PostgreSQL 上帶 FOR UPDATE。
 */
class ArticleWriteLockTest extends TestCase
{
    use FakesArticleSourceRepo;
    use RefreshDatabase;
    use StoresArticlesEitherWay;

    /** @var list<array{0: string, 1: int}> 寫入期間送出的查詢與當時的 transaction 層數 */
    private array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
        $this->actingAsOwner();
    }

    private function capture(callable $write): void
    {
        DB::listen(function (QueryExecuted $query) {
            $this->queries[] = [strtolower($query->sql), DB::transactionLevel()];
        });
        $write();
    }

    /**
     * 第一次寫入之前、在寫入的 transaction 裡送出的查詢，只留讀 $table 這張表而且條件符合的。
     *
     * @return array<int, string> 查詢的順序 => SQL
     */
    private function readsBeforeWriting(int $outside, string $table, string $condition): array
    {
        $reads = [];
        foreach ($this->queries as $index => [$sql, $level]) {
            if (preg_match('/^(insert|update|delete)/', $sql) === 1) {
                break;
            }
            if ($level > $outside && str_starts_with($sql, "select * from \"{$table}\" where") && str_contains($sql, $condition)) {
                $reads[$index] = $sql;
            }
        }

        return $reads;
    }

    private function assertLocks(string $sql): void
    {
        // SQLite 的語法沒有 FOR UPDATE，Laravel 不輸出
        if (DB::getDriverName() === 'pgsql') {
            $this->assertStringEndsWith('for update', $sql);
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function writes(): iterable
    {
        foreach (['PUT', 'DELETE'] as $method) {
            yield "{$method}，存成作品" => [$method, false];
            yield "{$method}，存成文件" => [$method, true];
        }
    }

    #[DataProvider('writes')]
    #[TestDox('修改、刪除文章：先在 transaction 裡鎖住那一列重讀，才開始寫')]
    public function test_the_article_row_is_locked_before_it_is_written(string $method, bool $storesDocuments): void
    {
        $this->storesDocuments = $storesDocuments;
        $article = $this->storeArticle();
        $table = $storesDocuments ? 'documentations' : 'implementations';
        $outside = DB::transactionLevel();

        $this->capture(fn () => $this->json($method, "/api/articles/{$article->id}", $method === 'DELETE' ? [] : [
            'type' => Documentation::articleTypeId(), 'title' => '新標題', 'body' => "新內文。\n",
        ])->assertOk());

        $reads = $this->readsBeforeWriting($outside, $table, "\"{$table}\".\"id\" = ?");
        $this->assertCount(1, $reads);
        $this->assertLocks(reset($reads));
        if (! $storesDocuments) {
            // 內容在鎖住作品之後才讀
            $contents = $this->readsBeforeWriting($outside, 'article_contents', 'implementation_id');
            $this->assertNotEmpty($contents);
            $this->assertGreaterThan(array_key_first($reads), array_key_first($contents));
        }
    }

    #[TestDox('匯入：寫入之前先鎖文件的來源列，再鎖作品的來源列')]
    public function test_an_import_locks_the_source_rows_of_both_storages(): void
    {
        $this->configureArticleSource();
        $this->fakeGitHub();
        $old = self::article('the-post', '標題', "舊版。\n");
        $imported = $this->publishSourceFiles(['post.md' => $old]);
        $new = self::article('the-post', '標題', "新版。\n");
        $commit = $this->publishSourceFiles(['post.md' => $new]);
        $article = $this->storeArticle(['title' => '標題', 'body' => "舊版。\n"])
            ->importedFrom($this->sourceRepo, 'the-post', 'post.md', self::blobSha($old), $imported);
        $outside = DB::transactionLevel();

        $this->capture(fn () => $this->postJson('/api/article-sources/import', [
            'commit_sha' => $commit,
            'items' => [['key' => 'the-post', 'expected_blob_sha' => self::blobSha($new), 'action' => 'update']],
        ])->assertOk());

        $documentations = $this->readsBeforeWriting($outside, 'documentations', '"source_repo" = ?');
        $works = $this->readsBeforeWriting($outside, 'implementations', '"source_repo" = ?');
        $this->assertSame([1, 1], [count($documentations), count($works)]);
        $this->assertLocks(reset($documentations));
        $this->assertLocks(reset($works));
        $this->assertLessThan(array_key_first($works), array_key_first($documentations));
        $this->assertSame("新版。\n", $article->refresh()->body);
        $this->assertInstanceOf(Implementation::class, $article->row);
    }

    #[TestDox('匯入時連結文章：要連結的那一列也先鎖住')]
    public function test_linking_locks_the_target(): void
    {
        $this->configureArticleSource();
        $this->fakeGitHub();
        $content = self::article('the-post', '來源標題');
        $commit = $this->publishSourceFiles(['post.md' => $content]);

        foreach (['implementations' => false, 'documentations' => true] as $table => $storesDocuments) {
            $this->storesDocuments = $storesDocuments;
            $article = $this->storeArticle();
            $this->queries = [];
            $outside = DB::transactionLevel();
            $this->capture(fn () => $this->postJson('/api/article-sources/import', [
                'commit_sha' => $commit,
                'items' => [['key' => 'the-post', 'expected_blob_sha' => self::blobSha($content), 'action' => 'link', 'article_id' => $article->id]],
            ])->assertOk());

            $reads = $this->readsBeforeWriting($outside, $table, "\"{$table}\".\"id\" = ?");
            $this->assertNotEmpty($reads);
            $this->assertLocks(end($reads));
            $article->row->forceDelete();
        }
    }
}
