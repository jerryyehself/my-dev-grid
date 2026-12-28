<?php

namespace Tests\Feature;

use App\Models\Documentation;
use App\Models\EntityRelation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Scope;
use App\Models\Technique;
use App\Services\SaveReposDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

class SaveReposDataServiceTest extends TestCase
{
    use RefreshDatabase;

    private function fakeGitHub(?array $repos = null): void
    {
        $repos ??= [
            [
                'id' => 111,
                'private' => false,
                'html_url' => 'https://github.com/acme/demo',
                'name' => 'demo',
                'description' => 'A demo repo',
                'languages_url' => 'https://api.github.com/repos/acme/demo/languages',
                'topics' => ['laravel'],
                'created_at' => '2026-06-15T00:00:00Z',
                'archived' => false,
            ],
        ];

        Http::fake([
            'https://api.github.com/user/repos*' => Http::sequence()
                ->push($repos)
                ->push([]),
            'https://api.github.com/repos/acme/demo/languages' => Http::response([
                'PHP' => 12345,
                'Blade' => 2340,
            ]),
        ]);
    }

    #[TestDox('同步 repo 時建立 project 類型的實作')]
    public function test_save_repos_data_creates_implementation_as_project()
    {
        $this->seed();
        $this->fakeGitHub();

        (new SaveReposDataService)->save_repos_data();

        $projectScopeId = Scope::where('name', 'project')->value('id');
        $this->assertDatabaseHas('implementations', [
            'git_repo_id' => 111,
            'title' => 'demo',
            'url' => 'https://github.com/acme/demo',
            'type' => $projectScopeId,
        ]);
    }

    #[TestDox('同步時記下 repo 的建立時間')]
    public function test_save_repos_data_stores_git_repo_created_at()
    {
        $this->seed();
        $this->fakeGitHub();

        (new SaveReposDataService)->save_repos_data();

        $implementation = Implementation::where('git_repo_id', 111)->firstOrFail();
        $this->assertSame('2026-06-15 00:00:00', $implementation->git_repo_created_at->format('Y-m-d H:i:s'));
    }

    #[TestDox('同步時記下 repo 的描述')]
    public function test_save_repos_data_stores_description()
    {
        $this->seed();
        $this->fakeGitHub();

        (new SaveReposDataService)->save_repos_data();

        $this->assertDatabaseHas('implementations', ['git_repo_id' => 111, 'description' => 'A demo repo']);
    }

    #[TestDox('未封存的 repo 標為維護中')]
    public function test_save_repos_data_marks_non_archived_repo_as_maintained()
    {
        $this->seed();
        $this->fakeGitHub();

        (new SaveReposDataService)->save_repos_data();

        $implementation = Implementation::where('git_repo_id', 111)->firstOrFail();
        $this->assertTrue($implementation->maintain_status);
    }

    #[TestDox('已封存的 repo 標為停止維護')]
    public function test_save_repos_data_marks_archived_repo_as_not_maintained()
    {
        $this->seed();
        $this->fakeGitHub([
            [
                'id' => 111,
                'private' => false,
                'html_url' => 'https://github.com/acme/demo',
                'name' => 'demo',
                'languages_url' => 'https://api.github.com/repos/acme/demo/languages',
                'topics' => [],
                'archived' => true,
            ],
        ]);

        (new SaveReposDataService)->save_repos_data();

        $implementation = Implementation::where('git_repo_id', 111)->firstOrFail();
        $this->assertFalse($implementation->maintain_status);
    }

    #[TestDox('依語言與 topic 建立技術')]
    public function test_save_repos_data_creates_techniques_for_languages_and_topics()
    {
        $this->seed();
        $this->fakeGitHub();

        (new SaveReposDataService)->save_repos_data();

        $languageScopeId = Scope::where('name', 'language')->value('id');
        $frameworkScopeId = Scope::where('name', 'framework')->value('id');

        $this->assertDatabaseHas('techniques', ['title' => 'PHP', 'type' => $languageScopeId]);
        $this->assertDatabaseHas('techniques', ['title' => 'Blade', 'type' => $languageScopeId]);
        // laravel 是 FRAMEWORK_BASE_LANGUAGE 已知的 topic,歸類到 framework
        // scope,不是 packagetool——覆蓋 packagetool 的分支見另一個測試
        // (test_save_repos_data_classifies_unmapped_topic_as_packagetool_scope)。
        $this->assertDatabaseHas('techniques', ['title' => 'laravel', 'type' => $frameworkScopeId]);
    }

    /**
     * 語意是「專案 uses 技術」；technique_implementation 一律 Technique 當主詞，所以存的是
     * 反向那一筆 usedBy（Technique → Implementation）。2026-09-30 以前名字跟方向對調了。
     */
    #[TestDox('以 uses 關係把專案連到技術')]
    public function test_save_repos_data_links_project_to_techniques_via_uses_relation()
    {
        $this->seed();
        $this->fakeGitHub();

        (new SaveReposDataService)->save_repos_data();

        $project = Implementation::where('git_repo_id', 111)->firstOrFail();
        $php = Technique::where('title', 'PHP')->firstOrFail();
        $usesRelationId = Relation::where('name', 'usedBy')->value('id');

        $this->assertDatabaseHas('technique_implementation', [
            'implementation_id' => $project->id,
            'technique_id' => $php->id,
            'relation_id' => $usesRelationId,
        ]);

        // 存的那一筆主詞是技術、受詞是實作，跟 technique_implementation 的方向一致
        $relation = Relation::with(['subject', 'object'])->findOrFail($usesRelationId);
        $this->assertSame('Technique', $relation->subject->name);
        $this->assertSame('Implementation', $relation->object->name);
    }

    #[TestDox('跨次同步重用既有技術，不重複建立')]
    public function test_save_repos_data_reuses_existing_technique_across_repos()
    {
        $this->seed();

        $repo = [
            'id' => 111,
            'private' => false,
            'html_url' => 'https://github.com/acme/demo',
            'name' => 'demo',
            'languages_url' => 'https://api.github.com/repos/acme/demo/languages',
            'topics' => ['laravel'],
        ];

        // 兩次完整同步（例如兩次排程觸發）看到相同的 language／topic 時，
        // 不得建立重複的 Technique 紀錄。
        Http::fake([
            'https://api.github.com/user/repos*' => Http::sequence()
                ->push([$repo])->push([])
                ->push([$repo])->push([]),
            'https://api.github.com/repos/acme/demo/languages' => Http::response(['PHP' => 12345]),
        ]);

        (new SaveReposDataService)->save_repos_data();
        $this->assertSame(1, Technique::where('title', 'PHP')->count());

        (new SaveReposDataService)->save_repos_data();
        $this->assertSame(1, Technique::where('title', 'PHP')->count());
    }

    #[TestDox('依 repo 編號更新既有實作')]
    public function test_save_repos_data_updates_existing_implementation_by_git_repo_id()
    {
        $this->seed();
        $this->fakeGitHub([
            [
                'id' => 111,
                'private' => false,
                'html_url' => 'https://github.com/acme/demo',
                'name' => 'demo-renamed',
                'languages_url' => 'https://api.github.com/repos/acme/demo/languages',
                'topics' => [],
            ],
        ]);
        Implementation::factory()->create(['git_repo_id' => 111, 'title' => 'demo']);

        (new SaveReposDataService)->save_repos_data();

        $this->assertSame(1, Implementation::where('git_repo_id', 111)->count());
        $this->assertDatabaseHas('implementations', ['git_repo_id' => 111, 'title' => 'demo-renamed']);
    }

    #[TestDox('同步指令會執行 repo 同步')]
    public function test_command_runs_the_sync()
    {
        $this->seed();
        $this->fakeGitHub();

        $this->artisan('github:sync-repos')->assertSuccessful();

        $this->assertDatabaseHas('implementations', ['git_repo_id' => 111]);
    }

    #[TestDox('已知框架 topic 以 requires 連到基底語言')]
    public function test_save_repos_data_links_known_framework_topic_to_its_base_language_via_requires()
    {
        $this->seed();
        $this->fakeGitHub(); // topics: ['laravel'], languages: PHP/Blade

        (new SaveReposDataService)->save_repos_data();

        $laravel = Technique::where('title', 'laravel')->firstOrFail();
        $php = Technique::where('title', 'PHP')->firstOrFail();
        $requiresRelationId = Relation::where('name', 'requires')->value('id');

        $this->assertDatabaseHas('entity_relations', [
            'entity_type' => 'technique',
            'subject_id' => $laravel->id,
            'object_id' => $php->id,
            'relation_id' => $requiresRelationId,
        ]);
    }

    #[TestDox('未對應的 topic 不會憑空建立 requires 關係')]
    public function test_save_repos_data_does_not_invent_a_requires_edge_for_an_unmapped_topic()
    {
        $this->seed();
        $this->fakeGitHub([
            [
                'id' => 111,
                'private' => false,
                'html_url' => 'https://github.com/acme/demo',
                'name' => 'demo',
                'languages_url' => 'https://api.github.com/repos/acme/demo/languages',
                'topics' => ['testing'],
                'archived' => false,
            ],
        ]);

        (new SaveReposDataService)->save_repos_data();

        $this->assertDatabaseHas('techniques', ['title' => 'testing']);
        $this->assertSame(0, EntityRelation::where('entity_type', 'technique')->count());
    }

    #[TestDox('已知技術以 specs 連到官方文件')]
    public function test_save_repos_data_creates_sourcesite_documentation_for_known_techniques_via_specs()
    {
        $this->seed();
        $this->fakeGitHub(); // topics: ['laravel'], languages: PHP/Blade

        (new SaveReposDataService)->save_repos_data();

        $laravel = Technique::where('title', 'laravel')->firstOrFail();
        $php = Technique::where('title', 'PHP')->firstOrFail();
        $specsRelationId = Relation::where('name', 'specs')->value('id');
        $sourcesiteScopeId = Scope::where('name', 'sourcesite')->value('id');

        $laravelDocs = Documentation::where('url', 'https://laravel.com/docs')->firstOrFail();
        $this->assertSame($sourcesiteScopeId, $laravelDocs->type);
        $this->assertDatabaseHas('documentation_technique', [
            'documentation_id' => $laravelDocs->id,
            'technique_id' => $laravel->id,
            'relation_id' => $specsRelationId,
        ]);

        $phpDocs = Documentation::where('url', 'https://www.php.net/docs.php')->firstOrFail();
        $this->assertDatabaseHas('documentation_technique', [
            'documentation_id' => $phpDocs->id,
            'technique_id' => $php->id,
            'relation_id' => $specsRelationId,
        ]);
    }

    #[TestDox('新建的官方文件用網站自己的名稱當標題')]
    public function test_new_official_docs_use_the_site_name(): void
    {
        $this->seed();
        $this->fakeGitHub(); // topics: ['laravel'], languages: PHP/Blade

        (new SaveReposDataService)->save_repos_data();

        $this->assertSame([
            'https://laravel.com/docs' => 'Laravel',
            'https://www.php.net/docs.php' => 'PHP: Documentation',
        ], Documentation::orderBy('url')->pluck('title', 'url')->all());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function legacyOfficialTitleProvider(): array
    {
        return [
            '舊規則的標題' => ['PHP 官方文件', 'PHP: Documentation'],
            '技術名稱大小寫不同' => ['php 官方文件', 'PHP: Documentation'],
            '前面的名稱對到別的網站' => ['vue 官方文件', 'vue 官方文件'],
            '後面多了字' => ['PHP 官方文件 v2', 'PHP 官方文件 v2'],
            '沒有空格' => ['PHP官方文件', 'PHP官方文件'],
            '後台改過的標題' => ['PHP 手冊', 'PHP 手冊'],
            '已經是新名稱' => ['PHP: Documentation', 'PHP: Documentation'],
        ];
    }

    #[DataProvider('legacyOfficialTitleProvider')]
    #[TestDox('既有官方文件：只有舊規則產生的標題改成網站名稱')]
    public function test_existing_official_docs_are_renamed_only_from_the_legacy_title(string $before, string $after): void
    {
        $this->seed();
        $php = Documentation::create(['type' => Scope::where('name', 'sourcesite')->value('id'), 'title' => $before, 'url' => 'https://www.php.net/docs.php', 'status' => 1]);
        $this->fakeGitHub();

        (new SaveReposDataService)->save_repos_data();

        $this->assertSame($after, $php->fresh()->title);
    }

    #[TestDox('既有官方文件改名後，再同步一次不再寫入')]
    public function test_official_doc_rename_is_idempotent(): void
    {
        $this->seed();
        $laravel = Documentation::create(['type' => Scope::where('name', 'sourcesite')->value('id'), 'title' => 'laravel 官方文件', 'url' => 'https://laravel.com/docs', 'status' => 1]);
        $repos = [[
            'id' => 111, 'private' => false, 'html_url' => 'https://github.com/acme/demo', 'name' => 'demo', 'description' => null,
            'languages_url' => 'https://api.github.com/repos/acme/demo/languages', 'topics' => ['laravel'], 'created_at' => '2026-06-15T00:00:00Z', 'archived' => false,
        ]];
        Http::fake([
            'https://api.github.com/user/repos*' => Http::sequence()->push($repos)->push([])->push($repos)->push([]),
            'https://api.github.com/repos/acme/demo/languages' => Http::response(['PHP' => 1]),
        ]);

        (new SaveReposDataService)->save_repos_data();
        $renamed = $laravel->fresh();
        $this->assertSame('Laravel', $renamed->title);

        $this->travel(5)->minutes();
        (new SaveReposDataService)->save_repos_data();
        $this->assertEquals($renamed->updated_at, $laravel->fresh()->updated_at);
    }

    #[TestDox('未對應的技術不會憑空建立官方文件')]
    public function test_save_repos_data_does_not_invent_a_sourcesite_for_an_unmapped_technique()
    {
        $this->seed();
        $this->fakeGitHub(); // languages include 'Blade', which has no OFFICIAL_DOCS entry

        (new SaveReposDataService)->save_repos_data();

        $blade = Technique::where('title', 'Blade')->firstOrFail();
        $this->assertDatabaseMissing('documentation_technique', ['technique_id' => $blade->id]);
    }

    #[TestDox('已知框架 topic 歸類為 framework')]
    public function test_save_repos_data_classifies_known_framework_topic_as_framework_scope()
    {
        $this->seed();
        $this->fakeGitHub(); // topics: ['laravel'] — a FRAMEWORK_BASE_LANGUAGE key

        (new SaveReposDataService)->save_repos_data();

        $frameworkScopeId = Scope::where('name', 'framework')->value('id');
        $packagetoolScopeId = Scope::where('name', 'packagetool')->value('id');

        $this->assertDatabaseHas('techniques', ['title' => 'laravel', 'type' => $frameworkScopeId]);
        $this->assertDatabaseMissing('techniques', ['title' => 'laravel', 'type' => $packagetoolScopeId]);
    }

    #[TestDox('未對應的 topic 歸類為 packagetool')]
    public function test_save_repos_data_classifies_unmapped_topic_as_packagetool_scope()
    {
        $this->seed();
        $this->fakeGitHub([
            [
                'id' => 111,
                'private' => false,
                'html_url' => 'https://github.com/acme/demo',
                'name' => 'demo',
                'languages_url' => 'https://api.github.com/repos/acme/demo/languages',
                'topics' => ['testing'],
                'archived' => false,
            ],
        ]);

        (new SaveReposDataService)->save_repos_data();

        $packagetoolScopeId = Scope::where('name', 'packagetool')->value('id');
        $this->assertDatabaseHas('techniques', ['title' => 'testing', 'type' => $packagetoolScopeId]);
    }

    #[TestDox('framework 類 topic 仍以 requires 連到基底語言')]
    public function test_save_repos_data_still_links_framework_scope_topic_to_base_language_via_requires()
    {
        $this->seed();
        $this->fakeGitHub(); // topics: ['laravel'], languages: PHP/Blade

        (new SaveReposDataService)->save_repos_data();

        $frameworkScopeId = Scope::where('name', 'framework')->value('id');
        $laravel = Technique::where('title', 'laravel')->where('type', $frameworkScopeId)->firstOrFail();
        $php = Technique::where('title', 'PHP')->firstOrFail();
        $requiresRelationId = Relation::where('name', 'requires')->value('id');

        $this->assertDatabaseHas('entity_relations', [
            'entity_type' => 'technique',
            'subject_id' => $laravel->id,
            'object_id' => $php->id,
            'relation_id' => $requiresRelationId,
        ]);
    }

    #[TestDox('vue3 topic 歸為 framework 的 Vue 版本 3')]
    public function test_save_repos_data_classifies_vue3_topic_as_framework_scope()
    {
        $this->seed();
        $this->fakeGitHub([
            [
                'id' => 111,
                'private' => false,
                'html_url' => 'https://github.com/acme/demo',
                'name' => 'demo',
                'languages_url' => 'https://api.github.com/repos/acme/demo/languages',
                // 這個 repo 真實用的 topic 是 vue3,不是 vue/vuejs——
                // FRAMEWORK_BASE_LANGUAGE 三個 key 都要各自涵蓋到。
                'topics' => ['vue3'],
                'archived' => false,
            ],
        ]);

        (new SaveReposDataService)->save_repos_data();

        $frameworkScopeId = Scope::where('name', 'framework')->value('id');
        $packagetoolScopeId = Scope::where('name', 'packagetool')->value('id');

        // 2026-09-30 起 vue3 經權威控制（SaveReposDataService::AUTHORITY）變成「Vue 版本 3」，
        // 不再建一筆叫 vue3 的技術；framework scope 這件事沒變
        $this->assertDatabaseHas('techniques', ['title' => 'Vue', 'version' => '3', 'type' => $frameworkScopeId]);
        $this->assertDatabaseMissing('techniques', ['title' => 'vue3']);
        $this->assertDatabaseMissing('techniques', ['type' => $packagetoolScopeId]);
    }

    #[TestDox('遷移就地把 vue3 從 packagetool 改歸 framework')]
    public function test_reclassify_vue3_topic_migration_moves_existing_packagetool_row_in_place()
    {
        $this->seed();

        $packagetoolScopeId = Scope::where('name', 'packagetool')->value('id');
        $frameworkScopeId = Scope::where('name', 'framework')->value('id');

        // 模擬修正前的同步結果:vue3 之前被誤分類進 packagetool。
        $existing = Technique::create(['type' => $packagetoolScopeId, 'title' => 'vue3']);

        $usesRelationId = Relation::where('name', 'usedBy')->value('id');
        $project = Implementation::factory()->create();
        $project->techniques()->attach($existing->id, ['relation_id' => $usesRelationId]);

        $unrelated = Technique::create(['type' => $packagetoolScopeId, 'title' => 'webpack']);

        $migration = require database_path('migrations/2026_09_09_000000_reclassify_vue3_topic_from_packagetool_to_framework.php');
        $migration->up();

        $existing->refresh();
        $unrelated->refresh();

        $this->assertSame($frameworkScopeId, $existing->type);
        $this->assertSame($packagetoolScopeId, $unrelated->type);

        $this->assertDatabaseHas('technique_implementation', [
            'implementation_id' => $project->id,
            'technique_id' => $existing->id,
            'relation_id' => $usesRelationId,
        ]);
    }

    #[TestDox('遷移就地把框架 topic 改歸 framework')]
    public function test_reclassify_framework_topics_migration_moves_existing_packagetool_row_in_place()
    {
        $this->seed();

        $packagetoolScopeId = Scope::where('name', 'packagetool')->value('id');
        $frameworkScopeId = Scope::where('name', 'framework')->value('id');

        // 模擬修正前的同步結果:laravel 之前被誤分類進 packagetool。
        $existing = Technique::create(['type' => $packagetoolScopeId, 'title' => 'laravel']);

        // 掛一個既有的 technique_implementation pivot row,用來驗證 migration
        // 是就地改 type、不是刪除重建(不然這筆 pivot 就會斷連)。
        $usesRelationId = Relation::where('name', 'usedBy')->value('id');
        $project = Implementation::factory()->create();
        $project->techniques()->attach($existing->id, ['relation_id' => $usesRelationId]);

        // 不相關的 packagetool row 不該被動到。
        $unrelated = Technique::create(['type' => $packagetoolScopeId, 'title' => 'webpack']);

        // RefreshDatabase 在測試套件一開始就把所有 migration(含這支)跑過一輪
        // 了(當時 DB 還是空的,up() 是 no-op),所以這裡不能靠再跑一次
        // `migrate` 指令(該 migration 已經記錄在 migrations table,指令會
        // 跳過它)。直接載入 migration 檔案、手動呼叫 up() 來驗證邏輯本身。
        $migration = require database_path('migrations/2026_09_07_000000_reclassify_framework_topics_from_packagetool_to_framework.php');
        $migration->up();

        $existing->refresh();
        $unrelated->refresh();

        $this->assertSame($frameworkScopeId, $existing->type);
        $this->assertSame($packagetoolScopeId, $unrelated->type);

        $this->assertDatabaseHas('technique_implementation', [
            'implementation_id' => $project->id,
            'technique_id' => $existing->id,
            'relation_id' => $usesRelationId,
        ]);
    }

    #[TestDox('重複同步時 requires 與 specs 關係不會重複')]
    public function test_save_repos_data_requires_and_specs_edges_are_idempotent_across_syncs()
    {
        $this->seed();

        $repo = [
            'id' => 111,
            'private' => false,
            'html_url' => 'https://github.com/acme/demo',
            'name' => 'demo',
            'languages_url' => 'https://api.github.com/repos/acme/demo/languages',
            'topics' => ['laravel'],
        ];

        // 與 test_save_repos_data_reuses_existing_technique_across_repos 的兩次完整同步結構相同：
        // 只用一個 Http::fake()，把 /user/repos 的序列加倍，而不是分兩次呼叫 fakeGitHub()
        // （第二次 Http::fake() 不會接續第一次的序列，而是取代它）。
        Http::fake([
            'https://api.github.com/user/repos*' => Http::sequence()
                ->push([$repo])->push([])
                ->push([$repo])->push([]),
            'https://api.github.com/repos/acme/demo/languages' => Http::response(['PHP' => 12345]),
        ]);

        (new SaveReposDataService)->save_repos_data();
        (new SaveReposDataService)->save_repos_data();

        $this->assertSame(1, EntityRelation::where('entity_type', 'technique')->count());
        $this->assertSame(1, Documentation::where('url', 'https://laravel.com/docs')->count());
        $this->assertSame(1, Documentation::where('url', 'https://www.php.net/docs.php')->count());
    }

    #[TestDox('傳入現成 repo 清單時不呼叫 GitHub')]
    public function test_save_repos_data_accepts_pre_fetched_repos_without_calling_github()
    {
        $this->seed();

        // 刻意不呼叫 Http::fake()——注入的集合必須
        // 完全略過 GitService 與網路。這正是讓
        // GitHubReposSnapshotSeeder 能在無法連到 GitHub API 的環境中重播 JSON 快照的原因。
        $repos = collect([
            [
                'id' => 111,
                'git_repo_id' => 111,
                'title' => 'demo',
                'html_url' => 'https://github.com/acme/demo',
                'description' => 'A demo repo',
                'topics' => ['laravel'],
                'languages' => ['PHP'],
                'created_at' => '2026-06-15T00:00:00Z',
                'archived' => false,
                'owner' => 'acme',
            ],
        ]);

        (new SaveReposDataService($repos))->save_repos_data();

        $this->assertDatabaseHas('implementations', [
            'git_repo_id' => 111,
            'title' => 'demo',
        ]);
    }
}
