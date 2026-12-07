<?php

namespace App\Services;

use App\Models\Documentation;
use App\Models\DocumentationImplementationLink;
use App\Models\DocumentationTechniqueLink;
use App\Models\EntityRelation;
use App\Models\Implementation;
use App\Models\Scope;
use App\Models\Technique;
use App\Models\TechniqueImplementationLink;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Model;

/**
 * 首頁網路圖的座標：存在快取裡，公開圖變了才重算。
 *
 * 座標只依「公開圖」排：已公開的文件、技術、設為公開的實作（都不含已軟刪除的），以及兩端都在裡面的真實邊。
 * 文章引用的外部來源（引文流程建的文件，`citation_key` 有值）不排：它們在 `GET /api/graph` 照常是節點，
 * 但沒有座標，也不算進任何一圈；站上自己的文章、同步建的官方文件站與後台手建的文件（`citation_key` 是 NULL）照排。
 * 這份清單不看這次請求有沒有登入，所以登入與否拿到的座標一樣；不在公開圖裡的節點沒有座標。
 *
 * 快取存上一份排好的版面與它的指紋（公開節點 id、邊的兩端、排版版本與參數的雜湊）。每次讀都重算指紋，
 * 跟快取的不同才重新排版：資料怎麼被改的（後台、GitHub 同步、seeder、直接寫 DB）都會被發現，
 * 不用每個寫入路徑都記得通知。另外兩個時機是提早算好，讓下一個讀的人不用等：
 * 後台的寫入請求在送出回應前重算一次（`startRequest()`／`markChanged()`／`finishRequest()`），
 * GitHub 同步指令結束時重算一次（`refresh()`）。
 *
 * 寫入請求的重算刻意在送出回應之前做，不用 `afterResponse()` 或 `defer()`：Cloud Run 預設只在處理請求時
 * 給 CPU，回應送出後的工作可能停在半路。代價是存檔的請求多花一次排版的時間。
 *
 * 兩個請求同時重算不加鎖：同一張圖排出來的結果一樣，後寫的蓋掉先寫的沒有差別。
 */
final class HomeGraphLayoutCache
{
    /** 上一份排好的版面：`{fingerprint, width, height, center, rings, positions}`。不設期限，指紋不同時才換掉。 */
    public const CACHE_KEY = 'home_graph:layout';

    /**
     * 寫入請求裡存檔或刪除時，要在送出回應前重算的 model。存檔、刪除（含軟刪除）、還原都會觸發 `saved` 或 `deleted`。
     * 連結表大多經由 `belongsToMany::sync()`／`attach()` 寫入，不會觸發這些 model 的事件；同一個請求裡通常
     * 也存了文件、技術或實作本身，沒有的話就靠讀的時候比對指紋補上。
     *
     * @var list<class-string<Model>>
     */
    public const WATCHED_MODELS = [
        Documentation::class,
        Technique::class,
        Implementation::class,
        DocumentationTechniqueLink::class,
        DocumentationImplementationLink::class,
        TechniqueImplementationLink::class,
        EntityRelation::class,
    ];

    /** 這個請求裡有沒有存過或刪過 `WATCHED_MODELS`。存了很多筆也只在最後重算一次。 */
    private bool $changed = false;

    public function __construct(
        private readonly HomeGraphLayout $layout,
        private readonly Repository $cache,
    ) {}

    /**
     * 目前的版面，必要時先重算。單位 pt，原點在左上角、y 向下，形狀見 `HomeGraphLayout::layout()`。
     *
     * @return array{width: float, height: float, center: array{x: float, y: float}, rings: list<array{key: string, r: float}>, positions: array<string, array{0: float, 1: float}>}
     */
    public function current(): array
    {
        $graph = $this->publicGraph();
        $fingerprint = $this->fingerprint($graph);
        $cached = $this->cachedLayout();

        if ($cached !== null && $cached['fingerprint'] === $fingerprint) {
            return $this->withoutFingerprint($cached);
        }

        $layout = $this->layout->layout(
            array_map(fn (string $id) => ['id' => $id, 'active' => true, 'subtype' => $graph['subtypes'][$id] ?? null], $graph['nodes']),
            array_map(fn (array $pair) => ['source' => $pair[0], 'target' => $pair[1]], $graph['edges']),
        );

        $this->cache->forever(self::CACHE_KEY, ['fingerprint' => $fingerprint, ...$layout]);

        return $layout;
    }

    /** 確認快取跟目前的公開圖一致，不一致就重算。給 GitHub 同步指令與寫入請求的結尾用。 */
    public function refresh(): void
    {
        $this->current();
    }

    /**
     * 開始處理一個 HTTP 請求（路由對到時呼叫）。之前記下的變動不算：那些是請求以外的寫入（測試準備資料、
     * 同一個程序裡先跑的指令），由讀的時候比對指紋處理，不該算到這個請求頭上。
     */
    public function startRequest(): void
    {
        $this->changed = false;
    }

    /** 圖的資料存檔或刪除了。 */
    public function markChanged(): void
    {
        $this->changed = true;
    }

    /** 請求處理完、回應還沒送出時呼叫：這個請求改過圖的資料，就在這裡重算一次。 */
    public function finishRequest(): void
    {
        $changed = $this->changed;
        $this->changed = false;

        if ($changed) {
            $this->refresh();
        }
    }

    /**
     * 公開圖：節點 id 與無向、去重複的邊，都排序過，輸入順序不影響指紋。
     *
     * 節點的條件是沒登入時 `GET /api/graph` 的 `active` 節點，再扣掉引文流程建的文件：文件看
     * `Documentation::scopeVisibleToViewer()` 沒登入的那一支，實作看 `Implementation::scopeVisibleToViewer()`
     * 沒登入的那一支，技術沒有不公開的狀態。
     * 這裡不呼叫那兩個 scope，因為它們依這次請求有沒有登入而變。
     *
     * `subtypes` 是技術節點所屬分類的名稱（跟 `GET /api/graph` 的 `subtype` 一樣，分類已軟刪除就沒有），
     * 分圈要用，所以也進指紋：技術換了分類，圈可能跟著變。
     *
     * @return array{nodes: list<string>, edges: list<array{0: string, 1: string}>, subtypes: array<string, string>}
     */
    private function publicGraph(): array
    {
        $nodes = [];
        foreach (Documentation::query()->where('status', Documentation::STATUS_PUBLISHED)->whereNull('citation_key')->pluck('id') as $id) {
            $nodes["documentation-{$id}"] = true;
        }
        $scopeNames = Scope::query()->pluck('name', 'id');
        $subtypes = [];
        foreach (Technique::query()->pluck('type', 'id') as $id => $scopeId) {
            $nodes["technique-{$id}"] = true;
            if (isset($scopeNames[$scopeId])) {
                $subtypes["technique-{$id}"] = (string) $scopeNames[$scopeId];
            }
        }
        ksort($subtypes, SORT_STRING);
        foreach (Implementation::query()->where('is_visible', true)->pluck('id') as $id) {
            $nodes["implementation-{$id}"] = true;
        }

        $edges = [];
        foreach ($this->rawEdges() as [$source, $target]) {
            if (! isset($nodes[$source], $nodes[$target])) {
                continue;
            }
            $pair = strcmp($source, $target) <= 0 ? [$source, $target] : [$target, $source];
            $edges[$pair[0]."\0".$pair[1]] = $pair;
        }
        ksort($edges, SORT_STRING);

        $ids = array_map('strval', array_keys($nodes));
        sort($ids, SORT_STRING);

        return ['nodes' => $ids, 'edges' => array_values($edges), 'subtypes' => $subtypes];
    }

    /**
     * 三張連結表與 entity_relations 的每一列，轉成節點 id 的兩端。來源跟 `GraphController` 組邊的一樣，
     * 只是不載入述詞：排版只看兩端。
     *
     * @return iterable<array{0: string, 1: string}>
     */
    private function rawEdges(): iterable
    {
        $pivots = [
            [DocumentationTechniqueLink::class, 'documentation_id', 'documentation', 'technique_id', 'technique'],
            [DocumentationImplementationLink::class, 'documentation_id', 'documentation', 'implementation_id', 'implementation'],
            [TechniqueImplementationLink::class, 'technique_id', 'technique', 'implementation_id', 'implementation'],
        ];
        foreach ($pivots as [$model, $sourceColumn, $sourceType, $targetColumn, $targetType]) {
            foreach ($model::query()->toBase()->get([$sourceColumn, $targetColumn]) as $row) {
                yield ["{$sourceType}-{$row->$sourceColumn}", "{$targetType}-{$row->$targetColumn}"];
            }
        }

        foreach (EntityRelation::query()->toBase()->get(['entity_type', 'subject_id', 'object_id']) as $row) {
            yield ["{$row->entity_type}-{$row->subject_id}", "{$row->entity_type}-{$row->object_id}"];
        }
    }

    /** @param  array{nodes: list<string>, edges: list<array{0: string, 1: string}>, subtypes: array<string, string>}  $graph */
    private function fingerprint(array $graph): string
    {
        return hash('sha256', json_encode([
            HomeGraphLayout::parameters(),
            $graph['nodes'],
            $graph['edges'],
            $graph['subtypes'],
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * 快取裡的版面；沒有，或形狀不對（例如換了格式的舊值）就當作沒有。
     *
     * @return array{fingerprint: string, width: float, height: float, center: array{x: float, y: float}, rings: list<array{key: string, r: float}>, positions: array<string, array{0: float, 1: float}>}|null
     */
    private function cachedLayout(): ?array
    {
        $cached = $this->cache->get(self::CACHE_KEY);

        $valid = is_array($cached)
            && is_string($cached['fingerprint'] ?? null)
            && is_float($cached['width'] ?? null)
            && is_float($cached['height'] ?? null)
            && is_array($cached['center'] ?? null)
            && is_array($cached['rings'] ?? null)
            && is_array($cached['positions'] ?? null);

        return $valid ? $cached : null;
    }

    /**
     * @param  array{fingerprint: string, width: float, height: float, center: array{x: float, y: float}, rings: list<array{key: string, r: float}>, positions: array<string, array{0: float, 1: float}>}  $cached
     * @return array{width: float, height: float, center: array{x: float, y: float}, rings: list<array{key: string, r: float}>, positions: array<string, array{0: float, 1: float}>}
     */
    private function withoutFingerprint(array $cached): array
    {
        return [
            'width' => $cached['width'],
            'height' => $cached['height'],
            'center' => $cached['center'],
            'rings' => $cached['rings'],
            'positions' => $cached['positions'],
        ];
    }
}
