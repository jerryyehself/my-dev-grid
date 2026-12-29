<?php

namespace Tests\Concerns;

use App\Services\ArticleIdMap;
use Closure;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 搬移文章的兩支 migration（搬過去、退回）共用的測試資料與工具。
 *
 * 資料的形狀跟正式站的公開資料相同（編號、連結的條數與分布），內容是編的：專案 1–21（含一個不公開、一個已刪除）、
 * 文章 12–22（21 是草稿）、已刪除的文章 6 與 7，另外有外部文件、段落單位與 `nomens`。
 * 直接寫資料表：指定編號，而且不觸發 model 事件。
 */
trait BuildsArticlesToMove
{
    /** 文章編號 => [談到幾個技術, 引用幾份文件] */
    private const LINK_COUNTS = [
        12 => [2, 0], 13 => [6, 26], 14 => [1, 9], 15 => [0, 14], 16 => [0, 7], 17 => [0, 21],
        18 => [1, 19], 19 => [1, 6], 20 => [1, 19], 21 => [3, 6], 22 => [2, 21],
    ];

    /** 每篇內文都含有容易在搬的途中被改掉的東西：頭尾空白、CRLF、反斜線、引號、組合字元、emoji */
    private const TRICKY_BODY = "\n  ## 標題 {#s1}  \r\n\r\n內文 \\n '單' \"雙\" % ? :name é \u{65}\u{301} \u{1F600} \$1\t\n\n";

    /** 草稿的短名在 migration 裡只有雜湊，測試用自己編的 */
    private const DRAFT_KEY = 'draft-key';

    /** @var array<string, int> */
    private array $scopes;

    /** @var array<string, int> */
    private array $predicates;

    private function onPostgres(): bool
    {
        return DB::getDriverName() === 'pgsql';
    }

    /** 流水號在 PostgreSQL 不跟著 transaction 退回，結束後放回原處，不影響同一個資料庫裡的其他測試 */
    private function restoreSequencesAfterTest(): void
    {
        if (! $this->onPostgres()) {
            return;
        }
        foreach (['implementations', 'documentations'] as $table) {
            $original = DB::selectOne("SELECT last_value, is_called FROM {$table}_id_seq");
            $this->beforeApplicationDestroyed(fn () => DB::statement(
                "SELECT setval('{$table}_id_seq', ?, CAST(? AS boolean))",
                [$original->last_value, $original->is_called ? 'true' : 'false'],
            ));
        }
    }

    private function setSequence(string $table, int $value): void
    {
        $this->onPostgres()
            ? DB::statement("SELECT setval('{$table}_id_seq', ?)", [$value])
            : DB::table('sqlite_sequence')->updateOrInsert(['name' => $table], ['seq' => $value]);
    }

    private function seedReferenceData(): void
    {
        $this->seed(ReferenceDataSeeder::class);
        $this->scopes = DB::table('scopes')->pluck('id', 'name')->all();
        $this->predicates = DB::table('relations')->pluck('id', 'name')->all();
    }

    /** 第一次上線之後、搬移之前的資料庫 */
    private function buildArticles(): void
    {
        $this->seedReferenceData();
        $keys = array_map(fn (array $article) => $article[1], $this->moveMigration()->articles);
        $at = fn (int $n) => sprintf('2026-11-%02d 08:00:%02d', 1 + $n % 28, $n % 60);

        foreach (range(1, 21) as $id) {
            DB::table('implementations')->insert([
                'id' => $id, 'type' => $this->scopes['project'], 'title' => "project-{$id}", 'git_repo_id' => (string) (9000 + $id),
                'is_visible' => $id !== 20, 'deleted_at' => $id === 21 ? $at(1) : null, 'created_at' => $at($id), 'updated_at' => $at($id),
            ]);
        }
        foreach (range(1, 6) as $id) {
            DB::table('techniques')->insert(['id' => 9000 + $id, 'type' => $this->scopes['language'], 'title' => "technique-{$id}", 'created_at' => $at($id), 'updated_at' => $at($id)]);
        }

        foreach (range(1, 5) as $id) {
            $this->insertDocumentation($id, 'sourcesite', ['title' => "site-{$id}"]);
        }
        foreach ([6, 7] as $id) {
            $this->insertDocumentation($id, 'post', ['title' => "deleted-{$id}", 'body' => "deleted body {$id}", 'deleted_at' => $at($id)]);
        }
        foreach (array_keys(self::LINK_COUNTS) as $id) {
            $draft = $id === 21;
            $this->insertDocumentation($id, 'post', [
                'title' => $draft ? 'draft-title-marker' : "article-{$id}", 'body' => "body {$id}".self::TRICKY_BODY, 'status' => $draft ? 0 : 1,
                'creation_date' => $at($id), 'source_repo' => 'example/articles', 'source_key' => $draft ? self::DRAFT_KEY : $keys[$id],
                'source_path' => "a/{$id}.md", 'source_blob_sha' => str_repeat('a', 40), 'source_commit_sha' => str_repeat('b', 40),
                'source_imported_at' => $at($id), 'source_body_hash' => str_repeat('c', 64),
            ]);
        }
        // 只被草稿引用的那 6 份（309 起）跟著是草稿
        DB::table('documentations')->insert(array_map(fn (int $id) => [
            'id' => $id, 'type' => $this->scopes['document'], 'title' => "source-{$id}", 'url' => "https://example.com/{$id}", 'citation_key' => "example.com/{$id}",
            'status' => $id < 309 ? 1 : 0, 'created_at' => $at($id), 'updated_at' => $at($id),
        ], range(170, 314)));

        $cited = 0;
        foreach (self::LINK_COUNTS as $id => [$techniques, $references]) {
            foreach (array_slice([1, 2, 3, 4, 5, 6], 0, $techniques) as $n) {
                DB::table('documentation_technique')->insert(['documentation_id' => $id, 'technique_id' => 9000 + $n, 'relation_id' => $this->predicates['about'], 'created_at' => $at($id + $n), 'updated_at' => $at($id + $n)]);
            }
            // 公開的文件不夠分時繞回開頭：同一份文件被兩篇文章引用
            $objects = array_map(function (int $n) use ($id, &$cited) {
                return $id === 21 ? 309 + $n : 170 + $cited++ % 139;
            }, $references === 0 ? [] : range(0, $references - 1));
            DB::table('entity_relations')->insert(array_map(fn (int $object) => [
                'entity_type' => 'documentation', 'subject_id' => $id, 'object_id' => $object, 'relation_id' => $this->predicates['references'],
                'created_at' => $at($object), 'updated_at' => $at($object),
            ], $objects));
            $this->insertUnit($id, 'lead');
            $parent = $this->insertUnit($id, 's1', ['removed_at' => $id === 13 ? $at(3) : null]);
            $this->insertUnit($id, null, ['parent_id' => $parent, 'level' => 3]);
            $this->insertNomen($id, 'technique-1');
        }
        foreach ([12 => 1, 14 => 2] as $id => $project) {
            DB::table('documentation_implementation')->insert(['documentation_id' => $id, 'implementation_id' => $project, 'relation_id' => $this->predicates['aboutProject'], 'created_at' => $at($id), 'updated_at' => $at($id + 1)]);
        }

        // 已刪除的文章也有連結與段落單位
        DB::table('documentation_technique')->insert(['documentation_id' => 6, 'technique_id' => 9001, 'relation_id' => $this->predicates['about'], 'created_at' => $at(6), 'updated_at' => $at(6)]);
        $this->insertUnit(6, 'lead');

        // 不該被動到的：專案的連結與 nomens、官方文件的連結
        DB::table('technique_implementation')->insert(['implementation_id' => 14, 'technique_id' => 9001, 'relation_id' => $this->predicates['usedBy']]);
        DB::table('documentation_technique')->insert(['documentation_id' => 1, 'technique_id' => 9001, 'relation_id' => $this->predicates['specs']]);
        $this->insertNomen(14, 'php', ['context_type' => 'implementation', 'source' => 'github_language']);

        $this->setSequence('documentations', 314);
        $this->setSequence('implementations', 33);
    }

    /** @param  array<string, mixed>  $attributes */
    private function insertDocumentation(int $id, string $type, array $attributes = []): void
    {
        DB::table('documentations')->insert($attributes + [
            'id' => $id, 'type' => $this->scopes[$type], 'title' => "documentation-{$id}", 'status' => 1,
            'created_at' => '2026-10-02 00:00:00', 'updated_at' => '2026-10-03 00:00:00',
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function insertUnit(int $articleId, ?string $unitId, array $attributes = []): int
    {
        return DB::table('article_units')->insertGetId($attributes + [
            'article_id' => $articleId, 'unit_id' => $unitId, 'role' => 'body', 'heading' => $unitId, 'content' => "unit {$articleId} {$unitId}",
            'content_hash' => str_repeat('d', 64), 'created_at' => '2026-11-24 00:00:00', 'updated_at' => '2026-11-24 00:00:00',
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function insertNomen(int $contextId, string $string, array $attributes = []): void
    {
        DB::table('nomens')->insert($attributes + [
            'string' => $string, 'normalized' => $string, 'source' => 'front_matter.about_techniques', 'scheme' => 'site',
            'context_type' => 'documentation', 'context_id' => $contextId, 'predicate_id' => $this->predicates['about'],
            'res_type' => 'technique', 'res_id' => 9001, 'resolution' => 'exact',
            'first_seen_at' => '2026-11-24 00:00:00', 'last_seen_at' => '2026-11-24 00:00:00',
            'created_at' => '2026-11-24 00:00:00', 'updated_at' => '2026-11-24 00:00:00',
        ]);
    }

    /** 再搬一次時會有第二份、時間戳記比較晚，測最新的那一份 */
    private function movePath(): string
    {
        $paths = glob(database_path('migrations/*_move_articles_from_documentations_to_implementations.php'));

        return $paths[array_key_last($paths)];
    }

    private function moveMigration(): object
    {
        $migration = require $this->movePath();
        // 測試的資料是固定的：之後再搬一次而改了條數、多了文章，不影響這裡
        $migration->expectedLinks = ['about' => 17, 'aboutProject' => 2, 'influences' => 0, 'references' => 148];
        $migration->articles = array_intersect_key($migration->articles, array_flip(range(12, 22)));
        $migration->articles[21][1] = 'sha256:'.hash('sha256', self::DRAFT_KEY);

        return $migration;
    }

    private function reverseMigration(): object
    {
        return require database_path('standby_migrations/move_articles_back_to_documentations.php');
    }

    /**
     * 會動到的每張表的完整內容；加上流水號與 `article_moves` 在不在，就能看出「什麼都沒有改」。
     *
     * @param  bool  $withMoves  退回之後 `article_moves` 會留著，跟搬之前比時不算
     * @return array<string, string|null>
     */
    private function snapshot(bool $withMoves = true): array
    {
        $tables = ['documentations', 'implementations', 'article_contents', 'article_units', 'documentation_technique', 'documentation_implementation',
            'technique_implementation', 'entity_relations', 'nomens', 'res_labels', 'scopes', 'relations', 'techniques'];
        $rows = [];
        foreach ($tables as $table) {
            $rows[$table] = DB::table($table)->orderBy($table === 'article_contents' ? 'implementation_id' : 'id')->get()->toJson(JSON_THROW_ON_ERROR);
        }
        if ($withMoves) {
            $rows['article_moves'] = Schema::hasTable('article_moves') ? DB::table('article_moves')->orderBy('documentation_id')->get()->toJson() : null;
        }

        return $rows;
    }

    /**
     * 作品裡的文章：內文、連結、段落單位與 nomens，不含每次搬都會不同的連結列 id。
     *
     * @return array<string, string>
     */
    private function worksSnapshot(): array
    {
        $links = ['relation_id', 'created_at', 'updated_at'];
        $ids = DB::table('article_contents')->pluck('implementation_id')->all();

        return array_map(fn ($query) => $query->get()->toJson(JSON_THROW_ON_ERROR), [
            'implementations' => DB::table('implementations')->orderBy('id'),
            'article_contents' => DB::table('article_contents')->orderBy('implementation_id'),
            'article_units' => DB::table('article_units')->orderBy('id'),
            'nomens' => DB::table('nomens')->orderBy('id'),
            'techniques' => DB::table('technique_implementation')->select(['implementation_id', 'technique_id', ...$links])->whereIn('implementation_id', $ids)->orderBy('implementation_id')->orderBy('technique_id')->orderBy('relation_id'),
            'documents' => DB::table('documentation_implementation')->select(['implementation_id', 'documentation_id', ...$links])->whereIn('implementation_id', $ids)->orderBy('implementation_id')->orderBy('documentation_id')->orderBy('relation_id'),
            'works' => DB::table('entity_relations')->select(['subject_id', 'object_id', ...$links])->where('entity_type', 'implementation')->orderBy('subject_id')->orderBy('object_id')->orderBy('relation_id'),
        ]);
    }

    /**
     * 同一份資料上逐項弄壞、驗證、還原。不用 `#[DataProvider]`：每一項都重建資料的話，PostgreSQL 上要多跑一分鐘。
     *
     * @param  iterable<string, array{0: Closure, 1: string}>  $cases  名稱 => [怎麼弄壞, 訊息裡要有的字]
     * @param  Closure(string, string): void  $assertStops
     */
    private function eachInSavepoint(iterable $cases, Closure $assertStops): void
    {
        foreach ($cases as $name => [$break, $message]) {
            DB::beginTransaction();
            $break($this);
            $assertStops($message, $name);
            DB::rollBack();
            $this->setSequence('implementations', max(33, (int) DB::table('implementations')->max('id'))); // PostgreSQL 的流水號不跟著退回
        }
    }

    /** 某張表每新增或修改一列就多跑一句 SQL，用來模擬「寫進去的跟預期不同」 */
    private function sabotage(string $table, string $event, string $sql): void
    {
        if ($this->onPostgres()) {
            DB::statement("CREATE FUNCTION sabotage() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN {$sql}; RETURN NULL; END \$\$");
            DB::statement("CREATE TRIGGER sabotage AFTER {$event} ON {$table} FOR EACH ROW EXECUTE FUNCTION sabotage()");
        } else {
            DB::statement("CREATE TRIGGER sabotage AFTER {$event} ON {$table} FOR EACH ROW BEGIN {$sql}; END");
        }
    }

    /** @return list<int> */
    private function newIds(): array
    {
        return array_values(ArticleIdMap::NEW_BY_OLD);
    }
}
