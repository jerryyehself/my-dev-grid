<?php

namespace App\Rules;

use App\Models\Documentation;
use App\Models\Implementation;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * 分類必須是文章的分類：存成文件時是 `post`，存成作品時是 `work`。
 *
 * 給只處理文章的寫入端點用：不擋的話，從文章端點可以建出不是文章的文件，或把文章改成別種文件。用戶端送 `post` 就好，
 * 存成作品時請求會先換成 `work`（`AcceptsArticleInput`），這裡看到的是換過的值。
 * 接在 `ForeignId::rules()` 後面，格式不對或不存在的分類由它先回報。
 */
class ScopeIsArticle implements ValidationRule
{
    public function __construct(private readonly bool $storesWork) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $required = $this->storesWork ? Implementation::articleTypeId() : Documentation::articleTypeId();
        if ($required === null || (int) $value !== $required) {
            $fail('文章的分類必須是「post」。');
        }
    }
}
