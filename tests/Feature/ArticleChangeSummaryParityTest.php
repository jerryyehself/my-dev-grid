<?php

namespace Tests\Feature;

use App\Models\ArticleUnit;
use App\Models\Documentation;
use App\Models\Implementation;
use App\Models\Scope;
use App\Services\ArticleChangeSummary;
use App\Services\ArticleUnitSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * 把 `ArticleChangeSummary` 預測的段落差異，跟真的用 `ArticleUnitSync` 同步新版之後 `article_units` 的變化比。
 *
 * 兩邊一致的案例逐項比；已知不同的案例（摘要不做內容相似度，見 `ArticleChangeSummary` 的說明）
 * 各釘住摘要的數字與匯入實際的數字，文件寫的差異就有測試守著。
 */
class ArticleChangeSummaryParityTest extends TestCase
{
    use RefreshDatabase;

    private const LONG = '這是一段夠長的內容，用來讓相似度比對可以運作，至少要二十個字元以上才行。';

    /**
     * @return iterable<string, array{string, string, array<string, mixed>, array<string, mixed>|null}> 舊內文、新內文、摘要的數字、匯入實際的數字（null 是跟摘要一致）
     */
    public static function cases(): iterable
    {
        $long = self::LONG;

        yield '補 ID，標題與內容不變' => [
            "## 甲\n\n{$long}\n\n### 子\n\n短。\n",
            "## 甲 {#a}\n\n{$long}\n\n### 子 {#b}\n\n短。\n",
            self::counts(0, 0, 0, 2),
            null,
        ];
        yield '有 ID 的單位只改內容' => [
            "## 甲 {#a}\n\n{$long}\n",
            "## 甲 {#a}\n\n{$long}改了\n",
            self::counts(1, 0, 0, 0, ['甲']),
            null,
        ];
        yield '有 ID 的單位改標題，ID 不變' => [
            "## 甲 {#a}\n\n{$long}\n",
            "## 乙 {#a}\n\n{$long}\n",
            self::counts(1, 0, 0, 0, ['乙']),
            null,
        ];
        yield '換 ID：移除加新增，不是 id_only_changed' => [
            "## 甲 {#a}\n\n{$long}\n",
            "## 甲 {#z}\n\n{$long}\n",
            self::counts(0, 1, 1, 0),
            null,
        ];
        yield '拿掉 ID：移除加新增' => [
            "## 甲 {#a}\n\n{$long}\n",
            "## 甲\n\n{$long}\n",
            self::counts(0, 1, 1, 0),
            null,
        ];
        yield '刪一節、加一節' => [
            "## 甲 {#a}\n\n{$long}\n\n## 乙 {#b}\n\n乙的內容。\n",
            "## 甲 {#a}\n\n{$long}\n\n## 丙 {#c}\n\n丙的內容。\n",
            self::counts(0, 1, 1, 0),
            null,
        ];
        yield '標題比對在雜湊比對之前：新版先出現的同名子單位不搶走舊單位' => [
            "## 甲\n\n{$long}甲\n\n### 小結\n\n短。\n",
            "## 新的\n\n全新內容\n\n### 小結\n\n短。\n\n## 甲\n\n{$long}甲\n\n### 小結\n\n改過的短。\n",
            self::counts(1, 2, 0, 0, ['小結']),
            null,
        ];
        yield '標題與內文同時大改：兩邊都是移除加新增' => [
            "## 舊標題\n\n舊的內容寫得很長很長很長很長很長很長很長。\n",
            "## 新標題\n\n完全不一樣的另一段文字，也寫得相當長相當長。\n",
            self::counts(0, 1, 1, 0),
            null,
        ];

        // 已知的不同：匯入靠內容相似度把沒有 ID、只改標題的單位對上同一列
        yield '沒有 ID 的單位只改標題' => [
            "## 舊標題\n\n{$long}\n",
            "## 新標題\n\n{$long}\n",
            self::counts(0, 1, 1, 0),
            self::counts(1, 0, 0, 0, ['新標題']),
        ];
        yield '沒有 ID 的單位改標題、內文也改一點' => [
            "## 舊標題\n\n{$long}\n",
            "## 新標題\n\n{$long}多一點\n",
            self::counts(0, 1, 1, 0),
            self::counts(1, 0, 0, 0, ['新標題']),
        ];
        yield 'H2 改標題連帶底下的 H3' => [
            "## 舊\n\n{$long}\n\n### 子\n\n子內容{$long}\n",
            "## 新\n\n{$long}\n\n### 子\n\n子內容改了{$long}\n",
            self::counts(0, 2, 2, 0),
            self::counts(2, 0, 0, 0, ['新', '子']),
        ];
        // 已知的不同：摘要多一步整份雜湊，內文太短（少於 20 字）匯入不會對上
        yield '內文很短的 H3 換了父單位' => [
            "## 甲\n\n{$long}甲\n\n### 小結\n\n短。\n\n## 乙\n\n{$long}乙\n",
            "## 甲\n\n{$long}甲\n\n## 乙\n\n{$long}乙\n\n### 小結\n\n短。\n",
            self::counts(0, 0, 0, 0),
            self::counts(0, 1, 1, 0),
        ];
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>|null  $import
     */
    #[DataProvider('cases')]
    #[TestDox('摘要的預測跟實際同步的結果比對')]
    public function test_summary_against_real_sync(string $old, string $new, array $summary, ?array $import): void
    {
        Scope::factory()->create(['name' => 'post']);
        Scope::factory()->create(['name' => 'work']);

        // 兩篇編號相同、存法不同的文章一起比：結果要各自對到自己的段落單位
        $document = Documentation::factory()->create(['body' => $old]);
        $work = Implementation::factory()->create(['id' => $document->id]);
        $work->articleContent()->create(['body' => $old]);
        $digest = app(ArticleChangeSummary::class)->digest(['body' => $new, 'creation_date' => null, 'about' => ['techniques' => [], 'projects' => []]]);

        foreach (['article_id' => $document, 'implementation_id' => $work] as $column => $article) {
            app(ArticleUnitSync::class)->sync($article);
            $predicted = app(ArticleChangeSummary::class)
                ->summaries([['row' => $article->fresh(), 'title' => $article->title, 'digest' => $digest]])[ArticleChangeSummary::key($article)]['paragraphs'];

            $before = ArticleUnit::where($column, $article->id)->get()->keyBy('id');
            $article->articleFields()->update(['body' => $new]);
            app(ArticleUnitSync::class)->sync($article->fresh());
            $after = ArticleUnit::where($column, $article->id)->get()->keyBy('id');

            $this->assertSame($summary, $predicted, "{$column} 摘要");
            $this->assertSame($import ?? $summary, $this->actualChanges($before, $after), "{$column} 匯入實際");
        }
    }

    /**
     * 同步前後的列怎麼變：標成移除的、新建（或從移除復原）的、內容雜湊變的、只有 ID 變的。
     *
     * @param  Collection<int, ArticleUnit>  $before
     * @param  Collection<int, ArticleUnit>  $after
     * @return array<string, mixed>
     */
    private function actualChanges($before, $after): array
    {
        $actual = self::counts(0, 0, 0, 0);
        foreach ($after as $id => $row) {
            $was = $before->get($id);
            if ($row->removed_at !== null) {
                $actual['removed'] += $was !== null && $was->removed_at === null ? 1 : 0;
            } elseif ($was === null || $was->removed_at !== null) {
                $actual['added']++;
            } elseif ($was->content_hash !== $row->content_hash) {
                $actual['changed']++;
                $actual['changed_titles'][] = $row->heading ?? ArticleChangeSummary::LEAD_TITLE;
            } elseif ($was->unit_id !== $row->unit_id) {
                $actual['id_only_changed']++;
            }
        }
        // 列的建立順序不一定是原稿順序，標題排序後再比
        sort($actual['changed_titles']);

        return $actual;
    }

    /**
     * @param  list<string>  $titles
     * @return array{changed: int, added: int, removed: int, id_only_changed: int, changed_titles: list<string>}
     */
    private static function counts(int $changed, int $added, int $removed, int $idOnly, array $titles = []): array
    {
        sort($titles);

        return ['changed' => $changed, 'added' => $added, 'removed' => $removed, 'id_only_changed' => $idOnly, 'changed_titles' => $titles];
    }
}
