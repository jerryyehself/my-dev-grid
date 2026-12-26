<?php

namespace Tests\Feature;

use App\Models\ArticleContent;
use App\Models\Implementation;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * 2026_12_26_000001_create_article_contents_table：一個作品最多一列內容、來源鍵的唯一性、刪除行為、
 * 內文逐字保存；down() 只拿掉這張新表。SQLite 與 PostgreSQL 都要成立。
 */
class CreateArticleContentsTableMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_26_000001_create_article_contents_table.php';

    /** @param  array<string, mixed>  $overrides */
    private static function insert(int $implementationId, array $overrides = []): void
    {
        DB::table('article_contents')->insert($overrides + ['implementation_id' => $implementationId, 'body' => '內文']);
    }

    #[TestDox('只帶作品與內文就能建立，其他欄位都是空值')]
    public function test_only_the_implementation_and_body_are_required(): void
    {
        self::insert($id = Implementation::factory()->create()->id);

        $this->assertSame(
            ['body' => '內文', 'created_at' => null, 'creation_date' => null, 'implementation_id' => $id, 'source_blob_sha' => null, 'source_body_hash' => null,
                'source_commit_sha' => null, 'source_imported_at' => null, 'source_key' => null, 'source_path' => null, 'source_repo' => null, 'updated_at' => null],
            collect((array) DB::table('article_contents')->first())->sortKeys()->all(),
        );
    }

    #[TestDox('內文可以是空字串，不能是 NULL')]
    public function test_body_accepts_an_empty_string_but_not_null(): void
    {
        self::insert($id = Implementation::factory()->create()->id, ['body' => '']);
        $this->assertSame('', ArticleContent::findOrFail($id)->body);

        $this->expectException(QueryException::class);
        self::insert(Implementation::factory()->create()->id, ['body' => null]);
    }

    #[TestDox('同一個作品不能有第二列內容')]
    public function test_an_implementation_has_at_most_one_content_row(): void
    {
        self::insert($id = Implementation::factory()->create()->id);

        $this->expectException(UniqueConstraintViolationException::class);
        self::insert($id, ['body' => '另一份內文']);
    }

    #[TestDox('指向不存在的作品會被外鍵擋下')]
    public function test_unknown_implementation_is_rejected(): void
    {
        $this->expectException(QueryException::class);
        self::insert(999999);
    }

    #[TestDox('同一組 repo 與 key 只能有一列，作品已軟刪除的也算')]
    public function test_a_duplicate_source_pair_is_rejected_even_when_the_first_is_trashed(): void
    {
        $source = ['source_repo' => 'example/articles', 'source_key' => 'my-post'];
        $first = Implementation::factory()->create();
        self::insert($first->id, $source);
        $first->delete();

        $this->expectException(UniqueConstraintViolationException::class);
        self::insert(Implementation::factory()->create()->id, $source);
    }

    #[TestDox('沒有來源、只有其中一欄、或有一欄不同的內容可以並存')]
    public function test_incomplete_or_different_source_pairs_coexist(): void
    {
        $sources = [[null, null], ['example/articles', null], [null, 'my-post'], ['example/articles', 'my-post'], ['example/articles', 'my-post-2'], ['example/other', 'my-post']];
        foreach ([...$sources, ...array_slice($sources, 0, 3)] as [$repo, $key]) {
            self::insert(Implementation::factory()->create()->id, ['source_repo' => $repo, 'source_key' => $key]);
        }

        $this->assertSame(9, DB::table('article_contents')->count());
    }

    #[TestDox('作品軟刪除時內容留著，還原後讀得到；真的刪掉時內容跟著刪，別篇不受影響')]
    public function test_content_follows_a_force_delete_but_not_a_soft_delete(): void
    {
        [$article, $other] = Implementation::factory()->count(2)->create()->all();
        self::insert($article->id);
        self::insert($other->id, ['body' => '別篇']);

        $article->delete();
        $this->assertDatabaseCount('article_contents', 2);
        $article->restore();
        $this->assertSame('內文', $article->articleContent()->value('body'));

        $article->forceDelete();
        $this->assertSame(['別篇'], DB::table('article_contents')->pluck('body')->all());
        $this->assertModelExists($other);
    }

    /** @return iterable<string, array{string}> */
    public static function bodies(): iterable
    {
        yield '開頭空白與縮排程式碼' => ["    \$ composer install\n\n正文"];
        yield 'Tab 與全形空白開頭' => ["\t\u{3000}正文"];
        yield '結尾空白與連續換行' => ["正文  \n\n\n "];
        yield 'CRLF 與 LF 混用' => ["第一行\r\n第二行\n第三行\r"];
        yield '只有空白' => [" \n\t "];
        yield 'emoji、組合字元與零寬字元' => ["🧭 e\u{0301} \u{200B}\u{FEFF}正文"];
        yield '引號、反斜線與佔位符' => ["'\"\\n \\\\ ? :id %s {{ x }} <b>&amp;</b>"];
        yield '超過 64 KB' => [str_repeat("  中文內文 *粗體*\n", 8000)];
    }

    #[DataProvider('bodies')]
    #[TestDox('內文存進去再讀出來，每個位元組都一樣')]
    public function test_body_round_trips_byte_for_byte(string $body): void
    {
        $article = Implementation::factory()->create();
        $article->articleContent()->create(['body' => $body, 'creation_date' => '2026-12-01']);

        $this->assertSame(bin2hex($body), bin2hex((string) DB::table('article_contents')->value('body')));

        // 只改別的欄位再存，內文不能被動到
        $content = Implementation::findOrFail($article->id)->articleContent;
        $content->update(['creation_date' => '2026-12-02']);
        $this->assertSame($body, $content->fresh()->body);
        $this->assertTrue($content->fresh()->implementation->is($article));
    }

    #[TestDox('down() 只刪掉 article_contents，作品與其他表都還在；up() 可以再建回來')]
    public function test_down_drops_only_the_article_contents_table(): void
    {
        $migration = require database_path(self::MIGRATION);
        self::insert(Implementation::factory()->create()->id);
        $tables = fn () => collect(Schema::getTableListing(schemaQualified: false))->sort()->values()->all();
        $columns = Schema::getColumns('article_contents');
        $implementations = DB::table('implementations')->get()->all();
        $before = $tables();

        $migration->down();
        $this->assertSame(['article_contents'], array_values(array_diff($before, $tables())));
        $this->assertEquals($implementations, DB::table('implementations')->get()->all());

        $migration->up();
        $this->assertSame($before, $tables());
        $this->assertEquals($columns, Schema::getColumns('article_contents'));
        $this->assertDatabaseCount('article_contents', 0);
    }
}
