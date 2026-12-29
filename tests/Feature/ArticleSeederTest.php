<?php

namespace Tests\Feature;

use App\Models\Documentation;
use App\Models\Implementation;
use App\Models\Scope;
use Database\Seeders\ArticleSeeder;
use Database\Seeders\ScopeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestDox;
use RuntimeException;
use Tests\TestCase;

/**
 * ArticleSeeder：把 4 份報告填成已發布文章，要冪等（重跑不重複）、公開 API 看得到。
 */
class ArticleSeederTest extends TestCase
{
    use RefreshDatabase;

    private const TITLES = [
        '前端建置工具與部署概念問答整理',
        '首頁知識視覺化設計決策記錄',
        '節省 Token／降變異度機制盤點',
        'my-dev-grid-front 部署到 Cloudflare 的完整流程',
    ];

    #[TestDox('重複執行 seeder 仍只有 4 篇已發布文章')]
    public function test_running_twice_yields_exactly_four_published_articles()
    {
        $this->seed(ScopeSeeder::class);

        $this->seed(ArticleSeeder::class);
        $this->seed(ArticleSeeder::class);

        $this->assertSame(4, Implementation::articles()->count());
        $this->assertSame(4, Implementation::where(['is_visible' => true, 'type' => Scope::where('name', 'work')->value('id')])->count());
        $this->assertSame(0, Documentation::count());
    }

    #[TestDox('文章不需登入即可從公開 API 看到')]
    public function test_articles_are_visible_via_the_public_api_without_auth()
    {
        $this->seed(ScopeSeeder::class);
        $this->seed(ArticleSeeder::class);
        $this->seed(ArticleSeeder::class);

        $response = $this->getJson('/api/articles')->assertOk();

        $this->assertCount(4, $response->json('data'));

        foreach (self::TITLES as $title) {
            $response->assertJsonFragment(['title' => $title, 'status' => 1]);
        }

        foreach ($response->json('data') as $article) {
            $this->assertSame('work', $article['scope']['name']);
            $this->assertNotEmpty($article['body']);
            // 標題是獨立欄位，body 不該再以重複的 H1 開頭
            $this->assertStringStartsNotWith('# ', $article['body']);
        }
    }

    #[TestDox('重跑 seeder 會覆寫內文而非重複建立')]
    public function test_rerun_overwrites_body_instead_of_duplicating()
    {
        $this->seed(ScopeSeeder::class);
        $this->seed(ArticleSeeder::class);

        $content = Implementation::where('title', self::TITLES[0])->sole()->articleContent;
        $content->update(['body' => '被手動改過']);

        $this->seed(ArticleSeeder::class);

        $this->assertSame(4, Implementation::count());
        $this->assertNotSame('被手動改過', $content->refresh()->body);
    }

    #[TestDox('已軟刪除的文章不會被重跑 seeder 復活')]
    public function test_soft_deleted_article_is_not_resurrected()
    {
        $this->seed(ScopeSeeder::class);
        $this->seed(ArticleSeeder::class);

        Implementation::where('title', self::TITLES[1])->sole()->delete();

        $this->seed(ArticleSeeder::class);

        $this->assertSame(3, Implementation::count());
        $this->assertSame(4, Implementation::withTrashed()->count());
    }

    #[TestDox('文章還存成文件時更新那一筆，刪掉的不另外建；同名的專案不受影響')]
    public function test_articles_stored_as_documents_are_updated_in_place(): void
    {
        $this->seed(ScopeSeeder::class);
        $post = Scope::where('name', 'post')->value('id');
        $kept = Documentation::factory()->create(['type' => $post, 'title' => self::TITLES[0], 'body' => '被手動改過']);
        Documentation::factory()->create(['type' => $post, 'title' => self::TITLES[1]])->delete();
        $project = Implementation::factory()->create(['title' => self::TITLES[2], 'is_visible' => false]);

        $this->seed(ArticleSeeder::class);

        $this->assertNotSame('被手動改過', $kept->refresh()->body);
        $this->assertEqualsCanonicalizing([self::TITLES[2], self::TITLES[3]], Implementation::articles()->pluck('title')->all());
        $this->assertFalse($project->refresh()->is_visible);
        $this->assertFalse($project->isArticle());
    }

    #[TestDox('缺少 post 或 work scope 時丟出明確錯誤')]
    public function test_it_throws_a_clear_error_when_the_post_scope_is_missing()
    {
        Scope::factory()->create(['name' => 'post']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('name = work');

        $this->seed(ArticleSeeder::class);
    }

    /**
     * 這些內容會公開。守住隱私檢查拿掉的東西，之後重新複製 fixture 時漏掉會直接紅燈。
     */
    #[TestDox('種入的文章內文不含敏感字串')]
    public function test_seeded_bodies_contain_no_sensitive_strings()
    {
        $this->seed(ScopeSeeder::class);
        $this->seed(ArticleSeeder::class);

        $articles = Implementation::articles()->with('articleContent')->get();
        $this->assertCount(4, $articles);
        foreach ($articles as $article) {
            $this->assertDoesNotMatchRegularExpression('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $article->articleContent->body, "{$article->title}: email");
            $this->assertDoesNotMatchRegularExpression('/\b(session_|cse_|trig_)[A-Za-z0-9]+/', $article->articleContent->body, "{$article->title}: session/trigger id");
            $this->assertDoesNotMatchRegularExpression('/\b[0-9a-f]{32}\b/', $article->articleContent->body, "{$article->title}: 32 位十六進位（帳號 id／token）");
            $this->assertDoesNotMatchRegularExpression('/\\b[DT]-[0-9]+\\b/', $article->articleContent->body, "{$article->title}: 內部決策／待辦編號");
            $this->assertStringNotContainsString('jerry40522', $article->articleContent->body);
            $this->assertStringNotContainsString('jerry-dev', $article->articleContent->body);
            $this->assertStringNotContainsString('求職', $article->articleContent->body);
            $this->assertStringNotContainsString('履歷', $article->articleContent->body);
            $this->assertStringNotContainsString('薪', $article->articleContent->body);
            // 私有 repo 的指標與對話敘述不進公開文章（public-repo-content）
            foreach (['daily-claude-summary', 'management-debt-ledger', 'decision-register', 'my-dev-grid-skills', 'roles/', 'reports/', '使用者提到'] as $needle) {
                $this->assertStringNotContainsString($needle, $article->articleContent->body, "{$article->title}: {$needle}");
            }
        }
    }
}
