<?php

namespace Tests\Concerns;

use App\Models\Documentation;
use App\Models\Implementation;
use App\Models\Relation;
use App\Models\Scope;
use Illuminate\Support\Facades\DB;

/**
 * 模擬把文章從 `documentations` 改存成作品（`implementations` 加 `article_contents`）。
 *
 * 文章用的連結換到作品能用的連結表與述詞，舊的那一列軟刪除、舊的連結留著，跟搬移之後資料庫會有的樣子一樣。
 * 需要先跑過 seeder（分類 `post`、`work` 與述詞）。
 */
trait MovesArticlesToWorks
{
    /** 直接寫資料表，不觸發 model 事件：軟刪除文章的事件會重算被引用文件的發布狀態。 */
    protected function moveArticleToWork(Documentation $article): Implementation
    {
        $relationId = fn (string $name) => (int) Relation::where('name', $name)->sole()->id;
        $times = fn (object $row) => ['created_at' => $row->created_at, 'updated_at' => $row->updated_at];
        $old = DB::table('documentations')->find($article->id);

        $id = (int) DB::table('implementations')->insertGetId([
            'type' => Scope::where('name', 'work')->sole()->id,
            'title' => $old->title,
            'is_visible' => $article->isPublished(),
            ...$times($old),
        ]);
        DB::table('article_contents')->insert(['implementation_id' => $id, 'body' => (string) $old->body, 'creation_date' => $old->creation_date, ...$times($old)]);

        foreach (DB::table('documentation_technique')->where('documentation_id', $article->id)->orderBy('id')->get() as $link) {
            DB::table('technique_implementation')->insert(['technique_id' => $link->technique_id, 'implementation_id' => $id, 'relation_id' => $relationId('techniqueDiscussedBy'), ...$times($link)]);
        }
        foreach (DB::table('entity_relations')->where(['entity_type' => 'documentation', 'subject_id' => $article->id])->orderBy('id')->get() as $link) {
            DB::table('documentation_implementation')->insert(['documentation_id' => $link->object_id, 'implementation_id' => $id, 'relation_id' => $relationId('documentReferencedBy'), ...$times($link)]);
        }
        foreach (DB::table('documentation_implementation')->where('documentation_id', $article->id)->orderBy('id')->get() as $link) {
            DB::table('entity_relations')->insert(['entity_type' => 'implementation', 'subject_id' => $id, 'object_id' => $link->implementation_id, 'relation_id' => $relationId('discussesProject'), ...$times($link)]);
        }

        DB::table('documentations')->where('id', $article->id)->update(['deleted_at' => now()]);

        return Implementation::findOrFail($id);
    }
}
