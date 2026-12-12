<?php

namespace App\Services;

use App\Models\ArticleUnit;
use App\Models\Documentation;
use App\Models\Nomen;

/**
 * 匯入清單上 `changed`、`conflict` 的項目：這次匯入會改站上的什麼。
 *
 * 來源檔只比站上舊的那一版新，沒有舊版原稿可以比，所以拿「剛下載解析好的新版」跟「站上現在的狀態」比：
 * - 變動原因（`reason()`）：標題、日期跟站上的值不同，內文雜湊不同，`about_techniques`、`about_projects`
 *   出現站上沒看過的名稱。
 * - 段落差異（`paragraphs()`）：新版切出的單位，跟 `article_units` 裡還在的單位用 `content_hash` 比。
 *
 * 新版只留一份不含內文的摘要（`digest()`，跟解析結果一起依 blob SHA 快取）：雜湊、標題、ID，沒有任何一段文字。
 * 比對用的資料全是已經下載、已經讀進資料庫的，不會多打 GitHub。清單上每個項目最後只輸出數量與標題，不輸出內文。
 *
 * 單位怎麼對上跟匯入時（`ArticleUnitSync`）的前兩步一致：先比 ID，再比父單位相同的標題，只有還沒有 ID 的舊單位
 * 能走第二步。再多一步比整份內容雜湊（標題與內文都不變，只有位置或父單位變）。不做第三步的內容相似度，
 * 因為它需要內文，而摘要不存內文：標題跟內文同時大改的單位，這裡算成一個移除加一個新增，匯入實際會把它當成同一個。
 *
 * `about_*` 的比對對象是 `nomens` 裡這篇文章看過的名稱（匯入時記的，不刪列），不是來源舊版：舊版 front matter
 * 沒有存。所以新增的名稱看得出來，拿掉或調換順序的看不出來（匯入本來也不會因此刪連結），這種差異
 * 在清單上會是 `front_matter_fields` 空、`body_changed` 為 false。
 *
 * @phpstan-type Digest array{body_hash: string, creation_date: string|null, about: array{techniques: list<string>, projects: list<string>}, units: list<array{unit_id: string|null, heading: string|null, parent_index: int|null, content_hash: string}>}
 * @phpstan-type Reason array{front_matter_fields: list<string>, body_changed: bool}
 * @phpstan-type Paragraphs array{changed: int, added: int, removed: int, id_only_changed: int, changed_titles: list<string>}
 * @phpstan-type Stored array{id: int, unit_id: string|null, parent_id: int|null, heading: string|null, content_hash: string}
 */
final class ArticleChangeSummary
{
    /** `changed_titles` 最多列幾個；超過的看 `changed` 的數量。 */
    public const MAX_CHANGED_TITLES = 20;

    /** 導言沒有標題，列在 `changed_titles` 時用的名稱。 */
    public const LEAD_TITLE = '導言';

    private const ABOUT_SOURCES = [
        'about_techniques' => Nomen::SOURCE_ABOUT_TECHNIQUES,
        'about_projects' => Nomen::SOURCE_ABOUT_PROJECTS,
    ];

    public function __construct(private readonly ArticleUnitSplitter $splitter = new ArticleUnitSplitter) {}

    /**
     * 新版原稿的摘要，放進依 blob SHA 的解析快取。不含內文。
     *
     * @param  array{body: string|null, creation_date: string|null, about: array{techniques: list<string>, projects: list<string>}}  $article  `ArticleSourceParser::parse()` 的結果（能匯入的）
     * @return Digest
     */
    public function digest(array $article): array
    {
        $body = (string) $article['body'];

        return [
            'body_hash' => hash('sha256', $body),
            'creation_date' => $article['creation_date'],
            'about' => $article['about'],
            'units' => array_map(fn (array $unit) => [
                'unit_id' => $unit['unit_id'],
                'heading' => $unit['heading'],
                'parent_index' => $unit['parent_index'],
                'content_hash' => ArticleUnitSync::unitHash($unit),
            ], $this->splitter->split($body)['units']),
        ];
    }

    /**
     * 一批項目的差異摘要。不管幾篇，只多兩次查詢（站上的段落單位、看過的名稱）。
     *
     * @param  list<array{row: Documentation, title: string|null, digest: Digest|null}>  $entries  `changed`、`conflict` 的項目
     * @return array<int, array{reason: Reason, paragraphs: Paragraphs|null}> 文章 id => 摘要；沒有摘要（`digest` 是 null）的項目不在裡面
     */
    public function summaries(array $entries): array
    {
        $entries = array_values(array_filter($entries, fn (array $entry) => $entry['digest'] !== null));
        if ($entries === []) {
            return [];
        }

        $ids = array_map(fn (array $entry) => $entry['row']->id, $entries);
        $stored = $this->storedUnits($ids);
        $seen = $this->seenNames($ids);

        $summaries = [];
        foreach ($entries as $entry) {
            $id = $entry['row']->id;
            $summaries[$id] = [
                'reason' => $this->reason($entry['title'], $entry['digest'], $entry['row'], $seen[$id] ?? []),
                'paragraphs' => $this->paragraphs($entry['digest']['units'], $stored[$id] ?? []),
            ];
        }

        return $summaries;
    }

    /**
     * @param  Digest  $digest
     * @param  array<string, array<string, true>>  $seen  欄位 => 這篇文章看過的名稱（正規化後）
     * @return Reason
     */
    public function reason(?string $title, array $digest, Documentation $row, array $seen): array
    {
        $fields = [];

        if ($title !== null && $title !== $row->title) {
            $fields[] = 'title';
        }
        // 來源沒寫日期時匯入不動站上的值，所以只有來源有寫的才比
        if ($digest['creation_date'] !== null
            && ArticleSourceService::normalizedDate($digest['creation_date']) !== ArticleSourceService::normalizedDate($row->creation_date)) {
            $fields[] = 'creation_date';
        }
        foreach (['about_techniques' => $digest['about']['techniques'], 'about_projects' => $digest['about']['projects']] as $field => $names) {
            foreach ($names as $name) {
                if (! isset(($seen[$field] ?? [])[NomenResolver::normalize($name)])) {
                    $fields[] = $field;

                    break;
                }
            }
        }

        return [
            'front_matter_fields' => $fields,
            'body_changed' => ! hash_equals($digest['body_hash'], hash('sha256', (string) $row->body)),
        ];
    }

    /**
     * 新版的單位跟站上還在的單位比。站上沒有任何單位時（這篇還沒切過）回 null，不把整篇都算成新增。
     *
     * `changed` 是內容雜湊不同的單位；`id_only_changed` 是雜湊相同、只有 `{#id}` 不同（例如原稿第一次補寫 ID）；
     * `added`、`removed` 是對不上的新單位、舊單位。四個互不重疊。
     *
     * @param  list<array{unit_id: string|null, heading: string|null, parent_index: int|null, content_hash: string}>  $units  新版的單位，照原稿順序
     * @param  list<Stored>  $stored  站上還在的單位
     * @return Paragraphs|null
     */
    public function paragraphs(array $units, array $stored): ?array
    {
        if ($stored === []) {
            return null;
        }

        $matches = $this->match($units, $stored);

        $changed = $idOnly = 0;
        $titles = [];
        foreach ($matches as $index => $storedIndex) {
            if ($units[$index]['content_hash'] !== $stored[$storedIndex]['content_hash']) {
                $changed++;
                $titles[] = $units[$index]['heading'] ?? self::LEAD_TITLE;
            } elseif ($units[$index]['unit_id'] !== $stored[$storedIndex]['unit_id']) {
                $idOnly++;
            }
        }

        return [
            'changed' => $changed,
            'added' => count($units) - count($matches),
            'removed' => count($stored) - count($matches),
            'id_only_changed' => $idOnly,
            'changed_titles' => array_slice($titles, 0, self::MAX_CHANGED_TITLES),
        ];
    }

    /**
     * @param  list<array{unit_id: string|null, heading: string|null, parent_index: int|null, content_hash: string}>  $units
     * @param  list<Stored>  $stored
     * @return array<int, int> 新單位的位置 => 對上的舊單位的位置（照新單位的順序）
     */
    private function match(array $units, array $stored): array
    {
        $matches = [];
        $taken = [];

        $byUnitId = [];
        foreach ($stored as $storedIndex => $row) {
            if ($row['unit_id'] !== null) {
                $byUnitId[$row['unit_id']] = $storedIndex;
            }
        }
        foreach ($units as $index => $unit) {
            if ($unit['unit_id'] !== null && isset($byUnitId[$unit['unit_id']])) {
                $matches[$index] = $byUnitId[$unit['unit_id']];
                $taken[$byUnitId[$unit['unit_id']]] = true;
            }
        }

        // 跟匯入時一樣，只有還沒有 ID 的舊單位能走標題與雜湊這兩步
        do {
            $before = count($matches);
            foreach ($units as $index => $unit) {
                if (isset($matches[$index])) {
                    continue;
                }
                $found = $this->matchByHeading($unit, $units, $stored, $matches, $taken) ?? $this->matchByHash($unit, $stored, $taken);
                if ($found !== null) {
                    $matches[$index] = $found;
                    $taken[$found] = true;
                }
            }
        } while (count($matches) > $before);

        ksort($matches);

        return $matches;
    }

    /**
     * 父單位相同（都沒有，或父單位已經對上同一個）、正規化後的標題相同。父單位還沒對上就先跳過。
     *
     * @param  array{heading: string|null, parent_index: int|null}  $unit
     * @param  list<array{parent_index: int|null}>  $units
     * @param  list<Stored>  $stored
     * @param  array<int, int>  $matches
     * @param  array<int, true>  $taken
     */
    private function matchByHeading(array $unit, array $units, array $stored, array $matches, array $taken): ?int
    {
        if ($unit['heading'] === null) {
            return null;
        }
        if ($unit['parent_index'] === null) {
            $parentId = null;
        } elseif (isset($matches[$unit['parent_index']])) {
            $parentId = $stored[$matches[$unit['parent_index']]]['id'];
        } else {
            return null;
        }

        $heading = ArticleUnitSync::normalizeHeading($unit['heading']);
        foreach ($stored as $storedIndex => $row) {
            if (! isset($taken[$storedIndex]) && $row['unit_id'] === null && $row['parent_id'] === $parentId
                && ArticleUnitSync::normalizeHeading($row['heading']) === $heading) {
                return $storedIndex;
            }
        }

        return null;
    }

    /**
     * 標題與內容都沒變（雜湊相同）的單位，不管在哪一層。
     *
     * @param  array{content_hash: string}  $unit
     * @param  list<Stored>  $stored
     * @param  array<int, true>  $taken
     */
    private function matchByHash(array $unit, array $stored, array $taken): ?int
    {
        foreach ($stored as $storedIndex => $row) {
            if (! isset($taken[$storedIndex]) && $row['unit_id'] === null && $row['content_hash'] === $unit['content_hash']) {
                return $storedIndex;
            }
        }

        return null;
    }

    /**
     * 站上還在的單位（沒有 `removed_at`），只取比對要用的欄位，不讀內文。
     *
     * @param  list<int>  $articleIds
     * @return array<int, list<Stored>> 文章 id => 單位，照建立的先後
     */
    private function storedUnits(array $articleIds): array
    {
        $byArticle = [];
        foreach (ArticleUnit::query()
            ->whereIn('article_id', $articleIds)
            ->whereNull('removed_at')
            ->orderBy('id')
            ->get(['id', 'article_id', 'unit_id', 'parent_id', 'heading', 'content_hash']) as $row) {
            $byArticle[$row->article_id][] = [
                'id' => $row->id,
                'unit_id' => $row->unit_id,
                'parent_id' => $row->parent_id,
                'heading' => $row->heading,
                'content_hash' => $row->content_hash,
            ];
        }

        return $byArticle;
    }

    /**
     * 每篇文章的 `about_*` 看過哪些名稱（`nomens` 裡的 `normalized`）。
     *
     * @param  list<int>  $articleIds
     * @return array<int, array<string, array<string, true>>> 文章 id => 欄位 => 正規化後的名稱
     */
    private function seenNames(array $articleIds): array
    {
        $fieldBySource = array_flip(self::ABOUT_SOURCES);
        $seen = [];
        foreach (Nomen::query()
            ->whereIn('source', array_keys($fieldBySource))
            ->where('context_type', Nomen::CONTEXT_DOCUMENTATION)
            ->whereIn('context_id', $articleIds)
            ->get(['source', 'context_id', 'normalized']) as $nomen) {
            $seen[(int) $nomen->context_id][$fieldBySource[$nomen->source]][$nomen->normalized] = true;
        }

        return $seen;
    }
}
