<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * 把首頁要畫的公開圖交給 Graphviz `neato` 排版，回傳 SVG 座標。
 *
 * 輸入是 `GET /api/graph` 的 `nodes`／`edges` 形狀（`GraphController::index()` 組出來的陣列），
 * 可見性的規則不在這裡重寫，只沿用 controller 已經算好的結果：沒登入時，那份回應已經沒有
 * 不公開的實作與已軟刪除的列。呼叫端要傳「沒登入看到的那一份」：登入後的回應多了不公開的實作，
 * 節點上沒有欄位能分辨，這裡擋不掉。未公開的文件節點照常在回應裡（`active` 為 false），
 * 這裡濾掉它們與連到它們的邊。
 *
 * 排版只用真實的邊，不加推導邊；節點是固定大小的圓、不帶標題，所以改標題不會讓整張圖動。
 * `start` 固定亂數種子，節點與邊先排序，所以同一張圖每次的結果一樣。
 *
 * 前端在桌機把整張圖等比縮放進約 1070×600 px 的畫布（寬度吃滿、高度最多 600），所以排完之後再整理外框：
 *
 * - 沒有任何邊的節點（孤立節點）不送進 `neato`，在主圖右邊排成整齊的一欄（太多時往右再開一欄）。
 *   送進去的話 `neato` 會把它們跟主圖分開打包，散落在主圖四周。
 * - 外框拉成 `TARGET_ASPECT_RATIO`（寬：高）：只放大不縮小，比較窄就拉寬、比較扁就拉高，最多拉 `MAX_STRETCH` 倍。
 *   不用 Graphviz 的 `ratio` 屬性：它管不到之後才加上的孤立節點欄，也不能設上限；
 *   兩者都是對座標做單軸放大，交叉數不會變，節點只會離得更遠。
 * - 外框由節點中心往外留 `NODE_DIAMETER_INCH` 的一半（14.4 pt），前端靠這個留白讓最外圈的節點不被切掉。
 *
 * 任何一步失敗（沒有 `neato`、非 0 結束、超過時限、輸出讀不懂）都記一筆 error log 並回 null，
 * 不丟例外，讓呼叫端的 API 照常回應。
 */
final class HomeGraphLayout
{
    /** `neato` 最多跑幾秒。Laravel 預設是 60 秒，卡住時會佔著 php-fpm worker 那麼久。 */
    public const TIMEOUT_SECONDS = 5;

    /**
     * 排版方式的版本。`dot()` 的屬性（`overlap`、節點形狀、邊長……）、`parse()` 或 `arrange()` 的換算，
     * 或下面不在指紋裡的常數（`TARGET_ASPECT_RATIO`、`MAX_STRETCH`、`ISOLATED_PITCH_PT`、`HUB_DEGREE`、
     * `LEAF_EDGE_LEN`、`HUB_EDGE_LEN`）改了就加一：`HomeGraphLayoutCache` 把它放進指紋，舊的座標才會被換掉，
     * 不用等圖的資料變動。`SEED`、`NODE_DIAMETER_INCH` 也在指紋裡，改它們不用另外加這個。
     */
    public const LAYOUT_VERSION = 2;

    /** `neato` 的亂數種子。固定它，同一張圖才會每次排出同一個結果。 */
    public const SEED = 157;

    /** 節點圓的直徑，單位 inch（Graphviz 的單位）。座標與外框的單位是 pt，1 inch = 72 pt。 */
    public const NODE_DIAMETER_INCH = 0.4;

    /**
     * 外框的目標寬高比（寬 ÷ 高）。前端桌機畫布約 1070×600 px（約 1.78），外框再小一點的話左右會空出一截。
     */
    public const TARGET_ASPECT_RATIO = 1.8;

    /** 拉成目標寬高比時，單一方向最多放大幾倍。再拉下去邊幾乎都躺平或立起來，比左右留白更難讀。 */
    public const MAX_STRETCH = 2.0;

    /** 孤立節點欄裡相鄰兩個節點中心的距離（pt），等於兩個節點直徑。 */
    public const ISOLATED_PITCH_PT = 57.6;

    /**
     * 關係數到這個數字的節點算樞紐，跟前端一直標名的門檻一樣。樞紐之間的邊拉長成 `HUB_EDGE_LEN`，
     * 讓幾個互相連著、又有很多共同鄰居的樞紐不擠成一團，名稱有地方放。
     */
    public const HUB_DEGREE = 5;

    /**
     * 連到葉節點（只有一條邊）的邊長，單位 inch（`neato` 預設 1）。葉節點的扇形收短一點，
     * 樞紐之間拉長之後整張圖才不會變大，縮放進畫布後節點也不會變小。
     */
    public const LEAF_EDGE_LEN = 0.7;

    /** 兩端都是樞紐的邊長，單位 inch。 */
    public const HUB_EDGE_LEN = 1.6;

    /**
     * 排出每個公開節點的座標。單位 pt，原點在左上角、y 向下，`width`／`height` 是外框大小。
     * 失敗時回 null。
     *
     * @param  iterable<array<string, mixed>>  $nodes  `GET /api/graph` 的節點，用到 `id`、`active`
     * @param  iterable<array<string, mixed>>  $edges  `GET /api/graph` 的邊，用到 `source`、`target`
     * @return array{width: float, height: float, positions: array<string, array{0: float, 1: float}>}|null
     */
    public function layout(iterable $nodes, iterable $edges): ?array
    {
        $ids = $this->publicNodeIds($nodes);

        if ($ids === []) {
            return ['width' => 0.0, 'height' => 0.0, 'positions' => []];
        }

        $edges = $this->publicEdges($ids, $edges);
        $degrees = array_fill_keys($ids, 0);
        foreach ($edges as [$source, $target]) {
            $degrees[$source]++;
            $degrees[$target]++;
        }
        // 鍵是節點 id，`publicNodeIds()` 已排序；數字樣子的 id 會變成整數鍵，換回字串
        $connected = array_map('strval', array_keys(array_filter($degrees)));
        $isolated = array_map('strval', array_keys($degrees, 0, true));

        if ($connected === []) {
            return $this->arrange([], $isolated);
        }

        $dot = $this->dot($connected, $edges, $degrees);

        try {
            $result = Process::timeout(self::TIMEOUT_SECONDS)->input($dot)->run(['neato', '-Tjson0']);
        } catch (Throwable $e) {
            // 超過時限（ProcessTimedOutException）、啟動不了程式都會到這裡
            return $this->fail('neato 沒有正常執行', ['exception' => $e::class, 'message' => $e->getMessage()]);
        }

        if (! $result->successful()) {
            return $this->fail('neato 非 0 結束', [
                'exit_code' => $result->exitCode(),
                'stderr' => mb_substr($result->errorOutput(), 0, 500),
            ]);
        }

        $centers = $this->parse($result->output(), $connected);

        if ($centers === null) {
            return $this->fail('neato 的輸出讀不懂', ['output_head' => mb_substr($result->output(), 0, 200)]);
        }

        return $this->arrange($centers, $isolated);
    }

    /**
     * 要排版的節點 id：只留已公開的（`active` 是 true）。沒有這個欄位也當作不公開。
     * 排序後回傳，輸入順序不影響結果。
     *
     * @param  iterable<array<string, mixed>>  $nodes
     * @return list<string>
     */
    private function publicNodeIds(iterable $nodes): array
    {
        $ids = [];
        foreach ($nodes as $node) {
            if (($node['active'] ?? false) === true && is_string($node['id'] ?? null)) {
                $ids[$node['id']] = true;
            }
        }
        $ids = array_map('strval', array_keys($ids));
        sort($ids, SORT_STRING);

        return $ids;
    }

    /**
     * 兩端都在公開節點裡的邊。邊沒有方向、重複的合成一條，排序後回傳。
     * 自己連自己的邊不算：它不影響排版，前端也畫不出線；只有這種邊的節點當作孤立節點。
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
            if (! is_string($source) || ! is_string($target) || ! isset($public[$source], $public[$target]) || $source === $target) {
                continue;
            }
            $pair = strcmp($source, $target) <= 0 ? [$source, $target] : [$target, $source];
            $pairs[$pair[0]."\0".$pair[1]] = $pair;
        }
        ksort($pairs, SORT_STRING);

        return array_values($pairs);
    }

    /**
     * 送給 `neato` 的 DOT，只有至少有一條邊的節點。邊長依兩端的關係數調整，見 `edgeLength()`。
     *
     * @param  list<string>  $ids
     * @param  list<array{0: string, 1: string}>  $edges
     * @param  array<string, int>  $degrees  節點 id => 關係數
     */
    private function dot(array $ids, array $edges, array $degrees): string
    {
        $lines = [
            'graph G {',
            sprintf('  graph [overlap=vpsc, start=%d];', self::SEED),
            sprintf('  node [shape=circle, fixedsize=true, width=%s, label=""];', self::NODE_DIAMETER_INCH),
        ];
        foreach ($ids as $id) {
            $lines[] = '  '.$this->quote($id).';';
        }
        foreach ($edges as [$source, $target]) {
            $length = $this->edgeLength($degrees[$source], $degrees[$target]);
            $attributes = $length === null ? '' : " [len={$length}]";
            $lines[] = '  '.$this->quote($source).' -- '.$this->quote($target).$attributes.';';
        }
        $lines[] = '}';

        return implode("\n", $lines)."\n";
    }

    /**
     * 邊長（inch），null 表示用 `neato` 預設的 1。有一端是葉節點的收短，兩端都是樞紐的拉長；
     * 樞紐連到葉節點的算葉節點那一種。
     *
     * 在種子資料上（61 個節點、91 條邊）跟全部用預設邊長比，20 個亂數種子的交叉數中位數從約 80 降到約 67；
     * 葉節點 0.6～0.7、樞紐 1.4～1.8 之間的組合結果都差不多，不是只對某個種子調出來的。
     */
    private function edgeLength(int $sourceDegree, int $targetDegree): ?float
    {
        if (min($sourceDegree, $targetDegree) === 1) {
            return self::LEAF_EDGE_LEN;
        }

        return min($sourceDegree, $targetDegree) >= self::HUB_DEGREE ? self::HUB_EDGE_LEN : null;
    }

    /** DOT 的字串要用雙引號包起來，裡面的 `"` 要跳脫；DOT 只認 `\"` 這個跳脫，`\` 照原樣留著。 */
    private function quote(string $id): string
    {
        return '"'.str_replace('"', '\\"', $id).'"';
    }

    /**
     * 讀 `neato -Tjson0` 的輸出，回傳每個節點中心的座標，y 翻成向下（Graphviz 的 y 軸向上）。
     * 外框 `bb` 是 "x0,y0,x1,y1"、每個節點的 `pos` 是 "x,y"。外框之後由 `arrange()` 依節點中心重算，
     * 這裡只拿 `bb` 檢查輸出像不像一份排好的版面。送進去的每個節點都要有座標，缺一個或多一個都算讀不懂。
     *
     * @param  list<string>  $ids
     * @return array<string, array{0: float, 1: float}>|null
     */
    private function parse(string $output, array $ids): ?array
    {
        $json = json_decode($output, true);
        $bb = is_array($json) ? $this->numbers($json['bb'] ?? null, 4) : null;
        if ($bb === null || ! is_array($json['objects'] ?? null)) {
            return null;
        }

        [$left, $bottom, $right, $top] = $bb;
        if ($right - $left <= 0 || $top - $bottom <= 0) {
            return null;
        }

        $centers = [];
        foreach ($json['objects'] as $object) {
            $name = is_array($object) ? ($object['name'] ?? null) : null;
            $pos = is_array($object) ? $this->numbers($object['pos'] ?? null, 2) : null;
            if (! is_string($name) || $pos === null) {
                return null;
            }
            $centers[$name] = [$pos[0], -$pos[1]];
        }

        $expected = $ids;
        $actual = array_map('strval', array_keys($centers));
        sort($actual, SORT_STRING);
        if ($actual !== $expected) {
            return null;
        }

        return $centers;
    }

    /**
     * 把主圖的節點中心與孤立節點排進最後的外框：原點在左上角，外框四邊離最外圈的節點中心各一個半徑，
     * 拉成 `TARGET_ASPECT_RATIO`，孤立節點在主圖右邊排成一欄（放不下就往右再開一欄），每欄上下置中。
     * 孤立節點多到排成一欄會比主圖還高時，欄數至少讓它們自己接近目標寬高比，外框跟著變高，主圖上下置中；
     * 不然主圖很矮時，孤立節點會排成一長列。沒有主圖（整張圖都沒有邊）時，孤立節點排成同樣的格子。
     *
     * @param  array<string, array{0: float, 1: float}>  $centers  主圖節點中心，y 向下，原點任意
     * @param  list<string>  $isolated  孤立節點 id，已排序
     * @return array{width: float, height: float, positions: array<string, array{0: float, 1: float}>}
     */
    private function arrange(array $centers, array $isolated): array
    {
        $radius = self::NODE_DIAMETER_INCH * 72 / 2;
        $pitch = self::ISOLATED_PITCH_PT;
        $count = count($isolated);
        // 孤立節點自己排成接近目標寬高比的格子時要幾列
        $gridRows = max(1, (int) ceil(sqrt($count / self::TARGET_ASPECT_RATIO)));

        if ($centers === []) {
            $columns = (int) ceil($count / $gridRows);
            $positions = [];
            foreach ($isolated as $i => $id) {
                $positions[$id] = [round(($i % $columns + 0.5) * $pitch, 2), round((intdiv($i, $columns) + 0.5) * $pitch, 2)];
            }

            return [
                'width' => round($columns * $pitch, 2),
                'height' => round((int) ceil($count / $columns) * $pitch, 2),
                'positions' => $positions,
            ];
        }

        $xs = array_column($centers, 0);
        $ys = array_column($centers, 1);
        $left = min($xs);
        $top = min($ys);
        // 節點中心散佈的寬高；主圖的外框是它再加上兩邊各一個半徑
        $spanX = max($xs) - $left;
        $spanY = max($ys) - $top;
        $mainHeight = $spanY + 2 * $radius;

        // 欄數用拉伸前的主圖高度算：拉高只會讓每欄放得下更多，欄寬不會因此變
        $columns = 0;
        $perColumn = 0;
        if ($count > 0) {
            $rows = max((int) floor($mainHeight / $pitch), $gridRows);
            $columns = (int) ceil($count / $rows);
            $perColumn = (int) ceil($count / $columns);
        }
        $isolatedWidth = $columns * $pitch;
        $isolatedHeight = $perColumn * $pitch;

        $height = max($mainHeight, $isolatedHeight);
        $ratio = ($spanX + 2 * $radius + $isolatedWidth) / $height;
        $stretchX = 1.0;
        $stretchY = 1.0;
        if ($ratio < self::TARGET_ASPECT_RATIO && $spanX > 0) {
            $stretchX = min(self::MAX_STRETCH, (self::TARGET_ASPECT_RATIO * $height - $isolatedWidth - 2 * $radius) / $spanX);
        } elseif ($ratio > self::TARGET_ASPECT_RATIO && $spanY > 0) {
            // 這時外框的目標高度一定比主圖與孤立節點欄都高，放大倍數大於 1
            $targetHeight = ($spanX + 2 * $radius + $isolatedWidth) / self::TARGET_ASPECT_RATIO;
            $stretchY = min(self::MAX_STRETCH, ($targetHeight - 2 * $radius) / $spanY);
        }

        $mainWidth = $spanX * $stretchX + 2 * $radius;
        $mainHeight = $spanY * $stretchY + 2 * $radius;
        $height = max($mainHeight, $isolatedHeight);
        $mainTop = ($height - $mainHeight) / 2;

        $positions = [];
        foreach ($centers as $id => [$x, $y]) {
            $positions[$id] = [
                round($radius + ($x - $left) * $stretchX, 2),
                round($mainTop + $radius + ($y - $top) * $stretchY, 2),
            ];
        }

        foreach ($isolated as $i => $id) {
            $column = intdiv($i, $perColumn);
            $inColumn = min($perColumn, $count - $column * $perColumn);
            $columnTop = ($height - $inColumn * $pitch) / 2;
            $positions[$id] = [
                round($mainWidth + ($column + 0.5) * $pitch, 2),
                round($columnTop + ($i % $perColumn + 0.5) * $pitch, 2),
            ];
        }

        return [
            'width' => round($mainWidth + $isolatedWidth, 2),
            'height' => round($height, 2),
            'positions' => $positions,
        ];
    }

    /**
     * 把 "1.5,2,3" 這種以逗號分隔的數字讀成 float 陣列；個數不對、不是有限的數字就回 null。
     *
     * @return list<float>|null
     */
    private function numbers(mixed $value, int $count): ?array
    {
        if (! is_string($value)) {
            return null;
        }
        $parts = explode(',', $value);
        if (count($parts) !== $count) {
            return null;
        }
        $numbers = [];
        foreach ($parts as $part) {
            if (! is_numeric($part) || ! is_finite((float) $part)) {
                return null;
            }
            $numbers[] = (float) $part;
        }

        return $numbers;
    }

    /**
     * 記一筆 error log、回 null。
     *
     * @param  array<string, mixed>  $context
     */
    private function fail(string $reason, array $context): null
    {
        Log::error("首頁網路圖排版失敗：{$reason}", $context);

        return null;
    }
}
