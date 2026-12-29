<?php

namespace Tests\Feature;

use App\Models\ArticleUnit;
use App\Models\Documentation;
use App\Models\Implementation;
use App\Models\Scope;
use App\Services\ArticleUnitSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\Concerns\FakesArticleSourceRepo;
use Tests\TestCase;

/**
 * `GET /api/article-sources`：`changed`、`conflict` 的項目附上這次匯入會改什麼
 * （`change_reason` 與 `paragraph_summary`）。
 *
 * 站上的狀態用真的匯入流程做出來（`create`），不手寫 `article_units` 與 `nomens`；來源檔用
 * `tests/Feature/fixtures/article-changes/` 底下來源 repo 的真實歷史版本：
 * - `*.before-ids.md` 到 `*.with-ids.md`：只替 H2、H3 標題補上 `{#id}` 的那次改動。
 * - `token-saving.with-ids.md` 到 `token-saving.with-about.md`：只在 front matter 加了 `about_techniques` 的那次改動。
 */
class ArticleSourceChangeSummaryTest extends TestCase
{
    use FakesArticleSourceRepo;
    use RefreshDatabase;

    private Scope $post;

    protected function setUp(): void
    {
        parent::setUp();

        $this->post = Scope::factory()->create(['name' => 'post']);
        Scope::factory()->create(['name' => 'work']);
        $this->configureArticleSource();
        $this->fakeGitHub();
    }

    #[TestDox('真實歷史：只補段落 ID 的版本，是 id_only_changed，不是 changed')]
    public function test_real_version_that_only_added_paragraph_ids(): void
    {
        $item = $this->listChange('token-saving.before-ids.md', 'token-saving.with-ids.md');

        $this->assertSame('changed', $item['status']);
        $this->assertSame(['front_matter_fields' => [], 'body_changed' => true], $item['change_reason']);
        // 九個 H2 各補了 ID；導言的 ID 本來就固定是 lead
        $this->assertSame(['changed' => 0, 'added' => 0, 'removed' => 0, 'id_only_changed' => 9, 'changed_titles' => []], $item['paragraph_summary']);
    }

    #[TestDox('真實歷史：有 H3 的文章只補段落 ID，H3 跟著父單位對上')]
    public function test_real_version_with_h3_that_only_added_paragraph_ids(): void
    {
        $item = $this->listChange('frontend-qa.before-ids.md', 'frontend-qa.with-ids.md');

        $this->assertSame('changed', $item['status']);
        $this->assertSame(['front_matter_fields' => [], 'body_changed' => true], $item['change_reason']);
        $this->assertSame(['changed' => 0, 'added' => 0, 'removed' => 0, 'id_only_changed' => 14, 'changed_titles' => []], $item['paragraph_summary']);
    }

    #[TestDox('真實歷史：只改 front matter 的 about_techniques，內文與段落都沒變')]
    public function test_real_version_that_only_changed_about_techniques(): void
    {
        $item = $this->listChange('token-saving.with-ids.md', 'token-saving.with-about.md');

        $this->assertSame('changed', $item['status']);
        $this->assertSame(['front_matter_fields' => ['about_techniques'], 'body_changed' => false], $item['change_reason']);
        $this->assertSame(['changed' => 0, 'added' => 0, 'removed' => 0, 'id_only_changed' => 0, 'changed_titles' => []], $item['paragraph_summary']);
    }

    #[TestDox('改一段、刪一節、加一節、換標題：數量與標題都對，id_only_changed 不重複算')]
    public function test_changed_added_and_removed_paragraphs_and_title(): void
    {
        $old = self::fixture('token-saving.with-ids.md');
        $new = $old;
        $new = $this->replaceOnce("## 模型與派工 {#s4}\n", "## 模型與派工 {#s4}\n\n新版多寫的一句話。\n", $new);
        $new = $this->removeSection('評估過未採用 {#s7}', '## 結論 {#s8}', $new);
        $new = $this->replaceOnce("## 結論 {#s8}\n", "## 新加的一節 {#s10}\n\n這是新的一節。\n\n## 結論 {#s8}\n", $new);
        $new = $this->replaceOnce('title: Claude Code 協作開發的省 token 機制盤點', 'title: 新的標題', $new);

        $item = $this->listChange('token-saving.with-ids.md', $new, rawNew: true);

        $this->assertSame('changed', $item['status']);
        $this->assertSame(['front_matter_fields' => ['title'], 'body_changed' => true], $item['change_reason']);
        $this->assertSame(['changed' => 1, 'added' => 1, 'removed' => 1, 'id_only_changed' => 0, 'changed_titles' => ['模型與派工']], $item['paragraph_summary']);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function creationDateEdits(): iterable
    {
        yield '來源改了日期' => ['date', ['creation_date']];
        yield '日期沒動，只是內文多一行' => ['same', []];
        yield '來源拿掉日期：匯入不會動站上的值' => ['dropped', []];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('creationDateEdits')]
    #[TestDox('日期：來源有寫而且不同才算；同一天、或來源沒寫都不算')]
    public function test_creation_date_is_reported_only_when_the_source_differs(string $edit, array $expected): void
    {
        $old = self::fixture('token-saving.with-ids.md');
        $new = match ($edit) {
            'date' => $this->replaceOnce('creation_date: 2026-09-04', 'creation_date: 2026-09-05', $old),
            'same' => $old."\n追加一行。\n",
            'dropped' => $this->replaceOnce("creation_date: 2026-09-04\n", '', $old)."\n追加一行。\n",
        };

        $item = $this->listChange('token-saving.with-ids.md', $new, rawNew: true);

        $this->assertSame('changed', $item['status']);
        $this->assertSame($expected, $item['change_reason']['front_matter_fields']);
    }

    #[TestDox('conflict 的項目也附上差異，比的是新版跟站上改過的內容')]
    public function test_conflict_items_compare_against_the_site_edits(): void
    {
        $before = self::fixture('token-saving.before-ids.md');
        $commit = $this->publishSourceFiles(['post.md' => $before]);
        $this->actingAsOwner();
        $id = $this->import([['key' => 'token-saving-mechanisms-inventory', 'expected_blob_sha' => self::blobSha($before), 'action' => 'create']], $commit)->assertOk()->json('data.0.article_id');

        // 後台在最後一節（來源）加了一段，標題也改了；後台存檔時會重切段落單位（DocumentationWriter）
        $article = Implementation::findOrFail($id);
        $article->update(['title' => '站上改過的標題']);
        $article->articleContent->update(['body' => $article->articleContent->body."\n站上加的一段。\n"]);
        app(ArticleUnitSync::class)->sync($article);

        $this->publishSourceFiles(['post.md' => self::fixture('token-saving.with-ids.md')]);
        $item = $this->getJson('/api/article-sources')->assertOk()->json('items.0');

        $this->assertSame('conflict', $item['status']);
        $this->assertSame(['front_matter_fields' => ['title'], 'body_changed' => true], $item['change_reason']);
        // 最後一節的內容跟站上不同（changed）；其他八節只有 ID 不同
        $this->assertSame(['changed' => 1, 'added' => 0, 'removed' => 0, 'id_only_changed' => 8, 'changed_titles' => ['來源']], $item['paragraph_summary']);
    }

    #[TestDox('站上這篇還沒有段落單位時，paragraph_summary 是 null，不把整篇算成新增')]
    public function test_article_without_stored_units_has_no_paragraph_summary(): void
    {
        $old = self::fixture('token-saving.before-ids.md');
        $commit = $this->publishSourceFiles(['post.md' => $old]);
        $this->actingAsOwner();
        $id = $this->import([['key' => 'token-saving-mechanisms-inventory', 'expected_blob_sha' => self::blobSha($old), 'action' => 'create']], $commit)->assertOk()->json('data.0.article_id');
        ArticleUnit::where('implementation_id', $id)->delete();

        $this->publishSourceFiles(['post.md' => self::fixture('token-saving.with-ids.md')]);
        $item = $this->getJson('/api/article-sources')->assertOk()->json('items.0');

        $this->assertSame('changed', $item['status']);
        $this->assertSame(['front_matter_fields' => [], 'body_changed' => true], $item['change_reason']);
        $this->assertNull($item['paragraph_summary']);
    }

    #[TestDox('只有被移除的段落單位的文章：已經標成移除的單位不算站上現有的')]
    public function test_removed_units_on_the_site_are_not_compared(): void
    {
        $old = self::fixture('token-saving.with-ids.md');
        $commit = $this->publishSourceFiles(['post.md' => $old]);
        $this->actingAsOwner();
        $id = $this->import([['key' => 'token-saving-mechanisms-inventory', 'expected_blob_sha' => self::blobSha($old), 'action' => 'create']], $commit)->assertOk()->json('data.0.article_id');
        // 站上先前有過、後來拿掉的單位（removed_at 有值）：新版寫回去時是新增，不是 changed
        ArticleUnit::where('implementation_id', $id)->where('unit_id', 's7')->update(['removed_at' => now()]);

        $this->publishSourceFiles(['post.md' => $old."\n追加一行。\n"]);
        $item = $this->getJson('/api/article-sources')->assertOk()->json('items.0');

        $this->assertSame(1, $item['paragraph_summary']['added']);
        $this->assertSame(1, $item['paragraph_summary']['changed']);
        $this->assertSame(0, $item['paragraph_summary']['removed']);
    }

    #[TestDox('其他狀態（new、unchanged、possible_match、site_deleted、invalid）兩個欄位都是 null')]
    public function test_other_statuses_have_no_change_fields(): void
    {
        $same = self::fixture('token-saving.with-ids.md');
        $this->actingAsOwner();
        $gone = self::article('gone-post', '站上刪掉的文章');
        $commit = $this->publishSourceFiles(['same.md' => $same, 'gone.md' => $gone]);
        $this->import([
            ['key' => 'token-saving-mechanisms-inventory', 'expected_blob_sha' => self::blobSha($same), 'action' => 'create'],
            ['key' => 'gone-post', 'expected_blob_sha' => self::blobSha($gone), 'action' => 'create'],
        ], $commit)->assertOk();
        Implementation::where('title', '站上刪掉的文章')->sole()->delete();
        Documentation::factory()->create(['type' => $this->post->id, 'title' => '同名的文章', 'status' => 0]);

        $this->publishSourceFiles([
            'same.md' => $same,
            'gone.md' => self::article('gone-post', '站上刪掉的文章', "來源又改過。\n"),
            'new.md' => self::article('new-post', '新文章'),
            'match.md' => self::article('match-post', '同名的文章'),
            'bad.md' => self::article(null, '沒有 slug'),
        ]);
        $items = collect($this->getJson('/api/article-sources')->assertOk()->json('items'))->keyBy('path');

        $this->assertSame(
            ['bad.md' => 'invalid', 'gone.md' => 'site_deleted', 'match.md' => 'possible_match', 'new.md' => 'new', 'same.md' => 'unchanged'],
            $items->map(fn (array $item) => $item['status'])->sortKeys()->all(),
        );
        foreach ($items as $item) {
            $this->assertNull($item['change_reason'], $item['path']);
            $this->assertNull($item['paragraph_summary'], $item['path']);
        }
    }

    #[TestDox('來源拿掉文章（removed）也不附差異')]
    public function test_removed_status_has_no_change_fields(): void
    {
        $old = self::fixture('token-saving.with-ids.md');
        $commit = $this->publishSourceFiles(['post.md' => $old]);
        $this->actingAsOwner();
        $this->import([['key' => 'token-saving-mechanisms-inventory', 'expected_blob_sha' => self::blobSha($old), 'action' => 'create']], $commit)->assertOk();

        $this->publishSourceFiles(['other.md' => self::article('other-post', '別篇')]);
        $item = collect($this->getJson('/api/article-sources')->assertOk()->json('items'))->firstWhere('status', 'removed');

        $this->assertNotNull($item);
        $this->assertNull($item['change_reason']);
        $this->assertNull($item['paragraph_summary']);
    }

    #[TestDox('算差異不多打 GitHub：清單只有 commit、tree 各一次，加上沒看過的檔案各下載一次；快取期間內再列一次是零次')]
    public function test_summary_makes_no_extra_github_requests(): void
    {
        $old = self::fixture('token-saving.before-ids.md');
        $commit = $this->publishSourceFiles(['post.md' => $old]);
        $this->actingAsOwner();
        $this->import([['key' => 'token-saving-mechanisms-inventory', 'expected_blob_sha' => self::blobSha($old), 'action' => 'create']], $commit)->assertOk();
        $this->publishSourceFiles(['post.md' => self::fixture('token-saving.with-ids.md')]);
        // 匯入時看過的 commit 不算：只數清單自己發出的請求
        Cache::flush();
        $before = count($this->githubRequests());

        $first = $this->getJson('/api/article-sources')->assertOk()->json('items.0');
        $this->assertSame('changed', $first['status']);
        $this->assertNotNull($first['paragraph_summary']);

        $requests = array_map(fn ($request) => parse_url($request->url(), PHP_URL_PATH), array_slice($this->githubRequests(), $before));
        $this->assertCount(3, $requests, implode("\n", $requests));
        $this->assertCount(1, array_filter($requests, fn (string $path) => str_contains($path, '/commits/')));
        $this->assertCount(1, array_filter($requests, fn (string $path) => str_contains($path, '/git/trees/')));
        $this->assertCount(1, array_filter($requests, fn (string $path) => str_contains($path, '/contents/')));

        // 同一個版本再列一次：commit 在 60 秒內不重打，解析結果（含差異摘要）從快取拿，不再下載檔案
        $second = $this->getJson('/api/article-sources')->assertOk()->json('items.0');
        $this->assertSame($first, $second);
        $this->assertCount($before + 3, $this->githubRequests());
    }

    #[TestDox('不管幾篇都只多兩次查詢（段落單位、看過的名稱）')]
    public function test_summary_queries_do_not_grow_with_the_number_of_items(): void
    {
        $files = [];
        foreach (['a', 'b', 'c'] as $slug) {
            $files["{$slug}.md"] = self::article($slug, "文章 {$slug}", "## 第一節\n\n舊的內容 {$slug}。\n");
        }
        $commit = $this->publishSourceFiles($files);
        $this->actingAsOwner();
        $this->import(array_map(fn (string $slug) => ['key' => $slug, 'expected_blob_sha' => self::blobSha($files["{$slug}.md"]), 'action' => 'create'], ['a', 'b', 'c']), $commit)->assertOk();

        $queriesFor = function (int $changed) use ($files): array {
            $new = $files;
            foreach (array_slice(['a', 'b', 'c'], 0, $changed) as $slug) {
                $new["{$slug}.md"] = self::article($slug, "文章 {$slug}", "## 第一節\n\n新的內容 {$slug}。\n");
            }
            $this->publishSourceFiles($new);
            Cache::flush();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $items = $this->getJson('/api/article-sources')->assertOk()->json('items');
            $log = DB::getQueryLog();
            DB::disableQueryLog();
            $this->assertCount($changed, array_filter($items, fn (array $item) => $item['status'] === 'changed'));

            return [
                count(array_filter($log, fn (array $q) => str_contains($q['query'], 'article_units'))),
                count(array_filter($log, fn (array $q) => str_contains($q['query'], 'nomens'))),
                count($log),
            ];
        };

        $one = $queriesFor(1);
        $three = $queriesFor(3);

        $this->assertSame([1, 1], array_slice($one, 0, 2));
        $this->assertSame($one, $three);
    }

    #[TestDox('解析快取只存雜湊、標題與名稱，不存內文')]
    public function test_cache_does_not_hold_body_text(): void
    {
        $old = self::fixture('token-saving.before-ids.md');
        $commit = $this->publishSourceFiles(['post.md' => $old]);
        $this->actingAsOwner();
        $this->import([['key' => 'token-saving-mechanisms-inventory', 'expected_blob_sha' => self::blobSha($old), 'action' => 'create']], $commit)->assertOk();
        $new = self::fixture('token-saving.with-about.md');
        $this->publishSourceFiles(['post.md' => $new]);

        $this->getJson('/api/article-sources')->assertOk();

        $cached = Cache::get('article-sources:blob:v4:'.self::blobSha($new));
        $this->assertIsArray($cached);
        $this->assertSame(9 + 1, count($cached['digest']['units']));
        $json = (string) json_encode($cached, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('整理一個用Claude Code多代理協作開發的個人專案', $json);
        $this->assertStringNotContainsString('這份盤點涵蓋', $json);
    }

    #[TestDox('回應裡不含任何一段內文')]
    public function test_response_does_not_include_body_text(): void
    {
        $old = self::fixture('token-saving.with-ids.md');
        $commit = $this->publishSourceFiles(['post.md' => $old]);
        $this->actingAsOwner();
        $this->import([['key' => 'token-saving-mechanisms-inventory', 'expected_blob_sha' => self::blobSha($old), 'action' => 'create']], $commit)->assertOk();
        $this->publishSourceFiles(['post.md' => $this->replaceOnce("## 模型與派工 {#s4}\n", "## 模型與派工 {#s4}\n\n只在新版出現的獨特句子。\n", $old)]);

        $response = $this->getJson('/api/article-sources')->assertOk();

        $this->assertSame(['模型與派工'], $response->json('items.0.paragraph_summary.changed_titles'));
        $this->assertStringNotContainsString('只在新版出現的獨特句子', $response->getContent());
        $this->assertStringNotContainsString('整理一個用Claude Code', $response->getContent());
    }

    /**
     * 站上先用 $old 匯入，來源換成 $new，回傳清單上那一項。
     *
     * @return array<string, mixed>
     */
    private function listChange(string $old, string $new, bool $rawNew = false): array
    {
        $oldContent = self::fixture($old);
        $commit = $this->publishSourceFiles(['post.md' => $oldContent]);
        $this->actingAsOwner();
        $key = preg_match('/^slug: (\S+)$/m', $oldContent, $match) === 1 ? $match[1] : throw new \LogicException('fixture 沒有 slug');
        $this->import([['key' => $key, 'expected_blob_sha' => self::blobSha($oldContent), 'action' => 'create']], $commit)->assertOk();

        $this->publishSourceFiles(['post.md' => $rawNew ? $new : self::fixture($new)]);
        $items = $this->getJson('/api/article-sources')->assertOk()->json('items');
        $this->assertCount(1, $items);

        return $items[0];
    }

    private function import(array $items, string $commit): TestResponse
    {
        return $this->postJson('/api/article-sources/import', ['commit_sha' => $commit, 'items' => $items]);
    }

    private static function fixture(string $file): string
    {
        return (string) file_get_contents(base_path('tests/Feature/fixtures/article-changes/'.$file));
    }

    private function replaceOnce(string $search, string $replace, string $subject): string
    {
        $this->assertSame(1, substr_count($subject, $search), $search);

        return str_replace($search, $replace, $subject);
    }

    /** `## <from>` 那一節（含標題）到 `<to>` 標題之前整段拿掉。 */
    private function removeSection(string $from, string $to, string $subject): string
    {
        $start = strpos($subject, '## '.$from);
        $end = strpos($subject, $to);
        $this->assertTrue($start !== false && $end !== false && $start < $end);

        return substr($subject, 0, $start).substr($subject, $end);
    }
}
