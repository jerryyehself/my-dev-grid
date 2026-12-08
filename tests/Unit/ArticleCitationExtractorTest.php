<?php

namespace Tests\Unit;

use App\Services\ArticleCitationExtractor;
use App\Services\ArticleSourceParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * 從文章內文的來源節抽出引用的外部網址：哪一節算來源、哪些寫法算網址、去重的鍵怎麼算，
 * 以及用已發布文章的原稿（`tests/Unit/fixtures/articles/`）釘住實際抽到的數量。
 *
 * 純函式，不碰資料庫，繼承 PHPUnit 的 TestCase（不啟動 Laravel）。
 */
class ArticleCitationExtractorTest extends TestCase
{
    /** 已發布的文章原稿與來源節抽到的引用數（去重後）、出現的網址數（去重前）。 */
    private const ARTICLES = [
        'agent-memory-staleness' => [19, 19],
        'ai-agent-layers-and-hooks' => [6, 6],
        'article-list-information-behavior' => [21, 21],
        'cjk-long-text-typography-evidence' => [19, 19],
        'cloudflare-workers-spa-deployment-guide' => [0, 0],
        'frontend-build-tooling-qa' => [26, 26],
        'homepage-graph-visualization-design' => [9, 9],
        'tech-logo-trademark' => [14, 14],
        'token-saving-mechanisms-inventory' => [7, 7],
        'web-ui-motion-reference' => [21, 22],
    ];

    private function extractor(): ArticleCitationExtractor
    {
        return new ArticleCitationExtractor;
    }

    /**
     * @return list<string>
     */
    private function urls(string $body): array
    {
        return array_column($this->extractor()->extract($body), 'url');
    }

    /** 把一段內容放進來源節裡。 */
    private function inSources(string $content): string
    {
        return "導言\n\n## 來源\n\n".$content."\n";
    }

    /**
     * 跟匯入時一樣，先過 `ArticleSourceParser` 拿到去掉 front matter 的內文。
     */
    private function articleBody(string $name): string
    {
        $result = (new ArticleSourceParser)->parse((string) file_get_contents(__DIR__.'/fixtures/articles/'.$name.'.md'));
        $this->assertTrue($result['import']);
        $this->assertNull($result['invalid']);

        return (string) $result['body'];
    }

    /**
     * @return array<string, list<array{url: string, key: string, line: int, label: string|null}>>
     */
    private function allArticles(): array
    {
        $citations = [];
        foreach (array_keys(self::ARTICLES) as $name) {
            $citations[$name] = $this->extractor()->extract($this->articleBody($name));
        }

        return $citations;
    }

    // ---- 哪一節算來源 ----

    /**
     * @return array<string, array{string, bool}>
     */
    public static function headingProvider(): array
    {
        return [
            '來源' => ['## 來源', true],
            '參考文獻' => ['## 參考文獻', true],
            '來源加錨點' => ['## 來源 {#s14}', true],
            '參考文獻加錨點' => ['## 參考文獻 {#s14}', true],
            '收尾的井號' => ['## 來源 ##', true],
            '行尾空白' => ['## 來源   ', true],
            '三個空白縮排' => ['   ## 來源', true],
            'H3 不算' => ['### 來源', false],
            'H1 不算' => ['# 來源', false],
            '資料來源' => ['## 資料來源', false],
            '來源說明' => ['## 來源說明', false],
            '參考資料' => ['## 參考資料', false],
            '英文 Sources' => ['## Sources', false],
            '井號後沒有空白' => ['##來源', false],
            '七個井號' => ['####### 來源', false],
            '四個空白縮排是程式碼' => ['    ## 來源', false],
            '錨點後還有字' => ['## 來源 {#s14} 補充', false],
        ];
    }

    #[DataProvider('headingProvider')]
    #[TestDox('來源節的標題判斷')]
    public function test_only_the_exact_source_headings_start_a_source_section(string $heading, bool $extracted): void
    {
        $body = "導言\n\n".$heading."\n\n- 說明：https://example.com/a\n";

        $this->assertSame($extracted ? ['https://example.com/a'] : [], $this->urls($body));
    }

    #[TestDox('沒有來源節的文章沒有引用，內文裡的網址不算')]
    public function test_article_without_a_source_section_has_no_citations(): void
    {
        $this->assertSame([], $this->urls("## 內文\n\n見 https://example.com/a 與 [b](https://example.com/b)\n"));
        $this->assertSame([], $this->urls(''));
        $this->assertSame([], $this->urls("\n\n"));
    }

    #[TestDox('來源節從標題的下一行到下一個 H2 或 H1 為止，H3 以下算在節裡')]
    public function test_source_section_runs_until_the_next_h2_or_h1(): void
    {
        $body = <<<'MD'
        https://example.com/before

        ## 前一節

        - https://example.com/prev

        ## 來源

        - https://example.com/one

        ### 論文

        - https://example.com/two

        #### 更深一層

        - https://example.com/three

        ## 後記

        - https://example.com/after
        MD;

        $this->assertSame(
            ['https://example.com/one', 'https://example.com/two', 'https://example.com/three'],
            $this->urls($body),
        );
        $this->assertSame(['https://example.com/one'], $this->urls("## 來源\n\n- https://example.com/one\n\n# 新的 H1\n\n- https://example.com/after\n"));
    }

    #[TestDox('來源節在文末或有兩個來源節時，每一節都收')]
    public function test_every_source_section_is_collected(): void
    {
        $body = "## 來源\n\n- https://example.com/a\n\n## 中間\n\n- https://example.com/x\n\n## 參考文獻\n\n- https://example.com/b\n";

        $this->assertSame(['https://example.com/a', 'https://example.com/b'], $this->urls($body));
    }

    #[TestDox('程式碼區塊裡長得像標題的行不是來源節的開頭或結尾')]
    public function test_headings_inside_code_blocks_do_not_count(): void
    {
        $this->assertSame([], $this->urls("```\n## 來源\n```\n\n- https://example.com/a\n"));
        $this->assertSame(
            ['https://example.com/a', 'https://example.com/b'],
            $this->urls("## 來源\n\n- https://example.com/a\n\n```\n## 後記\n```\n\n- https://example.com/b\n"),
        );
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function commentHeadingProvider(): array
    {
        return [
            '註解掉的來源節不算' => ["<!--\n## 來源\n\n- https://example.com/a\n-->\n", []],
            '註解開頭的那一行就有標題樣子' => ["<!-- 舊版\n## 來源\n- https://example.com/a -->\n", []],
            '縮排三格的註解開頭也算' => ["   <!--\n## 來源\n-->\n## 來源\n\n- https://example.com/b\n", ['https://example.com/b']],
            '來源節裡註解掉的 H2 不會提早結束來源節' => ["## 來源\n\n- https://example.com/a\n\n<!--\n## 後記\n-->\n\n- https://example.com/b\n", ['https://example.com/a', 'https://example.com/b']],
            '同一行就收尾的註解不影響下一行的標題' => ["<!-- 註解 -->\n## 來源\n\n- https://example.com/a\n", ['https://example.com/a']],
            '沒收尾的註解一路到最後' => ["## 來源\n\n- https://example.com/a\n\n<!--\n## 後記\n\n- https://example.com/b\n", ['https://example.com/a']],
            '註解收尾之後的標題照常算' => ["<!--\n## 來源\n-->\n\n## 來源\n\n- https://example.com/c\n", ['https://example.com/c']],
            '行中間開始的註解不是 HTML 區塊，下一行的標題照常算' => ["前文 <!--\n## 來源\n\n- https://example.com/a\n", ['https://example.com/a']],
            '程式碼區塊裡的 <!-- 不是註解開頭' => ["```\n<!--\n```\n## 來源\n\n- https://example.com/a\n", ['https://example.com/a']],
            '四格縮排的 <!-- 不是註解開頭' => ["    <!--\n## 來源\n\n- https://example.com/a\n", ['https://example.com/a']],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('commentHeadingProvider')]
    #[TestDox('多行 HTML 註解裡的標題不算標題')]
    public function test_headings_inside_html_comments_do_not_count(string $body, array $expected): void
    {
        $this->assertSame($expected, $this->urls($body));
    }

    // ---- 程式碼、註解、腳註、圖片不算引用 ----

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function notCitationProvider(): array
    {
        return [
            '反引號圍欄' => ["```\nhttps://example.com/code\n```\n- https://example.com/real", ['https://example.com/real']],
            '波浪號圍欄' => ["~~~sh\ncurl https://example.com/code\n~~~\n- https://example.com/real", ['https://example.com/real']],
            '較長的圍欄裡有較短的圍欄' => ["````\n```\nhttps://example.com/code\n```\n````\n- https://example.com/real", ['https://example.com/real']],
            '清單項裡縮排的圍欄' => ["- 步驟：\n\n  ```\n  curl https://example.com/code\n  ```\n- https://example.com/real", ['https://example.com/real']],
            '沒關上的圍欄一路延續到結尾' => ["- https://example.com/real\n\n```\nhttps://example.com/code\n", ['https://example.com/real']],
            '行內程式碼' => ['- `curl https://example.com/code` 與 https://example.com/real', ['https://example.com/real']],
            '兩個反引號的行內程式碼' => ['- ``a ` https://example.com/code`` https://example.com/real', ['https://example.com/real']],
            '行內程式碼跨行' => ["- `curl\nhttps://example.com/code` https://example.com/real", ['https://example.com/real']],
            '連結的目的地不在程式碼裡' => ['- [`fetch`](https://example.com/real)', ['https://example.com/real']],
            '沒有配對的反引號不吃掉後面的網址' => ['- 一個 ` 單獨的反引號 https://example.com/real', ['https://example.com/real']],
            '反引號數量不同不算配對' => ['- ``a` https://example.com/real', ['https://example.com/real']],
            'HTML 註解' => ["- <!-- https://example.com/old -->https://example.com/real\n<!--\nhttps://example.com/old2\n-->", ['https://example.com/real']],
            '腳註定義' => ["- https://example.com/real\n\n[^1]: 補充 https://example.com/note", ['https://example.com/real']],
            '腳註定義的縮排續行' => ["[^1]: 補充\n\n    https://example.com/note\n\n- https://example.com/real", ['https://example.com/real']],
            '腳註定義的惰性續行' => ["[^1]: 補充\nhttps://example.com/note\n\n- https://example.com/real", ['https://example.com/real']],
            '圖片' => ['- ![圖](https://example.com/a.png) https://example.com/real', ['https://example.com/real']],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('notCitationProvider')]
    #[TestDox('不算引用的內容')]
    public function test_code_comments_footnotes_and_images_are_not_citations(string $content, array $expected): void
    {
        $this->assertSame($expected, $this->urls($this->inSources($content)));
    }

    #[TestDox('腳註定義結束後的清單項照常收')]
    public function test_list_after_a_footnote_definition_is_still_collected(): void
    {
        $body = $this->inSources("[^1]: 補充 https://example.com/note\n\n- https://example.com/real\n- [b](https://example.com/b)");

        $this->assertSame(['https://example.com/real', 'https://example.com/b'], $this->urls($body));
    }

    // ---- 網址的寫法 ----

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function linkProvider(): array
    {
        return [
            '一般連結' => ['[說明](https://example.com/p)', ['https://example.com/p']],
            '連結後面接雙引號標題' => ['[說明](https://example.com/p "標題")', ['https://example.com/p']],
            '連結後面接單引號標題' => ["[說明](https://example.com/p '標題')", ['https://example.com/p']],
            '連結後面接括號標題' => ['[說明](https://example.com/p (標題))', ['https://example.com/p']],
            '角括號目的地可以有空白' => ['[說明](<https://example.com/a b>)', ['https://example.com/a b']],
            '括號成對的維基百科網址' => ['[Isotype (picture language)（Wikipedia）](https://en.wikipedia.org/wiki/Isotype_(picture_language))', ['https://en.wikipedia.org/wiki/Isotype_(picture_language)']],
            '巢狀成對的括號' => ['[x](https://example.com/a_(b_(c))_d)', ['https://example.com/a_(b_(c))_d']],
            '跳脫的括號' => ['[x](https://example.com/a\)b)', ['https://example.com/a)b']],
            '目的地裡的實體字元' => ['[x](https://example.com/?a=1&amp;b=2)', ['https://example.com/?a=1&b=2']],
            '連結文字裡有中括號' => ['[a [b] c](https://example.com/p)', ['https://example.com/p']],
            '連結文字是另一個網址時只收目的地' => ['[https://text.example/a](https://dest.example/b)', ['https://dest.example/b']],
            '目的地的括號沒配對時退回裸網址的判斷' => ['[x](https://example.com/(oops)', ['https://example.com/(oops)']],
            '連結後面接說明時不是連結，網址當裸網址' => ['[x](https://example.com/p 不是標題)', ['https://example.com/p']],
            '裸網址' => ['說明：https://example.com/p', ['https://example.com/p']],
            '裸網址結尾的句點與逗號' => ['見 https://example.com/p, 或 https://example.com/q.', ['https://example.com/p', 'https://example.com/q']],
            '裸網址結尾的其他標點' => ['https://example.com/p?!;:*_~\'"', ['https://example.com/p']],
            '包在括號裡的裸網址不帶收尾括號' => ['(見 https://example.com/p)', ['https://example.com/p']],
            '裸網址自己有成對括號' => ['https://en.wikipedia.org/wiki/Isotype_(picture_language)', ['https://en.wikipedia.org/wiki/Isotype_(picture_language)']],
            '裸網址括號成對後面又接收尾括號' => ['(https://en.wikipedia.org/wiki/Isotype_(picture_language))', ['https://en.wikipedia.org/wiki/Isotype_(picture_language)']],
            '裸網址收尾的中括號' => ['[https://example.com/p]', ['https://example.com/p']],
            '全形括號與標點截斷' => ['（存檔：https://example.com/p）。', ['https://example.com/p']],
            '全形分號與逗號截斷（沒有空白隔開）' => ['https://example.com/p；token：https://example.com/q，說明、補充', ['https://example.com/p', 'https://example.com/q']],
            '書名號與引號截斷' => ['〈https://example.com/p〉「https://example.com/q」“https://example.com/r”', ['https://example.com/p', 'https://example.com/q', 'https://example.com/r']],
            '路徑裡的中文不截斷' => ['https://example.com/路徑/頁面', ['https://example.com/路徑/頁面']],
            '角括號自動連結' => ['<https://example.com/p>', ['https://example.com/p']],
            '查詢字串與 fragment 保留在原網址' => ['https://example.com/p?a=1&b=2#sec', ['https://example.com/p?a=1&b=2#sec']],
            '大寫的 scheme 保留原樣' => ['HTTPS://EXAMPLE.COM/P', ['HTTPS://EXAMPLE.COM/P']],
            '連結與裸網址同一行，照出現的順序' => ['說明：https://example.com/a；[b](https://example.com/b) 與 https://example.com/c', ['https://example.com/a', 'https://example.com/b', 'https://example.com/c']],
            '一個清單項兩個網址' => ['- Fluent 2 motion：https://example.com/a ；token：https://example.com/b', ['https://example.com/a', 'https://example.com/b']],
            '連結後面緊接裸網址' => ['[a](https://example.com/a) https://example.com/b', ['https://example.com/a', 'https://example.com/b']],
            '角括號沒關上時不是連結，網址當裸網址' => ['[x](<https://example.com/a', ['https://example.com/a']],
            '標題沒關上時不是連結，網址當裸網址' => ['[x](https://example.com/p "標題)', ['https://example.com/p']],
            '連結跨行' => ["[說明\n文字](https://example.com/p)", ['https://example.com/p']],
            '裸網址裡的 &amp; 還原成 &' => ['說明：https://example.com/p?a=1&amp;b=2', ['https://example.com/p?a=1&b=2']],
            '裸網址結尾的 &amp; 不留下分號' => ['https://example.com/p?a=1&amp;', ['https://example.com/p?a=1&']],
            '表格欄位裡的裸網址到 | 為止' => ["| 來源 | 網址 |\n| --- | --- |\n| 說明 | https://example.com/p|https://example.com/q |", ['https://example.com/p', 'https://example.com/q']],
            '表格欄位裡的裸網址後面有空白' => ['| 說明 | https://example.com/p | 備註 |', ['https://example.com/p']],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('linkProvider')]
    #[TestDox('網址的寫法')]
    public function test_url_forms(string $content, array $expected): void
    {
        $this->assertSame($expected, $this->urls($this->inSources($content)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notUrlProvider(): array
    {
        return [
            'mailto' => ['[信](mailto:someone@example.com)'],
            'javascript' => ['[x](javascript:alert(1))'],
            'ftp' => ['ftp://example.com/file 與 [x](ftp://example.com/file)'],
            '相對路徑' => ['[x](/articles/5) [y](../a) [z](a.html)'],
            '只有錨點' => ['[x](#s7)'],
            '空的目的地' => ['[x]()'],
            '沒有 scheme 的網域' => ['www.example.com/a 與 example.com/b'],
            'https 後面沒有網域' => ['https:// 與 https://。 與 [x](https://)'],
            'scheme 前面還有字' => ['nothttps://example.com/a 與 git+https://example.com/b 與 x.http://example.com/c'],
            '空白隔在 scheme 後面' => ['https:// example.com/a'],
            '連接埠超出範圍' => ['https://example.com:99999/a'],
            '參考式連結' => ['[x][ref]'],
        ];
    }

    #[DataProvider('notUrlProvider')]
    #[TestDox('不是 http(s) 網址的不收')]
    public function test_non_http_urls_are_ignored(string $content): void
    {
        $this->assertSame([], $this->urls($this->inSources($content)));
    }

    #[TestDox('參考式連結的定義行，網址當裸網址收')]
    public function test_reference_style_definition_is_read_as_a_bare_url(): void
    {
        $this->assertSame(['https://example.com/p'], $this->urls($this->inSources("[x][ref]\n\n[ref]: https://example.com/p")));
    }

    #[TestDox('內文不是 UTF-8 時回傳空清單，不丟例外')]
    public function test_invalid_utf8_returns_nothing(): void
    {
        $this->assertSame([], $this->urls($this->inSources("- https://example.com/\xFF\xFE")));
        $this->assertSame([], $this->extractor()->extractAll("## 來源\n\n- https://example.com/\xC3\x28"));
    }

    // ---- 說明（建文件時的標題） ----

    /**
     * @return array<string, array{string, list<string|null>}>
     */
    public static function labelProvider(): array
    {
        return [
            '說明：網址' => ['- Chroma〈Context Rot〉：https://example.com/a', ['Chroma〈Context Rot〉']],
            '半形冒號' => ['- NoLiMa: https://example.com/a', ['NoLiMa']],
            '連結文字' => ['- [Public Suffix List](https://example.com/a)', ['Public Suffix List']],
            '連結文字裡的行內程式碼留著' => ['- [`fetch` 說明](https://example.com/a)', ['`fetch` 說明']],
            '連結文字跨行時空白收成一格' => ["- [說明\n  文字](https://example.com/a)", ['說明 文字']],
            '一項兩個來源用全形分號隔開' => ['- Mem0論文：https://example.com/a ；Mem0文件：https://example.com/b', ['Mem0論文', 'Mem0文件']],
            '連結後面接裸網址' => ['- [a](https://example.com/a) 另見：https://example.com/b', ['a', '另見']],
            '數字清單' => ['1. Wilson（1999）：https://example.com/a', ['Wilson（1999）']],
            '引用區塊裡的清單' => ['> - 說明：https://example.com/a', ['說明']],
            '表格欄位' => ['| 規格 | https://example.com/a |', ['規格']],
            '角括號自動連結' => ['- 說明：<https://example.com/a>', ['說明']],
            '前面沒有文字' => ['- https://example.com/a', [null]],
            '空的連結文字' => ['- [](https://example.com/a)', [null]],
            '只有分隔符號' => ['- ：https://example.com/a', [null]],
            '說明不跨行' => ["- 上一行的說明\n  https://example.com/a", [null]],
            '說明裡的 HTML 註解不算' => ['- <!-- 舊 -->新說明：https://example.com/a', ['新說明']],
        ];
    }

    /**
     * @param  list<string|null>  $expected
     */
    #[DataProvider('labelProvider')]
    #[TestDox('每個網址的說明')]
    public function test_labels(string $content, array $expected): void
    {
        $this->assertSame($expected, array_column($this->extractor()->extract($this->inSources($content)), 'label'));
    }

    #[TestDox('10 篇已發布文章的每個引用都有說明')]
    public function test_published_article_citations_have_labels(): void
    {
        foreach ($this->allArticles() as $name => $citations) {
            foreach ($citations as $citation) {
                $this->assertNotNull($citation['label'], "{$name} 第 {$citation['line']} 行沒有說明");
            }
        }
    }

    // ---- 作者指定的標題 ----

    /**
     * @return array<string, array{string, list<string|null>}>
     */
    public static function titleProvider(): array
    {
        return [
            '雙引號' => ['- [說明](https://example.com/a "官方標題")', ['官方標題']],
            '單引號' => ["- [說明](https://example.com/a '官方標題')", ['官方標題']],
            '括號' => ['- [說明](https://example.com/a (官方標題))', ['官方標題']],
            '角括號網址後面接標題' => ['- [說明](<https://example.com/a> "官方標題")', ['官方標題']],
            '跳脫的引號還原' => ['- [說明](https://example.com/a "他說 \"好\"")', ['他說 "好"']],
            '實體字元還原' => ['- [說明](https://example.com/a "A &amp; B")', ['A & B']],
            '空白與換行收成一格' => ["- [說明](https://example.com/a \"  第一行\n  第二行  \")", ['第一行 第二行']],
            '行內程式碼照原樣' => ['- [說明](https://example.com/a "用 `fetch` 抓")', ['用 `fetch` 抓']],
            '空的標題等於沒寫' => ['- [說明](https://example.com/a "")', [null]],
            '只有空白等於沒寫' => ['- [說明](https://example.com/a "   ")', [null]],
            '沒寫' => ['- [說明](https://example.com/a)', [null]],
            '裸網址後面的引號不是標題' => ['- 說明：https://example.com/a "不是標題"', [null]],
            '同一行兩個連結各自的標題' => ['- [a](https://example.com/a "甲") [b](https://example.com/b)', ['甲', null]],
        ];
    }

    /**
     * @param  list<string|null>  $expected
     */
    #[DataProvider('titleProvider')]
    #[TestDox('連結的 title 是作者指定的標題')]
    public function test_titles(string $content, array $expected): void
    {
        $this->assertSame($expected, array_column($this->extractor()->extract($this->inSources($content)), 'title'));
    }

    #[TestDox('同一個網址寫了好幾次：留下那筆沒寫標題時用其他筆的')]
    public function test_title_of_duplicates(): void
    {
        $archive = 'https://web.archive.org/web/2024/https://example.com/a';

        // 留下第一筆；第一筆沒寫，用後面那筆的
        $this->assertSame(['後面寫的'], array_column($this->extractor()->extract($this->inSources(
            "- [a](https://example.com/a)\n- [a 再一次](https://www.example.com/a/ \"後面寫的\")"
        )), 'title'));
        // 兩筆都寫了：用留下的第一筆的
        $this->assertSame(['先寫的'], array_column($this->extractor()->extract($this->inSources(
            "- [a](https://example.com/a \"先寫的\")\n- [a](https://example.com/a \"後寫的\")"
        )), 'title'));
        // 存檔網址先出現而且有標題、原網址在後面沒寫：留原網址，標題用存檔網址那筆的
        $citations = $this->extractor()->extract($this->inSources("- [存檔]({$archive} \"存檔上的標題\")\n- 原文：https://example.com/a"));
        $this->assertSame([['https://example.com/a', '存檔上的標題']], array_map(fn (array $c) => [$c['url'], $c['title']], $citations));
    }

    #[TestDox('圖片連結的標題不收')]
    public function test_image_titles_are_ignored(): void
    {
        $this->assertSame([], $this->extractor()->extract($this->inSources('- ![圖](https://example.com/a.png "圖的標題")')));
    }

    // ---- 去重的鍵 ----

    /**
     * @return array<string, array{string, string}>
     */
    public static function keyProvider(): array
    {
        return [
            '網域轉小寫、路徑大小寫不動' => ['https://Example.COM/Path/File', 'example.com/Path/File'],
            '拿掉 www' => ['https://www.example.com/a', 'example.com/a'],
            '大寫的 WWW 也拿掉' => ['https://WWW.Example.com/a', 'example.com/a'],
            'www 後面沒有網域時不拿掉' => ['https://www.com/a', 'www.com/a'],
            '多層的 www 只拿一層' => ['https://www.www.example.com/a', 'www.example.com/a'],
            '只有 www 開頭的子網域' => ['https://www2.example.com/a', 'www2.example.com/a'],
            'http 與 https 同一個鍵' => ['http://example.com/a', 'example.com/a'],
            '拿掉結尾的斜線' => ['https://example.com/a/b/', 'example.com/a/b'],
            '連續的結尾斜線' => ['https://example.com/a//', 'example.com/a'],
            '根路徑有沒有斜線一樣' => ['https://example.com/', 'example.com'],
            '沒有路徑' => ['https://example.com', 'example.com'],
            '拿掉預設 port 443' => ['https://example.com:443/a', 'example.com/a'],
            '拿掉預設 port 80' => ['http://example.com:80/', 'example.com'],
            '非預設 port 保留' => ['https://example.com:8443/a', 'example.com:8443/a'],
            'http 用 443 不是預設 port' => ['http://example.com:443/a', 'example.com:443/a'],
            'https 用 80 不是預設 port' => ['https://example.com:80/a', 'example.com:80/a'],
            '拿掉 fragment' => ['https://example.com/a#section', 'example.com/a'],
            '只有 fragment 的根路徑' => ['https://example.com/#top', 'example.com'],
            '查詢字串保留' => ['https://law.moj.gov.tw/LawClass/LawSingle.aspx?pcode=J0070001&flno=36', 'law.moj.gov.tw/LawClass/LawSingle.aspx?pcode=J0070001&flno=36'],
            '查詢字串與 fragment 同時有' => ['https://example.com/a?id=3#top', 'example.com/a?id=3'],
            '拿掉 utm 參數' => ['https://example.com/p?utm_source=x&id=3&utm_medium=y', 'example.com/p?id=3'],
            '只有 utm 參數時連問號也拿掉' => ['https://example.com/p?utm_source=x', 'example.com/p'],
            'utm 拿掉之後只剩空的參數時不留問號' => ['https://example.com/p?utm_source=x&', 'example.com/p'],
            '只有問號與空的參數' => ['https://example.com/p?&', 'example.com/p'],
            '空的參數不留下多的 &' => ['https://example.com/p?&id=3&&utm_medium=y&', 'example.com/p?id=3'],
            'utm 參數不分大小寫' => ['https://example.com/p?UTM_Source=x&id=3', 'example.com/p?id=3'],
            '只有開頭是 utm_ 才拿掉' => ['https://example.com/p?my_utm_source=x&utmx=1', 'example.com/p?my_utm_source=x&utmx=1'],
            '帳號密碼留在鍵裡，不會跟沒有帳號的撞在一起' => ['https://user:pw@example.com/a', 'user:pw@example.com/a'],
            '存檔網址的鍵是原網址的鍵' => ['https://web.archive.org/web/20241207133228/https://www.bruta11y.com/no-scrolljacking-please', 'bruta11y.com/no-scrolljacking-please'],
            '存檔網址的時間帶尾碼' => ['https://web.archive.org/web/20241207133228id_/https://example.com/a/', 'example.com/a'],
            '存檔網址的時間是星號' => ['https://web.archive.org/web/*/http://example.com/a', 'example.com/a'],
            '存檔網址裡原網址的查詢字串' => ['https://web.archive.org/web/2024/https://example.com/a?id=3&utm_source=x', 'example.com/a?id=3'],
            '存檔網址沒有原網址時當一般網址' => ['https://web.archive.org/web/20241207133228/', 'web.archive.org/web/20241207133228'],
            '存檔網址的原網址不是網址時當一般網址' => ['https://web.archive.org/web/2024/not-a-url', 'web.archive.org/web/2024/not-a-url'],
            '不是 web 路徑的存檔站網址' => ['https://web.archive.org/save/https://example.com/a', 'web.archive.org/save/https://example.com/a'],
            '網域只有尾部相同的不算存檔站' => ['https://notweb.archive.org/web/2024/https://example.com/a', 'notweb.archive.org/web/2024/https://example.com/a'],
        ];
    }

    #[DataProvider('keyProvider')]
    #[TestDox('網址的去重鍵')]
    public function test_key_normalisation(string $url, string $key): void
    {
        $citations = $this->extractor()->extract($this->inSources('- '.$url));

        $this->assertCount(1, $citations);
        $this->assertSame($url, $citations[0]['url']);
        $this->assertSame($key, $citations[0]['key']);
    }

    // ---- 同一篇文章去重 ----

    #[TestDox('同一篇文章裡鍵相同的網址只留第一個，原網址照原樣')]
    public function test_duplicates_within_an_article_keep_the_first(): void
    {
        $body = $this->inSources(implode("\n", [
            '- https://example.com/a',
            '- [同一份](http://www.example.com/a/)',
            '- https://EXAMPLE.com/a#section',
            '- https://example.com/a?utm_source=x',
            '- https://example.com/a?id=1',
            '- https://example.com/b',
        ]));

        $citations = $this->extractor()->extract($body);

        $this->assertSame(['https://example.com/a', 'https://example.com/a?id=1', 'https://example.com/b'], array_column($citations, 'url'));
        $this->assertSame(['example.com/a', 'example.com/a?id=1', 'example.com/b'], array_column($citations, 'key'));
    }

    #[TestDox('不去重的清單保留每個出現的網址')]
    public function test_extract_all_keeps_every_occurrence(): void
    {
        $all = $this->extractor()->extractAll($this->inSources("- https://example.com/a\n- https://example.com/a\n- https://web.archive.org/web/2024/https://example.com/a"));

        $this->assertSame([false, false, true], array_column($all, 'archived'));
        $this->assertSame(['example.com/a', 'example.com/a', 'example.com/a'], array_column($all, 'key'));
    }

    #[TestDox('原網址在存檔網址後面時，留原網址、位置不動')]
    public function test_original_wins_over_an_archive_copy_in_either_order(): void
    {
        $archive = 'https://web.archive.org/web/20241207133228/https://www.example.com/a';

        $after = $this->extractor()->extract($this->inSources("- 說明：https://example.com/a （存檔：{$archive} ）\n- https://example.com/b"));
        $before = $this->extractor()->extract($this->inSources("- 存檔：{$archive}\n- https://example.com/b\n- 原文：https://example.com/a"));

        $this->assertSame(['https://example.com/a', 'https://example.com/b'], array_column($after, 'url'));
        $this->assertSame(['https://example.com/a', 'https://example.com/b'], array_column($before, 'url'));
        $this->assertSame([7, 6], array_column($before, 'line'));
    }

    #[TestDox('只有存檔網址時用存檔網址，鍵是原網址的鍵')]
    public function test_archive_url_alone_is_kept(): void
    {
        $archive = 'https://web.archive.org/web/20241207133228/https://www.example.com/a';

        $this->assertSame(
            [['url' => $archive, 'key' => 'example.com/a', 'line' => 5, 'label' => '存檔', 'title' => null]],
            $this->extractor()->extract($this->inSources("- 存檔：{$archive}")),
        );
    }

    #[TestDox('網址的行號相對於內文，1 起算，CRLF 與 LF 一樣')]
    public function test_line_numbers_are_relative_to_the_body(): void
    {
        $lf = "第一行\n\n## 來源\n\n- [a](https://example.com/a)\n- b：https://example.com/b\n";

        $this->assertSame([5, 6], array_column($this->extractor()->extract($lf), 'line'));
        $this->assertSame([5, 6], array_column($this->extractor()->extract(str_replace("\n", "\r\n", $lf)), 'line'));
    }

    // ---- 已發布文章的原稿 ----

    /**
     * @return array<string, array{string, int, int}>
     */
    public static function articleProvider(): array
    {
        $rows = [];
        foreach (self::ARTICLES as $name => [$edges, $occurrences]) {
            $rows[$name] = [$name, $edges, $occurrences];
        }

        return $rows;
    }

    #[DataProvider('articleProvider')]
    #[TestDox('已發布文章的引用數與網址數')]
    public function test_published_article_counts(string $name, int $edges, int $occurrences): void
    {
        $body = $this->articleBody($name);

        $this->assertCount($edges, $this->extractor()->extract($body));
        $this->assertCount($occurrences, $this->extractor()->extractAll($body));
    }

    #[TestDox('10 篇已發布文章共 143 個網址、142 條引用，不重複 139 個，其中 3 個被兩篇同時引用')]
    public function test_published_article_totals(): void
    {
        $perArticle = $this->allArticles();

        $occurrences = array_sum(array_map(fn (string $name) => count($this->extractor()->extractAll($this->articleBody($name))), array_keys(self::ARTICLES)));
        $this->assertSame(143, $occurrences);
        $this->assertSame(142, array_sum(array_map('count', $perArticle)));

        $articlesByKey = [];
        foreach ($perArticle as $name => $citations) {
            $keys = array_column($citations, 'key');
            $this->assertSame($keys, array_values(array_unique($keys)), "{$name} 的鍵有重複");
            foreach ($keys as $key) {
                $articlesByKey[$key][] = $name;
            }
        }
        $this->assertCount(139, $articlesByKey);

        $shared = array_filter($articlesByKey, fn (array $names) => count($names) > 1);
        $this->assertEqualsCanonicalizing(
            ['arxiv.org/abs/2307.03172', 'platform.claude.com/docs/en/build-with-claude/prompt-caching', 'code.claude.com/docs/en/sub-agents'],
            array_keys($shared),
        );
        $this->assertSame([2, 2, 2], array_values(array_map('count', $shared)));
    }

    #[TestDox('每個引用都是 http(s) 網址，沒有存檔站與空的鍵')]
    public function test_published_article_citations_are_well_formed(): void
    {
        foreach ($this->allArticles() as $name => $citations) {
            foreach ($citations as $citation) {
                $this->assertMatchesRegularExpression('~^https?://[^\s]+$~', $citation['url'], $name);
                $this->assertNotSame('', $citation['key'], $name);
                $this->assertStringNotContainsString('web.archive.org', $citation['url'], $name);
                $this->assertGreaterThan(0, $citation['line'], $name);
            }
        }
    }

    #[TestDox('Cloudflare Workers 的文章沒有來源節，程式碼裡的網址一個都不算')]
    public function test_cloudflare_guide_has_no_citations(): void
    {
        $body = $this->articleBody('cloudflare-workers-spa-deployment-guide');

        // 文章裡確實有網址（都在程式碼裡），測試才不是空轉
        $this->assertGreaterThanOrEqual(9, preg_match_all('~https?://~', $body));
        $this->assertSame(0, preg_match('/^#{1,6}[ \t]+(來源|參考文獻)/mu', $body));
        $this->assertSame([], $this->extractor()->extract($body));
        $this->assertSame([], $this->extractor()->extractAll($body));
    }

    #[TestDox('用「參考文獻」當標題的文章也抽得到，維基百科的括號網址完整')]
    public function test_references_heading_and_wikipedia_parentheses(): void
    {
        $body = $this->articleBody('homepage-graph-visualization-design');

        $this->assertSame(1, preg_match_all('/^## 參考文獻 \{#s14\}$/mu', $body));
        $this->assertSame(0, preg_match('/^#{1,6}[ \t]+來源/mu', $body));

        $citations = $this->extractor()->extract($body);
        $wikipedia = array_values(array_filter($citations, fn (array $citation) => str_contains($citation['url'], 'wikipedia.org')));

        $this->assertSame(
            [['url' => 'https://en.wikipedia.org/wiki/Isotype_(picture_language)', 'key' => 'en.wikipedia.org/wiki/Isotype_(picture_language)', 'line' => 105, 'label' => 'Isotype (picture language)（Wikipedia）', 'title' => null]],
            $wikipedia,
        );
        $this->assertSame('https://doi.org/10.1145/800049.801816', $citations[0]['url']);
    }

    #[TestDox('web-ui-motion-reference：原網址與存檔副本只算一條，同一項的兩個來源各算一條')]
    public function test_archive_copy_is_merged_into_the_original(): void
    {
        $body = $this->articleBody('web-ui-motion-reference');
        $all = $this->extractor()->extractAll($body);
        $citations = $this->extractor()->extract($body);

        $this->assertSame(22, count($all));
        $archived = array_values(array_filter($all, fn (array $found) => $found['archived']));
        $this->assertCount(1, $archived);
        $this->assertSame('bruta11y.com/no-scrolljacking-please', $archived[0]['key']);

        $urls = array_column($citations, 'url');
        $this->assertContains('https://www.bruta11y.com/no-scrolljacking-please', $urls);
        $this->assertContains('https://fluent2.microsoft.design/motion', $urls);
        $this->assertContains('https://github.com/microsoft/fluentui/tree/master/packages/tokens/src/global', $urls);
        $this->assertSame([], array_filter($urls, fn (string $url) => str_contains($url, 'web.archive.org')));
    }
}
