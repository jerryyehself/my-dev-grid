<?php

namespace App\Services;

/**
 * 把首頁要畫的公開圖排成三圈同心圓，回傳座標。純 PHP 計算，不呼叫外部程式。
 *
 * 輸入是 `GET /api/graph` 的 `nodes`／`edges` 形狀（`GraphController::index()` 組出來的陣列），
 * 可見性的規則不在這裡重寫，只沿用 controller 已經算好的結果：沒登入時，那份回應已經沒有
 * 不公開的實作與已軟刪除的列。呼叫端要傳「沒登入看到的那一份」：登入後的回應多了不公開的實作，
 * 節點上沒有欄位能分辨，這裡擋不掉。未公開的文件節點照常在回應裡（`active` 為 false），
 * 這裡濾掉它們與連到它們的邊。
 *
 * 三圈由內到外是 `hub`、`middle`、`outer`，節點放哪一圈只看「直接關係有幾條」，不看節點是什麼：
 * 關係數是排版實際用到的邊（公開節點之間、同一對節點只算一條、不含連到自己的）上，跟這個節點相連的
 * 另一端有幾個。節點依關係數由多到少排，切成三組，每組的目標人數是總數的三分之一：關係最多的一組是
 * `hub`，其次是 `middle`，最少的是 `outer`。沒有固定的關係數門檻，門檻跟著資料走。
 * 關係數相同的節點一定在同一圈，所以切點只能落在關係數改變的地方，兩個切點要選讓三圈人數離三分之一
 * 的差距最平均（由最遠的一圈比起，見 `cutPoints()`）；完全一樣時選 `hub` 較小的，再一樣選 `middle` 較小的。
 * 關係最多的一組一定在 `hub`，最少的一組一定在 `outer`：關係數全部一樣時只有 `hub` 一圈，
 * 只有兩種時 `middle` 留空，三種以上時三圈都有節點。
 * 沒有節點的圈不排，剩下的圈照順序由內往外用起始半徑。圈不代表節點種類，種類由前端用節點顏色分辨。
 *
 * 每一圈的節點在角度上等距，第 0 格在正上方。有節點的圈由內數來的第二圈（三圈都在時是 `middle`）再多轉
 * 它自己的半格；這只是把那一圈的格位錯開，不保證不同圈的節點不會落在同一條半徑上：
 * 第一圈與第三圈從來沒有互相錯開，格數是奇數的圈會有一格在正下方，所以節點數剛好湊上時，
 * 不同圈的節點仍可能同角度。邊穿過別的節點中心也不算交叉（見 `segmentsCross()`）。
 * 圈內的順序用圓周重心法排：每個節點的重心是「所有鄰居的方向向量相加後的方向」，
 * 依重心的角度排序，再把整圈轉到重心與格位角度差最小的位置，跑 `ROUNDS` 輪，保留邊交叉最少的一輪
 * （起點的排序也算一輪，所以結果不會比一開始的排序差）；最後對每一圈的相鄰格位做互換，換了能減少交叉就換，
 * 直到沒有互換能再減少，或跑滿 `MAX_SWAP_PASSES` 輪。邊是節點中心到中心的直線，由前端畫，這裡只算交叉數。
 * 互換時只重算連到被換的兩個節點的邊，所以每輪的成本跟「節點數 × 這些邊數 × 總邊數」成正比，不是總邊數的平方乘節點數。
 *
 * 排版只用真實的邊，不加推導邊；節點不帶標題，所以改標題不會讓整張圖動。節點與邊先排序、平手時用 id 決勝，
 * 所以同一張圖每次的結果一樣，跟輸入順序無關。
 */
final class HomeGraphLayout
{
    /**
     * 排版方式的版本。演算法、分圈的規則或換算改了就加一：
     * `HomeGraphLayoutCache` 把它放進指紋，舊的座標才會被換掉，不用等圖的資料變動。
     * 下面的尺寸常數也在指紋裡（見 `parameters()`），改它們不用另外加這個。
     */
    public const LAYOUT_VERSION = 5;

    /** 由內到外的三圈的名稱，也是 `layout()` 回傳的 `rings[].key`。分圈的規則見類別的說明。 */
    public const RING_KEYS = ['hub', 'middle', 'outer'];

    /** 會排版的節點種類。節點 id 的開頭（`technique-12` 的 `technique`）就是種類，不是這三種的不排。 */
    public const NODE_TYPES = ['implementation', 'technique', 'documentation'];

    /** 三圈的起始半徑，單位 pt，由內到外。節點多到擠不下時會放大，見 `radii()`。 */
    public const BASE_RADII = [110.0, 300.0, 470.0];

    /** 節點圓的直徑，單位 pt（0.4 inch）。前端畫的節點大小要跟它一致。 */
    public const NODE_DIAMETER = 28.8;

    /** 同一圈相鄰兩個節點的中心距離下限：節點直徑加上放標籤的空間。 */
    public const MIN_NODE_PITCH = 60.0;

    /** 相鄰兩圈的半徑差下限。 */
    public const MIN_RING_GAP = 100.0;

    /** 最外圈到外框的距離：節點半徑加上最外圈標籤的空間。 */
    public const PADDING = 44.0;

    /** 圓周重心法跑幾輪。 */
    public const ROUNDS = 20;

    /** 多轉半格的那一圈，是由內數來第幾圈（從 0 算）。空的圈被略過後，是剩下的圈裡的第幾圈。 */
    public const OFFSET_RING_INDEX = 1;

    /**
     * 相鄰互換最多跑幾輪（每輪走過每一圈的每一對相鄰格位）。每次保留的互換都讓交叉數嚴格變少，所以不設上限
     * 也會停，但輪數沒有好的上界；上限讓最壞情況的時間有界（php-fpm 超過 `max_execution_time` 是擋不住的致命錯誤）。
     * 跑滿上限時留下的是當時的排法，仍然不比互換前差。
     */
    public const MAX_SWAP_PASSES = 10;

    /** 兩條線的方向判斷小於這個值就當作共線，不算交叉。 */
    private const EPSILON = 1e-7;

    /** 最近一次 `layout()` 的相鄰互換跑了幾輪（含最後一輪沒有改善的）。給測試確認沒有碰到上限用。 */
    private int $swapPasses = 0;

    /**
     * 影響座標的所有參數，給 `HomeGraphLayoutCache` 算指紋用：任何一個改了，快取的座標就要重算。
     *
     * @return list<mixed>
     */
    public static function parameters(): array
    {
        return [
            self::LAYOUT_VERSION,
            self::RING_KEYS,
            self::NODE_TYPES,
            self::BASE_RADII,
            self::NODE_DIAMETER,
            self::MIN_NODE_PITCH,
            self::MIN_RING_GAP,
            self::PADDING,
            self::ROUNDS,
            self::OFFSET_RING_INDEX,
            self::MAX_SWAP_PASSES,
            self::EPSILON,
        ];
    }

    /** 最近一次 `layout()` 的相鄰互換跑了幾輪，最多 `MAX_SWAP_PASSES`。 */
    public function swapPasses(): int
    {
        return $this->swapPasses;
    }

    /**
     * 排出每個公開節點的座標。單位 pt，原點在左上角、y 向下，`width`／`height` 是外框大小，
     * `center` 是圓心，`rings` 是有節點的圈由內到外的名稱（`hub`、`middle`、`outer`）與半徑（沒有節點的圈不列）。
     * 沒有任何公開節點時，外框是 0×0、`rings` 是空的。
     *
     * @param  iterable<array<string, mixed>>  $nodes  `GET /api/graph` 的節點，用到 `id`、`active`
     * @param  iterable<array<string, mixed>>  $edges  `GET /api/graph` 的邊，用到 `source`、`target`
     * @return array{width: float, height: float, center: array{x: float, y: float}, rings: list<array{key: string, r: float}>, positions: array<string, array{0: float, 1: float}>}
     */
    public function layout(iterable $nodes, iterable $edges): array
    {
        $this->swapPasses = 0;
        $public = $this->publicNodes($nodes);

        if ($public === []) {
            return ['width' => 0.0, 'height' => 0.0, 'center' => ['x' => 0.0, 'y' => 0.0], 'rings' => [], 'positions' => []];
        }

        $pairs = $this->publicEdges($public, $edges);
        $rings = $this->rings($public, $pairs);
        $counts = array_map(fn (array $ring) => count($ring['ids']), $rings);
        $radii = $this->radii($counts);
        $slots = $this->slotAngles($counts);

        $order = $this->optimise(array_column($rings, 'ids'), $pairs, $radii, $slots);

        $half = end($radii) + self::PADDING;
        $positions = [];
        foreach ($this->coordinates($order, $radii, $slots) as $id => [$x, $y]) {
            $positions[$id] = [round($half + $x, 2), round($half + $y, 2)];
        }

        return [
            'width' => round(2 * $half, 2),
            'height' => round(2 * $half, 2),
            'center' => ['x' => round($half, 2), 'y' => round($half, 2)],
            'rings' => array_map(fn (array $ring, float $r) => ['key' => $ring['key'], 'r' => round($r, 2)], $rings, $radii),
            'positions' => $positions,
        ];
    }

    /**
     * 要排的節點 id。只留已公開的（`active` 是 true），沒有這個欄位也當作不公開；
     * id 的開頭不是 `NODE_TYPES` 之一的也不排。同一個 id 重複出現只留一個。
     *
     * @param  iterable<array<string, mixed>>  $nodes
     * @return list<string>
     */
    private function publicNodes(iterable $nodes): array
    {
        $public = [];
        foreach ($nodes as $node) {
            $id = $node['id'] ?? null;
            if (($node['active'] ?? false) !== true || ! is_string($id)) {
                continue;
            }
            $type = strstr($id, '-', true);
            if ($type !== false && in_array($type, self::NODE_TYPES, true)) {
                $public[$id] = true;
            }
        }

        return array_map('strval', array_keys($public));
    }

    /**
     * 有節點的圈，由內到外（`RING_KEYS` 的順序，沒有節點的圈略過）。每圈的 id 先排序（數字照大小），
     * 輸入順序不影響結果。依關係數分三圈的規則見類別的說明。
     *
     * @param  list<string>  $ids  公開節點的 id
     * @param  list<array{0: string, 1: string}>  $pairs  `publicEdges()` 的結果，同一對節點只有一條
     * @return list<array{key: string, ids: list<string>}>
     */
    private function rings(array $ids, array $pairs): array
    {
        $degree = [];
        foreach ($pairs as [$a, $b]) {
            $degree[$a] = ($degree[$a] ?? 0) + 1;
            $degree[$b] = ($degree[$b] ?? 0) + 1;
        }

        // 關係數 => 節點 id；由關係數多的組排到少的組
        $groups = [];
        foreach ($ids as $id) {
            $groups[$degree[$id] ?? 0][] = $id;
        }
        krsort($groups, SORT_NUMERIC);
        $groups = array_values($groups);

        [$hubEnd, $middleEnd] = $this->cutPoints(array_map('count', $groups));
        $byKey = [
            'hub' => array_merge([], ...array_slice($groups, 0, $hubEnd)),
            'middle' => array_merge([], ...array_slice($groups, $hubEnd, $middleEnd - $hubEnd)),
            'outer' => array_merge([], ...array_slice($groups, $middleEnd)),
        ];

        $rings = [];
        foreach ($byKey as $key => $members) {
            if ($members === []) {
                continue;
            }
            sort($members, SORT_NATURAL);
            $rings[] = ['key' => $key, 'ids' => $members];
        }

        return $rings;
    }

    /**
     * 兩個切點：把由多到少排好的關係數分組切成三段（`hub`、`middle`、`outer`）。回傳 `[hub 的組數, hub 加 middle 的組數]`，
     * 也就是 `hub` 是前 `$hubEnd` 組、`middle` 是接著到 `$middleEnd` 為止、`outer` 是其餘。
     * 關係最多的一組一定在 `hub`，關係最少的一組（有兩組以上時）一定在 `outer`，有三組以上時 `middle` 也不空；
     * 這些限制寫在迴圈的範圍裡。所以只有一組時全部在 `hub`，只有兩組時高的在 `hub`、低的在 `outer`，只有這兩種情況 `middle` 是空的。
     *
     * 目標是三圈各佔 n/3 人（n 是總數）。每一種切法算三圈人數離 n/3 的差距，由大到小排好，
     * 逐項比較（先比最遠的那一圈，一樣再比第二遠的，再比第三），取最小的：不只讓最遠的一圈盡量近，
     * 被迫很大的那一圈（例如關係數最少的一大組）決定了最大差距時，其餘兩圈仍盡量平均。
     * 完全一樣時，`hub` 人數少的優先，再一樣 `middle` 人數少的優先，所以結果是唯一的。
     *
     * 比較時差距乘三（`|3·人數 - n|`），不用除法，沒有浮點誤差。
     *
     * @param  list<int>  $sizes  每一組的人數，由關係數多的組排到少的組
     * @return array{0: int, 1: int}
     */
    private function cutPoints(array $sizes): array
    {
        $total = array_sum($sizes);
        $prefix = [0];
        foreach ($sizes as $size) {
            $prefix[] = end($prefix) + $size;
        }

        $groups = count($sizes);
        // hubEnd：hub 至少一組；有三組以上時要留給 middle 與 outer 各至少一組
        $lastHubEnd = $groups >= 3 ? $groups - 2 : 1;
        // middleEnd：有兩組以上時 outer 至少一組；有三組以上時 middle 至少一組
        $lastMiddleEnd = $groups >= 2 ? $groups - 1 : $groups;

        $best = null;
        $bestScore = [PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX];
        for ($i = 1; $i <= $lastHubEnd; $i++) {
            for ($j = $groups >= 3 ? $i + 1 : $i; $j <= $lastMiddleEnd; $j++) {
                $score = [
                    abs(3 * $prefix[$i] - $total),
                    abs(3 * ($prefix[$j] - $prefix[$i]) - $total),
                    abs(3 * ($total - $prefix[$j]) - $total),
                ];
                rsort($score);
                // i、j 由小到大試，只有嚴格更好才換（同長度的整數陣列用 < 就是逐項比），
                // 所以完全一樣時留下 hub 較小、再來 middle 較小的
                if ($score < $bestScore) {
                    $bestScore = $score;
                    $best = [$i, $j];
                }
            }
        }

        return $best ?? [0, 0];
    }

    /**
     * 兩端都在公開節點裡的邊。邊沒有方向、重複的合成一條，連到自己的略過（沒有線可畫），排序後回傳。
     *
     * @param  list<string>  $ids
     * @param  iterable<array<string, mixed>>  $edges
     * @return list<array{0: string, 1: string}>
     */
    private function publicEdges(array $ids, iterable $edges): array
    {
        $public = array_flip($ids);
        $pairs = [];
        foreach ($edges as $edge) {
            $source = $edge['source'] ?? null;
            $target = $edge['target'] ?? null;
            if (! is_string($source) || ! is_string($target) || $source === $target || ! isset($public[$source], $public[$target])) {
                continue;
            }
            $pair = strcmp($source, $target) <= 0 ? [$source, $target] : [$target, $source];
            $pairs[$pair[0]."\0".$pair[1]] = $pair;
        }
        ksort($pairs, SORT_STRING);

        return array_values($pairs);
    }

    /**
     * 每一圈的半徑，由內到外。取起始半徑、「同一圈相鄰節點的弦長不小於 `MIN_NODE_PITCH`」需要的半徑、
     * 「跟內一圈至少差 `MIN_RING_GAP`」需要的半徑，三者最大的那一個。
     * 弦長是 2·r·sin(π/n)，所以 r ≥ MIN_NODE_PITCH / (2·sin(π/n))；一圈只有一個節點時沒有鄰居，不受這條限制。
     *
     * @param  list<int>  $counts  每圈的節點數
     * @return list<float>
     */
    private function radii(array $counts): array
    {
        $radii = [];
        foreach ($counts as $k => $n) {
            $r = self::BASE_RADII[$k];
            if ($n > 1) {
                $r = max($r, self::MIN_NODE_PITCH / (2 * sin(M_PI / $n)));
            }
            if ($k > 0) {
                $r = max($r, $radii[$k - 1] + self::MIN_RING_GAP);
            }
            $radii[] = $r;
        }

        return $radii;
    }

    /**
     * 每一圈每個格位的角度（弧度，0 在右邊、順時針增加，因為 y 向下）：第 0 格在正上方，格與格等距，
     * `OFFSET_RING_INDEX` 那一圈再轉半格。
     *
     * @param  list<int>  $counts
     * @return list<list<float>>
     */
    private function slotAngles(array $counts): array
    {
        $slots = [];
        foreach ($counts as $k => $n) {
            $step = 2 * M_PI / $n;
            $start = -M_PI / 2 + ($k === self::OFFSET_RING_INDEX ? $step / 2 : 0.0);
            $slots[$k] = array_map(fn (int $i) => $start + $i * $step, range(0, $n - 1));
        }

        return $slots;
    }

    /**
     * 決定每一圈的節點順序（第 i 個 id 放在第 i 格）。
     *
     * @param  list<list<string>>  $order  每圈的 id，起點的排序
     * @param  list<array{0: string, 1: string}>  $pairs
     * @param  list<float>  $radii
     * @param  list<list<float>>  $slots
     * @return list<list<string>>
     */
    private function optimise(array $order, array $pairs, array $radii, array $slots): array
    {
        $neighbours = [];
        foreach ($pairs as [$a, $b]) {
            $neighbours[$a][] = $b;
            $neighbours[$b][] = $a;
        }

        $best = $order;
        $bestCrossings = $this->crossings($pairs, $this->coordinates($order, $radii, $slots));

        for ($round = 0; $round < self::ROUNDS; $round++) {
            $before = $order;
            foreach (array_keys($order) as $k) {
                // 一圈一圈換，後面的圈用前面已經換好的位置算重心
                $order[$k] = $this->reorderRing($k, $order, $neighbours, $slots);
            }

            if ($order === $before) {
                break; // 沒有任何變動，再跑下去結果也一樣
            }

            $crossings = $this->crossings($pairs, $this->coordinates($order, $radii, $slots));
            if ($crossings < $bestCrossings) {
                $best = $order;
                $bestCrossings = $crossings;
            }
        }

        return $this->swapNeighbours($best, $pairs, $radii, $slots);
    }

    /**
     * 第 `$k` 圈依鄰居的圓周重心重排：先依重心的角度排序，再轉到「每個節點跟它重心的角度差總和」最小的位置
     * （一樣小就取轉得少的）。沒有鄰居、或鄰居的方向剛好互相抵銷的節點，用它目前格位的角度當重心。
     *
     * @param  list<list<string>>  $order
     * @param  array<string, list<string>>  $neighbours
     * @param  list<list<float>>  $slots
     * @return list<string>
     */
    private function reorderRing(int $k, array $order, array $neighbours, array $slots): array
    {
        $angles = $this->angles($order, $slots);
        $n = count($order[$k]);

        $barycentres = [];
        foreach ($order[$k] as $slot => $id) {
            $x = 0.0;
            $y = 0.0;
            foreach ($neighbours[$id] ?? [] as $neighbour) {
                $x += cos($angles[$neighbour]);
                $y += sin($angles[$neighbour]);
            }
            $barycentres[$id] = hypot($x, $y) < self::EPSILON ? $this->normalise($slots[$k][$slot]) : $this->normalise(atan2($y, $x));
        }

        $sorted = $order[$k];
        usort($sorted, fn (string $a, string $b) => $barycentres[$a] <=> $barycentres[$b] ?: strcmp($a, $b));

        $bestShift = 0;
        $bestCost = INF;
        for ($shift = 0; $shift < $n; $shift++) {
            $cost = 0.0;
            foreach ($sorted as $i => $id) {
                $cost += $this->angleBetween($slots[$k][($i + $shift) % $n], $barycentres[$id]);
            }
            if ($cost < $bestCost) {
                $bestCost = $cost;
                $bestShift = $shift;
            }
        }

        $reordered = [];
        foreach ($sorted as $i => $id) {
            $reordered[($i + $bestShift) % $n] = $id;
        }
        ksort($reordered);

        return array_values($reordered);
    }

    /**
     * 對每一圈的相鄰格位（含最後一格與第一格）互換，換了邊交叉變少才保留；整輪都沒有保留的互換就停，
     * 最多跑 `MAX_SWAP_PASSES` 輪。每次保留都讓交叉數嚴格變少，所以不管停在哪一輪都不比互換前差。
     * 互換只動到兩個節點，所以只比較連到它們的邊的交叉數（`crossingsOf()`），其他邊對的位置沒變。
     *
     * @param  list<list<string>>  $order
     * @param  list<array{0: string, 1: string}>  $pairs
     * @param  list<float>  $radii
     * @param  list<list<float>>  $slots
     * @return list<list<string>>
     */
    private function swapNeighbours(array $order, array $pairs, array $radii, array $slots): array
    {
        $xy = $this->coordinates($order, $radii, $slots);

        $incident = [];
        foreach ($pairs as $index => [$a, $b]) {
            $incident[$a][] = $index;
            $incident[$b][] = $index;
        }

        $this->swapPasses = 0;
        do {
            $this->swapPasses++;
            $improved = false;
            foreach ($order as $k => $ids) {
                $n = count($ids);
                if ($n < 2) {
                    continue;
                }
                // 兩格的圈只有一對，不用 (0,1) 與 (1,0) 各試一次
                for ($i = 0; $i < ($n === 2 ? 1 : $n); $i++) {
                    $j = ($i + 1) % $n;
                    [$a, $b] = [$order[$k][$i], $order[$k][$j]];
                    $edges = array_unique([...($incident[$a] ?? []), ...($incident[$b] ?? [])]);
                    if ($edges === []) {
                        continue; // 兩個都沒有邊：換不換都不影響交叉
                    }

                    $before = $this->crossingsOf($edges, $pairs, $xy);
                    [$pointA, $pointB] = [$xy[$a], $xy[$b]];
                    $xy[$a] = $pointB;
                    $xy[$b] = $pointA;

                    if ($this->crossingsOf($edges, $pairs, $xy) < $before) {
                        $order[$k][$i] = $b;
                        $order[$k][$j] = $a;
                        $improved = true;
                    } else {
                        $xy[$a] = $pointA;
                        $xy[$b] = $pointB;
                    }
                }
            }
        } while ($improved && $this->swapPasses < self::MAX_SWAP_PASSES);

        return $order;
    }

    /**
     * 邊的交叉數：兩條邊的端點互不相同、而且兩條線段真的穿過彼此才算；共用一個端點的兩條邊交在節點上，不算。
     *
     * @param  list<array{0: string, 1: string}>  $pairs
     * @param  array<string, array{0: float, 1: float}>  $xy
     */
    private function crossings(array $pairs, array $xy): int
    {
        return $this->crossingsOf(array_keys($pairs), $pairs, $xy);
    }

    /**
     * 至少有一條邊在 `$edges`（邊的索引）裡的邊對的交叉數，每一對只數一次。給全部的邊就是總交叉數；
     * 互換兩個節點前後，只有連到它們的邊的交叉會變，比這兩個數就夠了。
     *
     * @param  array<int, int>  $edges  `$pairs` 的索引
     * @param  list<array{0: string, 1: string}>  $pairs
     * @param  array<string, array{0: float, 1: float}>  $xy
     */
    private function crossingsOf(array $edges, array $pairs, array $xy): int
    {
        $selected = array_fill_keys($edges, true);
        $count = count($pairs);

        $total = 0;
        foreach ($edges as $i) {
            [$a, $b] = $pairs[$i];
            for ($j = 0; $j < $count; $j++) {
                // 兩條邊都在 $edges 裡時，只在索引小的那一條數一次
                if ($j === $i || (isset($selected[$j]) && $j < $i)) {
                    continue;
                }
                [$c, $d] = $pairs[$j];
                if ($a === $c || $a === $d || $b === $c || $b === $d) {
                    continue;
                }
                if ($this->segmentsCross($xy[$a], $xy[$b], $xy[$c], $xy[$d])) {
                    $total++;
                }
            }
        }

        return $total;
    }

    /**
     * 線段 ab 與 cd 是否互相穿過：c、d 在 ab 的兩側，同時 a、b 在 cd 的兩側。
     * 剛好共線（在容許誤差內）的不算穿過。
     *
     * @param  array{0: float, 1: float}  $a
     * @param  array{0: float, 1: float}  $b
     * @param  array{0: float, 1: float}  $c
     * @param  array{0: float, 1: float}  $d
     */
    private function segmentsCross(array $a, array $b, array $c, array $d): bool
    {
        // 這個函式在排版的最內圈，一次排版會被呼叫幾十萬次：算術寫在裡面、不符合就提早回，不另外建 closure
        $abx = $b[0] - $a[0];
        $aby = $b[1] - $a[1];
        $c1 = $abx * ($c[1] - $a[1]) - $aby * ($c[0] - $a[0]);
        $c2 = $abx * ($d[1] - $a[1]) - $aby * ($d[0] - $a[0]);
        if (! (($c1 > self::EPSILON && $c2 < -self::EPSILON) || ($c1 < -self::EPSILON && $c2 > self::EPSILON))) {
            return false;
        }

        $cdx = $d[0] - $c[0];
        $cdy = $d[1] - $c[1];
        $c3 = $cdx * ($a[1] - $c[1]) - $cdy * ($a[0] - $c[0]);
        $c4 = $cdx * ($b[1] - $c[1]) - $cdy * ($b[0] - $c[0]);

        return ($c3 > self::EPSILON && $c4 < -self::EPSILON) || ($c3 < -self::EPSILON && $c4 > self::EPSILON);
    }

    /**
     * 每個節點以圓心為原點的座標。
     *
     * @param  list<list<string>>  $order
     * @param  list<float>  $radii
     * @param  list<list<float>>  $slots
     * @return array<string, array{0: float, 1: float}>
     */
    private function coordinates(array $order, array $radii, array $slots): array
    {
        $xy = [];
        foreach ($order as $k => $ids) {
            foreach ($ids as $slot => $id) {
                $xy[$id] = $this->point($radii[$k], $slots[$k][$slot]);
            }
        }

        return $xy;
    }

    /**
     * 每個節點目前所在格位的角度。
     *
     * @param  list<list<string>>  $order
     * @param  list<list<float>>  $slots
     * @return array<string, float>
     */
    private function angles(array $order, array $slots): array
    {
        $angles = [];
        foreach ($order as $k => $ids) {
            foreach ($ids as $slot => $id) {
                $angles[$id] = $slots[$k][$slot];
            }
        }

        return $angles;
    }

    /** @return array{0: float, 1: float} */
    private function point(float $radius, float $angle): array
    {
        return [$radius * cos($angle), $radius * sin($angle)];
    }

    /** 把角度換到 [0, 2π)。 */
    private function normalise(float $angle): float
    {
        $angle = fmod($angle, 2 * M_PI);

        return $angle < 0 ? $angle + 2 * M_PI : $angle;
    }

    /** 兩個角度在圓周上的差，0 到 π。 */
    private function angleBetween(float $a, float $b): float
    {
        $diff = abs(fmod($a - $b, 2 * M_PI));

        return $diff > M_PI ? 2 * M_PI - $diff : $diff;
    }
}
