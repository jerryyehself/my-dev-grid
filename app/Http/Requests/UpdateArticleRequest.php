<?php

namespace App\Http\Requests;

use App\Models\Documentation;
use App\Rules\ScopeIsArticle;
use App\Services\ArticleReader;

class UpdateArticleRequest extends UpdateDocumentationRequest
{
    private ?Documentation $article = null;

    /** 路由上的編號不能用路由模型綁定，在驗證欄位之前自己找：編號不對時回 404，不會先回 422。 */
    protected function prepareForValidation(): void
    {
        $this->article = $this->container->make(ArticleReader::class)->findForWriting((string) $this->route('article'));
    }

    public function documentation(): ?Documentation
    {
        return $this->article;
    }

    protected function typeRules(): array
    {
        return [new ScopeIsArticle];
    }
}
