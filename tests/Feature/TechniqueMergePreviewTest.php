<?php

namespace Tests\Feature;

use App\Models\Documentation;
use App\Models\EntityRelation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Scope;
use App\Models\Technique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Concerns\CapturesSecurityEvents;
use Tests\TestCase;

/**
 * `GET /api/techniques/{technique}/merge-preview`：合併前列出會搬、會刪的連結與衝突，不寫資料。
 *
 * 最重要的一條是預覽跟真的合併一致：`test_preview_matches_the_merge_on_generated_data()` 用亂數產生的連結，
 * 每一組先預覽、再合併，逐列比對。
 */
class TechniqueMergePreviewTest extends TestCase
{
    use CapturesSecurityEvents;
    use RefreshDatabase;

    private const LINK_TABLES = ['technique_implementation', 'documentation_technique', 'entity_relations'];

    private Technique $old;

    private Technique $kept;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->old = $this->technique('Procfile', 'language');
        $this->kept = $this->technique('Heroku');
    }

    private function relationId(string $name): int
    {
        return (int) Relation::where('name', $name)->value('id');
    }

    private function technique(string $title, string $scope = 'packagetool', ?string $version = null): Technique
    {
        // 不用 factory：它的預設標題取自數量有限的不重複單字，亂數那個測試要建幾百筆
        return Technique::create(['type' => Scope::where('name', $scope)->value('id'), 'title' => $title, 'version' => $version]);
    }

    private function relate(Technique $subject, string $predicate, Technique $object): EntityRelation
    {
        return EntityRelation::create(['entity_type' => 'technique', 'subject_id' => $subject->id, 'object_id' => $object->id, 'relation_id' => $this->relationId($predicate)]);
    }

    /** @param  array<string, string>  $links  技術名稱（old 或 kept）=> 述詞 */
    private function project(string $title, array $links): Implementation
    {
        $project = Implementation::factory()->create(['title' => $title]);
        foreach ($links as $technique => $predicate) {
            $project->techniques()->attach($this->{$technique}->id, ['relation_id' => $this->relationId($predicate)]);
        }

        return $project;
    }

    private function preview(Technique $from, mixed $into): TestResponse
    {
        return $this->getJson("/api/techniques/{$from->id}/merge-preview?".http_build_query(['replaced_by_id' => $into instanceof Technique ? $into->id : $into]));
    }

    private function merge(Technique $from, Technique $into): TestResponse
    {
        return $this->patchJson("/api/techniques/{$from->id}/deprecation", ['deprecated' => true, 'replaced_by_id' => $into->id]);
    }

    /** @return array<string, list<array<string, mixed>>> 整個資料庫每張表的每一列 */
    private function databaseDump(): array
    {
        $dump = [];
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            // SQLite 的流水號表也比：建了又刪的列會留下痕跡
            $dump[$table] = DB::table($table)->get()->map(fn (object $row) => json_encode($row))->sort()->values()->all();
        }

        return $dump;
    }

    /** @return array<string, array<int, array{int, int, int}>> 連結表 => id => [兩端, 述詞] */
    private function linkRows(): array
    {
        $ends = ['technique_implementation' => ['technique_id', 'implementation_id'], 'documentation_technique' => ['documentation_id', 'technique_id'], 'entity_relations' => ['subject_id', 'object_id']];
        $rows = [];
        foreach ($ends as $table => [$subject, $object]) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()
                ->mapWithKeys(fn (object $row) => [(int) $row->id => [(int) $row->{$subject}, (int) $row->{$object}, (int) $row->relation_id]])->all();
        }

        return $rows;
    }

    #[TestDox('沒登入回 401，不帶出任何連結')]
    public function test_guests_get_401(): void
    {
        $this->project('preview-marker', ['old' => 'usedBy']);

        $this->preview($this->old, $this->kept)->assertUnauthorized()->assertDontSee('preview-marker');
    }

    #[TestDox('列出會搬的與會刪的連結：重複的、合併後自己連自己的，各自寫明理由')]
    public function test_lists_moved_and_removed_links_with_reasons(): void
    {
        $moved = $this->project('alpha', ['old' => 'usedBy']);
        $duplicated = $this->project('beta', ['old' => 'usedBy', 'kept' => 'usedBy']);
        $post = Documentation::factory()->create(['title' => '部署筆記', 'type' => Scope::where('name', 'post')->value('id')]);
        $post->techniques()->attach($this->old->id, ['relation_id' => $this->relationId('about')]);
        $selfLink = $this->relate($this->old, 'requires', $this->kept);
        $this->actingAsOwner();

        $data = $this->preview($this->old, $this->kept)->assertOk()->json('data');

        $this->assertTrue($data['can_merge']);
        $this->assertSame([], $data['conflicts']);
        $this->assertSame([
            ['implementation', 'alpha', ['subject_id' => $this->kept->id, 'subject_title' => 'Heroku', 'object_id' => $moved->id, 'object_title' => 'alpha']],
            ['article', 'Procfile', ['subject_id' => $post->id, 'subject_title' => '部署筆記', 'object_id' => $this->kept->id, 'object_title' => 'Heroku']],
        ], array_map(fn (array $l) => [$l['kind'], $l['object_title'], $l['after']], $data['moved']));
        $this->assertSame([
            ['technique_implementation', $duplicated->id, 'usedBy', 'duplicate'],
            ['entity_relations', $this->kept->id, 'requires', 'self_link'],
        ], array_map(fn (array $l) => [$l['source'], $l['object_id'], $l['predicate'], $l['reason']], $data['removed']));
        $this->assertSame($selfLink->id, $data['removed'][1]['id']);
        $this->assertFalse($data['moved'][0]['end_deleted']);
    }

    #[TestDox('相關改接後照 id 小的當主詞，after 是對調之後的兩端')]
    public function test_related_links_show_their_swapped_ends(): void
    {
        $dokku = $this->technique('Dokku');
        $older = $this->technique('heroku-buildpack');
        $this->relate($dokku, 'related', $older);
        $this->actingAsOwner();

        $moved = $this->preview($older, $this->kept)->assertOk()->json('data.moved');

        $this->assertSame([[$dokku->id, $older->id]], array_map(fn (array $l) => [$l['subject_id'], $l['object_id']], $moved));
        $this->assertSame(['subject_id' => $this->kept->id, 'subject_title' => 'Heroku', 'object_id' => $dokku->id, 'object_title' => 'Dokku'], $moved[0]['after']);
    }

    #[TestDox('述詞不同的衝突：列出兩邊的連結與述詞，搬與刪的清單是空的，跟合併的訊息相同')]
    public function test_predicate_conflicts_name_both_links(): void
    {
        $this->project('alpha', ['old' => 'usedBy']);
        $project = $this->project('beta', ['old' => 'usedBy', 'kept' => 'subjectOfProject']);
        $this->actingAsOwner();

        $data = $this->preview($this->old, $this->kept)->assertOk()->json('data');

        $this->assertSame([false, [], []], [$data['can_merge'], $data['moved'], $data['removed']]);
        $this->assertCount(1, $data['conflicts']);
        $conflict = $data['conflicts'][0];
        $this->assertSame('different_predicate', $conflict['reason']);
        $this->assertSame([$project->id, 'beta', 'Procfile', 'usedBy'], [$conflict['link']['object_id'], $conflict['link']['object_title'], $conflict['link']['subject_title'], $conflict['link']['predicate']]);
        $this->assertSame([['Heroku', 'beta', 'subjectOfProject']], array_map(fn (array $l) => [$l['subject_title'], $l['object_title'], $l['predicate']], $conflict['existing_links']));
        $this->assertSame([$conflict['message']], $this->merge($this->old, $this->kept)->assertUnprocessable()->json('errors.replaced_by_id'));
    }

    #[TestDox('舊技術自己有兩條述詞不同的連結連到同一個專案，也是衝突，列出那兩條')]
    public function test_two_links_of_the_old_technique_to_one_project_conflict(): void
    {
        $project = $this->project('beta', ['old' => 'usedBy']);
        $project->techniques()->attach($this->old->id, ['relation_id' => $this->relationId('subjectOfProject')]);
        $this->actingAsOwner();

        $conflicts = $this->preview($this->old, $this->kept)->assertOk()->json('data.conflicts');

        $this->assertCount(1, $conflicts);
        $this->assertSame(['Procfile', 'subjectOfProject'], [$conflicts[0]['link']['subject_title'], $conflicts[0]['link']['predicate']]);
        $this->assertSame([['Procfile', 'usedBy']], array_map(fn (array $l) => [$l['subject_title'], $l['predicate']], $conflicts[0]['existing_links']));
        $this->merge($this->old, $this->kept)->assertUnprocessable();
    }

    #[TestDox('分類不符與上下位的衝突也列出，後者不屬於哪一條連結')]
    public function test_scope_and_hierarchy_conflicts_are_listed(): void
    {
        $languageOnly = Relation::factory()->create([
            'name' => 'compiledBy', 'subject_id' => Scope::where('name', 'language')->value('id'),
            'object_id' => Scope::where('name', 'Implementation')->value('id'), 'reverse_id' => null, 'parent_class' => null,
        ]);
        Implementation::factory()->create(['title' => 'beta'])->techniques()->attach($this->old->id, ['relation_id' => $languageOnly->id]);
        $hosting = $this->technique('靜態託管');
        $this->relate($this->old, 'broader', $hosting);
        $this->relate($hosting, 'broader', $this->kept);
        $this->actingAsOwner();

        $data = $this->preview($this->old, $this->kept)->assertOk()->json('data');

        $this->assertSame([['cycle', null], ['scope_mismatch', 'beta']], array_map(fn (array $c) => [$c['reason'], $c['link']['object_title'] ?? null], $data['conflicts']));
        $this->assertSame(array_column($data['conflicts'], 'message'), $this->merge($this->old, $this->kept)->assertUnprocessable()->json('errors.replaced_by_id'));
    }

    #[TestDox('連到已刪除專案的連結，合併也會搬，預覽照列並標明')]
    public function test_links_to_deleted_items_are_listed_because_the_merge_moves_them(): void
    {
        $project = $this->project('gone', ['old' => 'usedBy']);
        $project->delete();
        $this->actingAsOwner();

        $moved = $this->preview($this->old, $this->kept)->assertOk()->json('data.moved');

        $this->assertSame([['gone', true]], array_map(fn (array $l) => [$l['object_title'], $l['end_deleted']], $moved));
        $this->merge($this->old, $this->kept)->assertOk();
        $this->assertSame($this->kept->id, (int) DB::table('technique_implementation')->where('id', $moved[0]['id'])->value('technique_id'));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidTargets(): iterable
    {
        yield '沒帶' => ['absent'];
        yield '空字串' => ['empty'];
        yield '自己' => ['self'];
        yield '已停用的技術' => ['deprecated'];
        yield '已軟刪除的技術' => ['trashed'];
        yield '不存在的 id' => ['missing'];
        yield '不是整數' => ['string'];
        yield '超出 bigint 範圍' => ['overflow'];
        yield '陣列' => ['array'];
    }

    #[DataProvider('invalidTargets')]
    #[TestDox('改用對象不合格時回 422，訊息在 replaced_by_id')]
    public function test_invalid_targets_are_rejected(string $case): void
    {
        if ($case === 'deprecated') {
            $this->kept->deprecate(null);
        } elseif ($case === 'trashed') {
            $this->kept->delete();
        }
        $this->actingAsOwner();

        $this->preview($this->old, match ($case) {
            'absent' => null,
            'empty' => '',
            'self' => $this->old->id,
            'deprecated', 'trashed' => $this->kept->id,
            'missing' => 999999,
            'string' => 'heroku',
            'overflow' => '99999999999999999999',
            'array' => [$this->kept->id],
        })->assertUnprocessable()->assertJsonValidationErrorFor('replaced_by_id');
    }

    #[TestDox('要合併的技術不存在或已刪除時回 404')]
    public function test_missing_and_deleted_techniques_return_404(): void
    {
        $this->actingAsOwner();
        $this->getJson("/api/techniques/999999/merge-preview?replaced_by_id={$this->kept->id}")->assertNotFound();

        $this->old->delete();
        $this->preview($this->old, $this->kept)->assertNotFound();
    }

    /** @return iterable<string, array{array{string, string|null}, array{string, string|null}, bool}> */
    public static function versionPairs(): iterable
    {
        // [舊的, 改用對象, 是不是只差版本]
        yield '未分版本到版本' => [['Vue', null], ['Vue', '3'], true];
        yield '版本到未分版本' => [['Vue', '3'], ['Vue', null], true];
        yield '版本到另一個版本' => [['Vue', '2'], ['Vue', '3'], true];
        yield '名稱大小寫與標點不同' => [['vue.js', '2'], ['VueJS', '3'], true];
        yield '版本拿掉標點後相同，仍是不同版本' => [['Vue', '3.0'], ['Vue', '30'], true];
        yield '兩筆都沒有版本：重複建立的同一筆' => [['vue', null], ['Vue', null], false];
        yield '沒有版本的兩種寫法（空字串與 null）' => [['Vue', ''], ['Vue', null], false];
        yield '同一個版本' => [['vue', '3'], ['Vue', ' 3'], false];
        yield '名稱只是開頭一樣' => [['Vue', null], ['Vuex', '3'], false];
        yield '名稱只有標點的兩個技術，正規化後都是空的' => [['---', null], ['***', '1'], false];
    }

    /**
     * @param  array{string, string|null}  $from
     * @param  array{string, string|null}  $into
     */
    #[DataProvider('versionPairs')]
    #[TestDox('只差版本的兩筆不能合併：預覽與合併都回 422，同一個訊息，什麼都不改')]
    public function test_versions_of_one_technique_cannot_be_merged(array $from, array $into, bool $blocked): void
    {
        [$fromTechnique, $intoTechnique] = [$this->technique($from[0], 'framework'), $this->technique($into[0], 'framework')];
        DB::table('techniques')->where('id', $fromTechnique->id)->update(['version' => $from[1]]);
        DB::table('techniques')->where('id', $intoTechnique->id)->update(['version' => $into[1]]);
        Implementation::factory()->create()->techniques()->attach($fromTechnique->id, ['relation_id' => $this->relationId('usedBy')]);
        $this->actingAsOwner();
        $before = $this->databaseDump();

        $preview = $this->preview($fromTechnique, $intoTechnique);
        if (! $blocked) {
            $preview->assertOk()->assertJsonPath('data.can_merge', true);
            $this->merge($fromTechnique, $intoTechnique)->assertOk();

            return;
        }

        $messages = $preview->assertUnprocessable()->json('errors.replaced_by_id');
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('是同一個技術，只差版本，不能合併', $messages[0]);
        $this->assertStringContainsString("「{$fromTechnique->fresh()->label}」跟「{$intoTechnique->fresh()->label}」", $messages[0]);
        $this->assertSame($messages, $this->merge($fromTechnique, $intoTechnique)->assertUnprocessable()->json('errors.replaced_by_id'));
        $this->assertSame($before, $this->databaseDump());
    }

    /**
     * 亂數的連結（種子固定，每次都一樣）：同一對的重複與述詞不同、手動指定、已刪除的專案、只收語言的述詞，
     * 以及技術之間的上下位、相關、需要，含兩筆互相連的。
     */
    private function generateLinks(Randomizer $random): void
    {
        $techniques = [$this->old, $this->kept, ...array_map(fn (int $i) => $this->technique("other-{$i}-{$this->old->id}"), range(1, 4))];
        $pick = fn (array $options) => $options[$random->getInt(0, count($options) - 1)];
        $times = [null, '2026-01-01 00:00:00', '2026-10-01 00:00:00'];
        $insert = function (string $table, array $keys, array $values): void {
            DB::table($table)->insertOrIgnore($keys + $values);
        };

        // 大部分用同一個述詞，衝突才不會多到每一組都合併不了
        $predicate = fn (string $usual, array $rare) => $this->relationId($random->getInt(1, 14) === 1 ? $pick($rare) : $usual);
        $projects = Implementation::withTrashed()->orderBy('id')->pluck('id')->all();
        $documents = Documentation::withTrashed()->orderBy('id')->pluck('id')->all();
        foreach (range(1, $random->getInt(2, 9)) as $ignored) {
            $insert('technique_implementation', ['technique_id' => $pick([$this->old, $this->old, $this->kept])->id, 'implementation_id' => $pick($projects), 'relation_id' => $predicate('usedBy', ['subjectOfProject', 'languageOnly'])],
                ['created_at' => $pick($times), 'manually_set_at' => $pick([null, null, '2026-11-20 10:00:00'])]);
            $insert('documentation_technique', ['technique_id' => $pick([$this->old, $this->kept])->id, 'documentation_id' => $pick($documents), 'relation_id' => $predicate('about', ['specs'])], ['created_at' => $pick($times)]);
        }
        foreach (range(1, $random->getInt(2, 8)) as $ignored) {
            $ends = [$pick([$this->old, $this->kept, $pick($techniques)]), $pick($techniques)];
            if ($random->getInt(0, 1) === 1) {
                $ends = array_reverse($ends);
            }
            $insert('entity_relations', ['entity_type' => 'technique', 'subject_id' => $ends[0]->id, 'object_id' => $ends[1]->id, 'relation_id' => $this->relationId($pick(['requires', 'requires', 'related', 'broader', 'broader']))], ['created_at' => $pick($times)]);
        }
    }

    #[TestDox('亂數產生的連結：先預覽再合併，搬與刪的是同樣的列，衝突是同樣的訊息，預覽不改資料庫')]
    public function test_preview_matches_the_merge_on_generated_data(): void
    {
        Relation::factory()->create([
            'name' => 'languageOnly', 'subject_id' => Scope::where('name', 'language')->value('id'),
            'object_id' => Scope::where('name', 'Implementation')->value('id'), 'reverse_id' => null, 'parent_class' => null,
        ]);
        Implementation::factory()->count(6)->create();
        Implementation::factory()->create()->delete();
        Documentation::factory()->count(5)->create();
        $this->actingAsOwner();
        // 每一組打兩次 API，會超過每分鐘的次數限制
        $this->withoutMiddleware(ThrottleRequests::class);
        // 自己的亂數產生器：全域的 mt_rand() 別的程式也會用，每次跑出來的資料就不一樣
        $random = new Randomizer(new Mt19937(20261225));
        $seen = [];

        for ($round = 1; $round <= 60; $round++) {
            $this->old = $this->technique("old-{$round}", 'language');
            $this->kept = $this->technique("kept-{$round}");
            foreach (self::LINK_TABLES as $table) {
                DB::table($table)->delete();
            }
            // 一半的組別讓改用對象的 id 比較小，相關對調兩端的情況才會出現
            if ($round % 2 === 0) {
                [$this->old, $this->kept] = [$this->kept, $this->old];
            }
            $this->generateLinks($random);
            $before = $this->linkRows();
            $dump = $this->databaseDump();

            $preview = $this->preview($this->old, $this->kept)->assertOk()->json('data');
            $this->assertSame($dump, $this->databaseDump(), "第 {$round} 組：預覽改了資料庫");

            $merge = $this->merge($this->old, $this->kept);
            $after = $this->linkRows();

            if (! $preview['can_merge']) {
                $merge->assertUnprocessable();
                $this->assertSame(array_values(array_unique(array_column($preview['conflicts'], 'message'))), $merge->json('errors.replaced_by_id'), "第 {$round} 組");
                $this->assertSame($before, $after);
                array_push($seen, ...array_column($preview['conflicts'], 'reason'));

                continue;
            }

            $merge->assertOk();
            foreach (self::LINK_TABLES as $table) {
                $removed = collect($preview['removed'])->where('source', $table);
                $moved = collect($preview['moved'])->where('source', $table);
                $this->assertEqualsCanonicalizing(array_keys(array_diff_key($before[$table], $after[$table])), $removed->pluck('id')->all(), "第 {$round} 組 {$table}：刪掉的列");
                $changed = array_filter($after[$table], fn (array $row, int $id) => $row !== $before[$table][$id], ARRAY_FILTER_USE_BOTH);
                ksort($changed);
                $this->assertSame($changed, $moved->sortBy('id')->mapWithKeys(fn (array $l) => [$l['id'] => [$l['after']['subject_id'], $l['after']['object_id'], $l['relation_id']]])->all(), "第 {$round} 組 {$table}：搬動的列");
                foreach ($removed->concat($moved) as $link) {
                    $this->assertSame($before[$table][$link['id']], [$link['subject_id'], $link['object_id'], $link['relation_id']], "第 {$round} 組 {$table}：合併前的兩端");
                }
                $seen = [...$seen, ...$removed->pluck('reason')->all(), ...$moved->map(fn () => "moved {$table}")->all()];
            }
        }

        // 每一種結果都真的出現過，上面的比對不是空轉
        $this->assertEqualsCanonicalizing([
            'duplicate', 'self_link', 'moved technique_implementation', 'moved documentation_technique', 'moved entity_relations',
            'different_predicate', 'scope_mismatch', 'cycle', 'related_in_hierarchy', 'redundant_broader',
        ], array_values(array_unique($seen)));
    }

    #[TestDox('預覽不寫稽核紀錄，連結變多時查詢次數不變，而且只有 SELECT')]
    public function test_preview_only_reads_with_a_fixed_number_of_queries(): void
    {
        $addOneOfEach = function (int $i): void {
            $this->project("moved-{$i}", ['old' => 'usedBy']);
            $this->project("duplicated-{$i}", ['old' => 'usedBy', 'kept' => 'usedBy']);
            Documentation::factory()->create()->techniques()->attach($this->old->id, ['relation_id' => $this->relationId('about')]);
            $this->relate($this->old, 'requires', $this->technique("needed-{$i}"));
        };
        $queries = function (): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->preview($this->old, $this->kept)->assertOk()->assertJsonPath('data.can_merge', true);
            DB::disableQueryLog();

            return array_column(DB::getQueryLog(), 'query');
        };
        $this->actingAsOwner();
        $addOneOfEach(0);
        $before = $queries();

        foreach (range(1, 8) as $i) {
            $addOneOfEach($i);
        }
        $this->captureLogs();
        $after = $queries();

        $this->assertCount(count($before), $after);
        $this->assertSame([], array_values(array_filter($after, fn (string $sql) => ! str_starts_with($sql, 'select'))));
        $this->assertNoSecurityEvent('authz_admin');
    }

    #[TestDox('有衝突時查詢次數也不隨衝突數增加')]
    public function test_conflicts_do_not_add_queries(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->preview($this->old, $this->kept)->assertOk()->assertJsonPath('data.can_merge', false);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->actingAsOwner();
        $this->project('first', ['old' => 'usedBy', 'kept' => 'subjectOfProject']);
        $before = $count();

        foreach (range(1, 8) as $i) {
            $this->project("more-{$i}", ['old' => 'usedBy', 'kept' => 'subjectOfProject']);
        }

        $this->assertSame($before, $count());
    }
}
