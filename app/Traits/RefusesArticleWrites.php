<?php

namespace App\Traits;

use App\Models\Implementation;

/** 專案的寫入端點用：文章也是 `Implementation`，但只能從文章的端點（`/api/articles`）改。 */
trait RefusesArticleWrites
{
    /**
     * 是文章就回 409。文章連到的文件是它的引用，在這裡整份覆蓋會讓被引用的文件跟公開狀態對不起來；填了
     * `git_repo_id` 會讓 GitHub 同步認得它；`manually_set_at` 也只對專案的技術有意義。
     */
    private function refuseArticle(Implementation $implementation): void
    {
        abort_if($implementation->isArticle(), 409, '這是一篇文章，請從文章的頁面修改或刪除。');
    }
}
