<?php

namespace App\Http\Controllers;

use App\Models\Documentation;
use App\Models\DocumentationImplementationLink;
use App\Models\DocumentationTechniqueLink;
use App\Models\EntityRelation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Technique;
use App\Models\TechniqueImplementationLink;
use App\Services\HomeGraphLayoutCache;
use App\Services\ImpliedBaseTechniques;
use Dedoc\Scramble\Attributes\Endpoint;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class GraphController extends Controller
{
    /** `nodeId()` 產生的格式：型別、連字號、不帶前導零的正整數 id。要 public：Scramble 產生文件時要讀得到驗證規則。 */
    public const NODE_ID_PATTERN = '/^(documentation|technique|implementation)-[1-9][0-9]*$/';

    /** 沒登入時，未公開文件節點的 `label`。不回標題，只讓人知道這裡有一篇還沒公開的文件。 */
    public const UNPUBLISHED_LABEL = '未公開';

    /**
     * 文章改存成作品（`Implementation::isArticle()`）後，節點的 `subtype`。只有文章的實作節點有值，其他實作一律是 null，
     * 所以前端看到 `type` 是 `implementation`、`subtype` 是這個值就是文章。寫成固定值，不讀分類名稱：
     * 後台把分類改名、或把文章改到別的分類，節點仍然認得出是文章。
     */
    public const ARTICLE_WORK_SUBTYPE = 'work';

    /**
     * 組出文件、技術、實作三族節點與它們之間的邊。
     *
     * 節點是還沒被軟刪除的文件、技術、實作：未公開的文件也列出來（沒登入時遮掉標題與連結），
     * 沒登入時看不到設為不公開的實作。邊來自三張 pivot（文件↔技術、文件↔實作、技術↔實作），
     * 加上通用的 entity_relations（同型別之間的關係，例如技術↔技術）。每條邊的 relation_id
     * 已解析成 Relation 的述詞名稱，前端不用再多打一次 API。
     * 同一個專案同時連到沒有版本的技術和它的版本（isVersionOf）時，只有版本那一條邊；文章兩條都留（`ImpliedBaseTechniques`）。
     *
     * 回應的形狀給力導向圖用：節點是 {id, type, label, created_at, added_at, updated_at, subtype, url, active, deprecated, replaced_by}，
     * 邊是 {source, target, predicate, label, relation_id, added_at, stale, predicate_deprecated, predicate_replaced_by}，
     * source／target 是節點 id。
     * created_at 只有實作節點有值（來自 git_repo_created_at），文件與技術沒有對應欄位，一律 null。
     * added_at／updated_at 是這個網站自己記下的時間：節點是資料列的 created_at／updated_at，
     * 邊的 added_at 是連結列（三張 pivot 或 entity_relations）的 created_at。2026-10-02 首次匯入的資料
     * 是基準，不是實際建立的時間；連結列在開始寫入時間之前存下來的沒有值，也不回補，所以邊的 added_at 可能是 null。
     * 沒登入時，未公開文件的 added_at／updated_at，以及連到它的邊的 added_at，也一律是 null。
     * stale 已停用，一律 false：技術與實作之間的基本關聯不會過期。之後的版本會移除這個欄位。
     * 文章改存成作品之後是實作節點：subtype 是 `ARTICLE_WORK_SUBTYPE`，active 依它公開了沒有，其他欄位跟一般實作一樣。
     * 沒登入時，未公開的文章是不公開的實作，節點和邊都不回（還存成文件時會列出「未公開」的節點）。
     * 技術節點的 subtype 是所屬分類的名稱；deprecated、replaced_by 是技術的停用狀態與改用對象的節點 id，
     * 其他種類的節點一律 false、null。技術沒有草稿或不公開的狀態，登入與否看到的一樣。
     *
     * x、y 與最外層的 layout 是首頁網路圖的座標與外框，一律依沒登入時看得到的公開圖排（已公開的文件、技術、
     * 公開的實作與它們之間的邊），登入與否拿到的座標相同。版面是三圈同心圓，由內到外是 hub、middle、outer，
     * 節點放哪一圈只看直接關係的數量，不看節點是什麼：依關係數由多到少排，切成人數盡量平均的三組，
     * 關係最多的一組放 hub，其次放 middle，最少的放 outer。沒有固定的關係數門檻，門檻跟著資料變動；
     * 關係數相同的節點一定在同一圈，所以三圈人數不一定剛好相等，
     * 關係最多的一組一定在 hub、最少的一組一定在 outer；關係數全部一樣時只有 hub 一圈，只有兩種時 middle 是空的，三種以上時三圈都有節點。
     * 關係數只算排版用到的邊：公開節點之間、同一對節點只算一條、不含連到自己的。圈不代表節點種類，種類看節點的 type 與 subtype。
     * layout.rings 列出有節點的圈（沒有節點的圈不列）的名稱 key 與半徑 r，layout.center 是圓心。
     * 未公開的文件（登入與否都會列出，active 為 false）與登入時才看得到的不公開實作，x、y 是 null。
     * 文章引用的外部來源（引文流程建的文件）照常列在 nodes 與 edges 裡，但不排版：x、y 是 null，也不算進任何一圈。
     * 沒有任何公開節點時，layout 的 width、height 是 0，rings 是空陣列。
     * 排版本身出錯時（正常不會發生，錯誤會記進 log），layout 與所有 x、y 都是 null，其他欄位照常回傳。
     */
    // 回應是手動組的陣列，Scramble 推不出節點的欄位，在這裡寫明給 OpenAPI 文件用。
    #[Endpoint(
        title: '取得知識圖譜',
        description: '回傳文件、技術、實作三種節點，以及它們之間的邊（含述詞名稱），可直接用在力導向圖。同一個實作同時關聯某個不分版本的技術與它的版本（`isVersionOf`，例如 Vue 與 Vue 3）時，只回版本那一條邊，路徑查詢與首頁版面也一樣；改存成作品的文章除外，兩條都回。`created_at` 只有實作節點有值（專案在 GitHub 上的建立日期）。`added_at` 是節點或邊加入這個網站的時間，`updated_at` 是節點最後更新的時間，格式為 `Y-m-d H:i:s`；2026-10-02 首次匯入的資料以匯入當天為基準，不代表內容實際建立的時間，開始記錄之前就存下來的邊沒有加入時間，`added_at` 為 null，不會回補。`stale` 已停用，一律為 false（技術與實作之間的基本關聯不會過期，包括 GitHub 同步建立的邊；repo 後來拿掉某個技術，這條邊也會留著），之後的版本會移除這個欄位。`predicate_deprecated` 為 true 表示這條邊的述詞已棄用，`predicate_replaced_by` 是建議改用的述詞名稱（改用的述詞後來也棄用時，給最後仍在使用的那一條；沒有可用的述詞時為 null）：邊照常回傳，述詞名稱維持原本的，路徑查詢也照常經過。未公開的文件也會列出，`active` 為 false，連到它的邊照常回傳；未登入時這類節點的 `label` 固定是「未公開」，`subtype`、`url`、`added_at`、`updated_at` 為 null，連到它的邊 `added_at` 也是 null。已刪除的文件、技術、實作不會出現，連到它們的邊也不會，路徑也不會經過它們。未登入時不含設為不公開的實作，連到它們的邊也不會出現。文章有兩種節點：`type` 為 `documentation`、`subtype` 為 `post`，或（改存成作品之後）`type` 為 `implementation`、`subtype` 為 `work`；其他實作節點的 `subtype` 一律為 null。改存成作品的文章，草稿等同不公開的實作：未登入時節點與邊都不出現，登入時 `active` 為 false。技術節點的 `subtype` 是所屬分類的名稱（例如 `language`、`framework`），`deprecated` 為 true 表示這個技術已停用：節點與它的邊照常回傳，`replaced_by` 是改用的技術節點 id（改用的技術後來也停用時，給最後仍在使用的那一個；沒有可用的改用對象時為 null）。文件與實作節點的 `deprecated` 一律為 false、`replaced_by` 一律為 null。`x`、`y` 是首頁網路圖的節點座標，`layout` 是整張圖的版面，單位都是 pt，原點在左上角、y 向下：`width`、`height` 是外框，`center` 是圓心，`rings` 是由內到外各圈的名稱 `key`（`hub`、`middle`、`outer`）與半徑 `r`。版面是三圈同心圓，節點放哪一圈只看直接關係的數量，圈本身不代表節點種類（種類看節點的 `type` 與 `subtype`）：節點依關係數由多到少排，切成人數盡量平均的三組，關係最多的一組放 `hub`，其次放 `middle`，最少的放 `outer`；沒有固定的關係數門檻，關係數相同的節點一定在同一圈，所以三圈人數不一定剛好相等，關係最多的一組一定在 `hub`、最少的一組一定在 `outer`；關係數全部一樣時只有 `hub` 一圈，只有兩種時 `middle` 是空的，三種以上時三圈都有節點。關係數只算排版用到的邊：公開節點之間、同一對節點只算一條、不含連到自己的邊，所以文章引用的外部來源不算。沒有節點的圈不會出現在 `rings`，剩下的圈照原順序由內往外排。座標只依未登入時看得到的公開節點（已公開的文件、技術、公開的實作）與它們之間的邊排出，登入與否拿到的座標相同；未公開的文件、登入時才看得到的不公開實作、文章引用的外部來源（由引用流程建立的文件），`x`、`y` 為 null，也不算進任何一圈；它們與相關的邊照常列在 `nodes`、`edges` 裡。沒有任何公開節點時，`width`、`height` 為 0，`rings` 為空陣列。排版暫時出錯時（正常不會發生），`layout` 與所有 `x`、`y` 都是 null，其他欄位照常回傳。',
    )]
    #[Response(200, type: 'array{nodes: list<array{id: string, type: "documentation"|"technique"|"implementation", label: string, created_at: string|null, added_at: string|null, updated_at: string|null, subtype: string|null, url: string|null, active: bool, deprecated: bool, replaced_by: string|null, x: float|null, y: float|null}>, edges: list<array{source: string, target: string, predicate: string|null, label: string|null, relation_id: int|null, added_at: string|null, stale: bool, predicate_deprecated: bool, predicate_replaced_by: string|null}>, layout: array{width: float, height: float, center: array{x: float, y: float}, rings: list<array{key: "hub"|"middle"|"outer", r: float}>}|null}')]
    public function index(HomeGraphLayoutCache $layouts)
    {
        // 登入態每個請求只在這裡判斷一次，往下傳給每個節點用，不在節點迴圈裡一個一個問
        $canSeeDrafts = Documentation::viewerCanSeeDrafts();

        $documentations = Documentation::with('scope')->get();

        $nodes = collect()
            // 未公開的文件也列出來（`active` 為 false），沒登入時由 nodesFor() 遮掉標題與連結
            ->concat($this->nodesFor($documentations, 'documentation', $canSeeDrafts))
            ->concat($this->nodesFor(Technique::with('scope')->get(), 'technique', $canSeeDrafts))
            ->concat($this->nodesFor(Implementation::visibleToViewer()->withArticleFlag()->get(), 'implementation', $canSeeDrafts))
            ->values();

        // 沒登入時，連到未公開文件的邊也不給加入時間：連結多半跟文件同時存下，
        // 邊的時間等於草稿的建立時間，之後新增的連結也會透露草稿什麼時候被編輯過
        $hiddenDraftIds = $documentations
            ->reject(fn (Documentation $documentation) => $this->documentationIsOpenToViewer($documentation, $canSeeDrafts))
            ->mapWithKeys(fn (Documentation $documentation) => [$this->nodeId('documentation', $documentation->id) => true]);

        // 改用對象的名稱用這份對，一次查完，不在每條邊各查一次
        $relationsById = Relation::all()->keyBy('id');

        $edges = $this->rawEdges()
            ->map(fn (array $e) => $this->edge(
                $e['source'],
                $e['target'],
                $e['relation'],
                $hiddenDraftIds->has($e['source']) || $hiddenDraftIds->has($e['target']) ? null : $e['added_at'],
                $relationsById,
            ))
            ->values();

        // 座標依公開圖排、不看這次請求有沒有登入，不在公開圖裡的節點查不到座標
        // 排版出錯不該讓整個端點 500：記一筆 error，這次回應不帶座標，其他欄位照常
        $layout = rescue(fn () => $layouts->current(), null, report: true);
        $positions = $layout['positions'] ?? [];
        $nodes = $nodes->map(fn (array $node) => [
            ...$node,
            'x' => $positions[$node['id']][0] ?? null,
            'y' => $positions[$node['id']][1] ?? null,
        ]);

        return response()->json([
            'nodes' => $nodes,
            'edges' => $edges,
            'layout' => $layout === null ? null : [
                'width' => $layout['width'],
                'height' => $layout['height'],
                'center' => $layout['center'],
                'rings' => $layout['rings'],
            ],
        ]);
    }

    /**
     * 兩個圖節點之間的最短路徑（BFS）。路徑搜尋時邊視為無向，
     * 讓「這兩者有什麼關係」不會因為實際關係的方向剛好相反而失敗。每一跳回報的
     * 謂詞依實際走過的方向決定：順著關係儲存的 subject→object 方向走，就用它自己的名稱；
     * 反向走時，改查該關係的 `reverse_id`，改用反向關係的名稱
     * （例如倒著走 `specs` 邊時，回報的是 `specifiedBy`，而不是 `specs`）。
     * `hasDefinedReverse` 只有在某筆關係沒有設定 `reverse_id` 時才會是 false。
     * 目前的 seed 資料每筆關係都有設定，所以這只是防禦性的 fallback，不是預期情況。
     *
     * 目前不支援 k 條最短路徑，也不回傳多條替代路徑，這裡只回傳單一最短路徑。
     * 刻意縮小範圍：這種規模的圖，第一版不需要更多功能。
     * 若將來真的有需要，再加入替代路徑搜尋（例如 Yen 演算法）。
     */
    // 同 index()：手動組的回應，在這裡寫明形狀。找不到路徑時 found 是 false、nodes／edges 是空陣列。
    #[Endpoint(
        title: '查詢最短路徑',
        description: '以 `start`、`end`（節點 id，格式同 `GET /graph` 的 `id`，例如 `technique-12`；格式不符時回 422）查詢兩個節點之間的最短路徑，只回傳一條。邊可以逆向走，每一步回傳實際走的方向所對應的述詞名稱。路徑可以經過未公開的文件，未登入時它的 `label` 同樣是「未公開」。`GET /graph` 回傳的邊都可以經過，包括述詞已棄用的邊，每一步的 `predicate_deprecated`、`predicate_replaced_by` 依實際走的方向所對應的述詞給。找不到路徑，或起訖點不存在（沒有這個 id，或已刪除），或未登入時起訖點是不公開的實作時，`found` 為 false，`nodes` 與 `edges` 為空陣列。',
    )]
    #[Response(200, type: 'array{found: bool, nodes: list<array{id: string, type: "documentation"|"technique"|"implementation", label: string|null}>, edges: list<array{source: string, target: string, predicate: string|null, label: string|null, relation_id: int|null, storedDirection: "forward"|"reverse", hasDefinedReverse: bool, predicate_deprecated: bool, predicate_replaced_by: string|null}>}')]
    public function path(Request $request)
    {
        // 只收 index() 產生的那種 node id
        $validated = $request->validate([
            'start' => ['required', 'string', 'regex:'.self::NODE_ID_PATTERN],
            'end' => ['required', 'string', 'regex:'.self::NODE_ID_PATTERN],
        ]);
        $start = $validated['start'];
        $end = $validated['end'];

        // 起訖點本身是不公開的專案：當成找不到。未公開的文件不擋，跟一般節點一樣，標題由 labelFor() 遮掉
        $hidden = $this->hiddenNodeIds();
        if (isset($hidden[$start]) || isset($hidden[$end])) {
            return response()->json(['found' => false, 'nodes' => [], 'edges' => []]);
        }

        // 起訖點不存在（沒有這個 id，或已軟刪除）：也當成找不到。起訖點相同時 BFS 不會走任何一條邊，
        // 沒有這道檢查，不存在的節點會被當成「只有自己」的路徑回傳。邊的那一側由 rawEdges() 另外排除已刪除的文件、技術、實作
        if (! $this->nodeExists($start) || ! $this->nodeExists($end)) {
            return response()->json(['found' => false, 'nodes' => [], 'edges' => []]);
        }

        $adjacency = $this->buildUndirectedAdjacency($this->rawEdges());

        $hops = $this->shortestPathHops($adjacency, $start, $end);

        if ($hops === null) {
            return response()->json(['found' => false, 'nodes' => [], 'edges' => []]);
        }

        $nodeIds = [$start, ...array_map(fn (array $hop) => $hop['to'], $hops)];
        $relationsById = Relation::all()->keyBy('id');

        return response()->json([
            'found' => true,
            'nodes' => $this->nodesByIds($nodeIds, Documentation::viewerCanSeeDrafts()),
            'edges' => collect($hops)->map(fn (array $hop) => $this->pathHopEdge($hop, $relationsById))->values(),
        ]);
    }

    private function nodeId(string $type, int $id): string
    {
        return "{$type}-{$id}";
    }

    /**
     * 節點的標籤。
     *
     * 技術的版本是獨立的一筆（title 相同、version 填主版號，2026-09-30），標籤要帶版本，
     * 不然圖上會出現兩個一模一樣的「Vue」。規則在 `Technique::label`，這裡不自己拼字串。
     * 沒登入時，未公開的文件不回標題，改回 `UNPUBLISHED_LABEL`。
     */
    private function labelFor($model, bool $canSeeDrafts): string
    {
        if ($model instanceof Documentation && ! $this->documentationIsOpenToViewer($model, $canSeeDrafts)) {
            return self::UNPUBLISHED_LABEL;
        }

        return $model instanceof Technique ? $model->label : $model->title;
    }

    /**
     * 這次請求能不能看這篇文件的標題與連結：已發布的誰都能看，未公開的要登入。
     * 判斷跟 `Documentation::scopeVisibleToViewer()` 一致，`status` 為 NULL 也算未公開。
     *
     * @param  bool  $canSeeDrafts  這次請求看不看得到草稿，由 action 判斷一次後往下傳
     */
    private function documentationIsOpenToViewer(Documentation $documentation, bool $canSeeDrafts): bool
    {
        return $documentation->isPublished() || $canSeeDrafts;
    }

    /**
     * 這次請求能不能看這個節點的 added_at／updated_at：技術與實作都可以；文件跟標題同一個判斷。
     *
     * @param  bool  $canSeeDrafts  這次請求看不看得到草稿，由 action 判斷一次後往下傳
     */
    private function nodeTimesVisible($model, string $type, bool $canSeeDrafts): bool
    {
        return $type !== 'documentation' || $this->documentationIsOpenToViewer($model, $canSeeDrafts);
    }

    private function nodesFor(Collection $models, string $type, bool $canSeeDrafts): Collection
    {
        // 改用對象沿「改用」找，用這份已載入的清單對，不在每個節點各查一次；已軟刪除的不在裡面，找不到就是 null
        $byId = $models->keyBy('id');

        return $models->map(fn ($model) => [
            'id' => $this->nodeId($type, $model->id),
            'type' => $type,
            'label' => $this->labelFor($model, $canSeeDrafts),
            // 只有 Implementation 有這個欄位（git_repo_created_at，來自 GitHub API），
            // Documentation/Technique 完全沒有對應的時間概念，一律回傳 null——不是
            // 每個節點都有意義的「熱度」資料，前端要誠實處理這個缺口，不是掰一個假時間。
            'created_at' => $type === 'implementation' && $model->git_repo_created_at
                ? $model->git_repo_created_at->format('Y-m-d')
                : null,
            // 節點加入網站與最後更新的時間（資料列自己的 created_at／updated_at），三種節點都有。
            // 跟上面的 created_at 不同：那個是專案在 GitHub 上的建立日期。
            // 沒登入時，未公開的文件兩個都回 null：不讓訪客看出草稿什麼時候建立、編輯過
            'added_at' => $this->nodeTimesVisible($model, $type, $canSeeDrafts) ? $this->formatTimestamp($model->created_at) : null,
            'updated_at' => $this->nodeTimesVisible($model, $type, $canSeeDrafts) ? $this->formatTimestamp($model->updated_at) : null,
            // 文章節點的子類（scope 名稱，例如 post 是自己寫的文章、sourcesite 是官方文件
            // 這類參考資料）與外部網址。前端的節點彈窗靠這兩個決定連去哪：post 連文章頁、
            // 有網址的連外部網址。改存成作品的文章見 ARTICLE_WORK_SUBTYPE；其他實作沒有這兩個概念，一律 null。沒登入時，未公開的文件
            // 兩個也都回 null：不給可以點進去的連結（文章頁對訪客本來就會回 404）
            // 技術節點的子類是所屬分類的名稱（language、framework…），讓前端分得出不同種類的技術。技術沒有草稿
            // 或不公開的狀態，不用遮
            'subtype' => match (true) {
                $type === 'technique' => $model->scope?->name,
                $type === 'documentation' && $this->documentationIsOpenToViewer($model, $canSeeDrafts) => $model->scope?->name,
                $type === 'implementation' && $model->isArticle() => self::ARTICLE_WORK_SUBTYPE,
                default => null,
            },
            'url' => $type === 'documentation' && $this->documentationIsOpenToViewer($model, $canSeeDrafts) ? $model->url : null,
            // `active` 是「這篇文件公開了沒有」的狀態，跟看不看得到標題無關，所以登入與否不影響這個值。
            // 改存成作品的文章也一樣，登入時才分得出草稿；不公開的專案維持 true，跟原本的回應一樣
            'active' => match (true) {
                $type === 'documentation' => $model->isPublished(),
                $type === 'implementation' && $model->isArticle() => (bool) $model->is_visible,
                default => true,
            },
            // 技術的停用狀態。停用的節點照常回傳：它的 id 是公開過的識別碼，合併後也還連得到；
            // 改用對象給節點 id，前端可以直接跳過去
            'deprecated' => $type === 'technique' && $model->isDeprecated(),
            'replaced_by' => $type === 'technique' && $model->isDeprecated()
                ? $this->replacementNodeId($model, $byId)
                : null,
        ]);
    }

    /**
     * 停用的技術沿「改用」找到仍在使用的那一筆的節點 id；沒有可用的改用對象時是 null。
     *
     * @param  Collection<int, Technique>  $techniquesById
     */
    private function replacementNodeId(Technique $technique, Collection $techniquesById): ?string
    {
        $replacement = $technique->inUse(fn (int $id) => $techniquesById->get($id));

        return $replacement === null ? null : $this->nodeId('technique', $replacement->id);
    }

    /**
     * 這次請求看得到的邊，Relation 還掛在上面（沒有攤平成公開的 {source,target,predicate,...}）。
     * index() 攤平後回傳，path() 逆向走時要用 Relation 本身查 reverse_id。
     *
     * 端點是看不到的專案（`hiddenNodeIds()`）或已軟刪除的文件（`deletedDocumentationNodeIds()`）、
     * 技術與實作（`deletedTechniqueAndImplementationNodeIds()`）的邊都不回。
     */
    private function rawEdges(): Collection
    {
        $excluded = $this->hiddenNodeIds()
            + $this->deletedDocumentationNodeIds()
            + $this->deletedTechniqueAndImplementationNodeIds();

        return $this->allRawEdges()
            ->reject(fn (array $e) => isset($excluded[$e['source']]) || isset($excluded[$e['target']]))
            ->values();
    }

    /**
     * 這次請求看不到的節點（沒登入時不公開的專案），以 node id 為 key。
     * 這些節點不出現、連到它們的邊也不出現，路徑查詢也不能經過它們。
     *
     * 未公開的文件不在這裡：它的節點和邊照常回傳，只是沒登入時遮掉標題與連結（`labelFor()`、`nodesFor()`）。
     *
     * @return array<string, true>
     */
    private function hiddenNodeIds(): array
    {
        if (Implementation::viewerCanSeeHidden()) {
            return [];
        }

        return Implementation::hidden()
            ->pluck('id')
            ->mapWithKeys(fn (int $id) => [$this->nodeId('implementation', $id) => true])
            ->all();
    }

    /**
     * 已軟刪除的文件，以 node id 為 key，不管這次請求有沒有登入。
     *
     * 節點清單的查詢受 SoftDeletes 影響，本來就沒有它們；但軟刪除不會動到連結表，
     * 邊是直接讀連結表，不另外排除就會留下指向不存在節點的邊，路徑查詢也會經過它們。
     *
     * @return array<string, true>
     */
    private function deletedDocumentationNodeIds(): array
    {
        return Documentation::onlyTrashed()
            ->pluck('id')
            ->mapWithKeys(fn (int $id) => [$this->nodeId('documentation', $id) => true])
            ->all();
    }

    /**
     * 已軟刪除的技術與實作，以 node id 為 key，不管這次請求有沒有登入。
     *
     * 理由同 `deletedDocumentationNodeIds()`：連結表與 entity_relations 的列不會跟著軟刪除，
     * 不排除的話，邊會指向不在 nodes 裡的節點，路徑查詢也會經過已刪除的技術或實作。
     * 實作要另外處理，是因為 `hiddenNodeIds()` 走的是 Implementation 的 SoftDeletes scope，已刪除的實作不在裡面。
     *
     * @return array<string, true>
     */
    private function deletedTechniqueAndImplementationNodeIds(): array
    {
        $ids = [];
        foreach (['technique' => Technique::class, 'implementation' => Implementation::class] as $type => $model) {
            foreach ($model::onlyTrashed()->pluck('id') as $id) {
                $ids[$this->nodeId($type, $id)] = true;
            }
        }

        return $ids;
    }

    private function allRawEdges(): Collection
    {
        return collect()
            ->concat($this->pivotRawEdges(
                DocumentationTechniqueLink::with('relation')->get(),
                'documentation_id',
                'documentation',
                'technique_id',
                'technique',
            ))
            ->concat($this->pivotRawEdges(
                DocumentationImplementationLink::with('relation')->get(),
                'documentation_id',
                'documentation',
                'implementation_id',
                'implementation',
            ))
            ->concat($this->pivotRawEdges(
                ImpliedBaseTechniques::fromDatabase()->withoutImpliedLinks(TechniqueImplementationLink::with('relation')->get()),
                'technique_id',
                'technique',
                'implementation_id',
                'implementation',
            ))
            ->concat($this->entityRelationRawEdges())
            ->values();
    }

    /**
     * 把一組 pivot 連結列（每列都有 `relation_id` 外鍵，且已預先載入 `relation` 關聯）
     * 轉換成原始的圖邊。$sourceColumn／$targetColumn 是 pivot 自己的外鍵欄位名稱；
     * $sourceType／$targetType 則是它們解析後對應的節點類型。
     */
    private function pivotRawEdges(
        Collection $links,
        string $sourceColumn,
        string $sourceType,
        string $targetColumn,
        string $targetType,
    ): Collection {
        return $links->map(fn ($link) => [
            'source' => $this->nodeId($sourceType, $link->$sourceColumn),
            'target' => $this->nodeId($targetType, $link->$targetColumn),
            'relation' => $link->relation,
            'added_at' => $this->formatTimestamp($link->created_at),
        ]);
    }

    private function entityRelationRawEdges(): Collection
    {
        return EntityRelation::with('relation')->get()->map(fn (EntityRelation $entityRelation) => [
            'source' => $this->nodeId($entityRelation->entity_type, $entityRelation->subject_id),
            'target' => $this->nodeId($entityRelation->entity_type, $entityRelation->object_id),
            'relation' => $entityRelation->relation,
            'added_at' => $this->formatTimestamp($entityRelation->created_at),
        ]);
    }

    /**
     * @param  string|null  $addedAt  連結列的 created_at；開始記錄之前就存在的邊沒有這個值，照實回 null
     * @param  Collection<int, Relation>  $relationsById  以 id 為 key，用來查改用對象的名稱
     */
    private function edge(string $source, string $target, $relation, ?string $addedAt, Collection $relationsById): array
    {
        return [
            'source' => $source,
            'target' => $target,
            'predicate' => optional($relation)->name,
            'label' => optional($relation)->name,
            'relation_id' => optional($relation)->id,
            'added_at' => $addedAt,
            'stale' => false, // 已停用：基本關聯不會過期，欄位保留給還在讀它的前端
            ...$this->deprecationFields($relation, $relationsById),
        ];
    }

    /**
     * 邊的述詞是否已棄用，以及改用對象的名稱。邊本身照常回傳、名稱照舊（顯示的是當初主張的述詞），
     * 只多這兩個標記；路徑搜尋也照常經過：棄用是「這個詞不再建議使用」，事實本身沒有撤回。
     * 改用對象是沿改用找到仍在使用的那一條（`Relation::finalReplacement()`）；一路都已棄用，或改用對象
     * 已軟刪除（不在 $relationsById 裡）時，名稱回 null。
     *
     * @param  Collection<int, Relation>  $relationsById
     * @return array{predicate_deprecated: bool, predicate_replaced_by: string|null}
     */
    private function deprecationFields(?Relation $relation, Collection $relationsById): array
    {
        return [
            'predicate_deprecated' => (bool) $relation?->isDeprecated(),
            'predicate_replaced_by' => $relation?->finalReplacement(fn (int $id) => $relationsById->get($id))?->name,
        ];
    }

    /** 時間欄位格式化成 `Y-m-d H:i:s`，欄位是 NULL 就回 null（見 docs/conventions/api.md）。 */
    private function formatTimestamp(?\DateTimeInterface $time): ?string
    {
        return $time?->format('Y-m-d H:i:s');
    }

    /**
     * 節點 id -> {to, relation, direction} 的清單。每一條原始邊會產生兩筆相鄰紀錄
     * （source->target 與 target->source），讓 BFS 可以往任一方向走；`direction`
     * 記錄這次走訪是否與關係本身儲存的 subject→object 方向一致（'forward'），
     * 或與它相反（'reverse'）。path() 用這個值決定每一跳要用哪個謂詞名稱。
     */
    private function buildUndirectedAdjacency(Collection $edges): array
    {
        $adjacency = [];
        foreach ($edges as $e) {
            $adjacency[$e['source']][] = ['to' => $e['target'], 'relation' => $e['relation'], 'direction' => 'forward'];
            $adjacency[$e['target']][] = ['to' => $e['source'], 'relation' => $e['relation'], 'direction' => 'reverse'];
        }

        return $adjacency;
    }

    /**
     * 在無向相鄰清單上做廣度優先搜尋（BFS）。回傳依序走過的每一跳（每筆為
     * {from, to, relation, direction}）的陣列；當 start === end 時（零跳）回傳空陣列；
     * 若真的無法到達，回傳 null，包括 $start 或 $end 根本不在相鄰清單裡的情況
     * （不存在的 id，或是沒有任何邊的真實節點）。
     */
    private function shortestPathHops(array $adjacency, string $start, string $end): ?array
    {
        if ($start === $end) {
            return [];
        }

        $visited = [$start => true];
        $cameFrom = [];
        $queue = [$start];

        while ($queue !== []) {
            $current = array_shift($queue);
            foreach ($adjacency[$current] ?? [] as $link) {
                if (isset($visited[$link['to']])) {
                    continue;
                }
                $visited[$link['to']] = true;
                $cameFrom[$link['to']] = ['from' => $current, 'link' => $link];
                if ($link['to'] === $end) {
                    return $this->reconstructHops($cameFrom, $start, $end);
                }
                $queue[] = $link['to'];
            }
        }

        return null;
    }

    private function reconstructHops(array $cameFrom, string $start, string $end): array
    {
        $hops = [];
        $cursor = $end;
        while ($cursor !== $start) {
            $step = $cameFrom[$cursor];
            $hops[] = [
                'from' => $step['from'],
                'to' => $cursor,
                'relation' => $step['link']['relation'],
                'direction' => $step['link']['direction'],
            ];
            $cursor = $step['from'];
        }

        return array_reverse($hops);
    }

    /**
     * @param  Collection<int, Relation>  $relationsById
     */
    private function pathHopEdge(array $hop, Collection $relationsById): array
    {
        $relation = $hop['relation'];

        if ($hop['direction'] === 'forward' || ! $relation) {
            return [
                'source' => $hop['from'],
                'target' => $hop['to'],
                'predicate' => optional($relation)->name,
                'label' => optional($relation)->name,
                'relation_id' => optional($relation)->id,
                'storedDirection' => $hop['direction'],
                'hasDefinedReverse' => true,
                ...$this->deprecationFields($relation, $relationsById),
            ];
        }

        // 逆向走：預設 relation 名稱本身用不上（那是正向的語意），要找它的
        // reverse_id 對應的真正反向關係名稱。目前種子資料裡每個 relation 都有
        // 定義 reverse_id，所以 $reverseRelation 理論上不會是 null——留著這個
        // 分支是防呆，不是預期會真的走到。
        $reverseRelation = $relation->reverse_id ? $relationsById->get($relation->reverse_id) : null;

        return [
            'source' => $hop['from'],
            'target' => $hop['to'],
            'predicate' => $reverseRelation?->name ?? $relation->name,
            'label' => $reverseRelation?->name ?? $relation->name,
            'relation_id' => $reverseRelation?->id ?? $relation->id,
            'storedDirection' => 'reverse',
            'hasDefinedReverse' => $reverseRelation !== null,
            // 反著走時用反向那一條的標記：成對一起棄用，改用對象也是改用對象的反向
            ...$this->deprecationFields($reverseRelation ?? $relation, $relationsById),
        ];
    }

    /** 這個節點 id 對應的資料還在（沒有這筆，或已軟刪除都算不存在）。不看可見性，不公開的專案由 `hiddenNodeIds()` 另外擋。 */
    private function nodeExists(string $nodeId): bool
    {
        [$type, $rawId] = explode('-', $nodeId, 2);
        $model = match ($type) {
            'documentation' => Documentation::class,
            'technique' => Technique::class,
            'implementation' => Implementation::class,
        };

        return $model::whereKey((int) $rawId)->exists();
    }

    private function nodesByIds(array $nodeIds, bool $canSeeDrafts): array
    {
        $idsByType = ['documentation' => [], 'technique' => [], 'implementation' => []];
        foreach ($nodeIds as $nodeId) {
            [$type, $rawId] = explode('-', $nodeId, 2);
            $idsByType[$type][] = (int) $rawId;
        }

        // 跟 index() 一樣套用可見性條件：未公開的文件照樣載入，標題由 labelFor() 遮掉
        $models = [
            'documentation' => Documentation::whereIn('id', $idsByType['documentation'])->get()->keyBy('id'),
            'technique' => Technique::whereIn('id', $idsByType['technique'])->get()->keyBy('id'),
            'implementation' => Implementation::visibleToViewer()->whereIn('id', $idsByType['implementation'])->get()->keyBy('id'),
        ];

        return collect($nodeIds)->map(function (string $nodeId) use ($models, $canSeeDrafts) {
            [$type, $rawId] = explode('-', $nodeId, 2);
            $model = $models[$type]->get((int) $rawId);

            return [
                'id' => $nodeId,
                'type' => $type,
                'label' => $model ? $this->labelFor($model, $canSeeDrafts) : null,
            ];
        })->values()->all();
    }
}
