<?php

namespace App\Http\Requests;

use App\Models\Technique;
use App\Rules\ForeignId;
use App\Rules\TechniqueReplacementIsUsable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class PreviewTechniqueMergeRequest extends FormRequest
{
    public function authorize(): bool
    {
        // 授權由 controller 的 $this->authorize() 交給 Policy，這裡不重複判斷。
        return true;
    }

    /**
     * 欄位名與規則跟真的合併（`DeprecateTechniqueRequest`）一致，422 的訊息才會落在同一個欄位。
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $technique = $this->route('technique');

        return [
            /** 要合併進去的技術 id。不能是自己、已停用的技術，或同一個技術的其他版本。 */
            'replaced_by_id' => [
                'required',
                ...ForeignId::rules('techniques'),
                new TechniqueReplacementIsUsable($technique instanceof Technique ? $technique : null),
            ],
        ];
    }
}
