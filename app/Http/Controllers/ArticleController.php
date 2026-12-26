<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreArticleRequest;
use App\Http\Requests\UpdateArticleRequest;
use App\Http\Resources\ArticleResource;
use App\Models\Implementation;
use App\Services\ArticleReader;
use App\Services\DocumentationWriter;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;

class ArticleController extends Controller
{
    public function __construct(
        private readonly ArticleReader $articles,
        private readonly DocumentationWriter $writer,
    ) {}

    #[Endpoint(
        title: '列出文章',
        description: '回傳所有文章，依標題排序，每篇含所屬分類、談到的技術與連到的專案。`id` 是文章目前的編號。未登入時只看得到已發布的文章，連到的專案也不含設為不公開的。',
    )]
    public function index(): JsonResponse
    {
        return response()->json([
            'type' => 'articles',
            'data' => ArticleResource::collection($this->articles->visible()),
        ]);
    }

    // 編號不符時回 200 而不是 301：瀏覽器會快取 301，文章的編號退回舊的之後，新舊兩個網址會互相轉
    #[Endpoint(
        title: '取得文章',
        description: '回傳單一文章，欄位跟文章清單的每一筆相同。部分文章有兩個編號，用哪一個都回 200 與同一篇文章，不會轉址；回應的 `id` 是目前的編號，跟網址上的不同時，以 `id` 為準。不是任何一篇文章的編號時回 404；專案或其他文件剛好也用同一個編號時，回的仍是文章。草稿對未登入的人等同不存在，回 404。',
    )]
    // 不用路由模型綁定：文章可能在兩張表，也可能用另一個編號查。型別是 string，格式不合法的值才會是 404 而不是 500
    #[PathParameter('article', '文章的編號。', type: 'integer')]
    public function show(string $article): JsonResponse
    {
        $found = $this->articles->find($article);
        abort_if($found === null, 404);

        return response()->json(new ArticleResource($found));
    }

    #[Endpoint(
        title: '建立文章',
        description: '建立一篇文章，並可同時指定談到的技術與連到的專案。需要登入並有建立權限。`type` 送文章（post）分類的 id，回應的 `type` 是文章實際所屬的分類，可能不同。`status` 是 1 或沒帶時發布，其他值（含 null）是草稿。`url`、`uri`、`note` 只能留空。述詞跟建立文件時一樣送（例如 `about`、`aboutProject`），存成對應的述詞，回應的 `relation_id` 是存下來的那一個。內文會一併切成段落單位，來源節列的網址會建成被引用的文件並連過去，新建的文件標題用那一頁的官方標題（建立時抓取，抓不到用連結文字）；標題行尾的 {#id} 有重複或太長時回 422，文章不會建立。回應的 `data` 跟取得文章的回應相同。',
    )]
    public function store(StoreArticleRequest $request): JsonResponse
    {
        $this->authorize('create', Implementation::class);

        $article = $this->writer->createArticle($request->validated());

        return response()->json([
            'data' => new ArticleResource($this->articles->reload($article)),
            'message' => 'Article created.',
        ], 201);
    }

    #[Endpoint(
        title: '更新文章',
        description: '更新文章欄位；有帶技術或專案時，用帶來的清單取代原本的連結，沒帶就不動。需要登入並有更新權限。編號只收文章目前的編號（讀取回應的 `id`），用另一個編號回 404。`type` 送文章（post）分類的 id，或讀取回應的 `type`，不能用這個端點把文章改成別種資料。`status` 是 1 時發布，其他值（含 null）改回草稿，沒帶就不動。讀到的 `url`、`uri`、`note` 是 null 時，這三個欄位只能留空。述詞送讀取回應的 `relation_id`，或跟更新文件時一樣送。內文有改時，段落單位與來源節的引用會一併更新；標題行尾的 {#id} 有重複或太長時回 422，文章不會更新。文章引用的文件只有在至少一篇已發布的文章引用時才公開，文章改發布狀態時跟著重算。回應的 `data` 跟取得文章的回應相同。',
    )]
    #[PathParameter('article', '文章目前的編號。', type: 'integer')]
    #[Response(404, '不是任何一篇文章目前的編號，或文章在存檔的期間被刪除。')]
    public function update(UpdateArticleRequest $request): JsonResponse
    {
        $article = $request->article();
        $this->authorize('update', $article);

        $this->writer->update($article, $request->validated());

        return response()->json([
            'data' => new ArticleResource($this->articles->reload($article)),
            'message' => 'Article updated.',
        ]);
    }

    #[Endpoint(
        title: '刪除文章',
        description: '刪除指定的文章。需要登入並有刪除權限。編號只收文章目前的編號（讀取回應的 `id`），用另一個編號回 404。只被這篇文章引用的文件會改回草稿。',
    )]
    #[PathParameter('article', '文章目前的編號。', type: 'integer')]
    #[Response(404, '不是任何一篇文章目前的編號，或文章在存檔的期間被刪除。')]
    public function destroy(string $article): JsonResponse
    {
        $found = $this->articles->findForWriting($article);
        $this->authorize('delete', $found);

        $this->writer->delete($found);

        return response()->json([
            'message' => "{$found->title} was deleted.",
        ]);
    }
}
