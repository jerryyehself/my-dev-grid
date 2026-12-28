<?php

namespace App\Http\Requests;

use App\Rules\ScopeIsArticle;

class StoreArticleRequest extends StoreDocumentationRequest
{
    protected function typeRules(): array
    {
        return [new ScopeIsArticle];
    }
}
