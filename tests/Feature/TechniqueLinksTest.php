<?php

namespace Tests\Feature;

use App\Models\Documentation;
use App\Models\EntityRelation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Scope;
use App\Models\Technique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * `GET /api/techniques/{technique}/links`：登入後取得一個技術的每一條連結，含讀取端點因為版本而略過的。
 */
class TechniqueLinksTest extends TestCase
{
    use RefreshDatabase;

    private Technique $vue;

    private Technique $vue3;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->vue = $this->technique('Vue');
        $this->vue3 = $this->technique('Vue', '3');
        $this->relate($this->vue3, 'isVersionOf', $this->vue);
    }

    private function relationId(string $name): int
    {
        return (int) Relation::where('name', $name)->value('id');
    }

    private function technique(string $title, ?string $version = null): Technique
    {
        return Technique::factory()->create(['type' => Scope::where('name', 'framework')->value('id'), 'title' => $title, 'version' => $version]);
    }

    private function relate(Technique $subject, string $predicate, Technique $object): EntityRelation
    {
        return EntityRelation::create(['entity_type' => 'technique', 'subject_id' => $subject->id, 'object_id' => $object->id, 'relation_id' => $this->relationId($predicate)]);
    }

    private function documentation(string $title, string $scope, int $status = Documentation::STATUS_PUBLISHED): Documentation
    {
        return Documentation::factory()->create(['title' => $title, 'type' => Scope::where('name', $scope)->value('id'), 'status' => $status]);
    }

    /** @return list<array<string, mixed>> */
    private function links(Technique $technique): array
    {
        return $this->getJson("/api/techniques/{$technique->id}/links")->assertOk()->assertJsonPath('type', 'links')->json('data');
    }

    #[TestDox('沒登入回 401，不帶出任何連結')]
    public function test_guests_get_401(): void
    {
        Implementation::factory()->create(['title' => 'links-marker'])->techniques()->attach($this->vue->id, ['relation_id' => $this->relationId('usedBy')]);

        $this->getJson("/api/techniques/{$this->vue->id}/links")->assertUnauthorized()->assertDontSee('links-marker');
    }

    #[TestDox('不存在與已刪除的技術回 404')]
    public function test_missing_and_deleted_techniques_return_404(): void
    {
        $this->actingAsOwner();
        $this->getJson('/api/techniques/999999/links')->assertNotFound();

        $this->vue3->delete();
        $this->getJson("/api/techniques/{$this->vue3->id}/links")->assertNotFound();
    }

    #[TestDox('四種連結都列出，依種類、名稱排，帶兩端的顯示名稱、述詞與手動指定時間')]
    public function test_lists_every_kind_of_link(): void
    {
        $project = Implementation::factory()->create(['title' => 'site', 'is_visible' => false]);
        $project->techniques()->attach($this->vue->id, ['relation_id' => $this->relationId('subjectOfProject'), 'manually_set_at' => '2026-11-20 10:00:00']);
        $synced = Implementation::factory()->create(['title' => 'app']);
        $synced->techniques()->attach($this->vue->id, ['relation_id' => $this->relationId('usedBy')]);
        $official = $this->documentation('Vue.js', 'sourcesite');
        $official->techniques()->attach($this->vue->id, ['relation_id' => $this->relationId('specs')]);
        $draft = $this->documentation('草稿文章', 'post', Documentation::STATUS_DRAFT);
        $draft->techniques()->attach($this->vue->id, ['relation_id' => $this->relationId('about')]);
        $nuxt = $this->technique('Nuxt');
        $this->relate($nuxt, 'requires', $this->vue);
        $this->actingAsOwner();

        $links = $this->links($this->vue);

        $this->assertSame([
            ['implementation', 'Vue', 'usedBy', 'app', null],
            ['implementation', 'Vue', 'subjectOfProject', 'site', '2026-11-20 10:00:00'],
            ['article', '草稿文章', 'about', 'Vue', null],
            ['documentation', 'Vue.js', 'specs', 'Vue', null],
            ['technique', 'Nuxt', 'requires', 'Vue', null],
            ['technique', 'Vue 3', 'isVersionOf', 'Vue', null],
        ], array_map(fn (array $l) => [$l['kind'], $l['subject_title'], $l['predicate'], $l['object_title'], $l['manually_set_at']], $links));

        $row = DB::table('technique_implementation')->where('implementation_id', $project->id)->sole();
        $this->assertSame([
            'id' => (int) $row->id, 'source' => 'technique_implementation', 'kind' => 'implementation',
            'subject_type' => 'technique', 'subject_id' => $this->vue->id, 'subject_title' => 'Vue',
            'object_type' => 'implementation', 'object_id' => $project->id, 'object_title' => 'site',
            'relation_id' => $this->relationId('subjectOfProject'), 'predicate' => 'subjectOfProject',
            'manually_set_at' => '2026-11-20 10:00:00', 'skipped_in_reads' => false, 'covered_by_versions' => [],
        ], $links[1]);
        $this->assertSame(['documentation_technique', 'documentation', $draft->id, 'technique', $this->vue->id],
            [$links[2]['source'], $links[2]['subject_type'], $links[2]['subject_id'], $links[2]['object_type'], $links[2]['object_id']]);
        $this->assertSame(['entity_relations', $nuxt->id, $this->vue->id], [$links[4]['source'], $links[4]['subject_id'], $links[4]['object_id']]);
    }

    #[TestDox('標出因為版本而略過的連結與是哪些版本，結果跟單一技術的讀取端點一致')]
    public function test_marks_the_links_that_read_endpoints_skip(): void
    {
        $vue2 = $this->technique('Vue', '2');
        $this->relate($vue2, 'isVersionOf', $this->vue);
        $usedBy = ['relation_id' => $this->relationId('usedBy')];
        foreach (['both' => [$this->vue, $this->vue3, $vue2], 'one' => [$this->vue, $this->vue3], 'plain' => [$this->vue]] as $title => $techniques) {
            $project = Implementation::factory()->create(['title' => $title]);
            foreach ($techniques as $technique) {
                $project->techniques()->attach($technique->id, $usedBy);
            }
        }
        // 文章不套用這條規則：連到 Vue 也連到 Vue 3，兩條都會輸出
        $post = $this->documentation('文章', 'post');
        $post->techniques()->attach([$this->vue->id => ['relation_id' => $this->relationId('about')], $this->vue3->id => ['relation_id' => $this->relationId('about')]]);
        $this->actingAsOwner();

        $links = collect($this->links($this->vue));
        $covered = $links->where('kind', 'implementation')->mapWithKeys(fn (array $l) => [$l['object_title'] => [$l['skipped_in_reads'], $l['covered_by_versions']]])->all();

        $v3 = ['id' => $this->vue3->id, 'title' => 'Vue 3'];
        $v2 = ['id' => $vue2->id, 'title' => 'Vue 2'];
        $this->assertSame(['both' => [true, [$v3, $v2]], 'one' => [true, [$v3]], 'plain' => [false, []]], $covered);
        $this->assertSame([false], $links->where('kind', 'article')->pluck('skipped_in_reads')->all());
        $this->assertSame(
            collect($this->getJson("/api/techniques/{$this->vue->id}")->json('implementations'))->pluck('title')->sort()->values()->all(),
            $links->where('kind', 'implementation')->where('skipped_in_reads', false)->pluck('object_title')->sort()->values()->all(),
        );
        // 從版本那一端看，沒有一條被略過
        $this->assertSame([false], collect($this->links($this->vue3))->pluck('skipped_in_reads')->unique()->values()->all());
    }

    #[TestDox('版本已刪除時，連結不算被略過')]
    public function test_a_deleted_version_does_not_cover_links(): void
    {
        $project = Implementation::factory()->create();
        $project->techniques()->attach([$this->vue->id => ['relation_id' => $this->relationId('usedBy')], $this->vue3->id => ['relation_id' => $this->relationId('usedBy')]]);
        $this->vue3->delete();
        $this->actingAsOwner();

        $links = $this->links($this->vue);

        $this->assertSame([['implementation', false, []]], array_map(fn (array $l) => [$l['kind'], $l['skipped_in_reads'], $l['covered_by_versions']], $links));
    }

    #[TestDox('另一端已刪除的連結不列，述詞已刪除的照列')]
    public function test_links_to_deleted_items_are_left_out(): void
    {
        $predicate = Relation::factory()->create(['name' => 'compiledBy']);
        Implementation::factory()->create(['title' => 'kept'])->techniques()->attach($this->vue3->id, ['relation_id' => $predicate->id]);
        $project = Implementation::factory()->create(['title' => 'links-deleted-project']);
        $project->techniques()->attach($this->vue3->id, ['relation_id' => $predicate->id]);
        $post = $this->documentation('links-deleted-post', 'post');
        $post->techniques()->attach($this->vue3->id, ['relation_id' => $this->relationId('about')]);
        $other = $this->technique('links-deleted-technique');
        $this->relate($this->vue3, 'requires', $other);
        // entity_relations 的兩端沒有外鍵，那一筆技術可能整個不在
        DB::table('entity_relations')->insert(['entity_type' => 'technique', 'subject_id' => $this->vue3->id, 'object_id' => 999999, 'relation_id' => $this->relationId('requires')]);
        foreach ([$project, $post, $other, $predicate] as $deleted) {
            $deleted->delete();
        }
        $this->actingAsOwner();

        $links = $this->links($this->vue3);

        $this->assertSame([['kept', 'compiledBy'], ['Vue', 'isVersionOf']], array_map(fn (array $l) => [$l['object_title'], $l['predicate']], $links));
    }

    #[TestDox('別種實體之間 id 相同的關係不會混進來')]
    public function test_relations_between_other_entity_types_are_ignored(): void
    {
        $a = Implementation::factory()->create(['id' => $this->vue->id]);
        $b = Implementation::factory()->create(['id' => $this->vue3->id]);
        EntityRelation::create(['entity_type' => 'implementation', 'subject_id' => $a->id, 'object_id' => $b->id, 'relation_id' => $this->relationId('precedes')]);
        $this->actingAsOwner();

        $this->assertSame(['isVersionOf'], array_column($this->links($this->vue), 'predicate'));
    }

    #[TestDox('連結變多，查詢次數不變')]
    public function test_query_count_does_not_grow_with_links(): void
    {
        $addOneOfEach = function (int $i): void {
            $project = Implementation::factory()->create();
            $project->techniques()->attach([$this->vue->id => ['relation_id' => $this->relationId('usedBy')], $this->vue3->id => ['relation_id' => $this->relationId('usedBy')]]);
            $this->documentation("post-{$i}", 'post')->techniques()->attach($this->vue->id, ['relation_id' => $this->relationId('about')]);
            $this->relate($this->technique("needs-vue-{$i}"), 'requires', $this->vue);
        };
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->links($this->vue);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->actingAsOwner();
        $addOneOfEach(0);
        $before = $queries();

        foreach (range(1, 8) as $i) {
            $addOneOfEach($i);
        }

        $this->assertCount(1 + 9 * 3, $this->links($this->vue));
        $this->assertSame($before, $queries());
    }
}
