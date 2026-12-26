<?php

use App\Http\Controllers\ArticleController;
use App\Http\Controllers\ArticleSourceController;
use App\Http\Controllers\Auth\CurrentUserController;
use App\Http\Controllers\Auth\TokenLoginController;
use App\Http\Controllers\Auth\TokenRefreshController;
use App\Http\Controllers\DocumentationController;
use App\Http\Controllers\GraphController;
use App\Http\Controllers\ImplementationController;
use App\Http\Controllers\ImplementationTechniqueController;
use App\Http\Controllers\RelationController;
use App\Http\Controllers\ScopeController;
use App\Http\Controllers\TechniqueController;
use App\Http\Controllers\TechniqueSemanticRelationController;
use Illuminate\Support\Facades\Route;

// 前端（SPA）開機時拿這支確認目前的登入狀態——未登入回 401，
// 已登入回目前的 User。`auth:sanctum` 對同源 session cookie 跟
// my-dev-grid-front（bearer token）一視同仁，兩種認證方式都吃。
// 用 controller 不用 closure：production 跑 route:cache，closure 上的 #[Endpoint]
// Scramble 讀不到（見 CurrentUserController）。
Route::get('/user', CurrentUserController::class)->middleware('auth:sanctum');

// my-dev-grid-front 版的 email+password 登入/登出，發 Sanctum API token，
// 不是 session（D-56）。OAuth 版在 routes/web.php
// （Socialite 需要 session 支援 state 防偽，這裡的 'api' middleware group
// 沒有 session）。跟 session 模式的 /auth/login、/auth/logout（routes/web.php，
// SessionAuthController）刻意不共用，見 TokenLoginController 的類別註解。
// 登入另外套 'login' limiter（每分鐘 5 次、依 IP），疊在整組 api 的 60 次之上。
//
// email＋密碼登入已停用：email-login.disabled 讓這條路由一律回 404（跟路由不存在一樣），
// 擋在 throttle 之前。controller 與 limiter 保留，要恢復時拿掉這個別名，見 DisableEmailLogin。
Route::post('/auth/login', [TokenLoginController::class, 'login'])
    ->middleware(['email-login.disabled', 'throttle:login'])
    ->name('api.auth.login');
// 登出要求 Origin＝FRONTEND_URL（frontend.origin，理由見 EnsureFrontendOrigin），
// 但不要求有效的 access token：bearer 或 refresh cookie 任一個就能撤銷自己的登入
// （理由見 TokenLoginController::logout）。不掛 auth:sanctum，所以另外套
// 'token-refresh' limiter（每分鐘 30 次/IP）。
Route::post('/auth/logout', [TokenLoginController::class, 'logout'])
    ->middleware(['throttle:token-refresh', 'frontend.origin'])
    ->name('api.auth.logout');

// 「重新整理後維持登入」（refresh token 放在 Partitioned httpOnly cookie，
// 見 TokenRefreshController 類別註解）：
// - refresh：不帶 Authorization，只看 cookie，換一組新的 access＋refresh token。
// - session：OAuth 回呼的短效 token 換成正式的一組，並設定 refresh cookie
//   （OAuth 回呼本身不能設，CHIPS 分區的關係）。
// 兩支都套 'token-refresh' limiter（每分鐘 30 次/IP，理由見 AppServiceProvider）
// 跟 Origin 檢查。
Route::middleware(['throttle:token-refresh', 'frontend.origin'])->group(function () {
    Route::post('/auth/refresh', [TokenRefreshController::class, 'refresh'])
        ->name('api.auth.refresh');
    Route::post('/auth/session', [TokenRefreshController::class, 'session'])
        ->middleware('auth:sanctum')
        ->name('api.auth.session');
});

// 知識圖譜資料，維持完全公開，這個 PR 不動它。
Route::get('/graph', [GraphController::class, 'index']);
// 起訖點之間的最短路徑查詢，跟 /graph 同一份公開資料、同一種公開等級。
Route::get('/graph/path', [GraphController::class, 'path']);

// 表單欄位定義（新增/編輯表單的欄位、型別與選項；原本給已移除的 Triple 後台用）。
//
// 一定要註冊在下面的 apiResources 之前——那組會註冊 /api/scopes/{scope}，
// 「create」會被當成 {scope} 的值去查資料庫，回 404。
//
// 這兩支在 2026-09-17 之前是靠 routes/web.php 的 Route::resources 提供的
// （當時的後台呼叫的是不帶 /api 前綴的 /scopes/create）。PR #55 把那組當成死碼移除，
// 沒注意到這個呼叫點，之後才移到 api.php。
Route::get('scopes/create', [ScopeController::class, 'create']);
Route::get('relations/create', [RelationController::class, 'create']);

// 使用某條述詞的邊（分頁）。跟 /graph 同一種公開等級——圖譜資料本來就公開唯讀。
// 多一段 /edges，所以不會跟下面 apiResources 的 /api/relations/{relation} 打架。
Route::get('relations/{relation}/edges', [RelationController::class, 'edges']);

// 讀（index/show）維持完全公開——my-dev-grid-front 要在不登入的情況下讀得到這些資料。
Route::apiResources([
    'scopes' => ScopeController::class,
    'relations' => RelationController::class,
    'documentations' => DocumentationController::class,
    'techniques' => TechniqueController::class,
    'implementations' => ImplementationController::class,
    'articles' => ArticleController::class,
], ['only' => ['index', 'show']]);

// 寫（store/update/destroy）收斂到「有沒有登入」，實際擋權邏輯在
// 對應的 Policy（見 app/Policies），這裡的 middleware 只負責先擋掉
// 完全沒有登入態的請求，回 401。
Route::middleware('auth:sanctum')->group(function () {
    // 從文章來源 repo 列出、匯入文章。清單會帶出來源檔案的路徑，連讀取也只給登入的人。
    Route::get('article-sources', [ArticleSourceController::class, 'index']);
    Route::post('article-sources/import', [ArticleSourceController::class, 'import']);

    // 述詞的棄用與取消棄用。多一段 /deprecation，不會跟下面 apiResources 的 /relations/{relation} 打架。
    Route::patch('relations/{relation}/deprecation', [RelationController::class, 'deprecate']);

    // 技術的停用、合併與取消停用。多一段 /deprecation，不會跟下面 apiResources 的 /techniques/{technique} 打架。
    Route::patch('techniques/{technique}/deprecation', [TechniqueController::class, 'deprecate']);

    // 技術管理畫面用的讀取：完整的連結清單（含草稿與不公開的專案），以及合併前的預覽。只給登入的人。
    Route::get('techniques/{technique}/links', [TechniqueController::class, 'links']);
    Route::get('techniques/{technique}/merge-preview', [TechniqueController::class, 'mergePreview']);

    // 技術之間的上下位與相關。上下位只存「下位 broader 上位」一個方向，narrower 是反著讀的名稱，沒有另外的端點。
    // 路徑比 apiResources 的 /techniques/{technique} 長，不會打架。
    Route::put('techniques/{technique}/broader/{broader}', [TechniqueSemanticRelationController::class, 'addBroader']);
    Route::delete('techniques/{technique}/broader/{broader}', [TechniqueSemanticRelationController::class, 'removeBroader']);
    Route::put('techniques/{technique}/related/{related}', [TechniqueSemanticRelationController::class, 'addRelated']);
    Route::delete('techniques/{technique}/related/{related}', [TechniqueSemanticRelationController::class, 'removeRelated']);

    // 站主指定一對專案與技術之間的述詞，或交還給 GitHub 同步。路徑比 apiResources 的 /implementations/{implementation} 長，不會打架。
    Route::patch('implementations/{implementation}/techniques/{technique}', [ImplementationTechniqueController::class, 'update']);
    Route::delete('implementations/{implementation}/techniques/{technique}/manual', [ImplementationTechniqueController::class, 'releaseToSync']);

    Route::apiResources([
        'scopes' => ScopeController::class,
        'relations' => RelationController::class,
        'documentations' => DocumentationController::class,
        'techniques' => TechniqueController::class,
        'implementations' => ImplementationController::class,
        'articles' => ArticleController::class,
    ], ['except' => ['index', 'show']]);
});
