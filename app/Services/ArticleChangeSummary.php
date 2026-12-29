<?php

namespace App\Services;

use App\Models\ArticleUnit;
use App\Models\Documentation;
use App\Models\Implementation;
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
 * 能走第二步；兩步照匯入的順序（標題那步對所有新單位跑完，才輪到雜湊那步）輪流跑到沒有新的配對。
 * 不做第三步的內容相似度，因為它需要內文，而摘要不存內文。跟匯入實際寫入的結果會有這幾處不同：
 * - 沒有 ID 的單位只改了標題（內文不變或只改一點，內文有 20 字以上時匯入靠相似度對上），摘要算成一個移除加一個新增，
 *   匯入實際會當成同一列（`changed`）。H2 改標題時，底下內容也改了的 H3 對不上父單位，一起算成移除加新增（內容沒變的 H3 靠雜湊仍對得上）。
 *   標題與內文同時大改時匯入也對不上，這時兩邊一致。
 * - 摘要多一步整份雜湊（標題與內文都不變、只換了位置或父單位）：內文少於 20 字的單位換父單位時，摘要算沒有變動，
 *   匯入會移除舊列、另建新列。
 * - 新單位的 ID 對上站上已經標成移除的列時，匯入會復原那一列；摘要不看已移除的單位，算成新增，
 *   而且它的標題可能先跟一個沒有 ID 的單位對上。
 *
 * `id_only_changed` 只指「舊單位沒有 ID、新版補上 ID，標題與內容不變」（原稿第一次補寫 `{#id}`）。
 * 換掉或拿掉 ID 的單位，匯入也是新建一列、舊的標成移除，這裡一樣算一個新增加一個移除。
 *
 * `about_*` 的比對對象是 `nomens` 裡這篇文章看過的名稱（匯入時記的，不刪列），不是來源舊版：舊版 front matter
 * 沒有存。所以新增的名稱看得出來，拿掉或調換順序的看不出來（匯入本來也不會因此刪連結），這種差異
 * 在清單上會是 `front_matter_fields` 空、`body_changed` 為 false。`nomens` 建立之前匯入、之後沒有重新匯入的文章，
 * 或當時影子寫入失敗的，沒有任何列，`about_*` 的每個名稱都會顯示成新增，即使匯入不會多建連結。
 *
 * 摘要的內容（`digest()`）跟解析結果一起依 blob SHA 快取；改了 `ArticleUnitSplitter` 的切法或 `ArticleUnitSync::unitHash()`
 * 的算法，要把 `ArticleSourceService::PARSER_VERSION` 加一，不然快取裡舊算法的雜湊會跟站上存的新雜湊對不上。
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
     * @param  list<array{row: Documentation|Implementation, title: string|null, digest: Digest|null}>  $entries  `changed`、`conflict` 的項目
     * @return array<string, array{reason: Reason, paragraphs: Paragraphs|null}> `key()` => 摘要；沒有摘要（`digest` 是 null）的項目不在裡面
     */
    public function summaries(array $entries): array
    {
        $entries = array_values(array_filter($entries, fn (array $entry) => $entry['digest'] !== null));
        if ($entries === []) {
            return [];
        }

        $articles = array_column($entries, 'row');
        $stored = $this->storedUnits($articles);
        $seen = $this->seenNames($articles);

        $summaries = [];
        foreach ($entries as $entry) {
            $key = self::key($entry['row']);
            $summaries[$key] = [
                'reason' => $this->reason($entry['title'], $entry['digest'], $entry['row'], $seen[$key] ?? []),
                'paragraphs' => $this->paragraphs($entry['digest']['units'], $stored[$key] ?? []),
            ];
        }

        return $summaries;
    }

    /** 兩種存法的文章可能有相同的 id，分得出是哪一篇的鍵。 */
    public static function key(Documentation|Implementation $article): string
    {
        return NomenRecorder::articleContext($article).':'.$article->id;
    }

    /**
     * @param  Digest  $digest
     * @param  array<string, array<string, true>>  $seen  欄位 => 這篇文章看過的名稱（正規化後）
     * @return Reason
     */
    public function reason(?string $title, array $digest, Documentation|Implementation $row, array $seen): array
    {
        $fields = [];

        if ($title !== null && $title !== $row->title) {
            $fields[] = 'title';
        }
        // 來源沒寫日期時匯入不動站上的值，所以只有來源有寫的才比
        if ($digest['creation_date'] !== null
            && ArticleSourceService::normalizedDate($digest['creation_date']) !== ArticleSourceService::normalizedDate($row->articleFields()->creation_date)) {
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
            'body_changed' => ! hash_equals($digest['body_hash'], hash('sha256', (string) $row->articleFields()->body)),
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

        // 跟匯入時一樣，只有還沒有 ID 的舊單位能走標題與雜湊這兩步；每一輪先把標題那一步對所有新單位跑完，
        // 再跑雜湊那一步，輪流跑到沒有新的配對為止（匯入的第 2、3 步也是這個順序，雜湊那步先搶會讓標題對得上的單位落空）
        do {
            $before = count($matches);
            foreach ($units as $index => $unit) {
                if (! isset($matches[$index]) && ($found = $this->matchByHeading($unit, $stored, $matches, $taken)) !== null) {
                    $matches[$index] = $found;
                    $taken[$found] = true;
                }
            }
            foreach ($units as $index => $unit) {
                if (! isset($matches[$index]) && ($found = $this->matchByHash($unit, $stored, $taken)) !== null) {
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
     * @param  list<Stored>  $stored
     * @param  array<int, int>  $matches
     * @param  array<int, true>  $taken
     */
    private function matchByHeading(array $unit, array $stored, array $matches, array $taken): ?int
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
     * @param  list<Documentation|Implementation>  $articles
     * @return array<string, list<Stored>> `key()` => 單位，照建立的先後
     */
    private function storedUnits(array $articles): array
    {
        $ids = self::idsByContext($articles);
        $byArticle = [];
        foreach (ArticleUnit::query()
            ->where(fn ($query) => $query->whereIn('article_id', $ids[Nomen::CONTEXT_DOCUMENTATION])->orWhereIn('implementation_id', $ids[Nomen::CONTEXT_IMPLEMENTATION]))
            ->whereNull('removed_at')
            ->orderBy('id')
            ->get(['id', 'article_id', 'implementation_id', 'unit_id', 'parent_id', 'heading', 'content_hash']) as $row) {
            $key = $row->implementation_id === null ? Nomen::CONTEXT_DOCUMENTATION.':'.$row->article_id : Nomen::CONTEXT_IMPLEMENTATION.':'.$row->implementation_id;
            $byArticle[$key][] = [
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
     * @param  list<Documentation|Implementation>  $articles
     * @return array<string, array<string, array<string, true>>> `key()` => 欄位 => 正規化後的名稱
     */
    private function seenNames(array $articles): array
    {
        $ids = self::idsByContext($articles);
        $fieldBySource = array_flip(self::ABOUT_SOURCES);
        $seen = [];
        foreach (Nomen::query()
            ->whereIn('source', array_keys($fieldBySource))
            ->where(function ($query) use ($ids) {
                foreach ($ids as $context => $contextIds) {
                    $query->orWhere(fn ($article) => $article->where('context_type', $context)->whereIn('context_id', $contextIds));
                }
            })
            ->get(['source', 'context_type', 'context_id', 'normalized']) as $nomen) {
            $seen[$nomen->context_type.':'.$nomen->context_id][$fieldBySource[$nomen->source]][$nomen->normalized] = true;
        }

        return $seen;
    }

    /**
     * @param  list<Documentation|Implementation>  $articles
     * @return array<string, list<int>> 出處（`NomenRecorder::articleContext()`）=> 文章的 id，兩種都有鍵
     */
    private static function idsByContext(array $articles): array
    {
        $ids = [Nomen::CONTEXT_DOCUMENTATION => [], Nomen::CONTEXT_IMPLEMENTATION => []];
        foreach ($articles as $article) {
            $ids[NomenRecorder::articleContext($article)][] = $article->id;
        }

        return $ids;
    }
}
