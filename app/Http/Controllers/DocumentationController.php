<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreDocumentationRequest;
use App\Http\Requests\UpdateDocumentationRequest;
use App\Http\Resources\DocumentationResource;
use App\Models\Documentation;
use App\Services\DocumentationWriter;
use Dedoc\Scramble\Attributes\Endpoint;
use Illuminate\Support\Str;

class DocumentationController extends Controller
{
    public function __construct(private readonly DocumentationWriter $writer) {}

    #[Endpoint(
        title: '列出文件',
        description: '回傳所有文件，依標題排序，每筆含所屬分類與關聯的技術、實作。未登入時只看得到已發布的文件，草稿要登入才會出現；關聯的實作也不含設為不公開的。',
    )]
    public function index()
    {
        $documentations = Documentation::visibleToViewer()
            ->with(['scope', 'techniques', 'implementations' => fn ($query) => $query->visibleToViewer()])
            ->orderBy('title')
            ->get();

        return response()->json([
            'type' => Str::of(Documentation::class)
                ->classBasename()
                ->lower()
                ->plural()
                ->toString(),
            'data' => DocumentationResource::collection($documentations),
        ]);
    }

    #[Endpoint(
        title: '建立文件',
        description: '建立一篇文件，並可同時指定關聯的技術與實作。需要登入並有建立權限。分類是文章（post）時，內文會一併切成段落單位，來源節列的網址會建成被引用的文件並連過去，新建的文件標題用那一頁的官方標題（建立時抓取，抓不到用連結文字）；標題行尾的 {#id} 有重複或太長時回 422，文件不會建立。',
    )]
    public function store(StoreDocumentationRequest $request)
    {
        $this->authorize('create', Documentation::class);

        $documentation = $this->writer->create($request->validated());

        return response()->json([
            'data' => new DocumentationResource($documentation->load(['scope', 'techniques', 'implementations'])),
            'message' => 'Documentation created.',
        ], 201);
    }

    #[Endpoint(
        title: '取得文件',
        description: '回傳單一文件，含所屬分類與關聯的技術、實作（未登入時不含設為不公開的實作）。草稿對未登入的人等同不存在，回 404。',
    )]
    public function show(Documentation $documentation)
    {
        // 草稿對沒登入的人等於不存在：回 404 而不是 403，不透露「這個 id 有一篇草稿」
        abort_unless($documentation->isPublished() || Documentation::viewerCanSeeDrafts(), 404);

        $documentation->load(['scope', 'techniques', 'implementations' => fn ($query) => $query->visibleToViewer()]);

        return response()->json(new DocumentationResource($documentation));
    }

    #[Endpoint(
        title: '更新文件',
        description: '更新文件欄位；有帶技術或實作時一併同步關聯，沒帶到的會移除（改存成作品的文章例外，不會移除）。需要登入並有更新權限。分類是文章（post）而且內文有改時，段落單位與來源節的引用會一併更新；標題行尾的 {#id} 有重複或太長時回 422，文件不會更新。文章引用的文件只有在至少一篇已發布的文章引用時才公開，文章改發布狀態時跟著重算。',
    )]
    public function update(UpdateDocumentationRequest $request, Documentation $documentation)
    {
        $this->authorize('update', $documentation);

        $isUpdated = $this->writer->update($documentation, $request->validated());

        return response()->json([
            'data' => new DocumentationResource($documentation->load(['scope', 'techniques', 'implementations'])),
            'message' => $isUpdated
                ? 'Documentation updated.'
                : 'Documentation update failed',
        ]);
    }

    #[Endpoint(
        title: '刪除文件',
        description: '刪除指定的文件。需要登入並有刪除權限。刪除的是文章時，只被這篇文章引用的文件會改回草稿。',
    )]
    public function destroy(Documentation $documentation)
    {
        $this->authorize('delete', $documentation);

        $title = $documentation->title;
        $this->writer->delete($documentation);

        return response()->json([
            'message' => "$title was deleted.",
        ]);
    }
}
