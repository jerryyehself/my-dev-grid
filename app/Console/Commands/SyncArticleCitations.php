<?php

namespace App\Console\Commands;

use App\Models\Documentation;
use App\Models\DocumentationImplementationLink;
use App\Models\EntityRelation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Services\ArticleCitationLinker;
use App\Services\DocumentationWriter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\LazyCollection;

/**
 * 對站上所有文章（存成作品的，加上還存成文件的；沒刪除的）跑一次 `ArticleCitationLinker::sync()`：把來源節的網址建成文件、
 * 補上與刪掉引用邊、重算被引用文件的發布狀態，規則見 `ArticleCitationLinker`。
 *
 * 給引文功能上線之前就在站上的文章用：原稿沒改的文章匯入時是「沒有變更」，不會經過匯入流程，不回填就沒有引用邊。
 * 不寫成 migration：這是從內文推出來的資料，不是預設資料，也不是修正既有資料。
 *
 * - 可以重跑：已經同步過的文章 0 變更。每篇文章各自一個 transaction，中途失敗時已完成的留著，重跑會接著補。
 * - 已刪除的文章不跑，抓標題的期間才被刪除的也跳過：它引用的文件不會因為它公開，不用為它建文件。之後還原，再跑一次這支指令（或在後台改一次內文）才會有邊。
 * - `--dry-run`：照樣跑完全部，算出筆數之後整批回滾，什麼都不留；這段期間記的 log 都帶 `dry_run`。
 *   PostgreSQL 的流水號（sequence）回滾不會退回，dry-run 會用掉一些 id，不影響資料。
 * - `--refresh-titles`：同步完再重抓被引用文件的官方標題（規則見 `ArticleCitationLinker::refreshTitles()`），
 *   印出改了標題的文件 id 與改前改後的標題。會連到被引用的網站，時間上限見 `CitationTitleFetcher`；
 *   跟 `--dry-run` 一起用時照樣連線抓，只是不寫入，可以先看會怎麼改。
 * - 除了 `--refresh-titles` 的標題清單，印出的只有筆數與文章 id，不印網址；log 只記筆數。
 * - 找不到 `post` 分類，或引用述詞找不到、已棄用而沒有改用對象（每篇都沒有建邊）時，結束碼是失敗。
 */
class SyncArticleCitations extends Command
{
    protected $signature = 'articles:sync-citations
        {--dry-run : 只印會有多少文件與邊，不寫入}
        {--refresh-titles : 同步完再重抓被引用文件的官方標題，印出改前改後}';

    protected $description = '替站上所有文章同步來源節的引用（建文件、補刪引用邊、重算發布狀態；可重跑）';

    /** 引用述詞找不到或不能用：每篇都沒有建邊，回填等於沒做。 */
    private const PREDICATE_WARNINGS = ['citation_predicate_missing', 'citation_predicate_deprecated'];

    public function handle(ArticleCitationLinker $linker, DocumentationWriter $writer): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $refreshTitles = (bool) $this->option('refresh-titles');

        // 跟 Documentation::isArticle() 同一個條件：最小 id 的 post 分類
        if (Documentation::articleTypeId() === null) {
            $this->error('找不到 post 分類，沒有文章可以同步。');

            return self::FAILURE;
        }

        if ($dryRun) {
            Log::withContext(['dry_run' => true]);
            DB::beginTransaction();
        }

        try {
            $before = $this->snapshot();
            $articles = 0;
            $warnings = [];
            foreach ($this->articles() as $article) {
                // 先抓好要新建的文件的標題，不拿著 transaction 等網路（--dry-run 整批本來就在一個 transaction 裡）
                $titles = $linker->prefetchTitles([(string) $article->articleFields()->body]);
                $result = DB::transaction(fn () => $writer->lockCurrent($article) ? $linker->sync($article, 1, $titles) : null);
                if ($result === null) {
                    continue;
                }
                $articles++;
                foreach ($result as $warning) {
                    $warnings[$warning['code']][] = $article->id;
                }
            }
            $retitled = $refreshTitles
                ? $linker->refreshTitles($this->articles())
                : [];
            $after = $this->snapshot();
        } finally {
            if ($dryRun) {
                DB::rollBack();
                Log::withoutContext(['dry_run']);
            }
        }

        $this->table(['項目', '同步前', '同步後', '新增', '移除'], [
            $this->row('引文建立的文件（不含已刪除）', $before['documents'], $after['documents']),
            $this->row('其中已發布', $before['published'], $after['published']),
            $this->row('引用邊', $before['edges'], $after['edges']),
        ]);

        if ($refreshTitles) {
            $this->table(['文件 id', '原本的標題', '新的標題'], array_map(fn (array $change) => [$change['id'], $change['before'], $change['after']], $retitled));
            $this->info('改了 '.count($retitled).' 個文件的標題');
        }

        foreach ($warnings as $code => $articleIds) {
            $ids = array_values(array_unique($articleIds));
            $this->warn("警告 {$code}：".count($articleIds).' 筆，文章 id '.implode(', ', $ids));
        }

        Log::info('文章引文：回填完成。', [
            'dry_run' => $dryRun,
            'articles' => $articles,
            'documents' => count($after['documents']),
            'edges' => count($after['edges']),
            'published' => count($after['published']),
            'retitled' => count($retitled),
        ]);
        $this->info("共 {$articles} 篇文章".($dryRun ? '（--dry-run，已回滾，沒有寫入）' : ''));

        return array_intersect(array_keys($warnings), self::PREDICATE_WARNINGS) === [] ? self::SUCCESS : self::FAILURE;
    }

    /** @return LazyCollection<int, Documentation|Implementation> */
    private function articles(): LazyCollection
    {
        return Implementation::articles()->with('articleContent')->lazyById(100)
            ->concat(Documentation::articles()->lazyById(100));
    }

    /**
     * 引文建的文件（`citation_key` 有值、沒刪除）、其中已發布的，以及引用邊，都用識別字串表示，前後相減就是這次的變動。
     * 引用邊兩種存法的都算，含沿改用解析到引用述詞的舊述詞；述詞找不到時沒有邊可數。只算這支指令會跑的文章的：
     * 文章搬成作品之後，舊的那一列只是軟刪除，邊還留著，一起算同一條引用會變成兩條。
     *
     * @return array{documents: list<string>, published: list<string>, edges: list<string>}
     */
    private function snapshot(): array
    {
        $documents = Documentation::whereNotNull('citation_key')->get(['id', 'status']);

        $edges = [];
        foreach ([
            [ArticleCitationLinker::PREDICATE, EntityRelation::where('entity_type', 'documentation')->whereIn('subject_id', Documentation::articles()->select('id'))],
            [ArticleCitationLinker::WORK_PREDICATE, DocumentationImplementationLink::whereIn('implementation_id', Implementation::articles()->select('id'))],
        ] as [$predicate, $query]) {
            $relation = Relation::resolveByName($predicate);
            $rows = $relation === null ? [] : $query->whereIn('relation_id', Relation::idsResolvingTo($relation->id))->pluck('id');
            foreach ($rows as $id) {
                $edges[] = "{$predicate}:{$id}";
            }
        }

        return [
            'documents' => $documents->map(fn (Documentation $d) => (string) $d->id)->all(),
            'published' => $documents->filter(fn (Documentation $d) => $d->isPublished())->map(fn (Documentation $d) => (string) $d->id)->values()->all(),
            'edges' => $edges,
        ];
    }

    /**
     * @param  list<string>  $before
     * @param  list<string>  $after
     * @return list<string|int>
     */
    private function row(string $label, array $before, array $after): array
    {
        return [$label, count($before), count($after), count(array_diff($after, $before)), count(array_diff($before, $after))];
    }
}
