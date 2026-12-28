<?php

namespace App\Http\Resources;

use App\Models\Technique;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class TechniqueResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Technique $technique */
        $technique = $this->resource;

        return [
            'id' => $this->id,
            'type' => $this->type,
            'title' => $this->title,
            'version' => $this->version,
            'note' => $this->note,
            /** 是否已停用。停用的技術不會被刪除；有改用對象時，同步與匯入文章改連到改用對象。 */
            'deprecated' => $technique->isDeprecated(),
            /** 停用的時間（`Y-m-d H:i:s`）；仍在使用時為 null。 */
            'deprecated_at' => $technique->deprecated_at?->format('Y-m-d H:i:s'),
            /** 停用後改用的技術 id；沒有指定或仍在使用時為 null。 */
            'replaced_by_id' => $technique->replaced_by_id,
            'created_at' => optional($this->created_at)->format('Y-m-d H:i:s'),
            'updated_at' => optional($this->updated_at)->format('Y-m-d H:i:s'),
            'relation_id' => $this->when(isset($this->pivot), fn () => $this->pivot->relation_id),
            // 只有技術與實作之間的邊有這一欄（其他連結表沒有），而且只在登入時給：訪客用不到「誰定的」這個資訊
            /** 這條邊的關係在後台手動指定的時間；有值時 GitHub 同步不改它。只有登入、而且是技術與實作之間的邊時才會附上。 */
            'manually_set_at' => $this->when(
                isset($this->pivot) && array_key_exists('manually_set_at', $this->pivot->getAttributes()) && User::viewerIsSignedIn(),
                fn () => $this->pivot->manually_set_at === null ? null : Carbon::parse($this->pivot->manually_set_at)->format('Y-m-d H:i:s'),
            ),
            /** 連到這個技術的實作有幾條連結，不含改存成作品的文章，只有技術清單會附上。含單一技術的 `implementations` 因為已連到某個版本而略過的。未登入時不含設為不公開的實作。 */
            'implementations_count' => $this->whenCounted('implementations'),
            /** 連到這個技術的文章有幾條連結（分類是 `post` 的文件，加上改存成作品的文章；不含官方文件等其他分類），只有技術清單會附上。未登入時不含草稿。 */
            'articles_count' => $this->when($technique->articles_count !== null, fn () => (int) $technique->articles_count),
            'scope' => new ScopeResource($this->whenLoaded('scope')),
            'documentations' => DocumentationResource::collection($this->whenLoaded('documentations')),
            'implementations' => ImplementationResource::collection($this->whenLoaded('implementations')),
            // 還沒有文章改存成作品時不附這個欄位，回應才跟原本一字不差
            /** 談到這個技術、已經改存成作品的文章，只有單一技術（包括建立與更新的回應）會附上，一篇都沒有時沒有這個欄位。還存成文件的文章在 `documentations`。未登入時不含草稿。 */
            'articles' => $this->when(
                $technique->relationLoaded('articleImplementations') && $technique->articleImplementations->isNotEmpty(),
                fn () => ImplementationResource::collection($technique->articleImplementations),
            ),
        ];
    }
}
