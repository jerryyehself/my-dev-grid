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
 * `GET /api/techniques` 每一筆的 `implementations_count` 與 `articles_count`。
 *
 * 清單是公開的，訪客的計數只能數到公開的實作與文章：多數一個，訪客跟公開的清單一比就知道有草稿或不公開的專案。
 */
class TechniqueCountsTest extends TestCase
{
    use RefreshDatabase;

    private Technique $vue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->vue = Technique::factory()->create(['title' => 'Vue']);
    }

    private function relationId(string $name): int
    {
        return (int) Relation::where('name', $name)->value('id');
    }

    /** @param  array<string, mixed>  $attributes */
    private function implementation(array $attributes = []): Implementation
    {
        $implementation = Implementation::factory()->create($attributes);
        $implementation->techniques()->attach($this->vue->id, ['relation_id' => $this->relationId('usedBy')]);

        return $implementation;
    }

    /** @param  array<string, mixed>  $attributes */
    private function documentation(string $scope, array $attributes = []): Documentation
    {
        $documentation = Documentation::factory()->create(['type' => Scope::where('name', $scope)->value('id')] + $attributes);
        $documentation->techniques()->attach($this->vue->id, ['relation_id' => $this->relationId('about')]);

        return $documentation;
    }

    /** @return array{int, int} [實作, 文章] */
    private function counts(?Technique $technique = null): array
    {
        $item = collect($this->getJson('/api/techniques')->assertOk()->json('data'))->firstWhere('id', ($technique ?? $this->vue)->id);

        return [$item['implementations_count'], $item['articles_count']];
    }

    #[TestDox('訪客的計數不含不公開的實作與草稿，登入後才數')]
    public function test_guests_only_get_counts_of_public_items(): void
    {
        $this->implementation(['is_visible' => true]);
        $this->documentation('post');
        $public = $this->getJson('/api/techniques')->assertOk()->getContent();

        $this->implementation(['is_visible' => false]);
        $this->documentation('post', ['status' => Documentation::STATUS_DRAFT]);
        $this->documentation('post', ['status' => null]);

        // 整個回應一字不差，訪客看不出多了草稿或不公開的專案
        $this->assertSame($public, $this->getJson('/api/techniques')->assertOk()->getContent());
        $this->assertSame([1, 1], $this->counts());
        $this->actingAsOwner();
        $this->assertSame([2, 3], $this->counts());
    }

    #[TestDox('官方文件不算文章，已刪除的實作與文章不算')]
    public function test_other_documents_and_deleted_items_are_not_counted(): void
    {
        $this->documentation('sourcesite');
        $this->documentation('document');
        $this->documentation('post');
        $this->documentation('post')->delete();
        $this->implementation();
        $this->implementation()->delete();

        $this->assertSame([1, 1], $this->counts());
        $this->actingAsOwner();
        $this->assertSame([1, 1], $this->counts());
    }

    #[TestDox('沒有任何連結的技術回 0；沒有文章分類時文章數也是 0')]
    public function test_unlinked_techniques_count_zero(): void
    {
        $this->assertSame([0, 0], $this->counts());

        $this->documentation('post');
        Scope::where('name', 'post')->sole()->delete();
        $this->assertSame([0, 0], $this->counts());
    }

    #[TestDox('實作數含讀取端點因為版本而略過的，跟連結清單的筆數一致')]
    public function test_implementation_count_includes_links_skipped_for_a_version(): void
    {
        $vue3 = Technique::factory()->create(['title' => 'Vue', 'version' => '3']);
        EntityRelation::create(['entity_type' => 'technique', 'subject_id' => $vue3->id, 'object_id' => $this->vue->id, 'relation_id' => $this->relationId('isVersionOf')]);
        $this->implementation()->techniques()->attach($vue3->id, ['relation_id' => $this->relationId('usedBy')]);

        $this->assertSame([], $this->getJson("/api/techniques/{$this->vue->id}")->assertOk()->json('implementations'));
        $this->assertSame([1, 0], $this->counts());
        $this->assertSame([1, 0], $this->counts($vue3));
    }

    #[TestDox('技術與連結變多，清單的查詢次數不變')]
    public function test_index_query_count_does_not_grow_with_rows(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/api/techniques')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->implementation();
        $this->documentation('post');
        $before = $queries();

        for ($i = 0; $i < 8; $i++) {
            $this->vue = Technique::factory()->create();
            $this->implementation();
            $this->documentation('post');
        }

        $this->assertSame($before, $queries());
    }
}
