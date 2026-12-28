<?php

namespace App\Services;

/**
 * 一次合併會怎麼動連結：哪些搬、哪些刪、留下的哪幾列要改值、哪裡有衝突。由 `TechniqueMerger::plan()` 填，不碰資料庫。
 *
 * `$writes` 是照判斷順序排的寫入，`TechniqueMerger::merge()` 逐筆執行；其餘的是同一批寫入的說明，給稽核紀錄與預覽用。
 * 每一筆都由同一個方法同時記進兩邊，所以說明跟實際寫入不會對不上。
 */
final class TechniqueMergePlan
{
    /** 刪掉的理由：改接後跟留下來的技術既有的連結完全相同。 */
    public const DUPLICATE = 'duplicate';

    /** 刪掉的理由：改接後兩端是同一個技術。 */
    public const SELF_LINK = 'self_link';

    /** 衝突：兩個技術連到同一個實作或文件，用的述詞不同。 */
    public const DIFFERENT_PREDICATE = 'different_predicate';

    /** 衝突：留下來的技術的分類不符合連結的述詞。 */
    public const SCOPE_MISMATCH = 'scope_mismatch';

    /** @var list<array{table: string, id: int, values: array<string, mixed>|null}> values 是 null 代表刪掉那一列 */
    public private(set) array $writes = [];

    /** @var array<string, list<array{row: array<string, mixed>, values: array<string, int>}>> 連結表 => 改接前的整列，與改接後的兩端 */
    public private(set) array $moved = [];

    /** @var array<string, list<array{row: array<string, mixed>, reason: string}>> 連結表 => 刪掉的整列與理由 */
    public private(set) array $removed = [];

    /** @var array<string, list<array<string, mixed>>> 連結表 => 改寫過的欄位原本的值（含 id） */
    public private(set) array $updated = [];

    /**
     * reason 是上面兩種衝突，或 `SemanticRelations::problems()` 的規則名稱（那種不屬於哪一條連結，table 與 row 是 null）。
     *
     * @var list<array{reason: string, message: string, table: string|null, row: array<string, mixed>|null, existing: list<array<string, mixed>>}>
     */
    public private(set) array $conflicts = [];

    /**
     * @param  array<string, mixed>  $row  改接前的整列
     * @param  array<string, int>  $values  改接後的兩端
     * @param  bool  $recordOriginal  把兩端原本的值也記進 `$updated`（只靠 id 還原不了的時候）
     */
    public function move(string $table, array $row, array $values, bool $recordOriginal = false): void
    {
        $this->writes[] = ['table' => $table, 'id' => (int) $row['id'], 'values' => $values];
        $this->moved[$table][] = ['row' => $row, 'values' => $values];
        if ($recordOriginal) {
            $this->updated[$table][] = ['id' => (int) $row['id']] + array_map(intval(...), array_intersect_key($row, $values));
        }
    }

    /** @param  array<string, mixed>  $row */
    public function remove(string $table, array $row, string $reason): void
    {
        $this->writes[] = ['table' => $table, 'id' => (int) $row['id'], 'values' => null];
        $this->removed[$table][] = ['row' => $row, 'reason' => $reason];
    }

    /**
     * 把 $values 寫進留下來的那一列，改寫前的值記進 `$updated`。沒有要改的就不動。
     *
     * $kept 也跟著改：後面的連結可能又跟同一列重複，要拿改過的值比。
     *
     * @param  array<string, mixed>  $values
     */
    public function updateKept(string $table, object $kept, array $values): void
    {
        if ($values === []) {
            return;
        }

        $this->writes[] = ['table' => $table, 'id' => (int) $kept->id, 'values' => $values];
        $original = ['id' => (int) $kept->id];
        foreach ($values as $column => $value) {
            $original[$column] = $kept->{$column};
            $kept->{$column} = $value;
        }
        $this->updated[$table][] = $original;
    }

    /**
     * @param  array<string, mixed>|null  $row  有衝突的那條連結
     * @param  list<array<string, mixed>>  $existing  跟它衝突的既有連結
     */
    public function conflict(string $reason, string $message, ?string $table = null, ?array $row = null, array $existing = []): void
    {
        $this->conflicts[] = ['reason' => $reason, 'message' => $message, 'table' => $table, 'row' => $row, 'existing' => $existing];
    }
}
