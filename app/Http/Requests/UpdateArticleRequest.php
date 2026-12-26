<?php

namespace App\Http\Requests;

use App\Models\Documentation;
use App\Models\Implementation;
use App\Services\ArticleReader;
use App\Traits\AcceptsArticleInput;

class UpdateArticleRequest extends UpdateDocumentationRequest
{
    use AcceptsArticleInput;

    private Documentation|Implementation|null $article = null;

    /** 路由上的編號不能用路由模型綁定，在驗證欄位之前自己找：編號不對時回 404，不會先回 422。 */
    protected function prepareForValidation(): void
    {
        $this->article = $this->container->make(ArticleReader::class)->findForWriting((string) $this->route('article'));
        $this->translateArticleInput();
    }

    public function article(): Documentation|Implementation|null
    {
        return $this->article;
    }

    public function documentation(): ?Documentation
    {
        return $this->article instanceof Documentation ? $this->article : null;
    }
}
