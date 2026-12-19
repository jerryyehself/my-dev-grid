<?php

namespace Tests\Unit;

use App\Models\Documentation;
use App\Services\ArticleChangeSummary;
use App\Services\ArticleUnitSplitter;
use App\Services\ArticleUnitSync;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * `ArticleChangeSummary` 的比對邏輯（不碰資料庫）：新版的單位對上站上的單位，數出 changed、added、removed、id_only_changed。
 * 經過清單 API 的完整流程在 `Tests\Feature\ArticleSourceChangeSummaryTest`。
 */
class ArticleChangeSummaryTest extends TestCase
{
    private ArticleChangeSummary $summary;

    protected function setUp(): void
    {
        parent::setUp();

        $this->summary = new ArticleChangeSummary;
    }

    #[TestDox('站上沒有單位時回 null，不把整篇算成新增')]
    public function test_no_stored_units_returns_null(): void
    {
        $this->assertNull($this->summary->paragraphs($this->units("## 甲\n\n內容。\n"), []));
    }

    #[TestDox('完全相同：四個數字都是 0')]
    public function test_identical_units(): void
    {
        $body = "導言。\n\n## 甲 {#a}\n\n內容甲。\n\n## 乙 {#b}\n\n內容乙。\n";

        $this->assertSame($this->counts(0, 0, 0, 0), $this->diff($body, $body));
    }

    #[TestDox('ID 相同、內容不同是 changed；導言用「導言」當標題')]
    public function test_changed_units_are_listed_by_heading_and_lead_has_a_name(): void
    {
        $result = $this->diff(
            "導言。\n\n## 甲 {#a}\n\n內容甲。\n\n## 乙 {#b}\n\n內容乙。\n",
            "導言改了。\n\n## 甲 {#a}\n\n內容甲。\n\n## 乙 {#b}\n\n內容乙改了。\n",
        );

        $this->assertSame(['changed' => 2, 'added' => 0, 'removed' => 0, 'id_only_changed' => 0, 'changed_titles' => [ArticleChangeSummary::LEAD_TITLE, '乙']], $result);
    }

    #[TestDox('舊單位沒有 ID、新版補了 ID：標題相同、內容相同是 id_only_changed；內容也改了則是 changed')]
    public function test_adding_ids_to_units_without_ids(): void
    {
        $result = $this->diff(
            "## 甲\n\n內容甲。\n\n## 乙\n\n內容乙。\n",
            "## 甲 {#a}\n\n內容甲。\n\n## 乙 {#b}\n\n內容乙改了。\n",
        );

        $this->assertSame(['changed' => 1, 'added' => 0, 'removed' => 0, 'id_only_changed' => 1, 'changed_titles' => ['乙']], $result);
    }

    #[TestDox('沒有 ID 的舊單位只有標題與內容都沒變（雜湊相同）時，換了位置或父單位也對得上')]
    public function test_unit_moved_to_another_parent_matches_by_hash(): void
    {
        $result = $this->diff(
            "## 甲\n\n### 子\n\n子的內容。\n\n## 乙\n\n乙的內容。\n",
            "## 甲\n\n## 乙\n\n乙的內容。\n\n### 子\n\n子的內容。\n",
        );

        $this->assertSame(0, $result['added']);
        $this->assertSame(0, $result['removed']);
        $this->assertSame(0, $result['changed']);
    }

    #[TestDox('有 ID 的舊單位換了 ID：跟匯入一樣當成一個移除、一個新增，不算 id_only_changed')]
    public function test_changed_id_is_removed_plus_added(): void
    {
        $result = $this->diff(
            "## 甲 {#a}\n\n內容甲。\n",
            "## 甲 {#z}\n\n內容甲。\n",
        );

        $this->assertSame($this->counts(0, 1, 1, 0), $result);
    }

    #[TestDox('新增與移除：舊單位拿掉、新單位加上')]
    public function test_added_and_removed(): void
    {
        $result = $this->diff(
            "## 甲 {#a}\n\n內容甲。\n\n## 乙 {#b}\n\n內容乙。\n",
            "## 甲 {#a}\n\n內容甲。\n\n## 丙 {#c}\n\n內容丙。\n\n## 丁 {#d}\n\n內容丁。\n",
        );

        $this->assertSame($this->counts(0, 2, 1, 0), $result);
    }

    #[TestDox('同一個父單位底下有兩個相同標題（都沒有 ID）：各配一個，不會兩個配到同一列')]
    public function test_duplicate_headings_are_each_matched_once(): void
    {
        $body = "## 甲\n\n第一個。\n\n## 甲\n\n第二個。\n";

        $this->assertSame($this->counts(0, 0, 0, 0), $this->diff($body, $body));
        // 舊的有兩個、新的只有一個：另一個算移除
        $this->assertSame($this->counts(0, 0, 1, 0), $this->diff($body, "## 甲\n\n第一個。\n"));
    }

    #[TestDox('標題的大小寫與多餘空白不影響對上（跟匯入同一個正規化）')]
    public function test_headings_are_compared_normalized(): void
    {
        $result = $this->diff("## Setup  Guide\n\n內容。\n", "## setup guide {#s}\n\n內容。\n");

        // 正規化後標題相同，對上了；但標題的原文不同，雜湊跟著不同，所以是 changed 不是 id_only
        $this->assertSame(0, $result['added']);
        $this->assertSame(0, $result['removed']);
        $this->assertSame(1, $result['changed']);
    }

    #[TestDox('標題與內文同時大改的沒有 ID 的單位：算一個移除加一個新增（不做內容相似度）')]
    public function test_heading_and_content_both_rewritten_without_id(): void
    {
        $result = $this->diff("## 舊標題\n\n舊的內容。\n", "## 新標題\n\n完全不同的內容。\n");

        $this->assertSame($this->counts(0, 1, 1, 0), $result);
    }

    #[TestDox('changed_titles 最多 20 個，changed 照實數')]
    public function test_changed_titles_are_capped(): void
    {
        $old = $new = '';
        for ($i = 1; $i <= 25; $i++) {
            $old .= "## 節{$i} {#n{$i}}\n\n舊。\n\n";
            $new .= "## 節{$i} {#n{$i}}\n\n新。\n\n";
        }

        $result = $this->diff($old, $new);

        $this->assertSame(25, $result['changed']);
        $this->assertCount(ArticleChangeSummary::MAX_CHANGED_TITLES, $result['changed_titles']);
        $this->assertSame('節1', $result['changed_titles'][0]);
    }

    #[TestDox('腳註的文字改了，引用它的單位算 changed（雜湊跟匯入存的一致）')]
    public function test_footnote_edit_marks_the_citing_unit(): void
    {
        $old = "## 甲 {#a}\n\n內容[^1]。\n\n[^1]: 舊的註。\n";
        $new = "## 甲 {#a}\n\n內容[^1]。\n\n[^1]: 新的註。\n";

        $this->assertSame(1, $this->diff($old, $new)['changed']);
    }

    /**
     * @return iterable<string, array{?string, string, bool}>
     */
    public static function bodyHashes(): iterable
    {
        yield '相同' => ['same', 'same', false];
        yield '空白也算不同（不把只差空白當成沒變）' => ["a\n", "a\n\n", true];
        yield '站上沒有內文' => [null, '有內文', true];
    }

    #[DataProvider('bodyHashes')]
    #[TestDox('body_changed 看內文雜湊：站上的內文跟新版不同才是 true')]
    public function test_body_changed(?string $site, string $source, bool $expected): void
    {
        $documentation = new Documentation(['title' => 'T', 'body' => $site]);
        $digest = $this->summary->digest(['body' => $source, 'creation_date' => null, 'about' => ['techniques' => [], 'projects' => []]]);

        $reason = $this->summary->reason('T', $digest, $documentation, []);

        $this->assertSame($expected, $reason['body_changed']);
    }

    #[TestDox('about 的名稱：看過的（正規化後相同）不算，沒看過的才算；兩個欄位分開看')]
    public function test_about_names_are_compared_against_seen_names(): void
    {
        $documentation = new Documentation(['title' => 'T', 'body' => 'x']);
        $digest = $this->summary->digest(['body' => 'x', 'creation_date' => null, 'about' => ['techniques' => ['Vue 3', 'Claude Code'], 'projects' => ['my-dev-grid']]]);
        $seen = ['about_techniques' => ['vue3' => true], 'about_projects' => ['mydevgrid' => true]];

        $this->assertSame(['about_techniques'], $this->summary->reason('T', $digest, $documentation, $seen)['front_matter_fields']);
        // 都看過了
        $seen['about_techniques']['claudecode'] = true;
        $this->assertSame([], $this->summary->reason('T', $digest, $documentation, $seen)['front_matter_fields']);
        // 這篇從來沒記過名稱：每個欄位有名稱的都算
        $this->assertSame(['about_techniques', 'about_projects'], $this->summary->reason('T', $digest, $documentation, [])['front_matter_fields']);
    }

    #[TestDox('日期：同一天不同寫法（有沒有時間）不算；有時間的不是午夜就算')]
    public function test_creation_date_representations(): void
    {
        $digest = $this->summary->digest(['body' => 'x', 'creation_date' => '2026-01-02', 'about' => ['techniques' => [], 'projects' => []]]);

        foreach (['2026-01-02', '2026-01-02 00:00:00'] as $site) {
            $row = new Documentation(['title' => 'T', 'body' => 'x', 'creation_date' => $site]);
            $this->assertSame([], $this->summary->reason('T', $digest, $row, [])['front_matter_fields'], $site);
        }
        foreach (['2026-01-03', '2026-01-02 08:00:00', null] as $site) {
            $row = new Documentation(['title' => 'T', 'body' => 'x', 'creation_date' => $site]);
            $this->assertSame(['creation_date'], $this->summary->reason('T', $digest, $row, [])['front_matter_fields'], (string) $site);
        }
    }

    #[TestDox('摘要沒有（快取裡沒有、或這個版本不能匯入）的項目不產生差異資料')]
    public function test_entries_without_a_digest_are_skipped(): void
    {
        $row = new Documentation(['title' => 'T']);
        $row->id = 7;

        $this->assertSame([], $this->summary->summaries([['row' => $row, 'title' => 'T', 'digest' => null]]));
        $this->assertSame([], $this->summary->summaries([]));
    }

    #[TestDox('摘要只有雜湊、標題與 ID，不含任何內文')]
    public function test_digest_holds_no_body_text(): void
    {
        $digest = $this->summary->digest([
            'body' => "導言獨特句子。\n\n## 甲 {#a}\n\n內文獨特句子。\n\n[^1]: 註腳獨特句子。\n",
            'creation_date' => null,
            'about' => ['techniques' => [], 'projects' => []],
        ]);

        $json = (string) json_encode($digest, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('獨特句子', $json);
        $this->assertSame(['lead', 'a'], array_column($digest['units'], 'unit_id'));
        $this->assertSame(['body_hash', 'creation_date', 'about', 'units'], array_keys($digest));
    }

    /**
     * @return array{changed: int, added: int, removed: int, id_only_changed: int, changed_titles: list<string>}
     */
    private function diff(string $old, string $new): array
    {
        $result = $this->summary->paragraphs($this->units($new), $this->stored($old));
        $this->assertNotNull($result);

        return $result;
    }

    /** @return array{changed: int, added: int, removed: int, id_only_changed: int, changed_titles: list<string>} 標題不管 */
    private function counts(int $changed, int $added, int $removed, int $idOnly): array
    {
        return ['changed' => $changed, 'added' => $added, 'removed' => $removed, 'id_only_changed' => $idOnly, 'changed_titles' => []];
    }

    /** @return list<array{unit_id: string|null, heading: string|null, parent_index: int|null, content_hash: string}> */
    private function units(string $body): array
    {
        return $this->summary->digest(['body' => $body, 'creation_date' => null, 'about' => ['techniques' => [], 'projects' => []]])['units'];
    }

    /**
     * 站上存的單位：跟 `ArticleUnitSync::write()` 寫進資料庫的欄位一致（列的 id 依序、父單位指向列的 id）。
     *
     * @return list<array{id: int, unit_id: string|null, parent_id: int|null, heading: string|null, content_hash: string}>
     */
    private function stored(string $body): array
    {
        $units = (new ArticleUnitSplitter)->split($body)['units'];
        $stored = [];
        foreach ($units as $index => $unit) {
            $stored[] = [
                'id' => $index + 100,
                'unit_id' => $unit['unit_id'],
                'parent_id' => $unit['parent_index'] === null ? null : $unit['parent_index'] + 100,
                'heading' => $unit['heading'],
                'content_hash' => ArticleUnitSync::unitHash($unit),
            ];
        }

        return $stored;
    }
}
