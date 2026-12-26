<?php

namespace Tests\Feature;

use App\Models\Documentation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Scope;
use App\Models\Technique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * 文章當成作品（Implementation）時用的五對述詞：談到技術、談到專案、引用外部來源、引用另一件作品、
 * 做法被專案採用。這裡只守述詞本身，還沒有程式用它們建連線。
 */
class WorkRelationsSeederTest extends TestCase
{
    use RefreshDatabase;

    private const PAIRS = [
        ['discussesTechnique', 'techniqueDiscussedBy'],
        ['discussesProject', 'projectDiscussedBy'],
        ['referencesDocument', 'documentReferencedBy'],
        ['referencesWork', 'workReferencedBy'],
        ['influencesProject', 'influencedByWork'],
    ];

    /** @return iterable<string, array{string, string, string, string, string}> */
    public static function predicates(): iterable
    {
        // [名稱, 反向名稱, 主詞端分類, 受詞端分類, 類號＋子類號]
        yield 'discussesTechnique' => ['discussesTechnique', 'techniqueDiscussedBy', 'Implementation', 'Technique', '2130'];
        yield 'techniqueDiscussedBy' => ['techniqueDiscussedBy', 'discussesTechnique', 'Technique', 'Implementation', '1230'];
        yield 'discussesProject' => ['discussesProject', 'projectDiscussedBy', 'Implementation', 'Implementation', '2270'];
        yield 'projectDiscussedBy' => ['projectDiscussedBy', 'discussesProject', 'Implementation', 'Implementation', '2275'];
        yield 'referencesDocument' => ['referencesDocument', 'documentReferencedBy', 'Implementation', 'Documentation', '2040'];
        yield 'documentReferencedBy' => ['documentReferencedBy', 'referencesDocument', 'Documentation', 'Implementation', '0240'];
        yield 'referencesWork' => ['referencesWork', 'workReferencedBy', 'Implementation', 'Implementation', '2280'];
        yield 'workReferencedBy' => ['workReferencedBy', 'referencesWork', 'Implementation', 'Implementation', '2285'];
        yield 'influencesProject' => ['influencesProject', 'influencedByWork', 'Implementation', 'Implementation', '2290'];
        yield 'influencedByWork' => ['influencedByWork', 'influencesProject', 'Implementation', 'Implementation', '2295'];
    }

    #[DataProvider('predicates')]
    #[TestDox('主詞、受詞、類號、反向與說明都正確，不掛在其他述詞底下')]
    public function test_predicate_definition(string $name, string $reverse, string $subject, string $object, string $number): void
    {
        $this->seed();

        $relation = Relation::where('name', $name)->firstOrFail();
        $this->assertSame(Scope::where('name', $subject)->value('id'), $relation->subject_id);
        $this->assertSame(Scope::where('name', $object)->value('id'), $relation->object_id);
        $this->assertSame($number, $relation->class_number.$relation->call_number);
        $this->assertSame(Relation::where('name', $reverse)->value('id'), $relation->reverse_id);
        $this->assertNull($relation->parent_class);
        $this->assertNotEmpty($relation->note);
    }

    #[TestDox('整張述詞表的類號＋子類號不重複')]
    public function test_numbers_stay_unique(): void
    {
        $this->seed();

        $numbers = Relation::all()->map(fn (Relation $relation) => $relation->class_number.$relation->call_number);
        $this->assertSame($numbers->count(), $numbers->unique()->count());
    }

    #[TestDox('重跑部署 seed：不多出列，後台改過的說明、取消的配對與刪掉的述詞都維持原樣')]
    public function test_rerun_keeps_admin_changes(): void
    {
        $this->seed();
        Relation::where('name', 'discussesTechnique')->firstOrFail()->update(['note' => '後台改過的說明']);
        Relation::where('name', 'referencesWork')->firstOrFail()->update(['reverse_id' => null]);
        Relation::where('name', 'influencedByWork')->firstOrFail()->delete();
        $before = $this->rows();

        $this->deploySeed();
        $this->deploySeed();

        $this->assertSame($before, $this->rows());
    }

    #[TestDox('部署 seed 把五對補進已有資料的資料庫：原有述詞、述詞清單與圖譜都不變')]
    public function test_deploy_seed_only_adds_predicates_to_an_existing_database(): void
    {
        $this->seed();
        $names = array_merge(...self::PAIRS);
        Relation::whereIn('name', $names)->update(['reverse_id' => null]);
        Relation::whereIn('name', $names)->forceDelete();
        // 放幾條既有的邊，清單上的邊數與圖譜才有東西可比
        $document = Documentation::factory()->create(['status' => Documentation::STATUS_PUBLISHED]);
        $technique = Technique::factory()->create();
        $project = Implementation::factory()->create(['is_visible' => true]);
        $document->techniques()->attach($technique->id, ['relation_id' => Relation::where('name', 'about')->value('id')]);
        $document->implementations()->attach($project->id, ['relation_id' => Relation::where('name', 'aboutProject')->value('id')]);
        $existingRows = $this->rows();
        $listBefore = $this->getJson('/api/relations')->assertOk()->json('data');
        $graphBefore = $this->getJson('/api/graph')->assertOk()->json();
        $this->assertNotEmpty($graphBefore['edges']);

        $this->deploySeed();

        $this->assertSame($existingRows, array_slice($this->rows(), 0, count($existingRows)));
        $listAfter = collect($this->getJson('/api/relations')->assertOk()->json('data'));
        $this->assertCount(count($listBefore) + count($names), $listAfter);
        $this->assertSame($listBefore, $listAfter->reject(fn (array $row) => in_array($row['name'], $names, true))->values()->all());
        $this->assertSame($graphBefore, $this->getJson('/api/graph')->assertOk()->json());
    }

    private function deploySeed(): void
    {
        $this->artisan('db:seed', ['--class' => 'ReferenceDataSeeder', '--force' => true])->assertSuccessful();
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        return Relation::withTrashed()->orderBy('id')->get()->map(fn (Relation $relation) => $relation->getAttributes())->all();
    }
}
