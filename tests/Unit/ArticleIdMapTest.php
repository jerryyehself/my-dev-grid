<?php

namespace Tests\Unit;

use App\Services\ArticleIdMap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * 文章新舊編號的對照表。這些數字會公開成網址，所以逐筆寫死在測試裡，不從常數推。
 */
class ArticleIdMapTest extends TestCase
{
    #[TestDox('對照表是 12 到 22 對 23 到 33，每個舊編號加 11')]
    public function test_the_map_is_exactly_the_eleven_known_pairs(): void
    {
        $this->assertSame(
            [12 => 23, 13 => 24, 14 => 25, 15 => 26, 16 => 27, 17 => 28, 18 => 29, 19 => 30, 20 => 31, 21 => 32, 22 => 33],
            ArticleIdMap::NEW_BY_OLD,
        );
    }

    #[TestDox('新舊編號互換都對得回來，兩段編號沒有重疊')]
    public function test_counterpart_works_in_both_directions(): void
    {
        foreach (ArticleIdMap::NEW_BY_OLD as $old => $new) {
            $this->assertSame($new, ArticleIdMap::counterpart($old));
            $this->assertSame($old, ArticleIdMap::counterpart($new));
        }

        $this->assertSame([], array_intersect(array_keys(ArticleIdMap::NEW_BY_OLD), ArticleIdMap::NEW_BY_OLD));
    }

    #[TestDox('保留編號的 migration 寫死的兩段編號，跟對照表的新舊編號一致')]
    public function test_the_reserve_ids_migration_covers_the_same_ids(): void
    {
        $migration = require __DIR__.'/../../database/migrations/2026_12_26_000000_reserve_implementation_ids_for_articles.php';

        $this->assertSame(range(...$migration::ARTICLE_IDS), array_keys(ArticleIdMap::NEW_BY_OLD));
        $this->assertSame(range(...$migration::RESERVED_IDS), array_values(ArticleIdMap::NEW_BY_OLD));
    }

    /** @return iterable<string, array{int}> */
    public static function idsOutsideTheMap(): iterable
    {
        yield '零' => [0];
        yield '舊編號之前' => [11];
        yield '新編號之後' => [34];
        yield '負數' => [-12];
        yield 'bigint 上限' => [PHP_INT_MAX];
    }

    #[DataProvider('idsOutsideTheMap')]
    #[TestDox('不在對照表裡的編號沒有另一個編號')]
    public function test_ids_outside_the_map_have_no_counterpart(int $id): void
    {
        $this->assertNull(ArticleIdMap::counterpart($id));
    }
}
