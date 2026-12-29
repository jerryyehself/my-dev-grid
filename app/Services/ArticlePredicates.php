<?php

namespace App\Services;

use App\Models\Documentation;
use App\Models\Implementation;
use App\Models\Relation;

/**
 * 文章連到技術與專案用的述詞，在兩種存法之間的對照。
 *
 * `about` 這類述詞規定主詞是文件，存成作品的文章用不了，所以同一件事另有一條主詞或受詞是作品的述詞。
 * 引用（`references`）的那一條在 `ArticleCitationLinker`，不從這裡取：它不能由使用者指定。
 */
final class ArticlePredicates
{
    /** @var array<string, string> 文章存成文件時的述詞 => 文章存成作品時，連結表實際存的述詞 */
    public const FOR_WORKS = [
        'about' => 'techniqueDiscussedBy',
        'aboutProject' => 'discussesProject',
        'influences' => 'influencesProject',
    ];

    /** 這篇文章的連結要存哪一條述詞。 */
    public static function nameFor(string $documentationPredicate, Documentation|Implementation $article): string
    {
        return $article instanceof Implementation ? self::FOR_WORKS[$documentationPredicate] : $documentationPredicate;
    }

    /**
     * 文章存成作品時，請求可能送來的述詞 => 實際要存的那一條。
     *
     * 編輯畫面照文章的分類列出述詞，選到的會是 `about` 這類給文件用的。沿改用解析後是它的（例如它的舊述詞）一樣換。
     * 另外也收 `discussesTechnique`：跟 `techniqueDiscussedBy` 是同一對，只是技術那張連結表固定以技術為主詞。
     *
     * @return array<int, int> 述詞 id => 述詞 id；不在裡面的不用換，或沒有對應的
     */
    public static function idsForWorks(): array
    {
        $ids = [];
        foreach (self::FOR_WORKS + ['discussesTechnique' => 'techniqueDiscussedBy'] as $from => $to) {
            $source = Relation::resolveByName($from);
            $target = Relation::resolveByName($to);
            if ($source !== null && $target !== null) {
                $ids += array_fill_keys(Relation::idsResolvingTo($source->id), (int) $target->id);
            }
        }

        return $ids;
    }
}
