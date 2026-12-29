<?php

namespace App\Http\Controllers;

use App\Http\Requests\IndexImplementationRequest;
use App\Http\Requests\StoreImplementationRequest;
use App\Http\Requests\UpdateImplementationRequest;
use App\Http\Resources\ImplementationResource;
use App\Models\Implementation;
use App\Services\ImpliedBaseTechniques;
use App\Traits\RefusesArticleWrites;
use App\Traits\SyncsPivotRelations;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class ImplementationController extends Controller
{
    use RefusesArticleWrites;
    use SyncsPivotRelations;

    #[Endpoint(
        title: '列出實作',
        description: '回傳所有實作，依標題排序，每筆含所屬分類與關聯的技術。同一個實作同時關聯某個不分版本的技術與它的版本（例如 Vue 與 Vue 3）時，只列版本那一筆；改存成作品的文章除外，兩筆都列。可用 `type` 查詢參數依類型篩選，`type` 不是整數時回 422。未登入時不含設為不公開的實作。',
    )]
    public function index(IndexImplementationRequest $request)
    {
        $implementations = Implementation::visibleToViewer()
            ->with(['scope', 'techniques'])
            ->when($request->filled('type'), fn ($query) => $query->where('type', $request->validated('type')))
            ->orderBy('title')
            ->get();
        $implied = ImpliedBaseTechniques::fromDatabase();
        $implementations->each(fn (Implementation $implementation) => $implied->applyToImplementation($implementation));

        return response()->json([
            'type' => Str::of(Implementation::class)
                ->classBasename()
                ->lower()
                ->plural()
                ->toString(),
            'data' => ImplementationResource::collection($implementations),
        ]);
    }

    #[Endpoint(
        title: '建立實作',
        description: '建立一項實作，並可同時指定關聯的文件與技術。需要登入並有建立權限。',
    )]
    public function store(StoreImplementationRequest $request)
    {
        $this->authorize('create', Implementation::class);

        $data = $request->validated();
        $implementation = Implementation::create(Arr::except($data, ['documentations', 'techniques']));

        if (isset($data['documentations'])) {
            $this->syncPivot($implementation->documentations(), $data['documentations']);
        }
        if (isset($data['techniques'])) {
            $this->syncPivot($implementation->techniques(), $data['techniques']);
        }

        return response()->json([
            'data' => new ImplementationResource($implementation->load(['scope', 'documentations', 'techniques'])),
            'message' => 'Implementation created.',
        ], 201);
    }

    #[Endpoint(
        title: '取得實作',
        description: '回傳單一實作，含所屬分類、關聯的技術（同時關聯某個不分版本的技術與它的版本時，只列版本那一筆；改存成作品的文章除外，兩筆都列），以及關聯的文件（未登入時不含草稿）。設為不公開的實作對未登入的人等同不存在，回 404。',
    )]
    public function show(Implementation $implementation)
    {
        // 不公開的專案對沒登入的人等於不存在：回 404 而不是 403，不透露「這個 id 有一個專案」
        abort_unless($implementation->is_visible || Implementation::viewerCanSeeHidden(), 404);

        $implementation->load(['scope', 'documentations' => fn ($query) => $query->visibleToViewer(), 'techniques']);
        ImpliedBaseTechniques::fromDatabase()->applyToImplementation($implementation);

        return response()->json(new ImplementationResource($implementation));
    }

    #[Endpoint(
        title: '更新實作',
        description: '更新實作欄位；有帶文件或技術時一併同步關聯，沒帶到的會移除：讀取端點會略過版本已經代表的技術，不要把讀到的 `techniques` 原樣送回。不能更新文章：文章也在實作清單裡，但只能從文章的端點更新，這裡回 409。需要登入並有更新權限。',
    )]
    #[Response(409, '這個實作是文章，要從文章的端點更新。')]
    public function update(UpdateImplementationRequest $request, Implementation $implementation)
    {
        $this->authorize('update', $implementation);
        $this->refuseArticle($implementation);

        $data = $request->validated();
        $isUpdated = $implementation->update(Arr::except($data, ['documentations', 'techniques']));

        if (isset($data['documentations'])) {
            $this->syncPivot($implementation->documentations(), $data['documentations']);
        }
        if (isset($data['techniques'])) {
            $this->syncPivot($implementation->techniques(), $data['techniques']);
        }

        return response()->json([
            'data' => new ImplementationResource($implementation->load(['scope', 'documentations', 'techniques'])),
            'message' => $isUpdated
                ? 'Implementation updated.'
                : 'Implementation update failed',
        ]);
    }

    #[Endpoint(
        title: '刪除實作',
        description: '刪除指定的實作。不能刪除文章：文章只能從文章的端點刪除，這裡回 409。需要登入並有刪除權限。',
    )]
    #[Response(409, '這個實作是文章，要從文章的端點刪除。')]
    public function destroy(Implementation $implementation)
    {
        $this->authorize('delete', $implementation);
        $this->refuseArticle($implementation);

        $title = $implementation->title;
        $implementation->delete();

        return response()->json([
            'message' => "$title was deleted.",
        ]);
    }
}
