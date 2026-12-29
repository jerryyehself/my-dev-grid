<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * 刪掉 GitHub 語言統計誤判出來的「使用」邊（`usedBy`），只處理 EDGES 列出的那幾條。
 *
 * 同步現在會略過太小的語言（`SaveReposDataService::is_too_small_language()`），但同步從不刪邊，以前連上的不會自己消失。
 * 名單逐條確認過，分三種原因（EDGES 的第三欄）：
 * - SMALL：這個語言在該專案不到 1 KB，不算真的有用到。執行時再看一次大小，真的不到 1 KB 才刪。
 * - MISDETECTED：Linguist 把 PHP 檔誤認成 Hack，跟大小無關；同步本來就略過 Hack。
 * - REPLACED：Procfile 已經改連到 Heroku，這條是多的。同一個專案要真的有 Heroku 的 `usedBy` 才刪。
 *
 * 名單以外的邊都不動。特別是 my-dev-grid 的 Blade 與 CSS：以前確實用過，留著當紀錄。
 *
 * 大小從哪裡來：`nomens` 的 `github_language` 列，`weight` 是每天同步讀到的位元組數。不在 migration 裡呼叫 GitHub：
 * 部署會因此多一個外部相依，而且這裡要的數字資料庫已經有了。這份數字要同時符合兩點才算可用：
 * - 是最新一次同步寫的（`last_seen_at` 等於同步來源裡最新的時間，跟 `NomenResolver::current()` 同一個判斷）。
 *   `nomens` 只增不刪，語言統計讀取失敗或那個語言已經不在專案裡時，留下的是舊的大小。
 * - 最新一次同步在 MAX_AGE_DAYS 天內。同步每天跑，超過就是同步或影子紀錄壞了，大小可能已經過時。
 *
 * 語言已經不在專案裡：大小是舊的，但最新一次同步記下了這個專案別的語言，而且最後記下的大小不到 1 KB，就當作這個語言
 * 已經從專案移除，照樣刪。再同步也不會有新的大小，停下來等不到結果。
 * 這不會把讀取失敗當成移除：一個專案的語言是一次請求整份讀回來、在同一個 transaction 裡寫進 `nomens`，失敗或讀到空的時候
 * 一列新的都不會有，所以看得到別的語言就表示整份都讀到了。整個專案都沒有新的語言列時照舊停下來。
 * 最後記下的大小有 1 KB 以上時也停下來：以前真的有用到，要由人決定那條邊留不留。
 *
 * 先把每一條都判斷完，再動手。每一條依序判斷，結果有四種：
 * - 停下來（丟例外，列出所有停下來的項目，什麼都不改，這支 migration 也不算跑過）：資料庫有這些專案，資料卻對不上預期。
 *   - 專案（url）或技術（title，不分大小寫、版本留空）找不到、或沒軟刪除的不只一筆。不寫死 id。技術不沿別名或「改用」
 *     往下找：Procfile 可能是 Heroku 的別名，跟過去會刪到 Heroku 那條。
 *   - 找不到述詞 `usedBy`。
 *   - 原因是 SMALL，但沒有可用的大小（沒有記錄、是舊的、或最新一次同步太久以前），也不符合上面「已經不在專案裡」。
 *   - 原因是 REPLACED，但專案沒有 Heroku 的 `usedBy`。
 *   只記 log 就放行的話，migration 會被記成跑過，這幾條就永遠留著、也沒有人發現。
 * - 留著：這條邊有理由存在，記進 info log 的 `kept`。
 *   - 這一對有任何一列是站主在後台指定過的（`manually_set_at` 有值）。
 *   - `nomens` 裡這個專案有別的證據指到同一個技術（topic、套件清單、另一個語言名稱），不管是哪一次同步看到的。
 *     這條邊就不只是語言誤判，而且刪了下次同步會照那個證據再建一條。
 *   - 原因是 SMALL，但現在已經有 1 KB 以上。
 * - 已經不在：這一對沒有 `usedBy` 的列。目的已經達到，記進 info log 的 `absent`。
 * - 刪掉：其他都符合的。因為語言已經不在專案裡而刪的，另外列在 info log 的 `gone`。
 *
 * 名單上的專案一個都沒有（全新的資料庫、測試環境）時什麼都不做。
 *
 * 刪掉之後同步不會建回來：Hack 被同步略過、Procfile 解析成 Heroku、不到 1 KB 的語言不新增邊。專案之後長到 1 KB 以上
 * 才會再連上，那時就是真的有用到。
 *
 * 可重跑：第二次執行時邊已經不在，什麼都不改，也不需要大小資料。只刪邊，不刪技術節點。
 * 刪掉的列整列記進 BACKUP（有東西要刪才建這張表）。`down()` 照它還原，只給本機與測試用；正式環境要還原的話，
 * 寫新的 migration 照備份表插回去，不跑 rollback。
 */
return new class extends Migration
{
    public const SMALL = 'small';

    public const MISDETECTED = 'misdetected';

    public const REPLACED = 'replaced';

    /** @var list<array{0: string, 1: string, 2: string}> [專案 url, 技術 title（也是 GitHub 的語言名稱）, 原因] */
    public const EDGES = [
        ['https://github.com/jerryyehself/Laravel-LearningLibrary', 'Hack', self::MISDETECTED],
        ['https://github.com/jerryyehself/Laravel-LearningLibrary', 'Procfile', self::REPLACED],
        ['https://github.com/jerryyehself/my-dev-grid-front', 'Shell', self::SMALL],
        ['https://github.com/jerryyehself/shorturl', 'HTML', self::SMALL],
        ['https://github.com/jerryyehself/shorturl', 'Shell', self::SMALL],
        ['https://github.com/jerryyehself/marqee-maker', 'Shell', self::SMALL],
        ['https://github.com/jerryyehself/laravel-migration-visualizer', 'HTML', self::SMALL],
        ['https://github.com/jerryyehself/laravel-migration-visualizer', 'Shell', self::SMALL],
        ['https://github.com/jerryyehself/laravel-migration-visualizer-pages', 'HTML', self::SMALL],
        ['https://github.com/jerryyehself/isbn-scanner', 'CSS', self::SMALL],
        ['https://github.com/jerryyehself/business-card-generator', 'CSS', self::SMALL],
        ['https://github.com/jerryyehself/business-card-generator', 'JavaScript', self::SMALL],
        ['https://github.com/jerryyehself/business-card-generator', 'TypeScript', self::SMALL],
    ];

    /** Procfile 改連到的技術 */
    public const REPLACEMENT = 'Heroku';

    /** 小於這個位元組數才算太小（`NomenResolver::MIN_LANGUAGE_BYTES` 的快照） */
    public const MIN_LANGUAGE_BYTES = 1024;

    public const MAX_AGE_DAYS = 3;

    /** 同一次同步一起寫入 `nomens` 的來源（`NomenResolver::SYNC_SOURCES` 的快照） */
    private const SYNC_SOURCES = ['github_language', 'github_topic', 'package_manifest'];

    private const BACKUP = 'misdetected_edge_backups';

    /** 每一條判斷的結果，見類別說明 */
    private const STOP = 'stop';

    private const KEEP = 'keep';

    private const ABSENT = 'absent';

    private const DELETE = 'delete';

    /** 也是刪掉，只是原因是語言已經不在專案裡，log 要分開列 */
    private const GONE = 'gone';

    public function up(): void
    {
        $urls = array_unique(array_column(self::EDGES, 0));
        if (! DB::table('implementations')->whereIn('url', $urls)->whereNull('deleted_at')->exists()) {
            return;
        }

        DB::transaction(function () {
            $usedBy = $this->uniqueId('relations', 'name', 'usedBy');
            $latestSync = $this->latestUsableSync();
            $results = [self::STOP => [], self::KEEP => [], self::ABSENT => [], self::DELETE => [], self::GONE => []];

            foreach (self::EDGES as [$url, $title, $reason]) {
                $label = basename($url)." → {$title}";
                [$result, $detail] = $this->decide($url, $title, $reason, $usedBy, $latestSync);
                $results[$result][$label] = $detail;
            }

            if ($results[self::STOP] !== []) {
                throw new RuntimeException($this->stopMessage($results[self::STOP]));
            }

            $deleting = $results[self::DELETE] + $results[self::GONE];
            $before = DB::table('technique_implementation')->count();
            foreach ($deleting as $label => $edge) {
                $this->delete($edge, $label);
            }
            $after = DB::table('technique_implementation')->count();

            $expected = count($deleting);
            if ($before - $after !== $expected) {
                throw new RuntimeException("預期總共刪 {$expected} 列，實際少了 ".($before - $after).' 列');
            }

            Log::info('資料修正：刪掉誤判的語言邊', [
                'before' => $before,
                'after' => $after,
                'deleted' => array_keys($deleting),
                'gone' => array_keys($results[self::GONE]),
                'kept' => $this->lines($results[self::KEEP]),
                'absent' => array_keys($results[self::ABSENT]),
            ]);
        });
    }

    /** @return array{0: string, 1: object|string|null} [結果, 要刪的那一列或原因]，規則見類別說明 */
    private function decide(string $url, string $title, string $reason, ?int $usedBy, ?string $latestSync): array
    {
        $project = $this->uniqueId('implementations', 'url', $url);
        if ($project === null) {
            return [self::STOP, '專案找不到或不只一筆'];
        }
        $technique = $this->techniqueId($title);
        if ($technique === null) {
            return [self::STOP, '技術找不到或不只一筆'];
        }

        $rows = DB::table('technique_implementation')
            ->where(['implementation_id' => $project, 'technique_id' => $technique])
            ->get();
        if ($rows->whereNotNull('manually_set_at')->isNotEmpty()) {
            return [self::KEEP, '在後台指定過'];
        }
        if ($usedBy === null) {
            return [self::STOP, '找不到述詞 usedBy'];
        }
        $edge = $rows->first(fn (object $row) => (int) $row->relation_id === $usedBy);
        if ($edge === null) {
            return [self::ABSENT, null];
        }

        if ($this->hasOtherEvidence($project, $technique, mb_strtolower($title))) {
            return [self::KEEP, 'topic、套件清單或其他語言也指到這個技術'];
        }

        if ($reason === self::REPLACED && ! $this->isUsedBy($project, self::REPLACEMENT, $usedBy)) {
            return [self::STOP, '專案沒有連到 '.self::REPLACEMENT];
        }
        if ($reason === self::SMALL) {
            $bytes = $this->currentBytes($project, mb_strtolower($title), $latestSync);
            if ($bytes === null && $this->isGone($project, mb_strtolower($title), $latestSync)) {
                return [self::GONE, $edge];
            }
            if ($bytes === null) {
                return [self::STOP, '沒有最近一次同步的大小'];
            }
            if ($bytes >= self::MIN_LANGUAGE_BYTES) {
                return [self::KEEP, "有 {$bytes} bytes，不算太小"];
            }
        }

        return [self::DELETE, $edge];
    }

    /** @param  array<string, string>  $stopped  哪一條 => 原因 */
    private function stopMessage(array $stopped): string
    {
        return '誤判的語言邊有 '.count($stopped).' 條無法確認，什麼都沒有改：'.implode('、', $this->lines($stopped)).'。'
            .'先跑 `php artisan github:sync-repos`，確認同步成功、沒有錯誤，再重新部署。'
            .'同步成功後仍然出現同一條，表示專案、技術或語言已經變了，要先改這支 migration 的名單。';
    }

    /**
     * @param  array<string, string>  $reasons  哪一條 => 原因
     * @return list<string>
     */
    private function lines(array $reasons): array
    {
        return array_map(fn (string $label, string $reason) => "{$label}（{$reason}）", array_keys($reasons), $reasons);
    }

    /** 最新一次同步的時間；沒有同步紀錄、或太舊時回 null */
    private function latestUsableSync(): ?string
    {
        $latest = DB::table('nomens')->whereIn('source', self::SYNC_SOURCES)->max('last_seen_at');

        return $latest !== null && now()->subDays(self::MAX_AGE_DAYS)->lte($latest) ? (string) $latest : null;
    }

    /** 最新一次同步記下的位元組數；沒有、或不是最新一次同步寫的回 null */
    private function currentBytes(int $project, string $language, ?string $latestSync): ?int
    {
        $bytes = $latestSync === null ? null : DB::table('nomens')
            ->where([
                'source' => 'github_language',
                'context_type' => 'implementation',
                'context_id' => $project,
                'normalized' => $language,
                'last_seen_at' => $latestSync,
            ])
            ->value('weight');

        return $bytes === null ? null : (int) $bytes;
    }

    /** 語言已經不在專案裡，見類別說明。只在 `currentBytes()` 回 null 時呼叫：有記大小就一定是舊的 */
    private function isGone(int $project, string $language, ?string $latestSync): bool
    {
        if ($latestSync === null) {
            return false;
        }

        $languages = fn () => DB::table('nomens')
            ->where(['source' => 'github_language', 'context_type' => 'implementation', 'context_id' => $project]);
        $lastBytes = $languages()->where('normalized', $language)->value('weight');

        return $lastBytes !== null
            && (int) $lastBytes < self::MIN_LANGUAGE_BYTES
            && $languages()->where('last_seen_at', $latestSync)->exists();
    }

    /** 除了這個語言名稱自己以外，這個專案還有沒有別的名稱指到同一個技術 */
    private function hasOtherEvidence(int $project, int $technique, string $language): bool
    {
        return DB::table('nomens')
            ->where(['context_type' => 'implementation', 'context_id' => $project])
            ->whereIn('source', self::SYNC_SOURCES)
            ->whereNot(fn ($query) => $query->where(['source' => 'github_language', 'normalized' => $language]))
            // 名稱對到不只一個節點時 res_id 是空的，所以字串相同也算
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->where(['res_type' => 'technique', 'res_id' => $technique]))
                ->orWhere('normalized', $language))
            ->exists();
    }

    private function isUsedBy(int $project, string $title, int $usedBy): bool
    {
        $technique = $this->techniqueId($title);

        return $technique !== null && DB::table('technique_implementation')
            ->where(['implementation_id' => $project, 'technique_id' => $technique, 'relation_id' => $usedBy])
            ->exists();
    }

    private function techniqueId(string $title): ?int
    {
        $ids = DB::table('techniques')
            ->whereRaw('lower(title) = ?', [mb_strtolower($title)])
            ->whereNull('version')
            ->whereNull('deleted_at')
            ->limit(2)
            ->pluck('id');

        return $ids->count() === 1 ? (int) $ids->first() : null;
    }

    /** 沒軟刪除、欄位值完全相等的列剛好一筆才回 id；沒有或不只一筆都回 null */
    private function uniqueId(string $table, string $column, string $value): ?int
    {
        $ids = DB::table($table)->where($column, $value)->whereNull('deleted_at')->limit(2)->pluck('id');

        return $ids->count() === 1 ? (int) $ids->first() : null;
    }

    private function delete(object $edge, string $label): void
    {
        if (! Schema::hasTable(self::BACKUP)) {
            Schema::create(self::BACKUP, function (Blueprint $table) {
                $table->id();
                $table->string('label')->comment('刪掉的是哪一條邊，給人看的');
                $table->json('original')->comment('technique_implementation 刪掉前的整列');
            });
        }

        DB::table(self::BACKUP)->insert(['label' => $label, 'original' => json_encode($edge, JSON_THROW_ON_ERROR)]);

        // 讀到與刪除之間被改過（例如後台剛好指定了述詞）就對不上：丟例外，整支回滾
        $affected = DB::table('technique_implementation')
            ->where(['id' => $edge->id, 'relation_id' => $edge->relation_id])
            ->whereNull('manually_set_at')
            ->delete();
        if ($affected !== 1) {
            throw new RuntimeException("{$label}：預期刪 1 列，實際 {$affected} 列");
        }
    }

    /**
     * 照備份把刪掉的列原樣插回去（含原本的 id 與時間）。插不回去的（同一對已經又有 `usedBy`、id 被用掉、
     * 專案、技術或述詞已經不在）留在備份表並記 warning；全部還原才刪掉備份表。
     */
    public function down(): void
    {
        if (! Schema::hasTable(self::BACKUP)) {
            return;
        }

        DB::transaction(function () {
            $skipped = [];
            foreach (DB::table(self::BACKUP)->orderBy('id')->get() as $entry) {
                $original = json_decode($entry->original, true, flags: JSON_THROW_ON_ERROR);
                if (! $this->canRestore($original)) {
                    $skipped[] = $entry->label;

                    continue;
                }

                DB::table('technique_implementation')->insert($original);
                DB::table(self::BACKUP)->where('id', $entry->id)->delete();
            }

            if ($skipped === []) {
                Schema::drop(self::BACKUP);
            } else {
                Log::warning('資料修正退回：有幾條邊插不回去，留在備份表', ['skipped' => $skipped]);
            }
        });
    }

    /** @param  array<string, mixed>  $original */
    private function canRestore(array $original): bool
    {
        $pair = array_intersect_key($original, array_flip(['implementation_id', 'technique_id', 'relation_id']));

        return DB::table('implementations')->where('id', $original['implementation_id'])->exists()
            && DB::table('techniques')->where('id', $original['technique_id'])->exists()
            && DB::table('relations')->where('id', $original['relation_id'])->exists()
            && DB::table('technique_implementation')->where('id', $original['id'])->doesntExist()
            && DB::table('technique_implementation')->where($pair)->doesntExist();
    }
};
