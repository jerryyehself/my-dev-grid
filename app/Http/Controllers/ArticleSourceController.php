<?php

namespace App\Http\Controllers;

use App\Http\Requests\ImportArticleSourcesRequest;
use App\Models\Implementation;
use App\Services\ArticleSourceService;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;

class ArticleSourceController extends Controller
{
    #[Endpoint(
        title: '列出可匯入的文章',
        description: '讀取設定好的文章來源 repo 最新版本，列出原稿 front matter 有 `import: true` 的 Markdown 檔，'
            .'以及它們跟站上文章的對應狀態：`new`（尚未匯入）、`changed`（來源有更新）、`unchanged`、'
            .'`conflict`（來源有更新，站上的標題、日期或內文也在匯入後改過）、`possible_match`（尚未連結，但有標題相同的文章）、'
            .'`site_deleted`（站上已刪除，不會再匯入）、`removed`（站上有連結，來源已經沒有這篇）、'
            .'`invalid`（不能匯入，原因在 `reason`）。`conflict` 的項目附上 `site_version`（站上目前標題、日期與內文的版本），'
            .'要覆蓋時匯入請求原樣帶回；其他狀態是 null。`warnings` 是發布前要人工確認的內容（疑似憑證、email 等），只提醒不阻擋。'
            .'`changed`、`conflict` 的項目另外附上這次匯入會改什麼（其他狀態兩者都是 null，不含內文）：'
            .'`change_reason` 的 `front_matter_fields` 列出跟站上不同的欄位（`title`、`creation_date`，'
            .'以及來源新增了站上沒看過名稱的 `about_techniques`、`about_projects`），`body_changed` 是內文有沒有變；'
            .'兩者都是空的、`false` 時，差異只在匯入不會用到的地方（例如拿掉或調換 `about_*` 的名稱）。'
            .'`paragraph_summary` 是內文切成段落後跟站上現有的段落比較的結果：`changed`（內容變了）、`added`、`removed`、'
            .'`id_only_changed`（站上的段落沒有 ID、新版補上 ID，標題與內容不變）的數量，四者互不重疊；換掉或拿掉 ID 的段落算一個移除加一個新增；'
            .'`changed_titles` 是內容變了的段落標題（最多 20 個，導言記為「導言」）。站上這篇還沒有段落資料時 `paragraph_summary` 是 null。'
            .'段落只比 ID、標題與內容的雜湊，不比內容的相似度：沒有 ID 的段落只改了標題，會算成一個移除加一個新增'
            .'（匯入實際會當成同一段更新），底下內容也改了的 H3 一起算；標題與內文同時大改的段落匯入也會建新的，兩邊一致。'
            .'`about_*` 與站上比對的是這篇文章匯入時記下的名稱，開始記錄匯入名稱之前匯入、之後沒有重新匯入的文章，名稱會全部顯示成新增。'
            .'`article_id` 是站上那篇文章目前的編號，跟文章端點的 `id` 相同；沒有對應的文章，或對到的文件不是文章時是 null。'
            .'`documentation_id` 只有還存成文件的文章才有，已經改存成作品的文章是 null。'
            .'需要登入。來源未設定回 503（`reason: not_configured`）；GitHub 拒絕或出錯回 502，被 GitHub 限流回 503，'
            .'`reason` 說明是哪一種。',
    )]
    #[Response(200, type: 'array{repo: string, commit_sha: string, fetched_at: string, items: list<array{key: string|null, path: string, blob_sha: string|null, title: string|null, status: "new"|"changed"|"unchanged"|"removed"|"site_deleted"|"conflict"|"possible_match"|"invalid", site_version: string|null, documentation_id: int|null, article_id: int|null, published: bool|null, reason: string|null, reason_message: string|null, warnings: list<array{code: string, message: string, line: int|null}>, change_reason: array{front_matter_fields: list<"title"|"creation_date"|"about_techniques"|"about_projects">, body_changed: bool}|null, paragraph_summary: array{changed: int, added: int, removed: int, id_only_changed: int, changed_titles: list<string>}|null}>}')]
    #[Response(502, 'GitHub 拒絕請求或回應錯誤，`reason` 說明是哪一種（例如 token 無效、沒有權限、找不到 repo）。')]
    #[Response(503, '文章來源未設定，或被 GitHub 限流（帶 `Retry-After`）。')]
    public function index(ArticleSourceService $articleSources): JsonResponse
    {
        $this->authorize('import', Implementation::class);

        return response()->json($articleSources->listing());
    }

    #[Endpoint(
        title: '匯入文章',
        description: '依清單的選擇匯入：`create` 新增成草稿；`update` 用來源的內容更新已連結的文章，不改它的發布狀態；'
            .'`link` 把來源記到既有文章上，不改標題與內文，要連結的文章用 `article_id` 指定（還存成文件的也可以改用 `documentation_id`，兩個只能帶一個）；'
            .'回應的 `article_id` 是那篇文章目前的編號，連結的文件不是文章時是 null；`documentation_id` 只有還存成文件的才有，新增的文章是 null。`create`、`update` 時，原稿 front matter 的 '
            .'`about_techniques`、`about_projects`（名稱清單，不分大小寫）會對上站上的技術與專案，新增文章到它們的連結；'
            .'只新增，不刪除也不改既有的連結，重複匯入不會重複，找不到、對上不只一筆或分類不符的名稱不會建立連結，也不會自動新增技術或專案，'
            .'只在該篇的 `warnings` 回報。`create`、`update` 也會把內文依 H2、H3 切成段落單位存起來，'
            .'標題行尾的 `{#id}` 是段落的固定 ID；ID 重複或超過 255 字元的原稿在清單上是 `invalid`，不能匯入，也不能連結。伺服器會以 `commit_sha` 那個版本重新讀取，'
            .'檔案跟 `expected_blob_sha` 不同、或站上的狀態已經改變時回 409，整批都不寫入，請重新列清單。'
            .'`update` 的 `commit_sha` 比站上那篇上次匯入時的 commit 舊（在它的歷史裡）時也回 409，不會把文章倒回舊內容。'
            .'判斷不出誰新時（來源 repo 的歷史改寫過、或 GitHub 已經查不到站上記的 commit）同樣回 409，'
            .'回應的 `unverified_commits` 列出這些項目的索引（`index`）與站上記的 commit（`commit_sha`）；'
            .'確認要用這個版本更新，把那個 commit 原樣放在該項的 `confirm_unverified_base` 再送一次。'
            .'站上記的 commit 跟帶來的值不同（例如這段時間又有人匯入過）時照樣回 409，比這次的 commit 新時帶了也不會放行。'
            .'狀態是 `conflict` 的項目要帶 `overwrite_site_edits: true`，並把清單上的 `site_version` 原樣放在 `expected_site_version`，才會更新；'
            .'少了 `expected_site_version` 回 422。站上的標題、日期或內文在列出清單之後又改過時回 409，整批都不寫入，'
            .'不會蓋掉看清單時還沒看到的修改。需要登入。',
    )]
    #[Response(200, type: 'array{commit_sha: string, data: list<array{key: string, action: "create"|"update"|"link", documentation_id: int|null, article_id: int|null, title: string, published: bool, warnings: list<array{code: string, message: string, line: int|null}>}>, message: string}')]
    #[Response(409, '清單已過期或要匯入的檔案不能匯入（`reason: stale`）、或站上的狀態已經改變（`reason: conflict`，包括站上的內容在列出清單之後又改過，key 是 `items.N.expected_site_version`）。`errors` 以請求欄位為 key 列出原因。判斷不出來源 commit 的先後、要確認才能更新的項目，key 是 `items.N.confirm_unverified_base`，並列在 `unverified_commits`（`[{index: int, commit_sha: string}]`，沒有這種項目時不會出現）。')]
    #[Response(502, 'GitHub 拒絕請求或回應錯誤，`reason` 說明是哪一種。')]
    #[Response(503, '文章來源未設定、找不到文章分類，或被 GitHub 限流（帶 `Retry-After`）。')]
    public function import(ImportArticleSourcesRequest $request, ArticleSourceService $articleSources): JsonResponse
    {
        $this->authorize('import', Implementation::class);

        $data = $request->validated();
        $items = array_map(fn (array $item) => [
            'key' => $item['key'],
            'expected_blob_sha' => $item['expected_blob_sha'],
            'action' => $item['action'],
            'documentation_id' => isset($item['documentation_id']) ? (int) $item['documentation_id'] : null,
            'article_id' => isset($item['article_id']) ? (int) $item['article_id'] : null,
            'overwrite_site_edits' => filter_var($item['overwrite_site_edits'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'expected_site_version' => $item['expected_site_version'] ?? null,
            'confirm_unverified_base' => $item['confirm_unverified_base'] ?? null,
        ], array_values($data['items']));

        return response()->json([
            'commit_sha' => $data['commit_sha'],
            'data' => $articleSources->import($data['commit_sha'], $items),
            'message' => 'Article sources imported.',
        ]);
    }
}
