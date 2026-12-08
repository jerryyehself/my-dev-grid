<?php

namespace App\Services;

/**
 * 從文章內文的「來源」節找出文章引用的外部網址（純函式，不碰資料庫）。
 *
 * 哪裡算引用：
 * - 只看標題（去掉 `{#id}` 之後）是「來源」或「參考文獻」的 H2，到下一個 H2 或 H1 為止，H3 以下的標題算在這一節裡。
 *   標題、程式碼區塊的判斷直接用 `ArticleUnitSplitter` 的；範圍跟它的 `references` 單位只差在 H1：
 *   拆段時 H1 不切段，這裡遇到 H1 就結束。標題清單（`SOURCE_HEADINGS`）跟它的 `REFERENCES_HEADINGS` 要一起改。
 *   「資料來源」「來源說明」這類只有部分相同的標題不算；文章裡沒有來源節就沒有引用。
 * - 來源節以外的網址（內文、示範用的網址）不算，作者明確標在來源節的才是引用。
 * - 行首 `<!--` 開始的多行 HTML 註解（CommonMark 的 HTML 區塊，到含 `-->` 的那一行為止）裡的標題不算標題，
 *   註解掉的「## 來源」不會開始一個來源節，註解裡的 H2 也不會提早結束來源節。
 * - 圍欄程式碼區塊、行內程式碼、HTML 註解裡的網址不算；腳註定義（判斷方式見 `ArticleFootnotes`）也不算，
 *   腳註是補充說明，不是來源清單的一項。
 * - 圖片（`![說明](網址)`）的網址不算，它是內容不是引用。
 *
 * 網址的兩種寫法都認：
 * - `[說明](網址)`：照 CommonMark 的 link destination 解析，括號要成對才算網址的一部分
 *   （`https://en.wikipedia.org/wiki/Isotype_(picture_language)` 不會被截斷），也認 `<網址>` 與後面接標題的寫法。
 * - 裸網址（`說明：網址`、`<網址>`）：照 GFM 自動連結的收尾規則，結尾的標點與沒有配對的 `)`、`]` 不算網址的一部分；
 *   全形標點（`（）。，；：、`）與空白、`<`、`>`、反引號、`|` 一律截斷。`|` 是表格的欄位分隔，RFC 3986 也不允許它
 *   不經編碼出現在網址裡。`&amp;` 這類實體字元跟連結的目的地一樣先還原（`&amp;` → `&`）。
 *
 * 每個網址另外附一個說明（`label`）：`[說明](網址)` 是連結文字；裸網址是同一行裡、
 * 網址前面那段文字（從行首的清單符號、前一個網址、`；` 或 `|` 之後算起），去掉前後的 `：`、`；` 這類分隔符號。
 * 前面沒有文字時是 null。說明是作者自由寫的文字，建文件時只在抓不到官方標題時才拿來當標題（`ArticleCitationLinker`）。
 *
 * 作者指定的標題（`title`）：連結寫成 `[說明](網址 "標題")`，就是 CommonMark 連結的 title，
 * 也可以用 `'標題'` 或 `(標題)` 包，裡面的 `\"` 這類跳脫與 `&amp;` 實體字元會還原，空白收成一格。
 * 被引用的那一頁抓不到標題、或抓到的不對時用它，它比自動抓的優先。前端不顯示連結的 title，寫了不影響內文。
 * 裸網址沒有這個寫法，要指定標題就改寫成連結。沒寫、或包起來的內容只有空白時是 null。
 * 同一篇文章裡同一個網址寫了好幾次時，用留下來的那一筆的；那一筆沒寫，再用其他筆最先寫的。
 *
 * 只收 `http`、`https`，其他（`mailto:`、`javascript:`、相對路徑、`https://` 後面沒有網域）不算。
 *
 * 每個網址附一個正規化後的 `key`，同一篇文章裡 `key` 相同的只留第一個：
 * - 不分 `http`／`https`；網域轉小寫、拿掉開頭的 `www.`（剩下的部分要還有 `.`，`www.com` 不動）；
 *   拿掉預設的 port、fragment、`utm_*` 查詢參數、空的查詢參數（`?`、`&&`）、路徑結尾的 `/`；
 *   其他查詢參數與路徑的大小寫照原樣。
 * - 存檔服務（`web.archive.org/web/<時間>/<原網址>`）的 `key` 是裡面那個原網址的 `key`：
 *   同一篇文章同時寫了原網址與存檔網址時只留原網址（不論誰先出現）；只有存檔網址時才用存檔網址。
 *
 * 不處理：setext 標題與縮排四格的程式碼區塊（跟 `ArticleUnitSplitter` 一樣）、不是 UTF-8 的內文（回傳空清單）、
 * 參考式連結 `[文字][標籤]`（定義那行的網址會當裸網址收到）。
 *
 * `line` 是網址在內文裡的行號，1 起算，相對於傳進來的內文。
 */
final class ArticleCitationExtractor
{
    /** 來源節的標題文字。 */
    public const SOURCE_HEADINGS = ['來源', '參考文獻'];

    /** 來源節的標題層級。 */
    private const SOURCE_LEVEL = 2;

    /** 行內程式碼：開頭與結尾是一樣長的一串反引號，不跨空行（同 `ArticleFootnotes`）。 */
    private const CODE_SPAN_PATTERN = '/(?<!`)(`+)(?!`)(?:(?!\n[ \t]*\n).)+?(?<!`)\1(?!`)/su';

    /**
     * 裸網址：前面不能接英數字或 `+.-`（`nothttps://` 不算），後面到空白、`<`、`>`、反引號、
     * `|`、一般標點區（U+2010 至 U+2027，含破折號、引號、刪節號）與 CJK 標點、全形符號為止。
     */
    private const BARE_URL_PATTERN = '~(?<![A-Za-z0-9+.\-])https?://[^\s<>`|\x{2010}-\x{2027}\x{3000}-\x{303F}\x{FF00}-\x{FFEF}]+~iu';

    /** `web.archive.org/web/<時間>/<原網址>`，時間可以帶 `id_` 這類尾碼，或是 `*`。 */
    private const ARCHIVE_PATTERN = '~^https?://web\.archive\.org/web/(?:\d{1,14}[a-z_]{0,3}|\*)/(https?://.+)$~i';

    /**
     * 這篇文章引用的網址，`key` 相同的只留一個（寫了原網址又寫存檔網址時留原網址），照第一次出現的順序。
     *
     * @return list<array{url: string, key: string, line: int, label: string|null, title: string|null}>
     */
    public function extract(string $body): array
    {
        $citations = [];
        $positions = [];
        $archived = [];
        $titles = [];

        foreach ($this->extractAll($body) as $found) {
            $key = $found['key'];
            $citation = ['url' => $found['url'], 'key' => $key, 'line' => $found['line'], 'label' => $found['label'], 'title' => $found['title']];
            $titles[$key] ??= $found['title'];

            if (! isset($positions[$key])) {
                $positions[$key] = count($citations);
                $archived[$key] = $found['archived'];
                $citations[] = $citation;
            } elseif ($archived[$key] && ! $found['archived']) {
                // 存檔網址先出現、原網址在後面：留原網址，位置不動
                $citations[$positions[$key]] = $citation;
                $archived[$key] = false;
            }
        }

        // 留下來的那一筆沒寫標題時，用同一個網址其他筆最先寫的
        foreach ($citations as $i => $citation) {
            $citations[$i]['title'] ??= $titles[$citation['key']];
        }

        return $citations;
    }

    /**
     * 來源節裡每一個出現的網址，不去重，照出現的順序。`archived` 是這個網址本身是存檔服務的網址。
     *
     * @return list<array{url: string, key: string, line: int, archived: bool, label: string|null, title: string|null}>
     */
    public function extractAll(string $body): array
    {
        if (! mb_check_encoding($body, 'UTF-8')) {
            return [];
        }

        $text = $this->sourceText(str_replace(["\r\n", "\r"], "\n", $body));
        if (trim($text) === '') {
            return [];
        }

        $text = $this->mask($text, '/<!--.*?-->/s');
        // 說明從這一版取：行內程式碼還在（說明裡的 `fetch` 這類字要留著），位置跟遮掉之後的一樣
        $labelSource = $text;
        $text = $this->mask($text, self::CODE_SPAN_PATTERN);

        [$candidates, $rest] = $this->inlineLinks($text, $labelSource);

        if (preg_match_all(self::BARE_URL_PATTERN, $rest, $matches, PREG_OFFSET_CAPTURE) !== false) {
            foreach ($matches[0] as [$raw, $offset]) {
                // 先還原實體字元再收尾：`&amp;` 結尾的分號不是網址的標點
                $url = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $candidates[] = ['url' => $this->trimTrailing($url), 'offset' => $offset, 'end' => $offset + strlen($raw), 'bare' => true, 'title' => null];
            }
        }
        usort($candidates, fn (array $a, array $b) => $a['offset'] <=> $b['offset']);

        $found = [];
        $previousEnd = 0;
        foreach ($candidates as $candidate) {
            $label = isset($candidate['bare']) ? $this->bareLabel($labelSource, $previousEnd, $candidate['offset']) : $candidate['label'];
            $previousEnd = $candidate['end'];
            $normalised = $this->normalise($candidate['url']);
            if ($normalised !== null) {
                $found[] = $normalised + ['line' => substr_count($text, "\n", 0, $candidate['offset']) + 1, 'label' => $label, 'title' => $candidate['title']];
            }
        }

        return $found;
    }

    /**
     * 裸網址的說明：同一行裡、網址前面那段文字，從行首、前一個網址（或連結）的結尾算起，用 `；`、`|` 切開後
     * 取最後一段有字的（表格裡網址那一格前面是 `| 說明 |`，說明在倒數第二段）。
     */
    private function bareLabel(string $source, int $previousEnd, int $offset): ?string
    {
        $lineStart = strrpos(substr($source, 0, $offset), "\n");
        $start = max($lineStart === false ? 0 : $lineStart + 1, $previousEnd);
        $before = substr($source, $start, $offset - $start);

        // 行首的引用符號與清單符號（`- `、`* `、`+ `、`1. `、`1) `）不算說明
        $before = (string) preg_replace('/^[ \t]*(?:>[ \t]*)*(?:(?:[-*+]|\d{1,9}[.)])[ \t]+)?/u', '', $before);

        foreach (array_reverse(preg_split('/；|\|/u', $before) ?: [$before]) as $part) {
            $label = $this->cleanLabel($part);
            if ($label !== null) {
                return $label;
            }
        }

        return null;
    }

    /**
     * 空白收成一格，去掉前後的分隔符號（`：`、`；`、`，`、`、`、破折號）與包住網址的左括號、角括號，空的是 null。
     */
    private function cleanLabel(string $label): ?string
    {
        $label = (string) preg_replace('/\s+/u', ' ', $label);
        $label = (string) preg_replace('/^[\s：:；;，,、|）)]+|[\s：:；;，,、|—–\-<（(]+$/u', '', $label);

        return $label === '' ? null : $label;
    }

    /**
     * 只留來源節裡「可能是引用」的行，其餘的行換成空行（行數不變，之後算行號才對得上原稿）。
     * 拿掉的有：來源節以外、標題行、程式碼區塊（含圍欄行）、行首開始的 HTML 註解（含沒收尾、一路到最後的）、腳註定義。
     */
    private function sourceText(string $body): string
    {
        $lines = explode("\n", $body);
        $codeLines = ArticleUnitSplitter::codeLines($lines);

        // 多行 HTML 註解裡的標題樣子不算標題（拆段工具沒有排除，這裡另外拿掉）
        $commentLines = self::htmlCommentLines($lines, $codeLines);
        $headings = array_diff_key(ArticleUnitSplitter::headings($lines), $commentLines);

        $keep = [];
        $start = null;
        foreach ($headings as $number => $heading) {
            if ($start !== null && $heading['level'] <= self::SOURCE_LEVEL) {
                $keep[] = [$start, $number - 1];
                $start = null;
            }
            if ($start === null && $heading['level'] === self::SOURCE_LEVEL && in_array($heading['text'], self::SOURCE_HEADINGS, true)) {
                $start = $number + 1;
            }
        }
        if ($start !== null) {
            $keep[] = [$start, count($lines)];
        }

        $skip = $codeLines + $commentLines;
        foreach (ArticleFootnotes::definitions($lines, $codeLines) as $definition) {
            foreach (range($definition['start_line'], $definition['end_line']) as $number) {
                $skip[$number] = true;
            }
        }

        $result = array_fill(0, count($lines), '');
        foreach ($keep as [$from, $to]) {
            for ($number = $from; $number <= $to; $number++) {
                if (! isset($skip[$number])) {
                    $result[$number - 1] = $lines[$number - 1];
                }
            }
        }

        return implode("\n", $result);
    }

    /**
     * 行首 `<!--` 開始的 HTML 區塊（CommonMark 第 2 種）的行號：從那一行到第一個含 `-->` 的行（可以是同一行），
     * 沒有收尾就到最後一行。程式碼區塊裡的 `<!--` 不算開頭。
     *
     * @param  list<string>  $lines
     * @param  array<int, true>  $codeLines
     * @return array<int, true>
     */
    private static function htmlCommentLines(array $lines, array $codeLines): array
    {
        $comment = [];
        $inside = false;

        foreach ($lines as $index => $line) {
            $number = $index + 1;
            if (! $inside && (isset($codeLines[$number]) || preg_match('/^ {0,3}<!--/', $line) !== 1)) {
                continue;
            }
            $comment[$number] = true;
            $inside = ! str_contains($line, '-->');
        }

        return $comment;
    }

    /**
     * 把符合的片段換成空白（換行保留），長度不變，其他地方的位置才不會移位。
     */
    private function mask(string $text, string $pattern): string
    {
        return (string) preg_replace_callback($pattern, fn (array $match) => $this->blank($match[0]), $text);
    }

    private function blank(string $text): string
    {
        return (string) preg_replace('/[^\n]/', ' ', $text);
    }

    /**
     * 找出 `[文字](目的地)` 的目的地，回傳 http(s) 網址的候選與「把整個連結（含文字）換成空白」之後的內文，
     * 之後的裸網址掃描不會重複算到連結文字裡的網址。圖片連結只換成空白，不收。
     * 說明（連結文字）與作者指定的標題（連結的 title）從 `$labelSource` 的同一個位置取。
     *
     * @return array{0: list<array{url: string, offset: int, end: int, label: string|null, title: string|null}>, 1: string}
     */
    private function inlineLinks(string $text, string $labelSource): array
    {
        $candidates = [];
        $rest = $text;
        $position = 0;

        while (($close = strpos($text, '](', $position)) !== false) {
            $position = $close + 2;
            if ($this->isEscaped($text, $close)) {
                continue;
            }
            $open = $this->linkTextStart($text, $close);
            if ($open === null) {
                continue;
            }
            $destination = $this->linkDestination($text, $close + 2);
            if ($destination === null) {
                continue;
            }

            if (($open === 0 || $text[$open - 1] !== '!') && preg_match('~^https?://~i', $destination['url']) === 1) {
                $candidates[] = [
                    'url' => $destination['url'],
                    'offset' => $destination['offset'],
                    'end' => $destination['end'],
                    'label' => $this->cleanLabel(substr($labelSource, $open + 1, $close - $open - 1)),
                    'title' => $destination['title'] === null ? null : $this->cleanTitle(substr($labelSource, $destination['title'][0], $destination['title'][1])),
                ];
            }
            $length = $destination['end'] - $open;
            $rest = substr_replace($rest, $this->blank(substr($text, $open, $length)), $open, $length);
            $position = $destination['end'];
        }

        return [$candidates, $rest];
    }

    /**
     * 從 `]` 往回找配對的 `[`（`[` `]` 要成對，跳脫的不算，不跨空行）。
     */
    private function linkTextStart(string $text, int $close): ?int
    {
        $depth = 1;
        for ($i = $close - 1; $i >= 0; $i--) {
            $char = $text[$i];
            if ($char === "\n" && preg_match('/\G[ \t]*\n/', $text, $match, 0, $i + 1) === 1) {
                return null;
            }
            if (($char === ']' || $char === '[') && ! $this->isEscaped($text, $i)) {
                $depth += $char === ']' ? 1 : -1;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    private function isEscaped(string $text, int $position): bool
    {
        $count = 0;
        for ($i = $position - 1; $i >= 0 && $text[$i] === '\\'; $i--) {
            $count++;
        }

        return $count % 2 === 1;
    }

    /**
     * 照 CommonMark 解析 `(` 之後的目的地與選填的標題，直到收尾的 `)`。解析不出來（括號沒配對、
     * 目的地後面接了不是標題的東西）就回傳 null，這段文字不是連結。
     *
     * 回傳的 `end` 是收尾 `)` 的下一個位置；`title` 是標題（不含包住它的引號或括號）的起點與長度，沒有標題是 null。
     *
     * @return array{url: string, offset: int, end: int, title: array{0: int, 1: int}|null}|null
     */
    private function linkDestination(string $text, int $position): ?array
    {
        $length = strlen($text);
        $position += strspn($text, " \t\n", $position);

        if ($position < $length && $text[$position] === '<') {
            $i = $position + 1;
            while ($i < $length && $text[$i] !== '>') {
                if ($text[$i] === "\n" || $text[$i] === '<') {
                    return null;
                }
                $i += $text[$i] === '\\' && $i + 1 < $length && ctype_punct($text[$i + 1]) ? 2 : 1;
            }
            if ($i >= $length) {
                return null;
            }
            $raw = substr($text, $position + 1, $i - $position - 1);
            $offset = $position + 1;
            $position = $i + 1;
        } else {
            $depth = 0;
            $i = $position;
            while ($i < $length) {
                $char = $text[$i];
                if ($char === '\\' && $i + 1 < $length && ctype_punct($text[$i + 1])) {
                    $i += 2;

                    continue;
                }
                if ($char === ' ' || $char === "\t" || $char === "\n" || ord($char) < 32) {
                    break;
                }
                if ($char === '(') {
                    $depth++;
                } elseif ($char === ')') {
                    if ($depth === 0) {
                        break;
                    }
                    $depth--;
                }
                $i++;
            }
            if ($depth !== 0) {
                return null;
            }
            $raw = substr($text, $position, $i - $position);
            $offset = $position;
            $position = $i;
        }

        $spaces = strspn($text, " \t\n", $position);
        $next = $position + $spaces;
        $title = null;

        if ($spaces > 0 && $next < $length && in_array($text[$next], ['"', "'", '('], true)) {
            $closing = $text[$next] === '(' ? ')' : $text[$next];
            for ($i = $next + 1; $i < $length && $text[$i] !== $closing; $i++) {
                if ($text[$i] === '\\') {
                    $i++;
                }
            }
            if ($i >= $length) {
                return null;
            }
            $title = [$next + 1, $i - $next - 1];
            $next = $i + 1 + strspn($text, " \t\n", $i + 1);
        }

        if ($next >= $length || $text[$next] !== ')') {
            return null;
        }

        $url = (string) preg_replace('/\\\\([!-\/:-@\[-`{-~])/', '$1', $raw);

        return ['url' => html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'offset' => $offset, 'end' => $next + 1, 'title' => $title];
    }

    /**
     * 連結的 title 照 CommonMark 還原：反斜線跳脫的標點換回標點、實體字元還原；再把空白（含換行）收成一格，
     * 去掉前後的空白。剩下空字串是 null（`""` 等於沒寫）。
     */
    private function cleanTitle(string $raw): ?string
    {
        $title = (string) preg_replace('/\\\\([!-\/:-@\[-`{-~])/', '$1', $raw);
        $title = html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));

        return $title === '' ? null : $title;
    }

    /**
     * GFM 自動連結的收尾規則：結尾的標點不算網址的一部分；`)`、`]` 只有在比開頭的多（沒有配對）時才不算。
     */
    private function trimTrailing(string $url): string
    {
        while ($url !== '') {
            $last = substr($url, -1);
            $unmatched = ($last === ')' && substr_count($url, ')') > substr_count($url, '('))
                || ($last === ']' && substr_count($url, ']') > substr_count($url, '['));

            if (! $unmatched && ! str_contains('.,:;!?*_~\'"', $last)) {
                break;
            }
            $url = substr($url, 0, -1);
        }

        return $url;
    }

    /**
     * 一個網址的去重鍵，規則跟 `extract()` 的 `key` 相同（存檔網址用裡面原網址的鍵）。
     * 拿來跟資料庫裡既有文件的 `url` 比對；不是 http(s) 網址、解析不出來是 null。
     */
    public function keyFor(string $url): ?string
    {
        return $this->normalise(trim($url))['key'] ?? null;
    }

    /**
     * @return array{url: string, key: string, archived: bool}|null 不是 http(s) 網址、沒有網域、解析不出來是 null
     */
    private function normalise(string $url): ?array
    {
        $archived = preg_match(self::ARCHIVE_PATTERN, $url, $match) === 1;
        $key = $this->key($archived ? $match[1] : $url);

        if ($key === null && $archived) {
            // 存檔網址裡的原網址解析不出來：當成一般網址
            $archived = false;
            $key = $this->key($url);
        }

        return $key === null ? null : ['url' => $url, 'key' => $key, 'archived' => $archived];
    }

    /**
     * 去重用的鍵：`網域[:port][/路徑][?查詢]`，規則見類別說明。
     */
    private function key(string $url): ?string
    {
        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }

        $host = mb_strtolower($parts['host']);
        if (str_starts_with($host, 'www.') && str_contains(substr($host, 4), '.')) {
            $host = substr($host, 4);
        }

        $key = isset($parts['user']) ? $parts['user'].(isset($parts['pass']) ? ':'.$parts['pass'] : '').'@' : '';
        $key .= $host;
        if (isset($parts['port']) && $parts['port'] !== ($scheme === 'https' ? 443 : 80)) {
            $key .= ':'.$parts['port'];
        }
        $key .= rtrim($parts['path'] ?? '', '/');

        if (isset($parts['query'])) {
            // 空的參數也拿掉：`?utm_source=x&` 拿掉 utm 之後、或網址本身結尾就是 `?`，不留一個空的 `?`
            $query = array_filter(
                explode('&', $parts['query']),
                fn (string $pair) => $pair !== '' && ! str_starts_with(strtolower($pair), 'utm_'),
            );
            if ($query !== []) {
                $key .= '?'.implode('&', $query);
            }
        }

        return $key;
    }
}
