<?php

namespace App\Http\Requests;

use App\Models\Documentation;
use App\Models\Implementation;
use App\Models\Technique;
use App\Rules\ForeignId;
use App\Rules\RelationFitsLinkedScopes;
use App\Rules\RelationIsNotDeprecated;
use App\Rules\ScopeIsNotArticle;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDocumentationRequest extends FormRequest
{
    public function authorize(): bool
    {
        // 授權由 controller 的 $this->authorize() 交給 Policy，這裡不重複判斷。
        return true;
    }

    /** 要更新的那一筆：既有的連結能不能保留、沒帶分類時用哪個分類，都要看它。 */
    public function documentation(): ?Documentation
    {
        return $this->route('documentation');
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'type' => ['required', ...ForeignId::rules('scopes'), ...$this->extraRules('type')],
            'title' => 'required|string|max:255',
            // 只收 http／https：這個欄位會被當成可點的連結輸出，不限 scheme 的話
            // javascript:、data: 這類網址存進來，點下去就可能在瀏覽器裡執行
            /** 外部連結，只接受 http 或 https 網址。 */
            'url' => ['nullable', 'url:http,https', ...$this->extraRules('url')],
            // 跟 url 一樣只收 http／https；目前沒有資料、前端也沒讀，之後再評估要不要刪掉這個欄位
            /** 外部連結，只接受 http 或 https 網址。 */
            'uri' => ['nullable', 'url:http,https', ...$this->extraRules('uri')],
            // 內文是 Markdown 原文,不設長度上限:Postgres 的 text 沒有上限,
            // 而一篇文章要多長是寫作的事,不該由驗證規則替作者決定
            /** 文件內文（Markdown 原文），沒有長度上限。 */
            'body' => 'nullable|string',
            'note' => ['nullable', 'string', ...$this->extraRules('note')],
            'status' => 'nullable|integer',
            'creation_date' => 'nullable|date',
            'techniques' => 'sometimes|array',
            'techniques.*.id' => ['required', ...ForeignId::rules('techniques')],
            /** 連結用的關係 id。兩端實體的分類須符合該關係規定的主詞與受詞分類（子分類也算符合）。不能用已棄用的關係建立新的連結，既有的連結照舊可以保留。 */
            'techniques.*.relation_id' => [
                'required', ...ForeignId::rules('relations'), ...$this->linkRules('techniques'),
            ],
            'implementations' => 'sometimes|array',
            'implementations.*.id' => ['required', ...ForeignId::rules('implementations'), ...$this->extraRules('implementations.*.id')],
            /** 連結用的關係 id。兩端實體的分類須符合該關係規定的主詞與受詞分類（子分類也算符合）。不能用已棄用的關係建立新的連結，既有的連結照舊可以保留。 */
            'implementations.*.relation_id' => [
                'required', ...ForeignId::rules('relations'), ...$this->linkRules('implementations'),
            ],
        ];
    }

    /**
     * 某個欄位另外要符合的規則；文章的請求覆寫它（`AcceptsArticleInput`）。原本就是文章的，分類照舊可以送文章。
     *
     * @return list<ValidationRule|string>
     */
    protected function extraRules(string $field): array
    {
        return $field === 'type' && ! $this->documentation()?->isArticle() ? [new ScopeIsNotArticle] : [];
    }

    /**
     * 連結用的述詞要符合的規則。兩張連結表（documentation_technique、documentation_implementation）的主詞都是文件，
     * 所以這裡文件是主詞端。
     *
     * @param  string  $link  techniques 或 implementations
     * @return list<ValidationRule>
     */
    protected function linkRules(string $link): array
    {
        return [
            new RelationFitsLinkedScopes(RelationFitsLinkedScopes::OWN_IS_SUBJECT, $link === 'techniques' ? Technique::class : Implementation::class, $this->documentation()?->type),
            new RelationIsNotDeprecated($this->documentation(), $link),
        ];
    }
}
