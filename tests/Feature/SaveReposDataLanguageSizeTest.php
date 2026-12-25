<?php

namespace Tests\Feature;

use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Technique;
use App\Services\SaveReposDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

/**
 * 同步不把太小的語言當成「使用」的證據：GitHub 語言在那個 repo 裡不到 `NomenResolver::MIN_LANGUAGE_BYTES`
 * 就不建技術、不新增連結，已經有的邊照舊留著。套件清單與 topic 照它們自己的規則，Procfile 不看大小。
 */
class SaveReposDataLanguageSizeTest extends TestCase
{
    use RefreshDatabase;

    private const FIRST_SYNC = '2026-11-19 03:17:00';

    private const SECOND_SYNC = '2026-11-20 03:17:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Carbon::setTestNow(self::FIRST_SYNC);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, int>  $bytes  語言 => 位元組數
     * @param  list<string>  $topics
     * @param  array<string, list<string>>  $packages
     * @return array<string, mixed>
     */
    private function repo(array $bytes, array $topics = [], array $packages = [], int $id = 111): array
    {
        return [
            'id' => $id,
            'git_repo_id' => $id,
            'title' => "demo-{$id}",
            'html_url' => "https://github.com/example/demo-{$id}",
            'description' => null,
            'topics' => $topics,
            'languages' => array_keys($bytes),
            'language_bytes' => $bytes,
            'packages' => $packages,
            'package_versions' => [],
            'created_at' => '2026-06-15T00:00:00Z',
            'archived' => false,
            'owner' => 'example',
        ];
    }

    /** @param  list<array<string, mixed>>  $repos */
    private function sync(array $repos): void
    {
        (new SaveReposDataService(collect($repos)))->save_repos_data();
    }

    /** @return array<string, string> 技術名稱 => 述詞名稱 */
    private function links(int $repoId = 111): array
    {
        $implementation = Implementation::where('git_repo_id', $repoId)->firstOrFail();

        return DB::table('technique_implementation as ti')
            ->join('techniques as t', 't.id', '=', 'ti.technique_id')
            ->join('relations as r', 'r.id', '=', 'ti.relation_id')
            ->where('ti.implementation_id', $implementation->id)
            ->orderBy('t.title')
            ->pluck('r.name', 't.title')
            ->all();
    }

    #[TestDox('語言差 1 byte 不到門檻：不建技術也不連邊')]
    public function test_language_just_under_the_limit_creates_nothing()
    {
        $this->sync([$this->repo(['PHP' => 5000, 'Shell' => 1023])]);

        $this->assertSame(['PHP' => 'usedBy'], $this->links());
        $this->assertFalse(Technique::where('title', 'Shell')->exists());
    }

    #[TestDox('語言剛好等於門檻就連，少 1 byte 的那個不連')]
    public function test_language_exactly_at_the_limit_is_linked()
    {
        $this->sync([$this->repo(['Shell' => 1024, 'CSS' => 1023])]);

        $this->assertSame(['Shell' => 'usedBy'], $this->links());
    }

    #[TestDox('占比再高，不到門檻一樣不連；占比再低，過門檻就連')]
    public function test_only_the_size_counts_not_the_share()
    {
        $this->sync([
            $this->repo(['CSS' => 1023]),
            $this->repo(['PHP' => 900000, 'Shell' => 1024], id: 222),
        ]);

        $this->assertSame([], $this->links());
        $this->assertSame(['PHP' => 'usedBy', 'Shell' => 'usedBy'], $this->links(222));
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function missingSizeData(): array
    {
        return [
            '沒有 language_bytes' => [[]],
            'language_bytes 是空的' => [['language_bytes' => []]],
            'language_bytes 是 null' => [['language_bytes' => null]],
            '清單裡沒有這個語言' => [['language_bytes' => ['PHP' => 5000]]],
        ];
    }

    /** @param  array<string, mixed>  $sizeData  蓋掉 repo 的 language_bytes；空陣列代表整個欄位拿掉 */
    #[DataProvider('missingSizeData')]
    #[TestDox('沒有大小資料的語言照舊連')]
    public function test_language_without_size_data_is_linked(array $sizeData)
    {
        $withoutSize = $this->repo(['Shell' => 1]);
        unset($withoutSize['language_bytes']);

        $this->sync([$withoutSize + $sizeData, $this->repo(['CSS' => 1023], id: 222)]);

        $this->assertSame('usedBy', $this->links()['Shell'] ?? null);
        $this->assertSame([], $this->links(222));
    }

    #[TestDox('太小的語言在套件清單裡也有時，仍然連成「使用」')]
    public function test_small_language_proven_by_a_package_is_still_used()
    {
        $this->sync([$this->repo(['TypeScript' => 300, 'Shell' => 300], packages: ['npm' => ['typescript']])]);

        $this->assertSame(['TypeScript' => 'usedBy'], $this->links());
    }

    #[TestDox('太小的語言同時是 topic 時，只連成「關於」')]
    public function test_small_language_that_is_also_a_topic_is_only_about()
    {
        $this->sync([$this->repo(['PHP' => 300], topics: ['php'])]);

        $this->assertSame(['PHP' => 'subjectOfProject'], $this->links());
    }

    #[TestDox('Procfile 再小也照舊連到 Heroku')]
    public function test_tiny_procfile_is_still_linked_to_heroku()
    {
        $this->sync([$this->repo(['PHP' => 5000, 'Procfile' => 30, 'Shell' => 30])]);

        $this->assertSame(['Heroku' => 'usedBy', 'PHP' => 'usedBy'], $this->links());
        $this->assertFalse(Technique::where('title', 'Procfile')->exists());
    }

    #[TestDox('已經有的邊在語言變小後原封不動，不刪、不降級')]
    public function test_existing_link_is_left_alone_when_the_language_becomes_small()
    {
        $this->sync([$this->repo(['PHP' => 5000, 'Shell' => 5000, 'CSS' => 5000])]);
        $manualRow = DB::table('technique_implementation')
            ->where('technique_id', Technique::where('title', 'CSS')->value('id'));
        $manualRow->update([
            'relation_id' => Relation::resolveByName('subjectOfProject')->id,
            'manually_set_at' => self::FIRST_SYNC,
        ]);
        $before = DB::table('technique_implementation')->orderBy('id')->get()->toArray();

        Carbon::setTestNow(self::SECOND_SYNC);
        // Shell 這次同時是 topic：topic 只夠寫「關於」，已經是「使用」的邊不能被它降下去
        $this->sync([$this->repo(['PHP' => 5000, 'Shell' => 300, 'CSS' => 300])]);

        $after = DB::table('technique_implementation')->orderBy('id')->get()->toArray();
        $this->assertSame(['CSS' => 'subjectOfProject', 'PHP' => 'usedBy', 'Shell' => 'usedBy'], $this->links());
        // Shell 與 CSS 那兩列連 last_seen_at 都沒動，只有 PHP 更新了
        $this->assertEquals(array_slice($before, 1), array_slice($after, 1));
        $this->assertSame(self::SECOND_SYNC, (string) $after[0]->last_seen_at);

        $this->sync([$this->repo(['PHP' => 5000, 'Shell' => 300], topics: ['shell'])]);

        $this->assertSame('usedBy', $this->links()['Shell']);
    }

    #[TestDox('同樣的資料同步兩次，技術與邊都一樣')]
    public function test_two_syncs_give_the_same_result()
    {
        $repos = [$this->repo(
            ['PHP' => 5000, 'Shell' => 1023, 'TypeScript' => 10, 'Python' => 10, 'Procfile' => 30],
            topics: ['python'],
            packages: ['npm' => ['typescript']],
        )];
        $snapshot = fn () => [
            $this->links(),
            Technique::orderBy('id')->pluck('title', 'id')->all(),
            DB::table('technique_implementation')->orderBy('id')->pluck('technique_id', 'id')->all(),
            DB::table('entity_relations')->count(),
        ];

        $this->sync($repos);
        $first = $snapshot();
        Carbon::setTestNow(self::SECOND_SYNC);
        $this->sync($repos);

        $this->assertSame($first, $snapshot());
        $this->assertSame(
            ['Heroku' => 'usedBy', 'PHP' => 'usedBy', 'Python' => 'subjectOfProject', 'TypeScript' => 'usedBy'],
            $first[0],
        );
    }
}
