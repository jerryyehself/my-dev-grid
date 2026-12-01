<?php

namespace App\Services;

use App\Jobs\RefreshHomeGraphLayout;
use App\Models\Documentation;
use App\Models\DocumentationImplementationLink;
use App\Models\DocumentationTechniqueLink;
use App\Models\EntityRelation;
use App\Models\Implementation;
use App\Models\Technique;
use App\Models\TechniqueImplementationLink;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Model;

/**
 * 首頁網路圖的座標：存在快取裡，公開圖變了才重算。
 *
 * 座標只依「公開圖」排：已公開的文件、技術、設為公開的實作（都不含已軟刪除的），以及兩端都在裡面的真實邊。
 * 這份清單不看這次請求有沒有登入，所以登入與否拿到的座標一樣；不在公開圖裡的節點沒有座標。
 *
 * 快取存上一份排成功的版面與它的指紋（公開節點 id、邊的兩端、排版參數的雜湊）。每次讀都重算指紋，
 * 跟快取的不同才重新排版：資料怎麼被改的（後台、GitHub 同步、seeder、直接寫 DB）都會被發現，
 * 不用每個寫入路徑都記得通知。存檔後在回應送出之後先排一次（`refreshAfterResponse()`），
 * 讓下一個讀的人不用等，但它只是提早，不是保證。
 *
 * 排版失敗時不寫進版面的快取，沿用上一份成功的（只留現在還在公開圖裡的節點），一份都沒有就回 null。
 * 同一個指紋失敗後 `RETRY_AFTER_SECONDS` 秒內不再試：還沒裝 Graphviz 的環境每個請求都會失敗，
 * 不擋的話每次讀都多開一次程式、多記一筆 error log。公開圖一變（指紋不同）就會立刻再試。
 * 兩個請求同時重算不加鎖：同一張圖排出來的結果一樣，後寫的蓋掉先寫的沒有差別。
 */
final class HomeGraphLayoutCache
{
    /** 上一份排成功的版面：`{fingerprint, width, height, positions}`。不設期限，指紋不同時才換掉。 */
    public const CACHE_KEY = 'home_graph:layout';

    /** 最近一次排版失敗的指紋，`RETRY_AFTER_SECONDS` 秒後過期。 */
    public const FAILED_KEY = 'home_graph:layout_failed';

    public const RETRY_AFTER_SECONDS = 600;

    /**
     * 寫入時要提早重算的 model。存檔、刪除（含軟刪除）、還原都會觸發 `saved` 或 `deleted`。
     * 連結表大多經由 `belongsToMany::sync()`／`attach()` 寫入，不會觸發這些 model 的事件；
     * 那些路徑靠讀的時候比對指紋補上。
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

    /** 指紋的格式版本：公開圖或快取值的定義改了（`HomeGraphLayout` 的常數以外）就加一，讓舊快取對不上。 */
    private const FINGERPRINT_VERSION = 1;

    /**
     * 這個請求（或這次 artisan 指令）是不是已經排了回應後重算。排過就不再排：存了很多筆也只做一次，
     * 而且回應後的 job 本身會比對指紋，不需要記著「排過之後又存了幾筆」。
     */
    private bool $refreshQueued = false;

    public function __construct(
        private readonly HomeGraphLayout $layout,
        private readonly Repository $cache,
    ) {}

    /**
     * 目前的版面，必要時先重算。單位 pt，原點在左上角、y 向下。沒有任何一份排成功的版面時回 null。
     *
     * @return array{width: float, height: float, positions: array<string, array{0: float, 1: float}>}|null
     */
    public function current(): ?array
    {
        $graph = $this->publicGraph();
        $fingerprint = $this->fingerprint($graph);
        $cached = $this->cachedLayout();

        if ($cached !== null && $cached['fingerprint'] === $fingerprint) {
            return $this->withoutFingerprint($cached);
        }

        if ($this->cache->get(self::FAILED_KEY) !== $fingerprint) {
            $layout = $this->layout->layout(
                array_map(fn (string $id) => ['id' => $id, 'active' => true], $graph['nodes']),
                array_map(fn (array $pair) => ['source' => $pair[0], 'target' => $pair[1]], $graph['edges']),
            );

            if ($layout !== null) {
                $this->cache->forever(self::CACHE_KEY, ['fingerprint' => $fingerprint, ...$layout]);
                $this->cache->forget(self::FAILED_KEY);

                return $layout;
            }

            $this->cache->put(self::FAILED_KEY, $fingerprint, self::RETRY_AFTER_SECONDS);
        }

        if ($cached === null) {
            return null;
        }

        // 沿用上一份：已經不在公開圖裡的節點（取消公開、刪除）不能帶著座標出現
        $layout = $this->withoutFingerprint($cached);
        $layout['positions'] = array_intersect_key($layout['positions'], array_flip($graph['nodes']));

        return $layout;
    }

    /** 確認快取跟目前的公開圖一致，不一致就重算。給回應後的 job 與 GitHub 同步用。 */
    public function refresh(): void
    {
        $this->current();
    }

    /**
     * 在回應送出之後重算一次。同一個請求裡存了很多筆，也只排一次（見 `$refreshQueued`）。
     *
     * 用 `afterResponse()` 而不是丟進 queue：正式環境沒有 queue worker，排進 queue 的 job 不會被執行。
     * artisan 指令（seeder、GitHub 同步）結束時也會跑。
     */
    public function refreshAfterResponse(): void
    {
        if ($this->refreshQueued) {
            return;
        }
        $this->refreshQueued = true;

        RefreshHomeGraphLayout::dispatch()->afterResponse();
    }

    /**
     * 公開圖：節點 id 與無向、去重複的邊，都排序過，輸入順序不影響指紋。
     *
     * 節點的條件要跟沒登入時 `GET /api/graph` 的 `active` 節點一致：文件看 `Documentation::scopeVisibleToViewer()`
     * 沒登入的那一支，實作看 `Implementation::scopeVisibleToViewer()` 沒登入的那一支，技術沒有不公開的狀態。
     * 這裡不呼叫那兩個 scope，因為它們依這次請求有沒有登入而變。
     *
     * @return array{nodes: list<string>, edges: list<array{0: string, 1: string}>}
     */
    private function publicGraph(): array
    {
        $nodes = [];
        foreach (Documentation::query()->where('status', Documentation::STATUS_PUBLISHED)->pluck('id') as $id) {
            $nodes["documentation-{$id}"] = true;
        }
        foreach (Technique::query()->pluck('id') as $id) {
            $nodes["technique-{$id}"] = true;
        }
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

        return ['nodes' => $ids, 'edges' => array_values($edges)];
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

    /** @param  array{nodes: list<string>, edges: list<array{0: string, 1: string}>}  $graph */
    private function fingerprint(array $graph): string
    {
        return hash('sha256', json_encode([
            self::FINGERPRINT_VERSION,
            HomeGraphLayout::SEED,
            HomeGraphLayout::NODE_DIAMETER_INCH,
            $graph['nodes'],
            $graph['edges'],
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * 快取裡的版面；沒有，或形狀不對（例如換了格式的舊值）就當作沒有。
     *
     * @return array{fingerprint: string, width: float, height: float, positions: array<string, array{0: float, 1: float}>}|null
     */
    private function cachedLayout(): ?array
    {
        $cached = $this->cache->get(self::CACHE_KEY);

        $valid = is_array($cached)
            && is_string($cached['fingerprint'] ?? null)
            && is_float($cached['width'] ?? null)
            && is_float($cached['height'] ?? null)
            && is_array($cached['positions'] ?? null);

        return $valid ? $cached : null;
    }

    /**
     * @param  array{fingerprint: string, width: float, height: float, positions: array<string, array{0: float, 1: float}>}  $cached
     * @return array{width: float, height: float, positions: array<string, array{0: float, 1: float}>}
     */
    private function withoutFingerprint(array $cached): array
    {
        return ['width' => $cached['width'], 'height' => $cached['height'], 'positions' => $cached['positions']];
    }
}
