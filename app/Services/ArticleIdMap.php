<?php

namespace App\Services;

/**
 * 文章從文件（`documentations`）改成作品（`implementations`）時，舊編號與新編號的固定對照。
 *
 * 文章的網址用編號，搬的前後編號不同，兩個編號都要查得到同一篇：搬之前用新編號查到舊的，搬之後用舊編號
 * 查到新的，搬完又退回時也一樣。所以對照是雙向的，不看現在搬了沒有。
 *
 * 程式裡只有這一份。保留編號與搬資料的 migration 依規則各自寫死自己的常數（`docs/conventions/data.md`），
 * 由測試拿來跟 `NEW_BY_OLD` 比對，三邊要一致。
 *
 * 新舊兩段編號不能重疊，否則一個編號會對到兩篇文章。
 */
final class ArticleIdMap
{
    /** @var array<int, int> 舊編號（`documentations.id`）=> 新編號（`implementations.id`） */
    public const NEW_BY_OLD = [
        12 => 23,
        13 => 24,
        14 => 25,
        15 => 26,
        16 => 27,
        17 => 28,
        18 => 29,
        19 => 30,
        20 => 31,
        21 => 32,
        22 => 33,
    ];

    /** 同一篇文章的另一個編號：舊的換新的，新的換舊的；不在對照表裡是 null。 */
    public static function counterpart(int $id): ?int
    {
        return (self::NEW_BY_OLD + array_flip(self::NEW_BY_OLD))[$id] ?? null;
    }
}
