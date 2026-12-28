<?php

namespace Tests\Feature;

use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Scope;
use App\Models\Technique;
use App\Services\NomenResolver;
use App\Services\SaveReposDataService;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use RuntimeException;
use Tests\TestCase;

/**
 * 2026_12_26_000000_remove_misdetected_language_edges：只刪名單上、確認得了是誤判的 `usedBy`；有理由存在的留著並記 log，
 * 資料對不上預期的丟例外、什麼都不改。刪掉的列可以還原，之後的同步不會建回來。
 *
 * 資料由真的同步（`SaveReposDataService`）寫進去：邊、技術與 `nomens` 的大小都是它產生的，再補上舊版同步留下、
 * 現在的同步不會再建的那幾條誤判邊。大小是測試用的數字，不是正式環境的。
 */
class RemoveMisdetectedLanguageEdgesMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_26_000000_remove_misdetected_language_edges.php';

    private const BACKUP = 'misdetected_edge_backups';

    private const SYNCED_AT = '2026-12-25 19:17:00';

    private const MIGRATED_AT = '2026-12-26 09:00:00';

    /** 專案 => 語言 => 位元組數。名單上的 13 條都在，其餘是不能動的 */
    private const LANGUAGES = [
        'Laravel-LearningLibrary' => ['PHP' => 50000, 'Hack' => 9000, 'Procfile' => 60],
        'my-dev-grid-front' => ['TypeScript' => 90000, 'HTML' => 3000, 'Shell' => 130],
        'shorturl' => ['PHP' => 50000, 'HTML' => 500, 'Shell' => 500],
        'marqee-maker' => ['PHP' => 50000, 'Shell' => 1023],
        'laravel-migration-visualizer' => ['Python' => 50000, 'HTML' => 400, 'Shell' => 400],
        'laravel-migration-visualizer-pages' => ['HTML' => 300],
        'isbn-scanner' => ['TypeScript' => 50000, 'CSS' => 200],
        'business-card-generator' => ['Vue' => 50000, 'CSS' => 200, 'JavaScript' => 200, 'TypeScript' => 200],
        'my-dev-grid' => ['PHP' => 900000, 'Shell' => 20000],
    ];

    private object $migration;

    private int $usedBy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->migration = require database_path(self::MIGRATION);
        $this->usedBy = Relation::where('name', 'usedBy')->value('id');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, array<string, int|null>>  $languages  專案 => 語言 => 位元組數，null 是沒有大小
     * @param  array<string, list<string>>  $topics
     * @param  array<string, array<string, list<string>>>  $packages
     */
    private function sync(string $at, array $languages = self::LANGUAGES, array $topics = [], array $packages = []): void
    {
        Carbon::setTestNow($at);
        $id = 1000;
        $repos = [];
        foreach ($languages as $name => $bytes) {
            $id++;
            $repos[] = [
                'id' => $id,
                'git_repo_id' => $id,
                'title' => $name,
                'html_url' => "https://github.com/jerryyehself/{$name}",
                'description' => null,
                'topics' => $topics[$name] ?? [],
                'languages' => array_keys($bytes),
                'language_bytes' => array_filter($bytes, fn (?int $size) => $size !== null),
                'packages' => $packages[$name] ?? [],
                'package_versions' => [],
                'created_at' => '2025-06-11T00:00:00Z',
                'archived' => false,
                'owner' => 'jerryyehself',
            ];
        }
        (new SaveReposDataService(collect($repos)))->save_repos_data();
    }

    /**
     * 正式環境的形狀：舊版同步留下的誤判邊，加上 my-dev-grid 以前用過的 Blade 與 CSS。
     *
     * @param  array<string, array<string, int|null>>  $languages
     * @param  array<string, list<string>>  $topics
     * @param  array<string, array<string, list<string>>>  $packages
     */
    private function productionShape(array $languages = self::LANGUAGES, array $topics = [], array $packages = []): void
    {
        // 技術節點早就在了：先建好，同步才會連到同一筆，不會照 topic 的小寫另外建
        foreach (['Hack', 'Procfile', 'Shell', 'HTML', 'CSS', 'JavaScript', 'TypeScript', 'Blade'] as $title) {
            Technique::factory()->create(['title' => $title, 'version' => null, 'type' => Scope::where('name', 'language')->value('id')]);
        }
        $this->sync(self::SYNCED_AT, $languages, $topics, $packages);

        foreach ($this->migration::EDGES as [$url, $title]) {
            $this->oldEdge(basename($url), $title);
        }
        $this->oldEdge('my-dev-grid', 'Blade');
        $this->oldEdge('my-dev-grid', 'CSS');
        Carbon::setTestNow(self::MIGRATED_AT);
    }

    private function oldEdge(string $project, string $title): void
    {
        DB::table('technique_implementation')->insertOrIgnore([
            'technique_id' => Technique::where('title', $title)->whereNull('version')->value('id'),
            'implementation_id' => Implementation::where('title', $project)->value('id'),
            'relation_id' => $this->usedBy,
            'last_seen_at' => '2026-12-24 19:17:00',
            'created_at' => '2026-10-02 02:47:29',
            'updated_at' => '2026-10-02 02:47:29',
        ]);
    }

    /** @return array<int, array<string, mixed>> 整張 technique_implementation，以 id 為 key */
    private function snapshot(): array
    {
        return DB::table('technique_implementation')->orderBy('id')->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->id => array_map(fn ($v) => $v === null ? null : (string) $v, (array) $row)])
            ->all();
    }

    /** @return list<string> 所有的邊，`專案 → 技術`，排序過 */
    private function edges(): array
    {
        return DB::table('technique_implementation as ti')
            ->join('implementations as i', 'i.id', '=', 'ti.implementation_id')
            ->join('techniques as t', 't.id', '=', 'ti.technique_id')
            ->get(['i.title as project', 't.title as technique'])
            ->map(fn (object $row) => "{$row->project} → {$row->technique}")
            ->sort()->values()->all();
    }

    /** @return list<string> 名單上的邊，`專案 → 技術` */
    private function listed(): array
    {
        return array_map(fn (array $edge) => basename($edge[0])." → {$edge[1]}", $this->migration::EDGES);
    }

    private function edgeQuery(string $label): Builder
    {
        [$project, $technique] = explode(' → ', $label);

        return DB::table('technique_implementation')
            ->where('implementation_id', DB::table('implementations')->where('title', $project)->value('id'))
            ->where('technique_id', DB::table('techniques')->where('title', $technique)->whereNull('version')->value('id'));
    }

    /**
     * 跑 `up()`，除了 $kept、$absent 以外名單上的都要刪掉，名單以外的一列都不動，log 要寫對。
     *
     * @param  array<string, string>  $kept  留下的邊 => log 裡的原因
     * @param  list<string>  $absent  本來就沒有的邊
     * @param  list<string>  $goneLanguages  因為語言已經不在專案裡而刪的邊，排在其他刪掉的後面
     */
    private function assertUpKeepsOnly(array $kept, array $absent = [], array $goneLanguages = []): void
    {
        $before = $this->snapshot();
        $deleted = [...array_diff($this->listed(), array_keys($kept), $absent, $goneLanguages), ...$goneLanguages];
        $gone = array_map(fn (string $label) => (int) $this->edgeQuery($label)->value('id'), $deleted);
        Log::spy();

        $this->migration->up();

        $this->assertSame(array_diff_key($before, array_flip($gone)), $this->snapshot());
        $lines = array_map(fn (string $label, string $reason) => "{$label}（{$reason}）", array_keys($kept), $kept);
        Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context) => $context['deleted'] === $deleted
            && $context['gone'] === $goneLanguages && $context['kept'] === $lines && $context['absent'] === $absent);
    }

    /**
     * 跑 `up()` 要丟例外、一次列出每一條的原因和下一步，而且什麼都沒改，備份表也沒建。
     *
     * @param  array<string, string>  $stopped  停下來的邊 => 原因
     */
    private function assertUpStops(array $stopped): void
    {
        $before = $this->snapshot();
        Log::spy();

        try {
            $this->migration->up();
        } catch (RuntimeException $e) {
            $lines = array_map(fn (string $label, string $reason) => "{$label}（{$reason}）", array_keys($stopped), $stopped);
            $this->assertStringContainsString('有 '.count($stopped).' 條無法確認，什麼都沒有改：'.implode('、', $lines).'。', $e->getMessage());
            $this->assertStringContainsString('先跑 `php artisan github:sync-repos`，確認同步成功、沒有錯誤，再重新部署。', $e->getMessage());
            $this->assertSame($before, $this->snapshot());
            $this->assertFalse(Schema::hasTable(self::BACKUP));
            Log::shouldNotHaveReceived('info');

            return;
        }
        $this->fail('應該丟例外');
    }

    /** 直接記一筆同步讀到的名稱，`res_*` 照參數，不經過 `NomenResolver` */
    private function nomen(string $project, string $normalized, ?string $resType, ?int $resId, string $source = 'github_topic'): void
    {
        DB::table('nomens')->insert([
            'string' => $normalized, 'normalized' => $normalized, 'source' => $source,
            'context_type' => 'implementation', 'context_id' => Implementation::where('title', $project)->value('id'),
            'res_type' => $resType, 'res_id' => $resId, 'resolution' => $resId === null ? 'ambiguous' : 'label',
            'first_seen_at' => self::SYNCED_AT,
            // 文章是另外匯入的，時間可以比最新一次同步晚
            'last_seen_at' => str_starts_with($source, 'front_matter') ? self::MIGRATED_AT : self::SYNCED_AT,
        ]);
    }

    /** @return array<string, string> 名單上依大小判斷的邊 => $reason */
    private function allSmall(string $reason): array
    {
        $small = array_filter($this->migration::EDGES, fn (array $edge) => $edge[2] === $this->migration::SMALL);

        return array_fill_keys(array_map(fn (array $edge) => basename($edge[0])." → {$edge[1]}", $small), $reason);
    }

    public function test_threshold_snapshot_matches_the_sync(): void
    {
        $this->assertSame(NomenResolver::MIN_LANGUAGE_BYTES, $this->migration::MIN_LANGUAGE_BYTES);
        $this->assertCount(13, array_unique($this->listed()));
    }

    #[TestDox('13 條都符合時全部刪掉，其他邊（含 my-dev-grid 的 Blade、CSS）一列都不動，技術節點留著')]
    public function test_up_deletes_exactly_the_listed_edges(): void
    {
        $this->productionShape();
        $total = count($this->snapshot());
        $techniques = Technique::orderBy('id')->pluck('title', 'id')->all();

        $this->assertUpKeepsOnly([]);

        $this->assertCount($total - 13, $this->snapshot());
        $this->assertContains('my-dev-grid → Blade', $this->edges());
        $this->assertContains('my-dev-grid → CSS', $this->edges());
        $this->assertContains('my-dev-grid → Shell', $this->edges());
        $this->assertContains('my-dev-grid-front → HTML', $this->edges());
        $this->assertContains('Laravel-LearningLibrary → Heroku', $this->edges());
        $this->assertSame($techniques, Technique::orderBy('id')->pluck('title', 'id')->all());
    }

    #[TestDox('名單上的語言剛好 1 KB 或更大就留著')]
    public function test_language_at_or_over_the_threshold_is_kept(): void
    {
        $this->productionShape(array_replace_recursive(self::LANGUAGES, [
            'shorturl' => ['HTML' => 1024],
            'isbn-scanner' => ['CSS' => 80000],
        ]));

        $this->assertUpKeepsOnly([
            'shorturl → HTML' => '有 1024 bytes，不算太小',
            'isbn-scanner → CSS' => '有 80000 bytes，不算太小',
        ]);
    }

    #[TestDox('在後台指定過的留著，不管原因是大小、誤判或改連；指定成別的述詞的也一樣')]
    public function test_hand_edited_edges_are_kept(): void
    {
        $this->productionShape();
        foreach (['my-dev-grid-front → Shell', 'Laravel-LearningLibrary → Hack', 'Laravel-LearningLibrary → Procfile'] as $label) {
            $this->edgeQuery($label)->update(['manually_set_at' => '2026-12-01 00:00:00']);
        }
        $this->edgeQuery('marqee-maker → Shell')->update([
            'relation_id' => Relation::where('name', 'assists')->value('id'),
            'manually_set_at' => '2026-12-01 00:00:00',
        ]);

        $this->assertUpKeepsOnly([
            'Laravel-LearningLibrary → Hack' => '在後台指定過',
            'Laravel-LearningLibrary → Procfile' => '在後台指定過',
            'my-dev-grid-front → Shell' => '在後台指定過',
            'marqee-maker → Shell' => '在後台指定過',
        ]);
    }

    #[TestDox('同一對另有一列是後台指定的別的述詞時，usedBy 那一列也留著')]
    public function test_pair_with_a_hand_set_sibling_row_is_kept(): void
    {
        $this->productionShape();
        $row = (array) $this->edgeQuery('shorturl → Shell')->first();
        unset($row['id']);
        DB::table('technique_implementation')->insert([
            'relation_id' => Relation::where('name', 'assists')->value('id'),
            'manually_set_at' => '2026-12-01 00:00:00',
        ] + $row);
        $before = $this->edgeQuery('shorturl → Shell')->count();

        $this->migration->up();

        $this->assertSame(2, $before);
        $this->assertSame(2, $this->edgeQuery('shorturl → Shell')->count());
    }

    #[TestDox('只有一條沒有大小也停下來，其他條也不刪')]
    public function test_null_size_stops(): void
    {
        $this->productionShape(array_replace_recursive(self::LANGUAGES, ['marqee-maker' => ['Shell' => null]]));

        $this->assertUpStops(['marqee-maker → Shell' => '沒有最近一次同步的大小']);
    }

    /**
     * 正式環境的形狀，之後又同步了一次，shorturl 已經沒有 Shell、其他語言還在。
     *
     * @param  int|null  $lastBytes  Shell 還在時最後記下的大小，null 是沒有大小
     * @param  array<string, list<string>>  $topics
     */
    private function shellGoneFromShorturl(?int $lastBytes = 898, array $topics = []): void
    {
        $this->productionShape(array_replace_recursive(self::LANGUAGES, ['shorturl' => ['Shell' => $lastBytes]]), $topics);
        $languages = self::LANGUAGES;
        unset($languages['shorturl']['Shell']);
        $this->sync('2026-12-26 08:00:00', $languages, $topics);
        Carbon::setTestNow(self::MIGRATED_AT);
    }

    #[TestDox('語言已經不在專案裡、專案的其他語言有讀到、最後的大小不到 1 KB：照刪，log 另外列出；可以重跑，down() 原樣還原')]
    public function test_small_language_gone_from_the_project_is_deleted(): void
    {
        $this->shellGoneFromShorturl(1023);
        $before = $this->snapshot();

        $this->assertUpKeepsOnly([], goneLanguages: ['shorturl → Shell']);

        $after = $this->snapshot();
        $this->assertCount(count($before) - 13, $after);
        $this->migration->up();
        $this->assertSame($after, $this->snapshot());
        $this->assertSame(13, DB::table(self::BACKUP)->count());

        $this->migration->down();
        $this->assertSame($before, $this->snapshot());
    }

    /** @return array<string, array{0: int|null}> */
    public static function sizesThatAreNotSmall(): array
    {
        return ['剛好 1 KB' => [1024], '沒有記到大小' => [null]];
    }

    #[DataProvider('sizesThatAreNotSmall')]
    #[TestDox('語言已經不在專案裡，但最後的大小有 1 KB 以上或沒有記到：停下來')]
    public function test_gone_language_that_was_not_small_stops(?int $lastBytes): void
    {
        $this->shellGoneFromShorturl($lastBytes);

        $this->assertUpStops(['shorturl → Shell' => '沒有最近一次同步的大小']);
    }

    #[TestDox('最新一次同步沒有這個專案的任何語言（只有 topic 是新的）：分不出是讀取失敗還是移除，停下來')]
    public function test_project_without_any_fresh_language_stops(): void
    {
        $topics = ['isbn-scanner' => ['barcode']];
        $this->productionShape(topics: $topics);
        $this->sync('2026-12-26 08:00:00', array_replace(self::LANGUAGES, ['isbn-scanner' => []]), $topics);
        Carbon::setTestNow(self::MIGRATED_AT);

        $this->assertUpStops(['isbn-scanner → CSS' => '沒有最近一次同步的大小']);
    }

    /** @return array<string, array{0: int, 1: string}> */
    public static function failedLanguageReads(): array
    {
        return ['伺服器錯誤' => [500, ''], '被限流' => [403, '{"message":"API rate limit exceeded"}'], '空的' => [200, '{}'], '不是 JSON' => [200, '{"PHP": 1']];
    }

    #[DataProvider('failedLanguageReads')]
    #[TestDox('從 GitHub 讀某個專案的語言失敗或讀到空的：不會寫出新的語言列，不會被當成語言已經移除，停下來')]
    public function test_failed_language_read_is_not_taken_for_a_removal(int $status, string $body): void
    {
        $this->productionShape();
        $ids = Implementation::whereNotNull('git_repo_id')->pluck('git_repo_id', 'title');
        $repos = $ids->map(fn ($id, string $name) => [
            'id' => (int) $id, 'private' => false, 'name' => $name, 'html_url' => "https://github.com/jerryyehself/{$name}",
            'languages_url' => "https://api.github.com/repos/jerryyehself/{$name}/languages", 'topics' => ['demo'],
            'owner' => ['login' => 'jerryyehself'],
        ])->values()->all();
        Http::fake([
            'https://api.github.com/user/repos*' => Http::sequence()->push($repos)->push([]),
            'https://api.github.com/repos/jerryyehself/shorturl/languages' => Http::response($body, $status),
            'https://api.github.com/repos/*/languages' => fn ($request) => Http::response(self::LANGUAGES[basename(dirname($request->url()))]),
            'https://api.github.com/repos/*' => Http::response(status: 409),
        ]);
        Carbon::setTestNow('2026-12-26 08:00:00');
        (new SaveReposDataService)->save_repos_data();
        Carbon::setTestNow(self::MIGRATED_AT);

        $this->assertUpStops([
            'shorturl → HTML' => '沒有最近一次同步的大小',
            'shorturl → Shell' => '沒有最近一次同步的大小',
        ]);
    }

    #[TestDox('語言已經不在專案裡，但最新一次同步超過三天：停下來')]
    public function test_gone_language_with_a_stale_sync_stops(): void
    {
        $this->shellGoneFromShorturl();
        Carbon::setTestNow('2026-12-29 08:00:01');

        $this->assertUpStops($this->allSmall('沒有最近一次同步的大小'));
    }

    #[TestDox('語言已經不在專案裡，但後台指定過：留著')]
    public function test_gone_language_set_by_hand_is_kept(): void
    {
        $this->shellGoneFromShorturl();
        $this->edgeQuery('shorturl → Shell')->update(['manually_set_at' => '2026-12-01 00:00:00']);

        $this->assertUpKeepsOnly(['shorturl → Shell' => '在後台指定過']);
    }

    #[TestDox('語言已經不在專案裡，但 topic 也指到這個技術：留著')]
    public function test_gone_language_with_other_evidence_is_kept(): void
    {
        $this->shellGoneFromShorturl(topics: ['shorturl' => ['shell']]);

        $this->assertUpKeepsOnly(['shorturl → Shell' => 'topic、套件清單或其他語言也指到這個技術']);
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function syncAges(): array
    {
        return [
            '剛好三天' => ['2026-12-28 19:17:00', true],
            '超過三天一秒' => ['2026-12-28 19:17:01', false],
        ];
    }

    #[DataProvider('syncAges')]
    #[TestDox('最後一次同步超過三天就停下來，列出所有依大小判斷的')]
    public function test_stale_sync_stops(string $now, bool $usable): void
    {
        $this->productionShape();
        Carbon::setTestNow($now);

        $usable ? $this->assertUpKeepsOnly([]) : $this->assertUpStops($this->allSmall('沒有最近一次同步的大小'));
    }

    #[TestDox('nomens 完全沒有資料時停下來')]
    public function test_empty_nomens_stops(): void
    {
        $this->productionShape();
        DB::table('nomens')->delete();

        $this->assertUpStops($this->allSmall('沒有最近一次同步的大小'));
    }

    #[TestDox('套件清單或 topic 也指到同一個技術的留著：那不是語言誤判，刪了也會被同步建回來')]
    public function test_edges_with_other_evidence_are_kept(): void
    {
        $this->productionShape(
            topics: ['shorturl' => ['shell']],
            packages: ['business-card-generator' => ['npm' => ['typescript']]],
        );

        $this->assertUpKeepsOnly([
            'shorturl → Shell' => 'topic、套件清單或其他語言也指到這個技術',
            'business-card-generator → TypeScript' => 'topic、套件清單或其他語言也指到這個技術',
        ]);
    }

    #[TestDox('只看對上的節點：名稱不同的別名（bash 是 Shell 的別名）指到同一個技術，留著')]
    public function test_evidence_by_resolved_technique_is_kept(): void
    {
        $this->productionShape();
        $this->nomen('shorturl', 'bash', 'technique', (int) Technique::where('title', 'Shell')->value('id'));

        $this->assertUpKeepsOnly(['shorturl → Shell' => 'topic、套件清單或其他語言也指到這個技術']);
    }

    #[TestDox('只看字串：同名的 topic 分不出是哪個節點（res_id 是空的），也留著')]
    public function test_evidence_by_name_alone_is_kept(): void
    {
        $this->productionShape();
        $this->nomen('shorturl', 'shell', null, null);

        $this->assertUpKeepsOnly(['shorturl → Shell' => 'topic、套件清單或其他語言也指到這個技術']);
    }

    #[TestDox('別的專案的 topic、對到專案而 id 剛好相同的、文章來的名稱，都不算這條邊的證據')]
    public function test_near_miss_evidence_does_not_keep_an_edge(): void
    {
        $this->productionShape();
        $shell = (int) Technique::where('title', 'Shell')->value('id');
        $this->nomen('my-dev-grid', 'shell', 'technique', $shell);
        $this->nomen('shorturl', 'bash', 'implementation', $shell);
        $this->nomen('shorturl', 'shell', 'technique', $shell, 'front_matter.about_techniques');

        $this->assertUpKeepsOnly([]);
    }

    #[TestDox('專案沒有連到 Heroku 時停下來')]
    public function test_procfile_needs_its_replacement(): void
    {
        $this->productionShape();
        $this->edgeQuery('Laravel-LearningLibrary → Heroku')->delete();

        $this->assertUpStops(['Laravel-LearningLibrary → Procfile' => '專案沒有連到 Heroku']);
    }

    #[TestDox('專案連到 Heroku 但不是 usedBy，不算已經改連，停下來')]
    public function test_replacement_must_be_used_by(): void
    {
        $this->productionShape();
        $this->edgeQuery('Laravel-LearningLibrary → Heroku')->update(['relation_id' => Relation::where('name', 'subjectOfProject')->value('id')]);

        $this->assertUpStops(['Laravel-LearningLibrary → Procfile' => '專案沒有連到 Heroku']);
    }

    #[TestDox('專案網址差一點、專案已刪除、專案或技術不只一筆：停下來，一次全部列出')]
    public function test_names_that_cannot_be_matched_stop(): void
    {
        $this->productionShape();
        DB::table('implementations')->where('title', 'isbn-scanner')->update(['url' => 'https://github.com/jerryyehself/isbn-scanner/']);
        DB::table('implementations')->where('title', 'marqee-maker')->update(['deleted_at' => now()]);
        Implementation::factory()->create(['title' => 'copy', 'url' => 'https://github.com/jerryyehself/my-dev-grid-front']);
        Technique::factory()->create(['title' => 'hack', 'version' => null, 'type' => Scope::where('name', 'packagetool')->value('id')]);

        $this->assertUpStops([
            'Laravel-LearningLibrary → Hack' => '技術找不到或不只一筆',
            'my-dev-grid-front → Shell' => '專案找不到或不只一筆',
            'marqee-maker → Shell' => '專案找不到或不只一筆',
            'isbn-scanner → CSS' => '專案找不到或不只一筆',
        ]);
    }

    #[TestDox('同名但有版本的技術不算同一筆，照刪不分版本的那一條')]
    public function test_versioned_namesake_is_ignored(): void
    {
        $this->productionShape();
        Technique::factory()->create(['title' => 'HTML', 'version' => '5', 'type' => Scope::where('name', 'language')->value('id')]);

        $this->assertUpKeepsOnly([]);
    }

    #[TestDox('同名、同網址但已軟刪除的不算同一筆，照刪仍在使用的那一條')]
    public function test_soft_deleted_namesakes_are_ignored(): void
    {
        $this->productionShape();
        Technique::factory()->create(['title' => 'Shell', 'version' => null, 'type' => Scope::where('name', 'language')->value('id')])->delete();
        Implementation::factory()->create(['title' => 'copy', 'url' => 'https://github.com/jerryyehself/shorturl'])->delete();

        $this->assertUpKeepsOnly([]);
    }

    #[TestDox('Procfile 併進 Heroku 成為別名後，不會沿別名刪到 Heroku 的邊，停下來')]
    public function test_alias_is_not_followed(): void
    {
        $this->productionShape();
        $this->edgeQuery('Laravel-LearningLibrary → Procfile')->delete();
        DB::table('res_labels')->insert([
            'res_type' => 'technique', 'res_id' => Technique::where('title', 'Heroku')->value('id'), 'label_type' => 'hidden',
            'label' => 'Procfile', 'normalized' => 'procfile', 'created_at' => now(), 'updated_at' => now(),
        ]);
        Technique::where('title', 'Procfile')->delete();

        $this->assertUpStops(['Laravel-LearningLibrary → Procfile' => '技術找不到或不只一筆']);
    }

    #[TestDox('邊已經不在、或已經不是 usedBy：目的達到，記 log，其他照刪；大小不能用也沒關係')]
    public function test_absent_edges_are_logged(): void
    {
        $this->productionShape(array_replace_recursive(self::LANGUAGES, ['shorturl' => ['HTML' => null, 'Shell' => null]]));
        $this->edgeQuery('shorturl → Shell')->delete();
        $this->edgeQuery('shorturl → HTML')->update(['relation_id' => Relation::where('name', 'subjectOfProject')->value('id')]);

        $this->assertUpKeepsOnly([], absent: ['shorturl → HTML', 'shorturl → Shell']);
    }

    #[TestDox('找不到述詞 usedBy 時停下來')]
    public function test_missing_predicate_stops(): void
    {
        $this->productionShape();
        DB::table('relations')->where('id', $this->usedBy)->update(['deleted_at' => now()]);

        $this->assertUpStops(array_fill_keys($this->listed(), '找不到述詞 usedBy'));
    }

    #[TestDox('名單上的專案一個都沒有（只有別的專案與已刪除的）時什麼都不做，不丟例外')]
    public function test_database_without_the_listed_projects_is_skipped(): void
    {
        $this->sync(self::SYNCED_AT, ['my-dev-grid' => self::LANGUAGES['my-dev-grid'], 'shorturl' => self::LANGUAGES['shorturl']]);
        Implementation::where('title', 'shorturl')->delete();
        $before = $this->snapshot();
        Log::spy();

        $this->migration->up();

        $this->assertNotSame([], $before);
        $this->assertSame($before, $this->snapshot());
        $this->assertFalse(Schema::hasTable(self::BACKUP));
        Log::shouldNotHaveReceived('info');
    }

    #[TestDox('全新的資料庫什麼都不做，不記 log、不建備份表，down() 也不出錯')]
    public function test_empty_database_is_skipped(): void
    {
        Log::spy();

        $this->migration->up();
        $this->migration->down();

        Log::shouldNotHaveReceived('info');
        $this->assertFalse(Schema::hasTable(self::BACKUP));
    }

    #[TestDox('跑第二次什麼都不改，備份也不變')]
    public function test_up_is_idempotent(): void
    {
        $this->productionShape();
        $this->migration->up();
        $edges = $this->snapshot();
        $backups = DB::table(self::BACKUP)->orderBy('id')->get()->all();

        // 大小資料之後不見了也不影響重跑
        DB::table('nomens')->delete();
        $this->migration->up();

        $this->assertSame($edges, $this->snapshot());
        $this->assertCount(13, $backups);
        $this->assertEquals($backups, DB::table(self::BACKUP)->orderBy('id')->get()->all());
    }

    #[TestDox('down() 把整張表原樣還原（含 id 與時間），可以再跑一次 up()')]
    public function test_down_restores_the_table_exactly(): void
    {
        $this->productionShape();
        $before = $this->snapshot();

        $this->migration->up();
        $after = $this->snapshot();
        $this->migration->down();

        $this->assertSame($before, $this->snapshot());
        $this->assertFalse(Schema::hasTable(self::BACKUP));

        $this->migration->up();
        $this->assertSame($after, $this->snapshot());
    }

    #[TestDox('down() 時已經又有同一條邊、或專案已經不在的，留在備份表並記 warning，其他照樣還原')]
    public function test_down_keeps_unrestorable_rows_in_the_backup(): void
    {
        $this->productionShape();
        $this->migration->up();
        $this->oldEdge('shorturl', 'Shell');
        DB::table('implementations')->where('title', 'isbn-scanner')->delete();
        Log::spy();

        $this->migration->down();

        $skipped = ['shorturl → Shell', 'isbn-scanner → CSS'];
        $this->assertSame($skipped, DB::table(self::BACKUP)->orderBy('id')->pluck('label')->all());
        $this->assertSame(1, $this->edgeQuery('shorturl → Shell')->count());
        $this->assertSame(1, $this->edgeQuery('shorturl → HTML')->count());
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context['skipped'] === $skipped);
    }

    #[TestDox('down() 時原本的 id 已經被別的邊用掉：那一條留在備份表，不蓋掉別的邊')]
    public function test_down_does_not_reuse_a_taken_id(): void
    {
        $this->productionShape();
        $label = 'my-dev-grid-front → Shell';
        $original = (array) $this->edgeQuery($label)->first();
        $this->migration->up();
        $other = ['technique_id' => Technique::where('title', 'Hack')->value('id')] + $original;
        DB::table('technique_implementation')->insert($other);

        $this->migration->down();

        $this->assertSame([$label], DB::table(self::BACKUP)->pluck('label')->all());
        $this->assertEquals($other, (array) DB::table('technique_implementation')->where('id', $original['id'])->first());
    }

    #[TestDox('刪除時多少了別的列：總筆數對不上，丟例外，全部回滾')]
    public function test_total_row_count_mismatch_rolls_everything_back(): void
    {
        $this->productionShape();
        $before = $this->snapshot();
        $id = $this->edgeQuery('my-dev-grid → Blade')->value('id');
        $done = false;
        DB::listen(function ($query) use ($id, &$done) {
            if (! $done && str_starts_with($query->sql, 'delete from "technique_implementation"')) {
                $done = true;
                DB::table('technique_implementation')->where('id', $id)->delete();
            }
        });

        try {
            $this->migration->up();
            $this->fail('應該丟例外');
        } catch (RuntimeException $e) {
            $this->assertSame('預期總共刪 13 列，實際少了 14 列', $e->getMessage());
        }

        $this->assertSame($before, $this->snapshot());
        $this->assertFalse(Schema::hasTable(self::BACKUP));
    }

    #[TestDox('讀到與刪除之間被後台指定過：丟例外，前面刪的也一起回滾')]
    public function test_concurrent_edit_rolls_everything_back(): void
    {
        $this->productionShape();
        $before = $this->snapshot();
        $label = 'my-dev-grid-front → Shell';
        $id = $this->edgeQuery($label)->value('id');
        $done = false;
        DB::listen(function ($query) use ($label, $id, &$done) {
            if (! $done && str_starts_with($query->sql, 'insert into "'.self::BACKUP) && in_array($label, $query->bindings, true)) {
                $done = true;
                DB::table('technique_implementation')->where('id', $id)->update(['manually_set_at' => now()]);
            }
        });

        try {
            $this->migration->up();
            $this->fail('應該丟例外');
        } catch (RuntimeException $e) {
            $this->assertSame("{$label}：預期刪 1 列，實際 0 列", $e->getMessage());
        }

        $this->assertTrue($done);
        $this->assertSame($before, $this->snapshot());
        $this->assertFalse(Schema::hasTable(self::BACKUP));
    }

    #[TestDox('之後的同步看到同樣的語言，不會把刪掉的邊建回來')]
    public function test_next_sync_does_not_recreate_them(): void
    {
        $this->productionShape();
        $this->migration->up();
        $edges = $this->edges();

        $this->sync('2026-12-26 19:17:00');
        $this->sync('2026-12-27 19:17:00');

        $this->assertSame($edges, $this->edges());
        $this->assertSame([], array_intersect($this->listed(), $this->edges()));
    }
}
