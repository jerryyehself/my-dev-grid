<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * 退回 `move_articles_from_documentations_to_implementations`：把所有文章從作品搬回 `documentations`。
 *
 * **平常的部署不會跑這支**：`php artisan migrate` 只讀 `database/migrations/`，不讀這個資料夾。
 *
 * 要用時（搬完之後發現資料有錯）：
 * 1. 先備份資料庫。
 * 2. 開一個上線 PR，把這個檔案複製到 `database/migrations/<當天的時間戳記>_move_articles_back_to_documentations.php`，
 *    同時還原只寫作品的程式，否則退回之後新增的文章又會寫到作品底下。
 * 3. 照一般流程上線。部署期間不要新增、修改、刪除或匯入文章，理由見搬家那支的說明；跟合併技術互相等待而被取消時，
 *    資料全部退回，重新部署就好。
 *
 * 退回之後要再搬一次：
 * 1. 把搬家那支**複製**一份，檔名換成比退回那支晚的時間戳記；原本那份留著，它已經跑過，不會再跑。測試會自動改用最新的那一份。
 * 2. 重跑一次上線前的唯讀查詢，照結果改新那份的 `EXPECTED_LINKS`。退回之後改過或重新匯入過文章，條數就會不同；
 *    搬過又刪掉的文章也算在內（刪除不會刪連結）。
 * 3. 搬家那支不認得文章引用文章（`referencesWork`，退回後是 `references` 連到另一篇文章），會停下來。目前沒有程式寫這種連結；
 *    有的話，同一個上線 PR 多放兩支 migration：新那份之前先刪掉它們；新那份之後，把 `article_moves.reverted`
 *    裡 `entity_relations` 的 `referencesWork` 原樣插回去（不帶 id）。作品的編號不變，兩端不用換。
 * 4. 退回之後才新增的文章不在對照表裡，也會停下來：先決定它的作品編號（沒有用過、流水號已經推過它，而且不能是
 *    12–22：那是搬走的文章的舊編號，舊網址要靠它轉到新網址），加進新那份的 `ARTICLES` 與 `ArticleIdMap`。寫死對照表的測試是故意的，要一起改。
 * 搬過的每一篇，包括搬完之後才新增的、以及中間刪掉的，都會拿回第一次的作品編號。
 *
 * 做什麼（一個 transaction，任何一步不符就全部取消）：
 * - 搬過去的文章（`article_moves` 有紀錄）：把作品現在的標題、內文、日期、來源、公開狀態與連結寫回舊的那一列，
 *   解除軟刪除。搬完之後的修改都會留下；搬完之後在後台刪掉的，退回後也是已刪除。
 * - 搬完之後才新增的文章：在 `documentations` 新增一列，沿用同一個編號，網址不變。編號已經有人用就停下來。
 * - 段落單位先掛回文章，再刪作品：兩個外鍵都是連帶刪除，順序反過來單位會全部消失。
 * - 真的刪掉作品，不是軟刪除：軟刪除的列還佔著編號，就不能用同樣的編號再搬一次。刪之前整列存進 `article_moves.reverted`。
 *
 * 舊的資料模型放不下的東西（LINKS 以外的連結、作品自己的別名）會讓它停下來，不默默丟掉。後台可以選到沒有對應的述詞
 * （例如 `usedBy`、`isBasedOnProject`），停在這裡時先在後台把那幾條連結換成有對應的述詞。
 *
 * 搬完之後又被寫入的舊文章（部署期間有人存檔）也會讓它停下來：這次修改只在舊的那一列，作品沒有，直接退回會被蓋掉。
 * 先比對舊文章跟作品，要留的補到作品上；再刪掉掛在舊文章底下的 `article_units` 與 `nomens`，把舊文章的 `updated_at`
 * 改回 `article_moves.documentation_updated_at`，然後重新部署。退回完成後跑一次 `php artisan articles:sync-citations`：
 * 舊文章被寫入或刪除時，它引用的文件會一起改回草稿，要靠這支指令重算。
 * 只改了連結（標題、內文、狀態都沒動）的寫入查不出來，不會停，那次修改會不見；存檔的人當時看到的是 404。
 */
return new class extends Migration
{
    /**
     * 文章的連結：作品用的述詞 => 退回到哪裡。位置是 [連結表, 文章那一欄, 另一端那一欄, 其他固定的欄位]。
     * 另一端也是文章的只有 `referencesWork`，它的另一端也要換回舊編號。
     *
     * @var array<string, array{from: array{0: string, 1: string, 2: string, 3: array<string, string>}, to: array{0: string, 1: string, 2: string, 3: array<string, string>}, predicate: string}>
     */
    private const LINKS = [
        'techniqueDiscussedBy' => ['from' => self::WORK_TECHNIQUES, 'to' => ['documentation_technique', 'documentation_id', 'technique_id', []], 'predicate' => 'about'],
        'documentReferencedBy' => ['from' => self::WORK_DOCUMENTS, 'to' => self::DOCUMENT_DOCUMENTS, 'predicate' => 'references'],
        self::BETWEEN_ARTICLES => ['from' => self::WORK_WORKS, 'to' => self::DOCUMENT_DOCUMENTS, 'predicate' => 'references'],
        'discussesProject' => ['from' => self::WORK_WORKS, 'to' => self::DOCUMENT_PROJECTS, 'predicate' => 'aboutProject'],
        'influencesProject' => ['from' => self::WORK_WORKS, 'to' => self::DOCUMENT_PROJECTS, 'predicate' => 'influences'],
    ];

    private const BETWEEN_ARTICLES = 'referencesWork';

    private const WORK_TECHNIQUES = ['technique_implementation', 'implementation_id', 'technique_id', []];

    private const WORK_DOCUMENTS = ['documentation_implementation', 'implementation_id', 'documentation_id', []];

    private const WORK_WORKS = ['entity_relations', 'subject_id', 'object_id', ['entity_type' => 'implementation']];

    private const DOCUMENT_DOCUMENTS = ['entity_relations', 'subject_id', 'object_id', ['entity_type' => 'documentation']];

    private const DOCUMENT_PROJECTS = ['documentation_implementation', 'documentation_id', 'implementation_id', []];

    /** 作品這一邊有連結的三個位置，不分述詞；每個位置是不同的表 */
    private const PLACES = [self::WORK_TECHNIQUES, self::WORK_DOCUMENTS, self::WORK_WORKS];

    /** `documentations` 與 `article_contents` 同名、逐字照搬的欄位 */
    private const CONTENT = [
        'body', 'creation_date', 'source_repo', 'source_key', 'source_path',
        'source_blob_sha', 'source_commit_sha', 'source_imported_at', 'source_body_hash',
    ];

    private const TABLES = [
        'documentations', 'implementations', 'article_contents', 'article_units', 'documentation_technique',
        'documentation_implementation', 'technique_implementation', 'entity_relations', 'nomens', 'res_labels',
    ];

    private const MOVES = 'article_moves';

    public function up(): void
    {
        DB::transaction(function () {
            $moves = Schema::hasTable(self::MOVES) ? DB::table(self::MOVES)->whereNull('reverted_at')->orderBy('implementation_id')->get() : collect();
            // 有搬過的紀錄、內容卻全部不見時不能跳過：會被記成跑過，由 problems() 停下來
            if ($moves->isEmpty() && DB::table('article_contents')->doesntExist()) {
                Log::info('搬回文章：沒有存成作品的文章，跳過');

                return;
            }

            if (DB::getDriverName() === 'pgsql') {
                DB::statement("SET LOCAL lock_timeout = '5s'");
                DB::statement('LOCK TABLE '.implode(', ', self::TABLES).' IN SHARE ROW EXCLUSIVE MODE');
            }

            $works = DB::table('implementations')->whereIn('id', DB::table('article_contents')->select('implementation_id'))->orderBy('id')->get()->keyBy('id');
            $contents = DB::table('article_contents')->get()->keyBy('implementation_id');
            $moved = $moves->pluck('documentation_id', 'implementation_id')->all();
            // 搬完之後才新增的沿用同一個編號
            $ids = $works->mapWithKeys(fn (object $work, int $id) => [$id => $moved[$id] ?? $id])->all();

            $problems = $this->problems($ids, $moved, $moves->pluck('documentation_updated_at', 'documentation_id')->all());
            if ($problems !== []) {
                throw new RuntimeException('搬回文章：有資料放不回去，什麼都沒有改：'.implode('；', $problems).'。');
            }

            $links = collect(self::PLACES)->mapWithKeys(fn (array $place) => [$place[0] => $this->rows($place, array_keys($ids))])->all();
            $this->saveOriginals($works, $contents, $links, $ids);
            $this->writeDocumentations($works, $contents, $ids, $moved);
            $this->moveUnitsAndNomens($ids);
            $this->writeLinks($ids);
            $this->deleteWorks($ids, $links);
            $this->verify($works, $contents, $ids);

            Log::info('搬回文章：完成');
        });
    }

    /** 刻意不做事：要再搬過去，重跑搬家那支（見類別說明）。 */
    public function down(): void
    {
        //
    }

    /**
     * 動手之前的檢查，列出所有不符的地方。
     *
     * @param  array<int, int>  $ids  作品編號 => 文件編號
     * @param  array<int, int>  $moved  搬過來的那些：作品編號 => 文件編號
     * @param  array<int, string|null>  $updatedAt  搬的當下舊文章的 `updated_at`：文件編號 => 時間
     * @return list<string>
     */
    private function problems(array $ids, array $moved, array $updatedAt): array
    {
        $list = fn (iterable $values) => collect($values)->implode('、');
        $problems = [];

        $gone = array_diff_key($moved, $ids);
        if ($gone !== []) {
            $problems[] = "這幾號作品或它的內容已經不在：{$list(array_keys($gone))}";
        }
        $intact = DB::table('documentations')->whereIn('id', $moved)->where('type', $this->postScopeId())->whereNotNull('deleted_at')->pluck('id')->all();
        $changed = array_diff($moved, $intact);
        if ($changed !== []) {
            $problems[] = "這幾號舊文章已經不在、被還原，或不再是文章：{$list($changed)}";
        }
        $written = collect([
            DB::table('documentations')->whereIn('id', $moved)->get(['id', 'updated_at'])->filter(fn (object $row) => $row->updated_at !== $updatedAt[$row->id])->pluck('id'),
            DB::table('article_units')->whereIn('article_id', $moved)->pluck('article_id'),
            DB::table('nomens')->where('context_type', 'documentation')->whereIn('context_id', $moved)->pluck('context_id'),
        ])->flatten()->unique()->sort();
        if ($written->isNotEmpty()) {
            $problems[] = "這幾號舊文章在搬完之後又被寫入過（部署期間有人存檔），作品沒有這次修改，處理方式見這支的說明：{$list($written)}";
        }
        if ($this->postScopeId() === null) {
            $problems[] = '找不到分類 post';
        }
        $taken = DB::table('documentations')->whereIn('id', array_diff_key($ids, $moved))->orderBy('id')->pluck('id');
        if ($taken->isNotEmpty()) {
            $problems[] = "documentations 的這幾號已經有資料，搬完之後新增的文章放不回去：{$list($taken)}";
        }

        $unusable = array_diff([...array_keys(self::LINKS), ...array_column(self::LINKS, 'predicate')], array_keys($this->predicateIds()));
        if ($unusable !== []) {
            $problems[] = "找不到述詞：{$list($unusable)}";
        }
        $names = array_flip($this->predicateIds());
        foreach (self::PLACES as $place) {
            $other = $this->rows($place, array_keys($ids))->reject(function (object $row) use ($place, $names, $ids) {
                $name = $names[$row->relation_id] ?? null;

                return $name !== null && (self::LINKS[$name]['from'] ?? null) === $place
                    // 連到作品的只有引用別的文章這一種可以指到文章，其他的另一端會跟著被刪掉
                    && ($place !== self::WORK_WORKS || isset($ids[$row->object_id]) === ($name === self::BETWEEN_ARTICLES));
            });
            if ($other->isNotEmpty()) {
                $problems[] = "{$place[0]} 有放不回去的連結，文章：{$list($other->pluck($place[1])->unique())}";
            }
        }

        $works = array_keys($ids);
        $references = [
            '別的作品連到' => DB::table('entity_relations')->where('entity_type', 'implementation')->whereIn('object_id', $works)->whereNotIn('subject_id', $works),
            'nomens 對上' => DB::table('nomens')->where('res_type', 'implementation')->whereIn('res_id', $works),
            'res_labels 指到' => DB::table('res_labels')->where('res_type', 'implementation')->whereIn('res_id', $works),
        ];
        foreach ($references as $what => $query) {
            if ($query->exists()) {
                $problems[] = "{$what}存成作品的文章，刪掉作品會讓它指到不存在的列";
            }
        }

        return $problems;
    }

    /**
     * 要刪的列先整列存起來。
     *
     * @param  Collection<int, object>  $works
     * @param  Collection<int, object>  $contents
     * @param  array<string, Collection<int, object>>  $links  連結表 => 列
     * @param  array<int, int>  $ids
     */
    private function saveOriginals(Collection $works, Collection $contents, array $links, array $ids): void
    {
        if (! Schema::hasTable(self::MOVES)) {
            // 結構跟搬家那支建的相同；沒搬過、文章一開始就存成作品的資料庫才會走到這裡
            Schema::create(self::MOVES, function (Blueprint $table) {
                $table->unsignedBigInteger('documentation_id')->primary();
                $table->unsignedBigInteger('implementation_id')->unique();
                $table->timestamp('documentation_updated_at')->nullable();
                $table->timestamp('reverted_at')->nullable();
                $table->json('reverted')->nullable();
            });
        }

        foreach ($ids as $work => $document) {
            DB::table(self::MOVES)->updateOrInsert(['documentation_id' => $document], [
                'implementation_id' => $work,
                'reverted_at' => now(),
                'reverted' => json_encode([
                    'implementations' => $works[$work],
                    'article_contents' => $contents[$work],
                    ...collect(self::PLACES)->mapWithKeys(fn (array $place) => [$place[0] => $links[$place[0]]->where($place[1], $work)->values()]),
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
        }
    }

    /**
     * @param  Collection<int, object>  $works
     * @param  Collection<int, object>  $contents
     * @param  array<int, int>  $ids
     * @param  array<int, int>  $moved
     */
    private function writeDocumentations(Collection $works, Collection $contents, array $ids, array $moved): void
    {
        foreach ($ids as $work => $document) {
            $values = $this->documentationValues($works[$work], $contents[$work]);

            if (! isset($moved[$work])) {
                DB::table('documentations')->insert([
                    'id' => $document,
                    'type' => $this->postScopeId(),
                    'status' => (int) $works[$work]->is_visible,
                    'created_at' => $works[$work]->created_at,
                ] + $values);

                continue;
            }

            $row = DB::table('documentations')->where('id', $document);
            // 公開狀態沒變就不動：草稿的 status 可能是 0 或 NULL，兩種意思相同，不改寫它
            $published = (int) $row->value('status') === 1;
            if ($published !== (bool) $works[$work]->is_visible) {
                $values['status'] = (int) $works[$work]->is_visible;
            }
            $this->affect($row->update($values), 1, "舊文章 {$document}");
        }

        // PostgreSQL 指定編號新增不會推流水號，下一筆新文件會撞主鍵；SQLite 會自己推
        $sequence = DB::getDriverName() === 'pgsql' ? DB::scalar("SELECT pg_get_serial_sequence('documentations', 'id')") : null;
        if ($sequence !== null) {
            DB::select("SELECT setval(CAST(? AS regclass), GREATEST((SELECT last_value FROM {$sequence}), (SELECT max(id) FROM documentations)))", [$sequence]);
        }
    }

    /** @return array<string, mixed> 作品現在的內容，換成 `documentations` 的欄位；公開狀態另外處理 */
    private function documentationValues(object $work, object $content): array
    {
        return [
            'title' => $work->title,
            'updated_at' => $work->updated_at,
            'deleted_at' => $work->deleted_at,
            ...array_intersect_key((array) $content, array_flip(self::CONTENT)),
        ];
    }

    /** @param  array<int, int>  $ids */
    private function moveUnitsAndNomens(array $ids): void
    {
        foreach ($ids as $work => $document) {
            $units = DB::table('article_units')->where('implementation_id', $work);
            $expected = $units->count();
            $this->affect($units->update(['article_id' => $document, 'implementation_id' => null]), $expected, "作品 {$work} 的段落單位");

            $nomens = DB::table('nomens')->where(['context_type' => 'implementation', 'context_id' => $work]);
            $expected = $nomens->count();
            $this->affect($nomens->update(['context_type' => 'documentation', 'context_id' => $document]), $expected, "作品 {$work} 的 nomens");
        }
    }

    /**
     * 讓舊文章的連結變成跟作品現在的一樣：搬完之後新增的補上、取消的刪掉、沒變的留著原本那一列。
     *
     * @param  array<int, int>  $ids
     */
    private function writeLinks(array $ids): void
    {
        $relationIds = $this->predicateIds();
        $wanted = [];
        foreach (self::LINKS as $name => $link) {
            [, $work, $other] = $link['from'];
            [$table, $article, $target, $extra] = $link['to'];
            foreach ($this->rows($link['from'], array_keys($ids))->where('relation_id', $relationIds[$name]) as $row) {
                $key = $extra + [
                    $article => $ids[$row->$work],
                    $target => $name === self::BETWEEN_ARTICLES ? $ids[$row->$other] : $row->$other,
                    'relation_id' => $relationIds[$link['predicate']],
                ];
                $wanted[$table][] = [$key, ['created_at' => $row->created_at, 'updated_at' => $row->updated_at]];
            }
        }

        foreach (array_unique(array_column(self::LINKS, 'to'), SORT_REGULAR) as $place) {
            $kept = [];
            foreach ($wanted[$place[0]] ?? [] as [$key, $times]) {
                DB::table($place[0])->updateOrInsert($key, $times);
                $kept[] = DB::table($place[0])->where($key)->value('id');
            }
            [$table, $article, , $extra] = $place;
            DB::table($table)->where($extra)->whereIn($article, $ids)->whereNotIn('id', $kept)->delete();
        }
    }

    /**
     * 段落單位已經掛回文章之後才能呼叫。
     *
     * @param  array<int, int>  $ids
     * @param  array<string, Collection<int, object>>  $links  作品的連結，連結表 => 列
     */
    private function deleteWorks(array $ids, array $links): void
    {
        $works = array_keys($ids);
        if (DB::table('article_units')->whereIn('implementation_id', $works)->exists()) {
            throw new RuntimeException('搬回文章：還有段落單位掛在作品底下，刪掉作品會連單位一起刪，全部取消');
        }

        foreach ($links as $table => $rows) {
            $this->affect(DB::table($table)->whereIn('id', $rows->pluck('id'))->delete(), $rows->count(), "{$table} 的作品連結");
        }
        $this->affect(DB::table('article_contents')->whereIn('implementation_id', $works)->delete(), count($works), '作品的內容');
        $this->affect(DB::table('implementations')->whereIn('id', $works)->delete(), count($works), '作品');
    }

    /**
     * 動手之後的檢查：退回的文章跟作品刪掉前逐欄相同。
     *
     * @param  Collection<int, object>  $works
     * @param  Collection<int, object>  $contents
     * @param  array<int, int>  $ids
     */
    private function verify(Collection $works, Collection $contents, array $ids): void
    {
        $documents = DB::table('documentations')->whereIn('id', $ids)->get()->keyBy('id');
        foreach ($ids as $work => $document) {
            foreach ($this->documentationValues($works[$work], $contents[$work]) as $column => $value) {
                if ($value !== $documents[$document]->$column) {
                    throw new RuntimeException("搬回文章：文章 {$document} 退回的 {$column} 跟作品不同，全部取消");
                }
            }
            if (((int) $documents[$document]->status === 1) !== (bool) $works[$work]->is_visible) {
                throw new RuntimeException("搬回文章：文章 {$document} 退回的公開狀態不對，全部取消");
            }
        }

        if (DB::table('article_units')->whereNull('article_id')->whereNull('implementation_id')->exists()) {
            throw new RuntimeException('搬回文章：有段落單位不屬於任何文章，全部取消');
        }
    }

    private function affect(int $affected, int $expected, string $what): void
    {
        if ($affected !== $expected) {
            throw new RuntimeException("搬回文章：{$what}預期 {$expected} 列，實際 {$affected} 列，全部取消");
        }
    }

    /**
     * 這幾篇文章在某個位置的連結，不分述詞。
     *
     * @param  array{0: string, 1: string, 2: string, 3: array<string, string>}  $place  LINKS 裡的位置
     * @param  list<int>  $works
     * @return Collection<int, object>
     */
    private function rows(array $place, array $works): Collection
    {
        [$table, $article, , $extra] = $place;

        return DB::table($table)->where($extra)->whereIn($article, $works)->orderBy('id')->get();
    }

    /** @return array<string, int> 名稱 => id。棄用的也算：述詞停用不該擋住退回 */
    private function predicateIds(): array
    {
        return DB::table('relations')
            ->whereIn('name', [...array_keys(self::LINKS), ...array_column(self::LINKS, 'predicate')])
            ->whereNull('deleted_at')
            ->pluck('id', 'name')
            ->all();
    }

    private function postScopeId(): ?int
    {
        return DB::table('scopes')->where('name', 'post')->whereNull('deleted_at')->min('id');
    }
};
