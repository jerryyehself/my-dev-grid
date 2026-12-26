<?php

namespace App\Rules;

use App\Models\Documentation;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * 分類不能是文章的分類（`post`）：文章只能從 `/api/articles` 新增。
 *
 * 給文件的端點用：新文章存成作品，從這裡建會多出一篇存成文件的。原本就是文章的文件還能照舊修改，那時不掛這條規則。
 * 接在 `ForeignId::rules()` 後面，格式不對或不存在的分類由它先回報。
 */
class ScopeIsNotArticle implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (Documentation::isArticleType($value)) {
            $fail('文件不能建成或改成文章，請改用 /api/articles 新增文章。');
        }
    }
}
