<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * 把文章從 `documentations` 搬成作品（`implementations` 加 `article_contents`）。
 *
 * 整支在一個 transaction 裡，任何一步不符就丟例外，全部退回，舊版程式照常服務。搬的東西：
 * - 文章本身：編號照 ARTICLES 固定加 11，舊網址才能一對一轉到新網址。標題、內文、日期、來源欄位、時間都逐字照搬；
 *   已發布的設為公開，草稿設為不公開。
 * - 連結：換成主詞是作品的述詞與能放它的連結表（LINKS），連結的時間照搬。舊的連結留著，跟舊文章一起等之後清掉。
 * - 段落單位：改掛到作品，同時把 `article_id` 清成 NULL。兩個外鍵都是連帶刪除，不清的話之後刪舊文章會把單位一起刪掉。
 * - `nomens`：出處改成作品與新編號。`predicate_id` 不改：它記的是當時讀到的主張。
 * - 舊文章標成軟刪除，不真的刪。
 *
 * 已軟刪除的文章也搬（不然重新匯入時會被當成新的），搬過去仍是已刪除，編號照流水號，不佔固定的那一段。
 *
 * 新舊編號的對照記在 `article_moves`。退回的 migration 平常不在這個資料夾，放在
 * `database/standby_migrations/move_articles_back_to_documentations.php`，怎麼上線寫在那支的說明。退回過的文章會留在
 * `article_moves`，再搬一次時沿用原本的作品編號，所以搬完之後才新增的文章，退回再搬編號也不變。
 *
 * 分三種情況：
 * - 沒有任何文章（全新的資料庫、測試環境）：跳過。正式環境有文件卻找不到文章（例如分類 `post` 改了名）會停下來：
 *   跳過會被記成跑過，之後就不會再搬。
 * - 已經搬過、沒有退回：什麼都不做。
 * - 對照表一篇都對不上、又不是正式環境：本機資料庫，文章編號本來就跟正式站不同，全部照流水號給，也不比對
 *   EXPECTED_LINKS。正式環境一篇都對不上就是資料錯了，會停下來。
 *
 * 什麼情況會停下來，見 `problems()`（動手之前，一次列出全部）與 `verify()`（動手之後）。訊息只列編號，不列標題與短名。
 * 動手之後才停下來時，資料全部退回，但 PostgreSQL 的流水號可能已經往前幾號（已刪除的文章用掉的）：只是跳號，沒有壞處。
 *
 * 用 `DB::table()`，不用 model：用 model 刪除文章會觸發事件，把它引用的文件全部改回草稿。
 *
 * PostgreSQL 先鎖住會讀寫的表（SHARE ROW EXCLUSIVE：擋寫入，不擋讀取），檢查完到搬完之間資料不會變；等超過 5 秒就放棄。
 * 讀取在 commit 之前都看到搬之前的樣子。
 *
 * **從開始部署到新版上線之間，不要新增、修改、刪除或匯入文章。** 搬的時候剛好送來的寫入會等到搬完才執行，改到的是
 * 已經標成刪除的舊文章：請求回 404，作品上也看不到這次修改。退回的 migration 遇到這種舊文章會停下來並列出編號。
 *
 * 搬的時候也不要合併技術：合併先鎖技術再改連結，這支先鎖連結表、寫入時外鍵才去鎖技術，可能互相等待。順序沒辦法排成
 * 一致（一般的寫入都是先改連結、再由外鍵鎖技術）。真的遇到時 PostgreSQL 會取消其中一邊：這支被取消的話全部退回，
 * 重新部署就會再跑一次；合併被取消的話，再合併一次就好。合併可能讓談到技術的連結變少，重新部署前先重跑唯讀查詢，
 * 條數不同就改 EXPECTED_LINKS。
 */
return new class extends Migration
{
    /**
     * 舊編號（`documentations.id`）=> [新編號（`implementations.id`）, 短名（`source_key`）]。
     *
     * 三個都對上才搬。`sha256:` 開頭的是短名的雜湊：那一篇還沒發布，短名不寫在公開的程式裡。
     *
     * @var array<int, array{0: int, 1: string}>
     */
    public const ARTICLES = [
        12 => [23, 'cloudflare-workers-spa-deployment-guide'],
        13 => [24, 'frontend-build-tooling-qa'],
        14 => [25, 'homepage-graph-visualization-design'],
        15 => [26, 'tech-logo-trademark'],
        16 => [27, 'token-saving-mechanisms-inventory'],
        17 => [28, 'article-list-information-behavior'],
        18 => [29, 'agent-memory-staleness'],
        19 => [30, 'ai-agent-layers-and-hooks'],
        20 => [31, 'cjk-long-text-typography-evidence'],
        21 => [32, 'sha256:2a594589aca0134f1c1be8b09b651c9cbb5fd5a7f2cacbd761b1808970c80691'],
        22 => [33, 'web-ui-motion-reference'],
    ];

    /**
     * ARTICLES 那幾篇連出去的連結，每個述詞各幾條。上線前用唯讀查詢核對，不同就改這裡。
     *
     * @var array<string, int>
     */
    public const EXPECTED_LINKS = ['about' => 17, 'aboutProject' => 2, 'influences' => 0, 'references' => 148];

    /**
     * 文章的四種連結：舊述詞 => 從哪裡搬到哪裡。位置是 [連結表, 文章那一欄, 另一端那一欄, 其他固定的欄位]。
     * 述詞有對應的只有這四對；用別的述詞連的沒有地方搬，會停下來。
     *
     * @var array<string, array{from: array{0: string, 1: string, 2: string, 3: array<string, string>}, to: array{0: string, 1: string, 2: string, 3: array<string, string>}, predicate: string}>
     */
    private const LINKS = [
        'about' => [
            'from' => ['documentation_technique', 'documentation_id', 'technique_id', []],
            'to' => ['technique_implementation', 'implementation_id', 'technique_id', []],
            'predicate' => 'techniqueDiscussedBy',
        ],
        'aboutProject' => [
            'from' => ['documentation_implementation', 'documentation_id', 'implementation_id', []],
            'to' => ['entity_relations', 'subject_id', 'object_id', ['entity_type' => 'implementation']],
            'predicate' => 'discussesProject',
        ],
        'influences' => [
            'from' => ['documentation_implementation', 'documentation_id', 'implementation_id', []],
            'to' => ['entity_relations', 'subject_id', 'object_id', ['entity_type' => 'implementation']],
            'predicate' => 'influencesProject',
        ],
        'references' => [
            'from' => ['entity_relations', 'subject_id', 'object_id', ['entity_type' => 'documentation']],
            'to' => ['documentation_implementation', 'implementation_id', 'documentation_id', []],
            'predicate' => 'documentReferencedBy',
        ],
    ];

    /** `documentations` 與 `article_contents` 同名、逐字照搬的欄位 */
    private const CONTENT = [
        'body', 'creation_date', 'source_repo', 'source_key', 'source_path',
        'source_blob_sha', 'source_commit_sha', 'source_imported_at', 'source_body_hash',
    ];

    /** 作品放不下的欄位，文章應該都是空的 */
    private const NOT_MOVED = ['url', 'uri', 'note', 'citation_key'];

    private const TABLES = [
        'documentations', 'implementations', 'article_contents', 'article_units', 'documentation_technique',
        'documentation_implementation', 'technique_implementation', 'entity_relations', 'nomens', 'res_labels',
    ];

    private const MOVES = 'article_moves';

    /**
     * 就是 ARTICLES。測試要換掉只有雜湊的那一篇的短名，才造得出對得上的資料。
     *
     * @var array<int, array{0: int, 1: string}>
     */
    public array $articles = self::ARTICLES;

    /**
     * 就是 EXPECTED_LINKS。再搬一次時會照當時的資料改條數，測試用自己造的資料，條數另外指定。
     *
     * @var array<string, int>
     */
    public array $expectedLinks = self::EXPECTED_LINKS;

    public function up(): void
    {
        // PostgreSQL 的 migrator 本來就會包 transaction；自己再包一層，SQLite 與直接呼叫時也一樣
        DB::transaction(function () {
            $post = $this->scopeId('post');
            if ($post === null || DB::table('documentations')->where('type', $post)->doesntExist()) {
                if (app()->isProduction() && DB::table('documentations')->exists()) {
                    throw new RuntimeException('搬移文章：有文件卻找不到任何文章（分類 post 可能改了名或已刪除），什麼都沒有改。');
                }
                Log::info('搬移文章：沒有文章，跳過');

                return;
            }

            if (DB::getDriverName() === 'pgsql') {
                DB::statement("SET LOCAL lock_timeout = '5s'");
                DB::statement('LOCK TABLE '.implode(', ', self::TABLES).' IN SHARE ROW EXCLUSIVE MODE');
            }

            $moves = Schema::hasTable(self::MOVES) ? DB::table(self::MOVES)->get() : collect();
            if ($moves->whereNull('reverted_at')->isNotEmpty()) {
                Log::info('搬移文章：已經搬過，沒有變動');

                return;
            }

            $articles = DB::table('documentations')->where('type', $post)->orderBy('id')->get()->keyBy('id');
            $known = $moves->pluck('implementation_id', 'documentation_id')->all();
            $production = app()->isProduction() || $this->matching($articles, $known) !== [];
            $fixed = ($production ? array_map(fn (array $article) => $article[0], $this->articles) : []) + $known;

            $problems = $this->problems($articles, $fixed, $known, $production);
            if ($problems !== []) {
                throw new RuntimeException('搬移文章：資料跟預期不同，什麼都沒有改：'.implode('；', $problems).'。');
            }

            $ids = $this->moveArticles($articles, $fixed);
            $links = $this->moveLinks($ids);
            $this->moveUnitsAndNomens($ids);
            $this->update(
                DB::table('documentations')->whereIn('id', array_keys($ids))->whereNull('deleted_at'),
                ['deleted_at' => now()],
                $articles->whereNull('deleted_at')->count(),
                '標成已刪除的舊文章',
            );
            $this->verify($articles, $ids, $links);

            // 不記編號與筆數：migrate 成功時的輸出會印在公開的部署日誌，已刪除的文章不是公開資料
            Log::info('搬移文章：完成');
        });
    }

    /**
     * 退回並拿掉 `article_moves`，只給本機與測試用；正式環境要退回時，照 `database/standby_migrations/` 那支的說明上線。
     */
    public function down(): void
    {
        DB::transaction(function () {
            (require database_path('standby_migrations/move_articles_back_to_documentations.php'))->up();
            Schema::dropIfExists(self::MOVES);
        });
    }

    /**
     * 動手之前的檢查，列出所有不符的地方。
     *
     * @param  Collection<int, object>  $articles  全部的文章，含已軟刪除的，以編號為鍵
     * @param  array<int, int>  $fixed  固定編號的文章：舊編號 => 新編號
     * @param  array<int, int>  $known  以前搬過又退回的文章：舊編號 => 新編號
     * @return list<string>
     */
    private function problems(Collection $articles, array $fixed, array $known, bool $production): array
    {
        $ids = $articles->keys()->all();
        $list = fn (iterable $values) => collect($values)->implode('、');
        $problems = [];

        if ($production) {
            $missing = array_diff(array_keys($this->articles), $this->matching($articles, $known));
            if ($missing !== []) {
                $problems[] = "這幾篇找不到、已刪除，或來源的短名不同：{$list($missing)}";
            }
            $extra = $articles->whereNull('deleted_at')->keys()->diff(array_keys($fixed));
            if ($extra->isNotEmpty()) {
                $problems[] = "有對照表以外的文章：{$list($extra)}";
            }
        }

        $withoutBody = $articles->whereNull('body')->keys();
        if ($withoutBody->isNotEmpty()) {
            $problems[] = "這幾篇的內文是 NULL，作品的內文必填，搬過去會變成空字串：{$list($withoutBody)}";
        }
        foreach (self::NOT_MOVED as $column) {
            $filled = $articles->filter(fn (object $article) => (string) $article->$column !== '')->keys();
            if ($filled->isNotEmpty()) {
                $problems[] = "作品沒有地方放 {$column}，這幾篇卻有值：{$list($filled)}";
            }
        }

        $taken = DB::table('implementations')->whereIn('id', $fixed)->orderBy('id')->pluck('id');
        if ($taken->isNotEmpty()) {
            $problems[] = "implementations 的這幾號已經有資料（含不公開與已軟刪除的）：{$list($taken)}";
        }
        if ($fixed !== [] && $this->lastImplementationId() < max($fixed)) {
            $problems[] = 'implementations 的流水號還沒推過 '.max($fixed).'，之後新增的專案會撞號';
        }
        $leftovers = $this->leftovers($fixed);
        if ($leftovers !== []) {
            $problems[] = "新編號上有別的資料留下的紀錄：{$list($leftovers)}";
        }
        if (DB::table('article_contents')->exists() || DB::table('article_units')->whereNotNull('implementation_id')->exists()) {
            $problems[] = '已經有文章內容或段落單位存在作品底下';
        }
        if ($this->orphanUnits()->exists()) {
            $problems[] = '原本就有段落單位不屬於任何文章';
        }

        $predicates = [...array_keys(self::LINKS), ...array_column(self::LINKS, 'predicate')];
        $unusable = array_diff($predicates, array_keys($this->predicateIds()));
        if ($unusable !== []) {
            $problems[] = "述詞不存在、已刪除或已棄用：{$list($unusable)}";
        }
        if ($this->scopeId('work') === null) {
            $problems[] = '找不到分類 work';
        }

        foreach (self::LINKS as $name => $link) {
            if ($production) {
                $relationId = $this->predicateIds()[$name] ?? 0;
                $count = $this->rows($link['from'], array_keys($this->articles))->where('relation_id', $relationId)->count();
                if ($count !== $this->expectedLinks[$name]) {
                    $problems[] = "{$name} 預期 ".$this->expectedLinks[$name]." 條，實際 {$count} 條";
                }
            }
        }
        foreach ($this->places('from') as $place) {
            $names = array_keys(array_filter(self::LINKS, fn (array $link) => $link['from'] === $place));
            $other = $this->rows($place, $ids)->whereNotIn('relation_id', array_intersect_key($this->predicateIds(), array_flip($names)))->pluck($place[1])->unique();
            if ($other->isNotEmpty()) {
                $problems[] = "{$place[0]} 有 ".implode('、', $names)." 以外的連結，沒有對應的新述詞，文章：{$list($other)}";
            }
        }
        $cited = DB::table('entity_relations')->where('entity_type', 'documentation')->whereIn('object_id', $ids)->distinct()->pluck('object_id');
        if ($cited->isNotEmpty()) {
            $problems[] = "有別的文件連到這幾篇文章：{$list($cited)}";
        }
        // entity_relations 沒有外鍵，搬過去的那張表有
        $dangling = $this->rows(self::LINKS['references']['from'], $ids)->whereNotIn('object_id', DB::table('documentations')->pluck('id'))->pluck('subject_id')->unique();
        if ($dangling->isNotEmpty()) {
            $problems[] = "引用的文件已經不在，文章：{$list($dangling)}";
        }

        return $problems;
    }

    /**
     * 編號與短名都跟 ARTICLES 相同、沒刪除的文章。以前搬過又退回的，中間刪掉也算：編號早就確定，刪除是搬過之後的修改。
     *
     * @param  Collection<int, object>  $articles
     * @param  array<int, int>  $known
     * @return list<int>
     */
    private function matching(Collection $articles, array $known): array
    {
        return collect($this->articles)
            ->filter(function (array $expected, int $id) use ($articles, $known) {
                $article = $articles->get($id);
                $key = (string) $article?->source_key;

                return $article !== null && ($article->deleted_at === null || isset($known[$id])) && in_array($expected[1], [$key, 'sha256:'.hash('sha256', $key)], true);
            })
            ->keys()
            ->all();
    }

    /**
     * 沒有外鍵的表，列可能比它指到的作品活得久。新文章用了同一個編號，這些紀錄就會算到它頭上。
     *
     * @param  array<int, int>  $newIds
     * @return list<string> 有殘留的表
     */
    private function leftovers(array $newIds): array
    {
        $references = [['nomens', 'context_type', 'context_id'], ['nomens', 'res_type', 'res_id'], ['res_labels', 'res_type', 'res_id'],
            ['entity_relations', 'entity_type', 'subject_id'], ['entity_relations', 'entity_type', 'object_id']];

        return collect($references)
            ->filter(fn (array $reference) => DB::table($reference[0])->where($reference[1], 'implementation')->whereIn($reference[2], $newIds)->exists())
            ->map(fn (array $reference) => "{$reference[0]}.{$reference[2]}")
            ->values()
            ->all();
    }

    /** 流水號已經用掉的最大編號；下一個新專案一定比它大 */
    private function lastImplementationId(): int
    {
        if (DB::getDriverName() !== 'pgsql') {
            return (int) DB::table('sqlite_sequence')->where('name', 'implementations')->value('seq');
        }

        $sequence = DB::scalar("SELECT pg_get_serial_sequence('implementations', 'id')");
        if ($sequence === null) {
            return 0;
        }
        // is_called 是 false 時，下一個拿到的就是 last_value 本身
        $state = DB::selectOne("SELECT last_value, is_called FROM {$sequence}");

        return (int) $state->last_value - ($state->is_called ? 0 : 1);
    }

    /**
     * @param  Collection<int, object>  $articles
     * @param  array<int, int>  $fixed
     * @return array<int, int> 舊編號 => 新編號
     */
    private function moveArticles(Collection $articles, array $fixed): array
    {
        if (! Schema::hasTable(self::MOVES)) {
            Schema::create(self::MOVES, function (Blueprint $table) {
                $table->unsignedBigInteger('documentation_id')->primary()->comment('文章在 documentations 的編號；不加外鍵，兩邊的列刪掉後紀錄還要在');
                $table->unsignedBigInteger('implementation_id')->unique()->comment('文章在 implementations 的編號；不加外鍵，理由同上');
                $table->timestamp('documentation_updated_at')->nullable()->comment('搬的當下舊文章的 updated_at；之後不同，就是搬完又有人寫到舊的那一列');
                $table->timestamp('reverted_at')->nullable()->comment('退回 documentations 的時間；現在是作品的是空值');
                $table->json('reverted')->nullable()->comment('最近一次退回時刪掉的作品、內容與連結，刪掉前的整列');
            });
        }

        $type = $this->scopeId('work');
        $ids = [];
        foreach ($articles as $old => $article) {
            $work = [
                'type' => $type,
                'title' => $article->title,
                'is_visible' => (int) $article->status === 1, // 1 是已發布；0 與 NULL 都是草稿
                'created_at' => $article->created_at,
                'updated_at' => $article->updated_at,
                'deleted_at' => $article->deleted_at,
            ];
            $new = $fixed[$old] ?? null;
            if ($new === null) {
                $new = (int) DB::table('implementations')->insertGetId($work);
            } else {
                DB::table('implementations')->insert(['id' => $new] + $work);
            }

            DB::table('article_contents')->insert([
                'implementation_id' => $new,
                'created_at' => $article->created_at,
                'updated_at' => $article->updated_at,
                ...array_intersect_key((array) $article, array_flip(self::CONTENT)),
            ]);
            DB::table(self::MOVES)->updateOrInsert(['documentation_id' => $old], ['implementation_id' => $new, 'documentation_updated_at' => $article->updated_at, 'reverted_at' => null]);
            $ids[$old] = $new;
        }

        return $ids;
    }

    /**
     * @param  array<int, int>  $ids  舊編號 => 新編號
     * @return array<string, list<array<int, mixed>>> 搬到哪張連結表 => 搬過去應該有的連結（`pairs()` 的形狀）
     */
    private function moveLinks(array $ids): array
    {
        // 先全部讀出來：連到專案的與連到文件的互換連結表，邊讀邊寫會讀到剛寫進去的
        $predicateIds = $this->predicateIds();
        $before = [];
        foreach (self::LINKS as $name => $link) {
            $before[$name] = $this->rows($link['from'], array_keys($ids))->where('relation_id', $predicateIds[$name]);
        }

        $moved = [];
        foreach (self::LINKS as $name => $link) {
            [, $oldArticle, $oldOther] = $link['from'];
            [$table, $article, $other, $extra] = $link['to'];
            $rows = $before[$name]->map(fn (object $row) => $extra + [
                $article => $ids[$row->$oldArticle],
                $other => $row->$oldOther,
                'relation_id' => $predicateIds[$link['predicate']],
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ])->values();
            DB::table($table)->insert($rows->all());
            $moved[$table] = [...$moved[$table] ?? [], ...$rows->map(fn (array $row) => (object) $row)];
        }

        return collect($this->places('to'))
            ->mapWithKeys(fn (array $place) => [$place[0] => $this->pairs(collect($moved[$place[0]]), $place)])
            ->all();
    }

    /** @param  array<int, int>  $ids */
    private function moveUnitsAndNomens(array $ids): void
    {
        foreach ($ids as $old => $new) {
            $units = DB::table('article_units')->where('article_id', $old);
            $this->update($units, ['implementation_id' => $new, 'article_id' => null], $units->count(), "文章 {$old} 的段落單位");

            $nomens = DB::table('nomens')->where(['context_type' => 'documentation', 'context_id' => $old]);
            $this->update($nomens, ['context_type' => 'implementation', 'context_id' => $new], $nomens->count(), "文章 {$old} 的 nomens");
        }
    }

    /**
     * 動手之後的檢查：搬過去的跟原本的逐欄相同，沒有漏、沒有多。
     *
     * @param  Collection<int, object>  $articles
     * @param  array<int, int>  $ids
     * @param  array<string, list<array<int, mixed>>>  $links  連結表 => 應該有的連結
     */
    private function verify(Collection $articles, array $ids, array $links): void
    {
        $moved = DB::table('implementations')
            ->join('article_contents', 'article_contents.implementation_id', '=', 'implementations.id')
            ->whereIn('implementations.id', $ids)
            ->get(['implementations.*', ...array_map(fn (string $column) => "article_contents.{$column}", self::CONTENT)])
            ->keyBy('id');
        $copied = [...self::CONTENT, 'title', 'created_at', 'updated_at', 'deleted_at'];
        foreach ($ids as $old => $new) {
            foreach ($copied as $column) {
                if (! $moved->has($new) || $moved[$new]->$column !== $articles[$old]->$column) {
                    throw new RuntimeException("搬移文章：文章 {$old} 搬過去的 {$column} 跟原本不同，全部取消");
                }
            }
            if ((bool) $moved[$new]->is_visible !== ((int) $articles[$old]->status === 1)) {
                throw new RuntimeException("搬移文章：文章 {$old} 搬過去的公開狀態不對，全部取消");
            }
        }

        foreach ($this->places('to') as $place) {
            if ($this->pairs($this->rows($place, $ids), $place) !== $links[$place[0]]) {
                throw new RuntimeException("搬移文章：{$place[0]} 的連結搬過去的跟原本不同，全部取消");
            }
        }

        // 兩欄都空的單位不屬於任何文章，之後也找不回來
        if ($this->orphanUnits()->exists()) {
            throw new RuntimeException('搬移文章：有段落單位不屬於任何文章，全部取消');
        }
    }

    /** 兩欄都是空的段落單位 */
    private function orphanUnits(): Builder
    {
        return DB::table('article_units')->whereNull('article_id')->whereNull('implementation_id');
    }

    /**
     * 條件式改寫並核對筆數，不同就丟例外。
     *
     * @param  array<string, mixed>  $values
     */
    private function update(Builder $query, array $values, int $expected, string $what): void
    {
        $affected = $query->update($values);
        if ($affected !== $expected) {
            throw new RuntimeException("搬移文章：{$what}預期改 {$expected} 列，實際 {$affected} 列，全部取消");
        }
    }

    /**
     * LINKS 用到的位置，不重複；兩種述詞可以在同一個位置。
     *
     * @param  'from'|'to'  $side
     * @return list<array{0: string, 1: string, 2: string, 3: array<string, string>}>
     */
    private function places(string $side): array
    {
        return array_values(array_unique(array_column(self::LINKS, $side), SORT_REGULAR));
    }

    /**
     * 這幾篇文章在某個位置的連結。
     *
     * @param  array{0: string, 1: string, 2: string, 3: array<string, string>}  $place  LINKS 的 `from` 或 `to`
     * @param  array<int, int>  $articleIds
     * @return Collection<int, object>
     */
    private function rows(array $place, array $articleIds): Collection
    {
        [$table, $article, , $extra] = $place;

        return DB::table($table)->where($extra)->whereIn($article, $articleIds)->orderBy('id')->get();
    }

    /**
     * 連結化成 [文章, 另一端, 述詞, 建立時間, 更新時間] 再排序，預期的與實際的才比得起來。
     *
     * @param  Collection<int, object>  $rows
     * @param  array{0: string, 1: string, 2: string, 3: array<string, string>}  $place
     * @return list<array<int, mixed>>
     */
    private function pairs(Collection $rows, array $place): array
    {
        [, $article, $other] = $place;

        return $rows
            ->map(fn (object $row) => [$row->$article, $row->$other, $row->relation_id, $row->created_at, $row->updated_at])
            ->sort()
            ->values()
            ->all();
    }

    /** @return array<string, int> 能用的述詞（沒刪除、沒棄用）：名稱 => id */
    private function predicateIds(): array
    {
        return DB::table('relations')
            ->whereIn('name', [...array_keys(self::LINKS), ...array_column(self::LINKS, 'predicate')])
            ->whereNull('deleted_at')
            ->whereNull('deprecated_at')
            ->pluck('id', 'name')
            ->all();
    }

    /** 同名的取編號最小的，跟程式判斷「是不是文章」用同一筆 */
    private function scopeId(string $name): ?int
    {
        return DB::table('scopes')->where('name', $name)->whereNull('deleted_at')->min('id');
    }
};
