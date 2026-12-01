<?php

namespace App\Console\Commands;

use App\Services\HomeGraphLayoutCache;
use App\Services\SaveReposDataService;
use Illuminate\Console\Command;

class SyncGitHubRepos extends Command
{
    protected $signature = 'github:sync-repos';

    protected $description = 'Pull public GitHub repos and sync them into Implementation/Technique records';

    public function handle(SaveReposDataService $service, HomeGraphLayoutCache $layouts): int
    {
        $service->save_repos_data();

        $this->info('GitHub repos synced.');

        // 同步可能新增或隱藏了實作、改了技術與實作之間的邊：首頁網路圖的座標在這裡就重算好，
        // 不留給第一個訪客。座標跟公開圖一致時不會重算
        $layouts->refresh();

        return self::SUCCESS;
    }
}
