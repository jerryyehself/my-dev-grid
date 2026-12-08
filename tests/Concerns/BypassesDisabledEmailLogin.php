<?php

namespace Tests\Concerns;

use App\Http\Middleware\DisableEmailLogin;

/**
 * 拿掉 email-login.disabled，讓測試打得到 `POST /api/auth/login`、`POST /auth/login` 背後的 controller。
 *
 * email＋密碼登入在路由層停用了（一律 404，見 DisableEmailLogin），但 TokenLoginController、
 * SessionAuthController 與登入的 limiter 都保留，恢復時拿掉路由上的別名就能用。
 * 用這個 trait 的測試繼續驗證那些保留下來的邏輯；停用本身由 EmailLoginDisabledTest 驗證。
 *
 * Laravel 會在每個測試的 setUp 自動呼叫 `setUp<trait 名稱>()`。
 */
trait BypassesDisabledEmailLogin
{
    protected function setUpBypassesDisabledEmailLogin(): void
    {
        $this->withoutMiddleware(DisableEmailLogin::class);
    }
}
