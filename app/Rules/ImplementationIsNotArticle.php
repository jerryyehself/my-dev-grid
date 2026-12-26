<?php

namespace App\Rules;

use App\Models\Implementation;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * 連結的對象不能是文章（存成作品的）。
 *
 * 給文章的 `implementations` 欄位用：那是文章連到的專案。文章也在同一張表，連過去的話讀取時不會列出來，
 * 而且會跟文章之間的引用混在一起。接在 `ForeignId::rules()` 後面，格式不對或不存在的由它先回報。
 */
class ImplementationIsNotArticle implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (Implementation::articles()->whereKey($value)->exists()) {
            $fail('這是一篇文章，不能當成專案連結。');
        }
    }
}
