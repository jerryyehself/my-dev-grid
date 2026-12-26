<?php

namespace Tests\Feature;

use App\Http\Controllers\GraphController;
use App\Models\Documentation;
use App\Models\EntityRelation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Scope;
use App\Models\Technique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\Concerns\MovesArticlesToWorks;
use Tests\TestCase;

/**
 * 文章不管存在 `documentations`，還是改存成作品（有 `article_contents` 的 `implementations`），圖、首頁版面、
 * 分類與技術的計數和連結都當成文章，不當成專案。
 *
 * 做法是同一份資料讀一次、模擬搬移（`MovesArticlesToWorks`）、再讀一次，兩次的節點用「種類加標題」比對，
 * 因為搬移之後節點 id 與述詞本來就會換。
 */
class ArticleStoredAsWorkTest extends TestCase
{
    use MovesArticlesToWorks, RefreshDatabase;

    private Technique $vue;

    private Technique $vue3;

    /** @var array<string, Documentation> 'live' 是已發布、'draft' 是草稿 */
    private array $articles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        $framework = Scope::where('name', 'framework')->sole()->id;
        $this->vue = Technique::factory()->create(['type' => $framework, 'title' => 'Vue', 'version' => null]);
        $this->vue3 = Technique::factory()->create(['type' => $framework, 'title' => 'Vue', 'version' => '3']);
        $this->relate('technique', $this->vue3->id, 'isVersionOf', $this->vue->id);

        $project = $this->project('專案');
        $project->techniques()->attach([$this->vue->id => $this->via('usedBy'), $this->vue3->id => $this->via('usedBy')]);
        $this->project('不公開的專案', ['is_visible' => false])->techniques()->attach($this->vue->id, $this->via('usedBy'));

        foreach (['live' => Documentation::STATUS_PUBLISHED, 'draft' => Documentation::STATUS_DRAFT] as $name => $status) {
            $article = $this->articles[$name] = $this->documentation("article-{$name}", 'post', ['status' => $status, 'body' => 'article-body-marker', 'url' => null]);
            // 同時談到 Vue 與 Vue 3：專案只輸出版本那一條，文章兩條都要
            $article->techniques()->attach([$this->vue->id => $this->via('about'), $this->vue3->id => $this->via('about')]);
            $article->implementations()->attach($project->id, $this->via('aboutProject'));
            $source = $this->documentation("source-of-{$name}", 'document', ['status' => $status]);
            $source->forceFill(['citation_key' => "https://example.test/{$name}"])->saveQuietly();
            $this->relate('documentation', $article->id, 'references', $source->id);
        }
    }

    private function relationId(string $name): int
    {
        return (int) Relation::where('name', $name)->sole()->id;
    }

    /** @return array{relation_id: int} */
    private function via(string $predicate): array
    {
        return ['relation_id' => $this->relationId($predicate)];
    }

    private function relate(string $type, int $subject, string $predicate, int $object): void
    {
        EntityRelation::create(['entity_type' => $type, 'subject_id' => $subject, 'object_id' => $object, ...$this->via($predicate)]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function project(string $title, array $attributes = []): Implementation
    {
        return Implementation::factory()->create(['title' => $title, 'type' => Scope::where('name', 'project')->sole()->id, ...$attributes]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function documentation(string $title, string $scope, array $attributes = []): Documentation
    {
        return Documentation::factory()->create(['title' => $title, 'type' => Scope::where('name', $scope)->sole()->id, ...$attributes]);
    }

    /** @return array<string, Implementation> */
    private function moveArticles(): array
    {
        return array_map(fn (Documentation $article) => $this->moveArticleToWork($article), $this->articles);
    }

    /** 節點是不是文章，用公開文件寫的判斷方式。 */
    private static function isArticleNode(array $node): bool
    {
        return [$node['type'], $node['subtype']] === ['documentation', 'post']
            || [$node['type'], $node['subtype']] === ['implementation', GraphController::ARTICLE_WORK_SUBTYPE];
    }

    /**
     * 圖的內容，節點 id 換成「種類:標題」，邊不看方向與述詞。
     *
     * @return array{nodes: array<string, array<string, mixed>>, edges: list<string>, rings: array<string, string>}
     */
    private function graph(): array
    {
        $graph = $this->getJson('/api/graph')->assertOk()->json();
        $names = $nodes = $rings = [];
        foreach ($graph['nodes'] as $node) {
            $name = $names[$node['id']] = (self::isArticleNode($node) ? 'article' : $node['type']).':'.$node['label'];
            $nodes[$name] = array_intersect_key($node, array_flip(['active', 'created_at', 'added_at', 'updated_at', 'url', 'deprecated']));
            if ($node['x'] !== null) {
                $radius = hypot($node['x'] - $graph['layout']['center']['x'], $node['y'] - $graph['layout']['center']['y']);
                $rings[$name] = collect($graph['layout']['rings'])->sortBy(fn (array $ring) => abs($ring['r'] - $radius))->first()['key'];
            }
        }
        $edges = array_map(function (array $edge) use ($names) {
            $ends = [$names[$edge['source']], $names[$edge['target']]];
            sort($ends);

            return implode(' - ', $ends);
        }, $graph['edges']);
        sort($edges);
        ksort($nodes);
        ksort($rings);

        return ['nodes' => $nodes, 'edges' => $edges, 'rings' => $rings];
    }

    /** @return array<string, array{int, int}> 技術的顯示名稱 => [實作, 文章] */
    private function techniqueCounts(): array
    {
        return collect($this->getJson('/api/techniques')->assertOk()->json('data'))
            ->mapWithKeys(fn (array $t) => [trim("{$t['title']} {$t['version']}") => [$t['implementations_count'], $t['articles_count']]])
            ->all();
    }

    #[TestDox('登入後，搬移前後的節點、邊、圈與計數都一樣')]
    public function test_the_owner_sees_the_same_graph_and_counts_after_the_move(): void
    {
        $this->actingAsOwner();
        $graph = $this->graph();
        $counts = $this->techniqueCounts();
        $this->assertSame([2, 2], $counts['Vue']);
        $this->assertSame([1, 2], $counts['Vue 3']);
        $this->assertFalse($graph['nodes']['article:article-draft']['active']);
        $this->assertContains('article:article-live - technique:Vue', $graph['edges']);

        $this->moveArticles();

        $this->assertSame($graph, $this->graph());
        $this->assertSame($counts, $this->techniqueCounts());
    }

    #[TestDox('訪客在搬移前後看到的差別，只有草稿的節點與它的邊不再列出')]
    public function test_guests_only_lose_the_draft_node_after_the_move(): void
    {
        $graph = $this->graph();
        $counts = $this->techniqueCounts();
        $this->assertSame([1, 1], $counts['Vue']);
        // 搬移前，訪客看到兩個「未公開」：草稿與只有它引用的來源（來源的 citation_key 不是文章）
        $before = $this->getJson('/api/graph')->json('nodes');

        $works = $this->moveArticles();
        $after = $this->graph();

        $this->assertSame($counts, $this->techniqueCounts());
        $this->assertSame($graph['rings'], $after['rings']);
        $this->assertSame($graph['nodes'], $after['nodes']);
        $this->assertCount(count($before) - 1, $this->getJson('/api/graph')->json('nodes'));
        $this->assertSame([], array_filter($after['edges'], fn (string $edge) => str_contains($edge, GraphController::UNPUBLISHED_LABEL)));
        $this->assertSame(
            array_values(array_filter($graph['edges'], fn (string $edge) => ! str_contains($edge, GraphController::UNPUBLISHED_LABEL))),
            $after['edges'],
        );
        $this->getJson('/api/graph')->assertDontSee("implementation-{$works['draft']->id}");
    }

    #[TestDox('文章的實作節點 subtype 是 work、active 跟著公開狀態，專案節點照舊')]
    public function test_article_nodes_are_marked_and_project_nodes_are_not(): void
    {
        $works = $this->moveArticles();
        $this->actingAsOwner();

        $nodes = collect($this->getJson('/api/graph')->assertOk()->json('nodes'))->keyBy('id');
        $marks = fn (array $node) => [$node['type'], $node['subtype'], $node['active'], $node['label']];

        $this->assertSame(['implementation', 'work', true, 'article-live'], $marks($nodes["implementation-{$works['live']->id}"]));
        $this->assertSame(['implementation', 'work', false, 'article-draft'], $marks($nodes["implementation-{$works['draft']->id}"]));
        foreach (['專案', '不公開的專案'] as $title) {
            $this->assertSame(['implementation', null, true, $title], $marks($nodes->firstWhere('label', $title)));
        }
    }

    #[TestDox('是不是文章看有沒有文章內容，不看分類')]
    public function test_the_content_row_decides_not_the_category(): void
    {
        $about = $this->via('techniqueDiscussedBy');
        $slides = $this->project('簡報', ['type' => Scope::where('name', 'work')->sole()->id]);
        $slides->techniques()->attach($this->vue->id, $about);
        $misfiled = $this->project('分類放錯的文章');
        $misfiled->articleContent()->create(['body' => '']);
        $misfiled->techniques()->attach($this->vue->id, $about);

        $nodes = collect($this->getJson('/api/graph')->assertOk()->json('nodes'))->keyBy('label');
        $this->assertNull($nodes['簡報']['subtype']);
        $this->assertSame('work', $nodes['分類放錯的文章']['subtype']);
        // 原本是 [1, 1]，各多一個
        $this->assertSame([2, 2], $this->techniqueCounts()['Vue']);
    }

    /** @return iterable<string, array{bool}> */
    public static function viewers(): iterable
    {
        yield '訪客' => [false];
        yield '登入' => [true];
    }

    #[DataProvider('viewers')]
    #[TestDox('單一技術的實作清單搬移前後一字不差，文章改列在 articles')]
    public function test_a_technique_lists_articles_apart_from_projects(bool $signedIn): void
    {
        if ($signedIn) {
            $this->actingAsOwner();
        }
        $read = fn () => $this->getJson("/api/techniques/{$this->vue3->id}")->assertOk()->assertDontSee('article-content');
        $before = $read()->assertJsonMissingPath('articles')->json();
        $this->assertSame(['專案'], array_column($before['implementations'], 'title'));

        $this->moveArticles();
        $after = $read()->assertDontSee('article-body-marker')->json();

        $this->assertSame($before['implementations'], $after['implementations']);
        $expected = $signedIn ? ['article-draft', 'article-live'] : ['article-live'];
        $this->assertSame($expected, collect($before['documentations'])->pluck('title')->sort()->values()->all());
        $this->assertSame($expected, collect($after['articles'])->pluck('title')->sort()->values()->all());
        $this->assertSame([], $after['documentations']);
    }

    #[TestDox('讀單一作品時，文章談到的技術不因為版本而少列，專案照舊只列版本')]
    public function test_an_article_keeps_every_technique_it_discusses(): void
    {
        $article = $this->moveArticles()['live'];
        $project = Implementation::where('title', '專案')->sole();
        $versions = fn (Implementation $work) => collect($this->getJson("/api/implementations/{$work->id}")->assertOk()->json('techniques'))->pluck('version')->sort()->values()->all();

        $this->assertSame([null, '3'], $versions($article));
        $this->assertSame(['3'], $versions($project));
    }

    #[TestDox('只有草稿談到的技術，訪客讀不到 articles 欄位')]
    public function test_guests_get_no_articles_field_when_only_drafts_discuss_the_technique(): void
    {
        $this->moveArticles()['live']->techniques()->detach($this->vue->id);

        $this->getJson("/api/techniques/{$this->vue->id}")->assertOk()->assertJsonMissingPath('articles')->assertDontSee('article-draft');
        $this->assertSame([1, 0], $this->techniqueCounts()['Vue']);
    }

    #[TestDox('更新技術的回應也把文章列在 articles，不混進 implementations')]
    public function test_write_responses_list_articles_apart_from_projects(): void
    {
        $this->moveArticles();
        $this->actingAsOwner();

        $data = $this->putJson("/api/techniques/{$this->vue->id}", ['type' => $this->vue->type, 'title' => 'Vue'])->assertOk()->json('data');

        $this->assertSame(['不公開的專案', '專案'], collect($data['implementations'])->pluck('title')->sort()->values()->all());
        $this->assertSame(['article-draft', 'article-live'], collect($data['articles'])->pluck('title')->sort()->values()->all());
    }

    #[TestDox('技術的連結清單裡，文章搬移前後都是 article，不標成被版本略過')]
    public function test_technique_links_keep_the_article_kind(): void
    {
        $this->actingAsOwner();
        $read = fn () => array_map(
            fn (array $link) => [$link['kind'], $link['kind'] === 'technique' ? null : [$link['subject_title'], $link['object_title']], $link['skipped_in_reads']],
            $this->getJson("/api/techniques/{$this->vue->id}/links")->assertOk()->json('data'),
        );
        // 連結存的方向會換，兩端的名稱排序後再比
        $normalize = fn (array $links) => array_map(function (array $link) {
            if (is_array($link[1])) {
                sort($link[1]);
            }

            return $link;
        }, $links);
        $before = $normalize($read());
        $this->assertContains(['article', ['Vue', 'article-live'], false], $before);
        $this->assertContains(['implementation', ['Vue', '專案'], true], $before);

        $this->moveArticles();

        $this->assertSame($before, $normalize($read()));
    }

    #[TestDox('合併技術的預覽把改存成作品的文章標成 article')]
    public function test_merge_preview_reports_the_article_kind(): void
    {
        $this->moveArticles();
        $this->actingAsOwner();
        $react = Technique::factory()->create(['type' => $this->vue->type, 'title' => 'React']);

        $moved = $this->getJson("/api/techniques/{$this->vue3->id}/merge-preview?replaced_by_id={$react->id}")->assertOk()->json('data.moved');

        // 搬移後舊文章只是軟刪除，它的連結也在預覽裡（end_deleted），這裡只看還在的
        $kinds = array_count_values(array_column(array_filter($moved, fn (array $link) => ! $link['end_deleted']), 'kind'));
        $this->assertSame([1, 2], [$kinds['implementation'], $kinds['article']]);
    }

    #[TestDox('文章從 post 移到 work 計算，project 分類的筆數與總數不變，訪客數不到草稿')]
    public function test_scope_counts_move_from_post_to_work(): void
    {
        $counts = fn () => collect($this->getJson('/api/scopes')->assertOk()->json('data'))
            ->mapWithKeys(fn (array $s) => [$s['name'] => [$s['documentations_count'], $s['implementations_count'], $s['entities_count']]]);
        $guestBefore = $counts();
        $this->moveArticles();
        $guestAfter = $counts();

        $this->assertSame([[1, 0, 1], [0, 0, 0], [0, 1, 1]], [$guestBefore['post'], $guestBefore['work'], $guestBefore['project']]);
        $this->assertSame([[0, 0, 0], [0, 1, 1], [0, 1, 1]], [$guestAfter['post'], $guestAfter['work'], $guestAfter['project']]);
        $this->assertSame($guestBefore->sum(2), $guestAfter->sum(2));

        $this->actingAsOwner();
        $this->assertSame([[0, 0, 0], [0, 2, 2], [0, 2, 2]], [$counts()['post'], $counts()['work'], $counts()['project']]);
    }

    #[TestDox('路徑可以經過公開的文章；草稿只有登入後走得到')]
    public function test_paths_go_through_articles_but_not_drafts_for_guests(): void
    {
        $works = $this->moveArticles();
        $path = fn (string $name) => $this->getJson("/api/graph/path?start=implementation-{$works[$name]->id}&end=technique-{$this->vue->id}")->assertOk();

        $path('live')->assertJsonPath('found', true)->assertJsonPath('edges.0.predicate', 'discussesTechnique');
        $path('draft')->assertJsonPath('found', false)->assertDontSee('article-draft');
        $this->actingAsOwner();
        $path('draft')->assertJsonPath('found', true)->assertJsonPath('nodes.0.label', 'article-draft');
    }

    /** @return iterable<string, array{string}> */
    public static function countedUrls(): iterable
    {
        yield '圖' => ['/api/graph'];
        yield '技術清單' => ['/api/techniques'];
        yield '單一技術' => ['/api/techniques/{technique}'];
        yield '技術的連結' => ['/api/techniques/{technique}/links'];
        yield '分類清單' => ['/api/scopes'];
        yield '路徑' => ['/api/graph/path?start=technique-{technique}&end=implementation-{article}'];
    }

    #[DataProvider('countedUrls')]
    #[TestDox('改存成作品的文章變多，查詢次數不變')]
    public function test_query_count_does_not_grow_with_the_number_of_articles(string $url): void
    {
        $this->actingAsOwner();
        $url = strtr($url, ['{technique}' => (string) $this->vue->id, '{article}' => (string) $this->moveArticles()['live']->id]);
        $queries = function () use ($url): int {
            // 先讀一次讓版面進快取，快取的寫入不算
            $this->getJson($url)->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson($url)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $before = $queries();

        foreach (range(1, 8) as $n) {
            $article = $this->documentation("more-{$n}", 'post', ['status' => $n % 2]);
            $article->techniques()->attach([$this->vue->id => $this->via('about'), $this->vue3->id => $this->via('about')]);
            $this->moveArticleToWork($article);
        }

        $this->assertSame($before, $queries());
    }
}
