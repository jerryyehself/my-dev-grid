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
 * 任何一步失敗（沒有 `neato`、非 0 結束、超過時限、輸出讀不懂）都記一筆 error log 並回 null，
 * 不丟例外，讓呼叫端的 API 照常回應。
 */
final class HomeGraphLayout
{
    /** `neato` 最多跑幾秒。Laravel 預設是 60 秒，卡住時會佔著 php-fpm worker 那麼久。 */
    public const TIMEOUT_SECONDS = 5;

    /**
     * 排版方式的版本。`dot()` 的屬性（`overlap`、節點形狀……）或 `parse()` 的換算改了就加一：
     * `HomeGraphLayoutCache` 把它放進指紋，舊的座標才會被換掉，不用等圖的資料變動。
     * `SEED`、`NODE_DIAMETER_INCH` 也在指紋裡，改它們不用另外加這個。
     */
    public const LAYOUT_VERSION = 1;

    /** `neato` 的亂數種子。固定它，同一張圖才會每次排出同一個結果。 */
    public const SEED = 157;

    /** 節點圓的直徑，單位 inch（Graphviz 的單位）。座標與外框的單位是 pt，1 inch = 72 pt。 */
    public const NODE_DIAMETER_INCH = 0.4;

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

        $dot = $this->dot($ids, $this->publicEdges($ids, $edges));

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

        $layout = $this->parse($result->output(), $ids);

        return $layout ?? $this->fail('neato 的輸出讀不懂', ['output_head' => mb_substr($result->output(), 0, 200)]);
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
            if (! is_string($source) || ! is_string($target) || ! isset($public[$source], $public[$target])) {
                continue;
            }
            $pair = strcmp($source, $target) <= 0 ? [$source, $target] : [$target, $source];
            $pairs[$pair[0]."\0".$pair[1]] = $pair;
        }
        ksort($pairs, SORT_STRING);

        return array_values($pairs);
    }

    /**
     * @param  list<string>  $ids
     * @param  list<array{0: string, 1: string}>  $edges
     */
    private function dot(array $ids, array $edges): string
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
            $lines[] = '  '.$this->quote($source).' -- '.$this->quote($target).';';
        }
        $lines[] = '}';

        return implode("\n", $lines)."\n";
    }

    /** DOT 的字串要用雙引號包起來，裡面的 `"` 要跳脫；DOT 只認 `\"` 這個跳脫，`\` 照原樣留著。 */
    private function quote(string $id): string
    {
        return '"'.str_replace('"', '\\"', $id).'"';
    }

    /**
     * 讀 `neato -Tjson0` 的輸出：外框 `bb` 是 "x0,y0,x1,y1"，每個節點的 `pos` 是 "x,y"，
     * Graphviz 的 y 軸向上。平移到原點、y 翻成向下。每個公開節點都要有座標，缺一個或多一個都算讀不懂。
     *
     * @param  list<string>  $ids
     * @return array{width: float, height: float, positions: array<string, array{0: float, 1: float}>}|null
     */
    private function parse(string $output, array $ids): ?array
    {
        $json = json_decode($output, true);
        $bb = is_array($json) ? $this->numbers($json['bb'] ?? null, 4) : null;
        if ($bb === null || ! is_array($json['objects'] ?? null)) {
            return null;
        }

        [$left, $bottom, $right, $top] = $bb;
        $width = $right - $left;
        $height = $top - $bottom;
        if ($width <= 0 || $height <= 0) {
            return null;
        }

        $positions = [];
        foreach ($json['objects'] as $object) {
            $name = is_array($object) ? ($object['name'] ?? null) : null;
            $pos = is_array($object) ? $this->numbers($object['pos'] ?? null, 2) : null;
            if (! is_string($name) || $pos === null) {
                return null;
            }
            $positions[$name] = [round($pos[0] - $left, 2), round($top - $pos[1], 2)];
        }

        $expected = $ids;
        $actual = array_map('strval', array_keys($positions));
        sort($actual, SORT_STRING);
        if ($actual !== $expected) {
            return null;
        }

        return ['width' => round($width, 2), 'height' => round($height, 2), 'positions' => $positions];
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
