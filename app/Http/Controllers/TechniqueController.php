<?php

namespace App\Http\Controllers;

use App\Http\Requests\DeprecateTechniqueRequest;
use App\Http\Requests\PreviewTechniqueMergeRequest;
use App\Http\Requests\StoreTechniqueRequest;
use App\Http\Requests\UpdateTechniqueRequest;
use App\Http\Resources\TechniqueResource;
use App\Models\Technique;
use App\Services\ImpliedBaseTechniques;
use App\Services\TechniqueLinks;
use App\Services\TechniqueMergePreview;
use App\Services\TechniqueMerger;
use App\Traits\SyncsPivotRelations;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class TechniqueController extends Controller
{
    use SyncsPivotRelations;

    /** 一條連結在 API 文件裡的欄位，links() 與 mergePreview() 共用；實際的內容由 TechniqueLinks::describe() 組。 */
    private const LINK_SHAPE = 'id: int, source: "technique_implementation"|"documentation_technique"|"entity_relations", kind: "implementation"|"article"|"documentation"|"technique", subject_type: "documentation"|"technique", subject_id: int, subject_title: string|null, object_type: "technique"|"implementation", object_id: int, object_title: string|null, relation_id: int, predicate: string|null, manually_set_at: string|null';

    #[Endpoint(
        title: '列出技術',
        description: '回傳所有技術，依標題排序，每筆含所屬分類，以及連到它的實作（不含文章）與文章各有幾條連結。未登入時，連結數不含設為不公開的實作與草稿。',
    )]
    public function index()
    {
        $techniques = Technique::with('scope')
            ->withLinkCounts()
            ->orderBy('title')
            ->get();

        return response()->json([
            'type' => Str::of(Technique::class)
                ->classBasename()
                ->lower()
                ->plural()
                ->toString(),
            'data' => TechniqueResource::collection($techniques),
        ]);
    }

    #[Endpoint(
        title: '建立技術',
        description: '建立一項技術，並可同時指定關聯的文件與實作。需要登入並有建立權限。',
    )]
    public function store(StoreTechniqueRequest $request)
    {
        $this->authorize('create', Technique::class);

        $data = $request->validated();
        $technique = Technique::create(Arr::except($data, ['documentations', 'implementations']));

        if (isset($data['documentations'])) {
            $this->syncPivot($technique->documentations(), $data['documentations']);
        }
        if (isset($data['implementations'])) {
            $this->syncPivot($technique->implementations(), $data['implementations']);
        }

        return response()->json([
            'data' => new TechniqueResource($this->loadEveryLink($technique)),
            'message' => 'Technique created.',
        ], 201);
    }

    #[Endpoint(
        title: '取得技術',
        description: '回傳單一技術，含所屬分類、關聯的實作（未登入時不含設為不公開的），以及關聯的文件（未登入時不含草稿）。不分版本的技術不列同時關聯它某個版本的實作（那些實作列在版本底下）。改存成作品的文章不列在 `implementations`，另外列在 `articles`；一篇都沒有時沒有這個欄位。',
    )]
    public function show(Technique $technique)
    {
        $technique->load([
            'scope',
            'documentations' => fn ($query) => $query->visibleToViewer(),
            'implementations' => fn ($query) => $query->visibleToViewer()->exceptArticles(),
            'articleImplementations' => fn ($query) => $query->visibleToViewer(),
        ]);
        ImpliedBaseTechniques::fromDatabase()->applyToTechnique($technique);

        return response()->json(new TechniqueResource($technique));
    }

    /** 寫入端點的回應：資料庫裡的每一條連結都列，不看這次請求看不看得到；文章一樣跟專案分開。 */
    private function loadEveryLink(Technique $technique): Technique
    {
        return $technique->load([
            'scope',
            'documentations',
            'implementations' => fn ($query) => $query->exceptArticles(),
            'articleImplementations',
        ]);
    }

    // 回應是手動組的，Scramble 推不出來，形狀寫在這裡；內容見 TechniqueLinks。
    #[Endpoint(
        title: '列出技術的所有連結',
        description: '一次回傳連到這個技術的每一條連結：實作、文章、其他文件（官方文件等），以及跟其他技術之間的關係，依種類再依名稱排序，不分頁。含草稿與不公開的實作，所以需要登入。`kind` 是另一端的種類，文章不管存成文件或作品都是 `article`（這時另一端是 `subject` 還是 `object`，看 `subject_type`、`object_type`）；`source` 是連結存在哪一種連結表，`id` 只在同一個 `source` 裡不重複。`manually_set_at` 有值代表關係是在後台手動指定的，GitHub 同步不會改它；為 null 代表由同步決定，或這種連結沒有手動指定。`skipped_in_reads` 為 true 代表同一個實作也連到這個技術的某個版本（列在 `covered_by_versions`），單一技術、實作與圖譜的讀取端點因此略過這一條。另一端已刪除的連結不列。',
    )]
    #[Response(200, type: 'array{type: "links", data: list<array{'.self::LINK_SHAPE.', skipped_in_reads: bool, covered_by_versions: list<array{id: int, title: string}>}>}')]
    public function links(Technique $technique, TechniqueLinks $links): JsonResponse
    {
        $this->authorize('viewLinks', $technique);

        return response()->json([
            'type' => 'links',
            'data' => $links->of($technique),
        ]);
    }

    #[Endpoint(
        title: '預覽合併技術',
        description: '列出把這個技術合併進 `replaced_by_id` 會怎麼動每一條連結，不寫入任何資料；規則跟真的合併（`PATCH /techniques/{technique}/deprecation`）是同一套。`moved` 是會改接的連結，`after` 是改接後的兩端。`removed` 是會刪掉的連結，`reason` 為 `duplicate`（改用對象已經有同一條）或 `self_link`（改接後兩端是同一個技術）。`conflicts` 是擋住合併的原因，有任何一個時 `can_merge` 為 false，合併整個不做，`moved` 與 `removed` 都是空的；`reason` 為 `different_predicate`（同一個實作或文件，兩個技術用的述詞不同，`existing_links` 是跟它衝突的連結）、`scope_mismatch`（改用對象的分類不符合述詞），或上下位與相關的問題：`cycle`（繞成環）、`related_in_hierarchy`（標了相關的兩個技術有上下位路徑）、`redundant_broader`（上位重複），這三種不屬於哪一條連結，`link` 為 null。兩者是同一個技術、只差版本時不能合併，直接回 422。`end_deleted` 為 true 代表連結的一端已刪除：其他清單不列這種連結，但合併仍會處理它。需要登入並有更新權限。',
    )]
    #[Response(200, type: 'array{data: array{can_merge: bool, moved: list<array{'.self::LINK_SHAPE.', end_deleted: bool, after: array{subject_id: int, subject_title: string|null, object_id: int, object_title: string|null}}>, removed: list<array{'.self::LINK_SHAPE.', end_deleted: bool, reason: "duplicate"|"self_link"}>, conflicts: list<array{reason: "different_predicate"|"scope_mismatch"|"cycle"|"related_in_hierarchy"|"redundant_broader", message: string, link: array{'.self::LINK_SHAPE.', end_deleted: bool}|null, existing_links: list<array{'.self::LINK_SHAPE.', end_deleted: bool}>}>}}')]
    public function mergePreview(PreviewTechniqueMergeRequest $request, Technique $technique, TechniqueMergePreview $preview): JsonResponse
    {
        $this->authorize('deprecate', $technique);

        return response()->json([
            'data' => $preview->between($technique, Technique::findOrFail($request->validated('replaced_by_id'))),
        ]);
    }

    #[Endpoint(
        title: '更新技術',
        description: '更新技術欄位；有帶文件或實作時一併同步關聯，沒帶到的會移除：讀取端點會略過已連到某個版本的實作，不要把讀到的 `implementations` 原樣送回。改存成作品的文章例外：`implementations` 沒帶到也不會移除，要移除請更新那篇文章。需要登入並有更新權限。',
    )]
    public function update(UpdateTechniqueRequest $request, Technique $technique)
    {
        $this->authorize('update', $technique);

        $data = $request->validated();
        $isUpdated = $technique->update(Arr::except($data, ['documentations', 'implementations']));

        if (isset($data['documentations'])) {
            $this->syncPivot($technique->documentations(), $data['documentations']);
        }
        if (isset($data['implementations'])) {
            $this->syncPivot($technique->implementations(), $data['implementations']);
        }

        return response()->json([
            'data' => new TechniqueResource($this->loadEveryLink($technique)),
            'message' => $isUpdated
                ? 'Technique updated.'
                : 'Technique update failed',
        ]);
    }

    // 獨立端點，不併進 update()：那條要求整份表單，而且合併會搬動其他資料的連結，跟改欄位是兩回事。
    #[Endpoint(
        title: '停用、合併或取消停用技術',
        description: '把技術標為停用（`deprecated` 為 true），或取消停用（`deprecated` 為 false，改用對象一併清除）。停用時可以用 `replaced_by_id` 指定改用的技術，等於把這個技術合併進去：這個技術的正式名變成改用對象的隱藏別名，連到文件、實作與其他技術的連結都改接到改用對象，改接後跟改用對象既有的連結重複的會刪掉，留下的那一條保留兩者中較早的加入時間（圖譜邊的 `added_at`）。下列情況整個不做，回 422：兩者是同一個技術、只差版本；同一個文件或實作，兩個技術用的述詞不同；改用對象的分類不符合某條連結的述詞；合併後上下位會繞成環、標了相關的兩個技術會有上下位路徑，或上位重複。只停用、不指定改用對象時，連結都不動。停用的技術不會被刪除，id 照舊；同步與匯入文章之後改連到改用對象，沒有改用對象的不再新增或更新連結。取消停用不會把合併時搬走的連結搬回來。重送同樣的內容回 200，停用時間維持第一次停用的時間。需要登入並有更新權限。',
    )]
    public function deprecate(DeprecateTechniqueRequest $request, Technique $technique, TechniqueMerger $merger): JsonResponse
    {
        $this->authorize('deprecate', $technique);

        $validatedData = $request->validated();

        if (! $validatedData['deprecated']) {
            $technique->undeprecate();
        } elseif (($validatedData['replaced_by_id'] ?? null) === null) {
            $technique->deprecate(null);
        } else {
            $merger->merge($technique, Technique::findOrFail($validatedData['replaced_by_id']));
        }

        return response()->json([
            'data' => new TechniqueResource($technique->fresh()->load('scope')),
            'message' => 'Technique updated.',
        ]);
    }

    #[Endpoint(
        title: '刪除技術',
        description: '刪除指定的技術。需要登入並有刪除權限。',
    )]
    public function destroy(Technique $technique)
    {
        $this->authorize('delete', $technique);

        // 用顯示名稱：只說「Vue was deleted.」分不出刪的是 Vue 還是 Vue 3
        $label = $technique->label;
        $technique->delete();

        return response()->json([
            'message' => "$label was deleted.",
        ]);
    }
}
