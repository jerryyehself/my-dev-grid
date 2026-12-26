<?php

namespace App\Http\Controllers;

use App\Http\Resources\ArticleResource;
use App\Services\ArticleReader;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\PathParameter;
use Illuminate\Http\JsonResponse;

class ArticleController extends Controller
{
    public function __construct(private readonly ArticleReader $articles) {}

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
}
