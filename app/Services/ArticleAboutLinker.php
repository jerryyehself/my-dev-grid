<?php

namespace App\Services;

use App\Logging\AdminAudit;
use App\Models\Documentation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Scope;
use App\Models\Technique;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * 匯入文章時，依 front matter 的 `about_techniques`、`about_projects`（見 `ArticleSourceParser`）
 * 把文章連到站上的技術與專案。跟後台編輯器寫的是同一批連結表，用哪張表、哪條述詞看文章的存法：
 *
 * |  | 技術 | 專案 |
 * | --- | --- | --- |
 * | 存成作品 | `technique_implementation`，`techniqueDiscussedBy`（技術是主詞） | `entity_relations`，`discussesProject` |
 * | 還存成文件 | `documentation_technique`，`about` | `documentation_implementation`，`aboutProject` |
 *
 * 述詞見 `RelationSeeder` 與 `ArticlePredicates`；棄用後改用它們的改用對象（`Relation::resolveByName()`）。
 *
 * 只新增，不刪除也不改：
 * - 名稱不在清單上的連結一律不動，不管是後台加的還是上次匯入加的，所以拿掉 front matter 的某一項
 *   不會讓連結消失，要取消請在後台刪。
 * - 文章已經連到那個技術（或專案）就跳過，不論用的是哪個述詞。後台編輯器一次存一整份清單，
 *   而且一個技術只對應一個述詞（`sync()` 以技術 id 為鍵）；同一個技術連兩次，下次在後台存檔就會
 *   撞到連結表的唯一約束。這也讓重複匯入不會產生重複的連結。
 * - 名稱對不上、對上不只一筆、分類不符述詞，都只回警告，不自動建立技術或專案，也不猜。
 *
 * 名稱比對不分大小寫：技術比對顯示名稱（`Technique::labelFrom()`，有版本是「Vue 3」，沒有是「Vue」），
 * 專案比對 `title`。技術與專案都沒有 slug 欄位，所以只認名稱。專案只比對分類是 `project`（含子分類）的實作，
 * 跟 `NomenResolver` 一致：實作裡也有別種作品（例如文章），標題剛好相同時不能連過去，也不能讓專案變成「對上不只一筆」。
 *
 * 對到已停用的技術時，沿「改用」連到仍在使用的那一筆（`Technique::inUse()`），合併掉的舊名照樣連得上；
 * 停用而找不到可用改用對象的不當候選，名稱只對到這種技術時回警告、不建立連結。
 *
 * 連結前檢查兩端的分類符合述詞的主詞與受詞（跟 `RelationFitsLinkedScopes` 同一條規則）：
 * 後台編輯器存檔時會逐筆重新驗證現有連結，這裡寫進不符的連結，會讓那篇文章在後台存不了檔。
 */
final class ArticleAboutLinker
{
    /** 種類 => [述詞名稱（文章存成文件時的），在警告裡怎麼稱呼, front matter 欄位]。 */
    private const KINDS = [
        'technique' => ['about', '技術', 'about_techniques'],
        'project' => ['aboutProject', '專案', 'about_projects'],
    ];

    /** @param  NomenRecorder  $nomens  影子模式：另外記下 front matter 的名稱，不影響這裡建的連結 */
    public function __construct(private readonly NomenRecorder $nomens) {}

    /**
     * @param  array{techniques: list<string>, projects: list<string>}  $about
     * @return list<array{code: string, message: string, line: int|null}> 警告；沒有問題就是空的
     */
    public function link(Documentation|Implementation $article, array $about): array
    {
        $warnings = [];
        $ancestry = null;

        foreach (['technique' => $about['techniques'], 'project' => $about['projects']] as $kind => $names) {
            if ($names === []) {
                continue;
            }
            [$predicate, $noun, $field] = self::KINDS[$kind];
            $predicate = ArticlePredicates::nameFor($predicate, $article);

            // 述詞已棄用、有改用對象時改用改用對象；改用對象的主詞與受詞分類跟原述詞相同（ReplacementIsCompatible）
            $relation = Relation::resolveByName($predicate);
            if ($relation === null) {
                $warnings[] = self::warning('about_predicate_missing', "找不到述詞「{$predicate}」，{$field} 沒有建立任何連結。");

                continue;
            }
            // 沒辦法往下找的棄用述詞（沒有改用對象）：新的連結不能用棄用的述詞，比照找不到述詞
            if ($relation->isDeprecated()) {
                $warnings[] = self::warning('about_predicate_deprecated', "述詞「{$relation->name}」已棄用，而且沒有可用的改用對象，{$field} 沒有建立任何連結。");

                continue;
            }

            $ancestry ??= ScopeAncestry::fromDatabase();
            $link = match (true) {
                $kind === 'technique' => $article->techniques(),
                $article instanceof Implementation => $article->articleProjects(),
                default => $article->implementations(),
            };
            // technique_implementation 這張表固定以技術為主詞，其他三種連結都是文章當主詞
            $articleIsSubject = $kind === 'project' || $article instanceof Documentation;
            $candidates = $this->candidates($kind, $ancestry);
            $linked = array_flip($link->pluck($link->getRelated()->getQualifiedKeyName())->all());

            $attach = [];
            foreach ($names as $name) {
                $named = $candidates[mb_strtolower($name)] ?? [];
                $matches = $kind === 'technique' ? $this->techniquesInUse($named) : $named;

                if ($named !== [] && $matches === []) {
                    $warnings[] = self::warning('about_deprecated', "{$field} 的「{$name}」對到的{$noun}已停用，而且沒有可用的改用對象，沒有建立連結。");
                } elseif ($matches === []) {
                    $warnings[] = self::warning('about_not_found', "{$field} 的「{$name}」找不到對應的{$noun}，沒有建立連結。");
                } elseif (count($matches) > 1) {
                    $warnings[] = self::warning('about_ambiguous', "{$field} 的「{$name}」對上不只一筆{$noun}，沒有建立連結。");
                } elseif (! $ancestry->matches($this->type($article), (int) ($articleIsSubject ? $relation->subject_id : $relation->object_id))
                    || ! $ancestry->matches($this->type($matches[0]), (int) ($articleIsSubject ? $relation->object_id : $relation->subject_id))) {
                    $warnings[] = self::warning('about_scope_mismatch', "{$field} 的「{$name}」所屬的分類不符合述詞「{$relation->name}」，沒有建立連結。");
                } elseif (! isset($linked[$matches[0]->getKey()])) {
                    $attach[$matches[0]->getKey()] = ['relation_id' => $relation->id];
                }
            }

            $this->attach($link, $attach);
        }

        $this->nomens->recordArticle($article, $about);

        return $warnings;
    }

    /**
     * 站上所有的技術或專案，以小寫的名稱為鍵。同名的收在同一個鍵底下，讓呼叫端分辨「對上一筆」與「對上不只一筆」。
     *
     * 在 PHP 裡轉小寫，不靠資料庫的 `LOWER()`：SQLite 的 `LOWER()` 只轉 ASCII，PostgreSQL 依資料庫的語系，
     * 兩邊對中文以外的字母（例如帶重音的）結果會不同。技術與專案的筆數是幾百筆的量級，整份撈出來沒有問題。
     *
     * @return array<string, list<Model>>
     */
    private function candidates(string $kind, ScopeAncestry $ancestry): array
    {
        $models = $kind === 'technique' ? Technique::all(['id', 'type', 'title', 'version', 'deprecated_at', 'replaced_by_id']) : $this->projects($ancestry);

        $byName = [];
        foreach ($models as $model) {
            $name = $model instanceof Technique ? $model->label : $model->title;
            $byName[mb_strtolower(trim($name))][] = $model;
        }

        return $byName;
    }

    /** @return Collection<int, Implementation> 沒有 `project` 分類時是空的 */
    private function projects(ScopeAncestry $ancestry): Collection
    {
        $project = (int) Scope::where('name', 'project')->orderBy('id')->value('id');

        return Implementation::all(['id', 'type', 'title'])
            ->filter(fn (Implementation $implementation) => $ancestry->matches($this->type($implementation), $project));
    }

    /**
     * 同名的技術換成實際要連的那一筆：停用的換成改用對象，換不到的拿掉，同一筆只留一次。
     *
     * @param  list<Model>  $techniques
     * @return list<Model>
     */
    private function techniquesInUse(array $techniques): array
    {
        $inUse = [];
        foreach ($techniques as $technique) {
            $target = $technique instanceof Technique ? $technique->inUse() : null;
            if ($target !== null) {
                $inUse[$target->id] = $target;
            }
        }

        return array_values($inUse);
    }

    private function type(Model $model): ?int
    {
        return $model->type === null ? null : (int) $model->type;
    }

    /**
     * @param  array<int, array{relation_id: int}>  $attach  實體 id => 連結表欄位
     */
    private function attach(BelongsToMany $link, array $attach): void
    {
        if ($attach === []) {
            return;
        }

        $link->attach($attach);
        // pivot 沒有自己的 model，attach() 不會觸發 model 事件，跟後台編輯器一樣交給稽核紀錄補記
        AdminAudit::pivotSynced($link, ['attached' => array_keys($attach)]);
    }

    /** @return array{code: string, message: string, line: null} */
    private static function warning(string $code, string $message): array
    {
        return ['code' => $code, 'message' => $message, 'line' => null];
    }
}
