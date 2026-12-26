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
 * 部署會因此多一個外部相依，而且這裡要的數字資料庫已經有了。這份數字要同時符合兩點才採用，不然當作沒有：
 * - 是最新一次同步寫的（`last_seen_at` 等於同步來源裡最新的時間，跟 `NomenResolver::current()` 同一個判斷）。
 *   `nomens` 只增不刪，語言統計讀取失敗或那個語言已經不在專案裡時，留下的是舊的大小。
 * - 最新一次同步在 MAX_AGE_DAYS 天內。同步每天跑，超過就是同步或影子紀錄壞了，大小可能已經過時。
 *
 * 每一條要全部符合才刪，任何一點確認不了就留著、記進 warning log 的 `kept`，不丟例外：
 * - 專案用 url、技術用 title（不分大小寫、版本留空）找，沒軟刪除而且剛好一筆。不寫死 id。技術不沿別名或「改用」往下找：
 *   Procfile 可能是 Heroku 的別名，跟過去會刪到 Heroku 那條；改名或合併過的技術找不到就留著。
 * - 這一對有 `usedBy` 的列，而且沒有任何一列是站主在後台指定過的（`manually_set_at` 有值）。
 * - `nomens` 裡這個專案沒有別的證據指到同一個技術（topic、套件清單、另一個語言名稱），不管是哪一次同步看到的。
 *   有的話這條邊就不只是語言誤判，而且刪了下次同步會照那個證據再建一條。
 * - 上面各原因自己的條件。
 *
 * 刪掉之後同步不會建回來：Hack 被同步略過、Procfile 解析成 Heroku、不到 1 KB 的語言不新增邊。專案之後長到 1 KB 以上
 * 才會再連上，那時就是真的有用到。
 *
 * 可重跑：第二次執行時邊已經不在，什麼都不改。只刪邊，不刪技術節點。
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

    public function up(): void
    {
        // 全新的資料庫沒有這些邊，不用記一整串 warning
        if (! DB::table('technique_implementation')->exists()) {
            return;
        }

        DB::transaction(function () {
            $before = DB::table('technique_implementation')->count();
            $usedBy = $this->uniqueId('relations', 'name', 'usedBy');
            $latestSync = $this->latestUsableSync();
            $deleted = [];
            $kept = [];

            foreach (self::EDGES as [$url, $title, $reason]) {
                $label = basename($url)." → {$title}";
                $decision = $usedBy === null ? '找不到述詞 usedBy' : $this->decide($url, $title, $reason, $usedBy, $latestSync);

                if (is_string($decision)) {
                    $kept[] = "{$label}（{$decision}）";

                    continue;
                }

                $this->delete($decision, $label);
                $deleted[] = $label;
            }

            $after = DB::table('technique_implementation')->count();
            if ($before - $after !== count($deleted)) {
                throw new RuntimeException('預期刪 '.count($deleted).' 列，實際少了 '.($before - $after).' 列');
            }

            if ($kept !== []) {
                Log::warning('資料修正：誤判的語言邊有幾條無法確認，沒有刪', ['kept' => $kept]);
            }
            Log::info('資料修正：刪掉誤判的語言邊', ['before' => $before, 'after' => $after, 'deleted' => $deleted]);
        });
    }

    /** @return object|string 可以刪的那一列；不能刪時是原因 */
    private function decide(string $url, string $title, string $reason, int $usedBy, ?string $latestSync): object|string
    {
        $project = $this->uniqueId('implementations', 'url', $url);
        $technique = $this->techniqueId($title);
        if ($project === null || $technique === null) {
            return '專案或技術找不到或不只一筆';
        }

        $rows = DB::table('technique_implementation')
            ->where(['implementation_id' => $project, 'technique_id' => $technique])
            ->get();
        if ($rows->whereNotNull('manually_set_at')->isNotEmpty()) {
            return '在後台指定過';
        }
        $edge = $rows->first(fn (object $row) => (int) $row->relation_id === $usedBy);
        if ($edge === null) {
            return '沒有 usedBy 的邊';
        }

        if ($this->hasOtherEvidence($project, $technique, mb_strtolower($title))) {
            return 'topic、套件清單或其他語言也指到這個技術';
        }

        $blocked = match ($reason) {
            self::MISDETECTED => null,
            self::REPLACED => $this->isUsedBy($project, self::REPLACEMENT, $usedBy) ? null : '專案沒有連到 '.self::REPLACEMENT,
            self::SMALL => $this->whyNotSmall($project, mb_strtolower($title), $latestSync),
        };

        return $blocked ?? $edge;
    }

    /** 最新一次同步的時間；沒有同步紀錄、或太舊時回 null */
    private function latestUsableSync(): ?string
    {
        $latest = DB::table('nomens')->whereIn('source', self::SYNC_SOURCES)->max('last_seen_at');

        return $latest !== null && now()->subDays(self::MAX_AGE_DAYS)->lte($latest) ? (string) $latest : null;
    }

    /** @return string|null 確認不到 1 KB 時回 null；不然是不能刪的原因 */
    private function whyNotSmall(int $project, string $language, ?string $latestSync): ?string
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

        if ($bytes === null) {
            return '沒有最近一次同步的大小';
        }

        return (int) $bytes < self::MIN_LANGUAGE_BYTES ? null : "有 {$bytes} bytes，不算太小";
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
