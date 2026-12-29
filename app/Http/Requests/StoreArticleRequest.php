<?php

namespace App\Http\Requests;

use App\Models\Documentation;
use App\Models\Implementation;
use App\Traits\AcceptsArticleInput;

class StoreArticleRequest extends StoreDocumentationRequest
{
    use AcceptsArticleInput;

    protected function prepareForValidation(): void
    {
        $this->translateArticleInput();
    }

    public function article(): Documentation|Implementation|null
    {
        return null;
    }
}
