<?php

namespace App\Rules;

use App\Models\Documentation;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * 分類必須是文章的分類（`Documentation::isArticleType()`）。
 *
 * 給只處理文章的寫入端點用：不擋的話，從文章端點可以建出不是文章的文件，或把文章改成別種文件。
 * 接在 `ForeignId::rules()` 後面，格式不對或不存在的分類由它先回報。
 */
class ScopeIsArticle implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! Documentation::isArticleType($value)) {
            $fail('文章的分類必須是「post」。');
        }
    }
}
