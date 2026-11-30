<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 停用 email＋密碼登入：掛著這個 middleware 的路由一律回 404，請求不會進到 controller。
 *
 * 掛在兩支 email＋密碼登入上（`routes/api.php` 的 `POST /api/auth/login`、
 * `routes/web.php` 的 `POST /auth/login`），別名 `email-login.disabled`（bootstrap/app.php）。
 * 登入只剩 Google／LINE OAuth。TokenLoginController、SessionAuthController 跟登入的
 * limiter 都保留：要恢復 email 登入時，拿掉兩支路由上的這個別名，以及
 * TokenLoginController::login 上讓它不列進 API 文件的 #[ExcludeRouteFromDocs]。
 *
 * 回 404 不回 403：這個 repo 對不提供的路徑一律 404（routes/web.php、WebRoutesTest）。
 * 丟的例外跟訊息都跟「路由不存在」時 Laravel 自己丟的一樣
 * （Illuminate\Routing\AbstractRouteCollection::handleMatchedRoute）。
 * 路由本身還在路由表裡，所以用 POST 以外的方法打這兩個網址仍是 405（跟停用前一樣）。
 *
 * 排在路由其他 middleware 前面（bootstrap/app.php 把它放在 middleware 優先順序的最前面）：
 * 不先吃 throttle 的額度（連打拿到的是 404 不是 429），也不先跑 session、CSRF。
 */
class DisableEmailLogin
{
    public function handle(Request $request, Closure $next): Response
    {
        throw new NotFoundHttpException(sprintf(
            'The route %s could not be found.',
            $request->path()
        ));
    }
}
