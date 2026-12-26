<?php

namespace App\Services;

use App\Models\Documentation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Technique;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 一個技術在三張連結表（`technique_implementation`、`documentation_technique`、`entity_relations`）的每一條連結，
 * 整理成同一種形狀。兩端與述詞的欄位跟述詞的邊清單（`RelationEdgeQuery`）同名。
 *
 * 給登入後的管理畫面用，不濾草稿與不公開的專案；公開的端點不要用這個類別。
 * 兩端的名稱與述詞各一次查完，查詢次數不隨連結數增加。
 *
 * @phpstan-type Link array{id: int, source: string, kind: string, subject_type: string, subject_id: int, subject_title: string|null, object_type: string, object_id: int, object_title: string|null, relation_id: int, predicate: string|null, manually_set_at: string|null}
 */
final class TechniqueLinks
{
    /** 另一端的種類，也是輸出的順序。文章不管存成文件或作品都是 `article`，跟其他文件（官方文件等）、專案分開，因為管理畫面分開列。 */
    private const KINDS = ['implementation', 'article', 'documentation', 'technique'];

    /** 連結表 => [主詞的型別, 主詞的欄位, 受詞的型別, 受詞的欄位] */
    private const ENDS = [
        'technique_implementation' => ['technique', 'technique_id', 'implementation', 'implementation_id'],
        'documentation_technique' => ['documentation', 'documentation_id', 'technique', 'technique_id'],
        'entity_relations' => ['technique', 'subject_id', 'technique', 'object_id'],
    ];

    /**
     * 這個技術的每一條連結，含讀取端點因為專案已連到某個版本而略過的（`skipped_in_reads`，規則見 `ImpliedBaseTechniques`）。
     * 另一端已軟刪除的不列，跟其他清單一致。
     *
     * @return list<array<string, mixed>> `Link` 加上 skipped_in_reads 與 covered_by_versions
     */
    public function of(Technique $technique): array
    {
        $rows = [];
        foreach (['technique_implementation', 'documentation_technique'] as $table) {
            foreach (DB::table($table)->where('technique_id', $technique->id)->get() as $row) {
                $rows[] = ['table' => $table, 'row' => (array) $row];
            }
        }
        $edges = DB::table('entity_relations')->where('entity_type', 'technique')
            ->where(fn ($query) => $query->where('subject_id', $technique->id)->orWhere('object_id', $technique->id))
            ->get();
        foreach ($edges as $row) {
            $rows[] = ['table' => 'entity_relations', 'row' => (array) $row];
        }

        $versions = ImpliedBaseTechniques::fromDatabase()->versionsByImplementation($technique);
        $versionTitles = Technique::findMany(array_unique(array_merge([], ...array_values($versions))))
            ->mapWithKeys(fn (Technique $version) => [$version->id => ['id' => $version->id, 'title' => $version->label]]);

        $links = [];
        foreach ($this->describe($rows) as ['link' => $link, 'end_deleted' => $endDeleted]) {
            if ($endDeleted) {
                continue;
            }
            $covering = $link['kind'] === 'implementation' ? $versions[$link['object_id']] ?? [] : [];
            $links[] = $link + [
                'skipped_in_reads' => $covering !== [],
                'covered_by_versions' => array_map(fn (int $id) => $versionTitles[$id], $covering),
            ];
        }

        return self::sorted($links);
    }

    /**
     * 把連結表的列整理成輸出的形狀，順序與筆數跟傳進來的一樣。
     *
     * 兩端與述詞都含已軟刪除的：合併會搬動它們，預覽要說得出是哪一條。`end_deleted` 表示任一端已刪除；
     * `entity_relations` 的兩端沒有外鍵，那一筆整個不在時名稱是 null。
     *
     * @param  list<array{table: string, row: array<string, mixed>}>  $rows
     * @return list<array{link: array<string, mixed>, end_deleted: bool}>
     */
    public function describe(array $rows): array
    {
        $ids = ['technique' => [], 'documentation' => [], 'implementation' => []];
        foreach ($rows as ['table' => $table, 'row' => $row]) {
            [$subjectType, $subjectColumn, $objectType, $objectColumn] = self::ENDS[$table];
            $ids[$subjectType][] = (int) $row[$subjectColumn];
            $ids[$objectType][] = (int) $row[$objectColumn];
        }

        /** @var array<string, EloquentCollection<int, Technique|Documentation|Implementation>> $entities */
        $entities = [
            'technique' => Technique::withTrashed()->findMany(array_unique($ids['technique']), ['id', 'title', 'version', 'deleted_at'])->keyBy('id'),
            // 不選 body：文章內文很長，這裡只要名稱與分類
            'documentation' => Documentation::withTrashed()->findMany(array_unique($ids['documentation']), ['id', 'title', 'type', 'deleted_at'])->keyBy('id'),
            'implementation' => Implementation::withTrashed()->select(['id', 'title', 'deleted_at'])->withArticleFlag()->findMany(array_unique($ids['implementation']))->keyBy('id'),
        ];
        $predicates = Relation::withTrashed()->pluck('name', 'id');
        $articleType = Documentation::articleTypeId();

        $described = [];
        foreach ($rows as ['table' => $table, 'row' => $row]) {
            [$subjectType, $subjectColumn, $objectType, $objectColumn] = self::ENDS[$table];
            $subject = $entities[$subjectType]->get((int) $row[$subjectColumn]);
            $object = $entities[$objectType]->get((int) $row[$objectColumn]);
            $manuallySetAt = $row['manually_set_at'] ?? null;

            $described[] = [
                'link' => [
                    'id' => (int) $row['id'],
                    'source' => $table,
                    'kind' => match ($table) {
                        'technique_implementation' => $object?->isArticle() ? 'article' : 'implementation',
                        'documentation_technique' => $articleType !== null && (int) $subject?->type === $articleType ? 'article' : 'documentation',
                        default => 'technique',
                    },
                    'subject_type' => $subjectType,
                    'subject_id' => (int) $row[$subjectColumn],
                    'subject_title' => self::title($subject),
                    'object_type' => $objectType,
                    'object_id' => (int) $row[$objectColumn],
                    'object_title' => self::title($object),
                    'relation_id' => (int) $row['relation_id'],
                    'predicate' => $predicates->get((int) $row['relation_id']),
                    'manually_set_at' => $manuallySetAt === null ? null : Carbon::parse($manuallySetAt)->format('Y-m-d H:i:s'),
                ],
                'end_deleted' => $subject === null || $object === null || $subject->trashed() || $object->trashed(),
            ];
        }

        return $described;
    }

    /**
     * 依種類，再依兩端的名稱排。在 PHP 排，順序不受資料庫的定序影響。
     *
     * @param  list<array<string, mixed>>  $links
     * @return list<array<string, mixed>>
     */
    public static function sorted(array $links): array
    {
        $key = fn (array $link) => [array_search($link['kind'], self::KINDS, true), (string) $link['subject_title'], (string) $link['object_title'], $link['id']];
        usort($links, fn (array $a, array $b) => $key($a) <=> $key($b));

        return $links;
    }

    private static function title(Technique|Documentation|Implementation|null $entity): ?string
    {
        return $entity instanceof Technique ? $entity->label : $entity?->title;
    }
}
