<?php

namespace App\Traits;

use App\Models\Documentation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Technique;
use App\Rules\ImplementationIsNotArticle;
use App\Rules\RelationFitsLinkedScopes;
use App\Rules\RelationIsNotDeprecated;
use App\Rules\ScopeIsArticle;
use App\Services\ArticlePredicates;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * 文章端點（`/api/articles`）新增與修改的請求共用：同一份輸入，不管文章存成作品還是文件都能收。
 *
 * 用戶端一律可以照文件的那一套送：`type` 是 `post` 的 id，連結用 `about`、`aboutProject` 這類述詞。文章存成作品時，
 * 驗證之前先換成實際要存的分類與述詞，之後的規則與寫入都看換過的值。讀取端點給的值（分類 `work`、
 * `techniqueDiscussedBy`）原樣送回也收。
 */
trait AcceptsArticleInput
{
    /** 要修改的文章；新增時是 null。 */
    abstract public function article(): Documentation|Implementation|null;

    /** 新文章一律存成作品；修改時看那篇文章現在存在哪裡（`DocumentationWriter`）。 */
    private function storesWork(): bool
    {
        return ! $this->article() instanceof Documentation;
    }

    private function translateArticleInput(): void
    {
        $articleTypes = array_filter([Documentation::articleTypeId(), Implementation::articleTypeId()]);
        $storedType = $this->storesWork() ? Implementation::articleTypeId() : Documentation::articleTypeId();
        // 只換文章的分類；其他的留給 ScopeIsArticle 擋
        if ($storedType !== null && in_array(self::asId($this->input('type')), $articleTypes, true)) {
            $this->merge(['type' => $storedType]);
        }

        if ($this->storesWork()) {
            foreach (['techniques', 'implementations'] as $field) {
                if (is_array($this->input($field))) {
                    $this->merge([$field => $this->translatePredicates($field, $this->input($field))]);
                }
            }
        }
    }

    /**
     * 送來的述詞本身已經棄用時，只有連結已經存在才換；新的連結不換，由後面的規則擋下，跟文件的端點一樣。
     *
     * @param  array<mixed>  $items  還沒驗證
     * @return array<mixed>
     */
    private function translatePredicates(string $field, array $items): array
    {
        $storedIds = ArticlePredicates::idsForWorks();
        $deprecatedIds = Relation::whereNotNull('deprecated_at')->pluck('id')->all();

        return array_map(function (mixed $item) use ($field, $storedIds, $deprecatedIds) {
            $sent = is_array($item) ? self::asId($item['relation_id'] ?? null) : null;
            $stored = $storedIds[$sent] ?? null;
            if ($stored !== null && (! in_array($sent, $deprecatedIds, true) || $this->alreadyLinked($field, self::asId($item['id'] ?? null), $stored))) {
                $item['relation_id'] = $stored;
            }

            return $item;
        }, $items);
    }

    private function alreadyLinked(string $field, ?int $linkedId, int $relationId): bool
    {
        $article = $this->article();
        if (! $article instanceof Implementation || $linkedId === null) {
            return false;
        }
        $link = $field === 'techniques' ? $article->techniques() : $article->articleProjects();

        return $link->whereKey($linkedId)->wherePivot('relation_id', $relationId)->exists();
    }

    /** 整數（或整數字串）才當 id 用，其餘回 null；理由見 `RelationFitsLinkedScopes::asId()`。 */
    private static function asId(mixed $value): ?int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT);

        return $id === false ? null : $id;
    }

    /** @return list<ValidationRule|string> */
    protected function extraRules(string $field): array
    {
        return match ($field) {
            'type' => [new ScopeIsArticle($this->storesWork())],
            'implementations.*.id' => [new ImplementationIsNotArticle],
            // 作品沒有放這幾個欄位的地方：有值就退回，不要收下之後默默丟掉
            'url', 'uri', 'note' => $this->storesWork() ? ['prohibited'] : [],
            default => [],
        };
    }

    /** @return list<ValidationRule> */
    protected function linkRules(string $link): array
    {
        if (! $this->storesWork()) {
            return parent::linkRules($link);
        }
        $article = $this->article();
        $type = $article === null ? null : (int) $article->type;

        return $link === 'techniques'
            // technique_implementation 的主詞是技術、受詞是作品，所以文章是受詞端
            ? [new RelationFitsLinkedScopes(RelationFitsLinkedScopes::OWN_IS_OBJECT, Technique::class, $type), new RelationIsNotDeprecated($article, 'techniques')]
            : [new RelationFitsLinkedScopes(RelationFitsLinkedScopes::OWN_IS_SUBJECT, Implementation::class, $type), new RelationIsNotDeprecated($article, 'articleProjects')];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['prohibited' => '文章沒有這個欄位，只能留空。'];
    }
}
