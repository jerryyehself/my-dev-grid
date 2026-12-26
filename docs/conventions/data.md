# 資料：migration、seeder、結構變更

## migration 還是 seeder

需要用程式碼把資料填進資料庫時，寫成 seeder（`database/seeders/`），不要寫成 migration。

- **預設資料**（分類、述詞這類程式要有才能運作的資料）**只放在 seeder**，加進 `ReferenceDataSeeder` 呼叫的 seeder 裡。部署流程在 `php artisan migrate --force` 之後自動跑 `php artisan db:seed --class=ReferenceDataSeeder --force`（`deploy/lightsail/deploy.sh`，由 `.github/workflows/deploy-lightsail.yml` 執行），新加的預設資料跟著部署進正式環境，舊資料庫不用另外寫 migration 補。本機的 `migrate:fresh --seed`（`DatabaseSeeder`）跑的也是同一支。
- **migration**：結構變更，以及修正**既有**資料（改名、改分類、合併重複），正常情況下每支只執行一次。例子：`2026_09_09_000000_reclassify_vue3_topic_from_packagetool_to_framework.php`（修正一次錯誤分類）。seeder 只會「沒有才建」，改不到已經存在的資料，所以這類修正還是寫 migration。
- **其他 seeder**：不在部署時跑，需要時手動 `php artisan db:seed --class=X`。例如 `ArticleSeeder`（文章內容，會蓋回 fixture）、`GitHubReposSnapshotSeeder`（沒有 GitHub API 時的替代資料）、`RepoLineageRelationsSeeder`（要先有同步進來的 repo）。
- **舊做法，不要再用**：在部署會自動跑 seeder 之前，新增的預設資料要 migration、seeder 各放一份（migration 補舊資料庫、seeder 建新資料庫，再用測試檢查兩份一致），例如 `2026_09_30_190100_add_technique_version_relations.php`＋`RelationSeeder`＋`RelationSourceVocabularyTest`。已經跑過的 migration 留著不刪，`RelationSeeder` 也還在讀它的常數；之後新增預設資料只改 seeder。

加進 `ReferenceDataSeeder` 的 seeder，每次部署都會在已經有資料的正式環境跑，要符合 `ReferenceDataSeeder` 的 PHPDoc 列的條件：可以重跑、不蓋掉後台改過的內容、不把後台刪掉的建回來、不打外部服務、不讀密鑰、不建立使用者。另外，seeder 跑完到新版上線之間，舊版程式已經讀得到新的預設資料，所以預設資料也只能新增，而且要讓上一版程式讀得懂（跟下面「結構變更的順序」同一個道理）。

## 寫 migration

- 用匿名類別（`return new class extends Migration`），在類別的 PHPDoc 寫為什麼要改。
- （提議）新欄位加 `->comment('…')`，寫這一欄存什麼：`$table->text('body')->comment('內文（Markdown 原文）')`。目前 29 支 migration 裡有 12 支這樣做。
- 修正資料的 migration：
  - 用 `DB::table()`，不要用 `App\Models`。model 之後會改，migration 要能在任何時間點跑出一樣的結果。現有的資料修正 migration 都是這樣寫。
  - 需要的對照表寫成 migration 自己的常數，當成當時的快照，不要引用程式裡的常數：`2026_09_30_190200_merge_duplicate_techniques.php` 的 `AUTHORITY`。
  - 全新的資料庫要能直接跑過：資料不存在時就跳過（`if (! DB::table('techniques')->exists()) return;`）。
  - 有 `down()`。會刪資料或改寫資料的，先把原值備份到暫存表，`down()` 照備份還原（`merge_duplicate_techniques` 的 `technique_merge_backups`）。
    - 例外：只改寫少數幾列，舊值能由 `up()` 的篩選條件唯一決定（例如固定常數），而且改過的列帶有記號、`down()` 能憑記號精確找回並還原時，可以不建備份表。`2026_12_12_000000_change_vitest_and_postgresql_edges_to_used_by.php` 是這種情況：舊值固定是 `subjectOfProject`、`manually_set_at` 為 null，`down()` 只還原帶 `manually_set_at = 2026-12-12 00:00:00` 的列。舊值不固定、或找不回是哪幾列改過的，照上面建備份表。
  - 補一個測試，跑 `up()`、`down()` 驗證資料：`FixUsesRelationDirectionMigrationTest`、`MergeDuplicateTechniquesMigrationTest`。
- README 兩張 ER 圖（`docs/readme/er_model_*.svg`）不畫資料表與欄位：概念圖畫基礎類別與基礎述詞，機制圖畫類別階層、述詞三元組與兩種邊。只有這些改變時（新增或刪除基礎類別、基礎述詞，或改變述詞、邊的組成方式），同一個 PR 一起改圖，子類與子述詞的表格也一起改；當下改不了，就開 issue 寫明圖上哪裡要改。只加欄位或資料表不用改圖。
- 想看這一支 migration 前後的結構差異（資料表、欄位、索引、外鍵），在本機跑 `scripts/migration-schema-diff.sh <migration>`，用法與限制見 [`docs/zero-downtime-migrations.md`](../zero-downtime-migrations.md) §5.5。

## 改寫正式環境既有資料的 migration

上面「寫 migration」管每一支資料修正 migration 都要有的做法；這一節是**會改寫或刪除正式環境既有的列**的 migration 多加的四條。只改結構、不碰既有列的不用看。這類 migration 寫的時候看到的資料，跟上線那天資料庫裡的資料不一定一樣（後台改過、同步改過、中間又有別的 migration），所以每一步都要驗證，不能靠「應該是這樣」。

- **條件式寫入，並核對筆數**：`UPDATE`／`DELETE` 的 `WHERE` 除了挑出列，還要把預期的舊值一起寫進去（舊的述詞、舊的欄位值；那一列不該被人改過的話，加 `manually_set_at` 仍是 null），舊值對不上的列就不動。寫完拿回傳的筆數跟預期比，不一樣就丟例外，讓 transaction 整個回滾，不要只記一筆 log 就繼續。

  ```php
  $affected = DB::table('technique_implementation')
      ->where('id', $row->id)
      ->where('relation_id', $oldRelationId)  // 舊值還是預期的那個
      ->whereNull('manually_set_at')          // 沒被後台指定過
      ->update(['relation_id' => $newRelationId]);

  if ($affected !== 1) {
      throw new RuntimeException("預期改 1 列，實際 {$affected} 列");
  }
  ```

  全新的資料庫或測試環境本來就沒有這些資料，照上面的規則先整批跳過；「資料庫有資料、但對不上預期」才是要丟例外的情況，不要跟「沒有資料」混成同一種跳過。
- **上線前唯讀預檢**：合併進 `main`（上線）之前，用只讀的查詢（`SELECT`）對正式環境資料列出 migration 會動到的每一列（id、舊值、`manually_set_at`、是否已停用），跟預期的筆數與內容逐列對過。對到 0 筆、或比預期多，都**停止上線**，回頭改 migration 或預期，不要在 log 留一筆 warning 就放行。列出的列是正式資料，記進內部上線紀錄，PR 說明只寫已確認筆數吻合，不貼列的內容。
- **回滾依據是實際改過的列**：`up()` 實際改了哪幾列、原值是什麼，要記下來：id 與原值存進備份表，或寫進 log 的 JSON，`down()` 照那份記錄還原。不要用「所有 `manually_set_at` 等於某個固定時間」這類共用記號去反推改過哪些列：同一個時間值可能也出現在別支 migration、或原本就有那個值的列上，還原時會連不相干的列一起改。「寫 migration」裡憑記號還原的例外，只適用舊值固定、改的列又很少的情況；`up()` 是依條件篩選、改了哪幾列要看資料才知道的，照這一條記 id 與原值。
- **選列要把大小寫、版本、別名、改用鏈算進去**：同一個技術或述詞在資料裡可能有不同大小寫、分版本的另一筆（正式名含版本）、已被合併成別名的舊名、已停用而改用另一筆的情況。用小寫字串完全相等去比，會漏列，也會選到已經停用的那一筆。判斷「這個名稱指的是哪一筆」用現有的邏輯，不要自己寫一份比對：
  - 述詞：`Relation::resolveByName()`，沿「改用」往下找到仍在使用的那一條。
  - 技術：名稱比對的鍵是 `NomenResolver::normalize()`，別名在 `res_labels`（`TechniqueMerger` 合併時把舊正式名寫成隱藏別名）；停用的技術沿 `Technique::replacementPath()`／`inUse()` 找到仍在使用的那一筆。
  - migration 本身不引用 `App\Models`（見上面「寫 migration」），所以不是在 migration 裡呼叫這些方法：預檢時用它們（例如在 `php artisan tinker`）找出會選到的列，migration 裡用 `DB::table()` 把同樣的條件寫出來（`res_labels.normalized`、`deprecated_at`、`replaced_by_id`），再用預檢的結果核對兩邊選到同一批列。

## 寫 seeder

- 要能重跑：跑兩次不能多出資料、不能蓋掉後台改過的內容、不能把後台刪掉的建回來。可以在後台編輯的資料，用 `withTrashed()->firstOrCreate(['name' => …], …)`（`ScopeSeeder`、`RelationSeeder`）；內容完全由 fixture 決定的，用 `updateOrCreate`（`ArticleSeeder`，所以不能在部署時跑）。由 `SeederIdempotencyTest`、`ReferenceDataSeederTest` 守住。
- 資料之間的連結（例如述詞的反向關係）也算後台可以改的內容：只在這次新建的那一筆上設，兩筆都早就存在就不動（`RelationSeeder::pairReverse()`）。
- 以 name 為鍵的限制：後台把預設資料改名之後，seeder 找不到原本的名字，下次部署會用原名再建一筆。預設資料要改名，改 seeder 裡的名字，既有的那一筆另寫 migration 改。
- 不要寫死資料的 id。SQLite 測試每次 rollback 會重設流水號，PostgreSQL 的 sequence 不會，寫死的 id 只在 SQLite 上剛好會過。用名稱查 id：`Scope::where('name', 'project')->value('id')`。

## 軟刪除

- `Scope`、`Relation`、`Documentation`、`Technique`、`Implementation` 都用 `SoftDeletes`。
- 用 query builder（`DB::table()`、`DB::query()`）查這些表時，全域 scope 不會生效，每個查詢都要自己加 `whereNull('deleted_at')`（`RelationEdgeQuery`）。

## 結構變更的順序

migration 跑完到新版上線之間，舊版程式還在用新的資料庫結構接流量，所以只做向下相容的新增（加欄位、加資料表、加索引），刪除或改名欄位要分次上線。「一次上線」就是一次部署，部署只發生在合進 `main` 的時候（`CLAUDE.md`「分支策略」）。

- 回填或刪除資料的 migration：PR 裡記錄執行前後的筆數，說明怎麼確認影響範圍正確；大量改寫資料時，先用查詢確認筆數再動手。
- 會刪資料的 migration 第一次在正式環境跑之前，先照 [`zero-downtime-migrations.md`](../zero-downtime-migrations.md) §6.3 做一次備份：正式資料庫跑在 Lightsail 主機的 docker compose 裡，不是代管資料庫，主機有沒有開自動快照〔未驗證〕。

每種變更的分次步驟、PostgreSQL 的鎖與 `lock_timeout`、用 `->online()` 建索引、回滾、合併前的檢查清單，都在 [`docs/zero-downtime-migrations.md`](../zero-downtime-migrations.md)，不要在這裡重寫一份。回滾方式與資料安全檢查寫進內部上線紀錄、PR 說明只寫已依內部清單完成，見 `CLAUDE.md`「高風險改動與資料庫結構變更」。

## 資料歸屬

每種資料、欄位、關係聽誰的。表中的名稱是守住規則的程式或測試（`app/`、`database/seeders/`、`tests/` 底下的檔名），標「沒有測試」的改壞了不會被抓到。這一節只指路；改規則時一起改這裡。

- **站主**：登入後台的人。
- **同步**：GitHub 同步（`SaveReposDataService`）。
- **匯入**：把文章來源 repo 的原稿匯進網站（`ArticleSourceService`）。
- **文章**：有 `article_contents` 的作品（`Implementation::isArticle()`）。它不是專案，同步與實作端點的寫入都不碰它（`ArticleWorkWriteTest`）。

### 每種資料聽誰的

| 資料與欄位 | 以誰為準 | 誰寫 | 衝突時 | 守住的地方 |
| --- | --- | --- | --- | --- |
| 文章的標題、日期、內文 | 網站；原稿只單向匯入 | 匯入、後台（`DocumentationWriter`） | 站上改過的贏，匯入要明確選擇覆蓋 | `ArticleSourceImportTest` |
| 文章的發布狀態 | 網站 | 後台；匯入的新文章是草稿 | 更新匯入不改它 | `ArticleSourceImportTest` |
| 引文建立的文件（`citation_key` 有值）的標題 | 原稿指定的標題；沒指定的聽網站 | 引文同步（`ArticleCitationLinker`）、後台 | 原稿指定的會蓋掉後台改的；沒指定的，後台改過就不動 | `ArticleSourceCitationsTest`、`SyncArticleCitationsCommandTest` |
| 引文建立的文件的公開與否 | 引用它的文章 | 程式 | 至少一篇已發布的文章引用才公開；後台改的會在下次重算時蓋掉 | `DocumentationCitationSyncTest` |
| 官方文件站 | 網址與初始標題在 `SaveReposDataService::OFFICIAL_DOCS`，建立後聽網站 | 同步建立（已發布）、後台 | 同步不改後台改的標題與公開與否。引文先建的那一筆（`citation_key` 有值），公開與否跟著引用它的文章。網址是同步認它的鍵，改了會另建一筆 | 標題：`SaveReposDataServiceTest`；公開與否：`SaveReposDataService`，沒有測試 |
| 其他外部文件 | 網站 | 後台、資料修正 migration | 引文對到同一個網址時共用這一筆，不改它 | `ArticleSourceCitationsTest` |
| 技術的正式名與版本 | 資料庫：同步不改既有的名稱，對照表有列的也一樣 | 同步與 `TechniqueSeeder`（只建新的）、後台、資料修正 migration | 改過名而舊名是別名時，同步照用新名。改名的做法見表下 | `SaveReposDataVocabularyTest` |
| 技術的分類 | 資料庫 | 同步只在建立時給；之後是後台 | 同步不改既有的分類 | `SaveReposDataService` |
| 技術的停用與合併 | 資料庫 | 後台（`TechniqueMerger`）、資料修正 migration | 同步改連改用對象；停用又沒有改用對象的跳過 | `TechniqueDeprecationTest`、`SaveReposDataVocabularyTest` |
| GitHub 來的專案的標題、說明、網址、分類、建立時間、是否維護 | GitHub | 同步 | 同步蓋掉後台改的 | `SaveReposDataService::save_repos_content()`；覆蓋只有標題有測試（`SaveReposDataServiceTest`） |
| 專案的公開與否、副標題 | 網站 | 後台 | 同步不寫這兩欄 | `SaveReposDataService::save_repos_content()`，沒有測試 |
| 分類與述詞 | 資料庫；seeder 只給初始值 | 部署時的 seeder（只補缺的）、後台、資料修正 migration | 後台贏。被引用的述詞不能改身分欄位；程式用名稱找的分類（例如 `work`、`project`）不要改名 | `ReferenceDataSeederTest`、`RelationReferenceLockTest` |
| 技術的別名（`res_labels`） | 資料庫 | 合併技術（`TechniqueMerger`）、資料修正 migration；沒有編輯端點 | 同步讀它，匯入的 `about_techniques` 不讀 | `SaveReposDataVocabularyTest`、`TechniqueDeprecationTest`、`ArticleAboutLinker` |
| 段落單位（`article_units`） | 從文章內文推出來 | 匯入與後台存文章（`ArticleUnitSync`），不直接編輯 | 重切時以內文為準；原稿拿掉的只標成移除 | `ArticleUnitSyncTest` |
| 讀到的名稱字串（`nomens`） | GitHub 與原稿的原文 | 同步與匯入（`NomenRecorder`） | 只是紀錄，不影響邊；對到哪個節點每次重算 | `NomenShadowEdgeSnapshotTest`、`NomenShadowRecordingTest` |

手動跑 `ArticleSeeder` 會把同名文章的內文與日期蓋回附帶的原稿、草稿改回已發布，不重切段落單位、不重讀來源節；已刪除的不復活。部署不跑它。

**技術改名**：資料列與程式的對照表要在同一次上線一起改，不要只改一邊。

- `SaveReposDataService` 的 `AUTHORITY`、`FRAMEWORK_BASE_LANGUAGE`、`OFFICIAL_DOCS`（後兩張用技術名稱查，要加上新名的鍵）。
- `config/package_technologies.php`。
- `PackageTechniqueMap::VERSIONED_TECHNIQUES`（有分版本的技術，用小寫名稱比對）：漏改的話，專案會連到沒有版本的那一筆，而且不會報錯。
- `TechniqueSeeder`：它用名稱找預設節點，沒改會用舊名再建一筆。
- `techniques`（含各版本）與 `res_labels`（舊名寫成別名，每個版本各一筆）。
- 文章原稿的 `about_techniques`：匯入只比對顯示名稱、不讀別名（`ArticleAboutLinker`）。
- 前端 repo 的 `src/features/projects/projectTechIcons.ts`：用名稱找圖示，漏改的話圖示會不見。

### 目前在用的述詞

述詞寫的是連結實際存的方向；反向述詞是反著讀的名稱。

| 述詞 | 歸哪種資料 | 證據在哪 | 衝突時 | 守住的地方 |
| --- | --- | --- | --- | --- |
| `usedBy`、`subjectOfProject`（技術 → 專案） | 專案 | GitHub 的語言、套件清單是 `usedBy`；只出現在 topic 的是 `subjectOfProject` | 站主指定過的贏（`manually_set_at`）。否則同步只升成 `usedBy`、不降、不刪 | `SaveReposDataEvidencePredicateTest`、`ImplementationTechniquePredicateApiTest` |
| `isBasisFor`（文件 → 專案） | 專案 | 站主判斷 | 只由後台或資料修正 migration 寫；有這條的專案，同步不寫技術邊 | `SaveReposDataEvidencePredicateTest` |
| `requires`、`isVersionOf` | 技術 | 程式的對照表與套件版本 | 同步只補缺的；刪掉會補回 | `SaveReposDataServiceTest`、`TechniqueAuthorityTest`；補回沒有測試 |
| `specs`（官方文件 → 技術） | 技術 | `OFFICIAL_DOCS` | 同步再讀到那個技術時設回 `specs`，後台改過述詞或刪掉都一樣 | `SaveReposDataService::link_official_docs()`，沒有測試 |
| `broader`、`related` | 技術 | 站主判斷 | 只有站主寫，同步不碰 | `SemanticTechniqueEdges`、`TechniqueSemanticRelationTest`；同步不碰沒有測試 |
| `techniqueDiscussedBy`（技術 → 文章）、`discussesProject`（文章 → 專案） | 文章 | 原稿 front matter 的 `about_techniques`、`about_projects`；後台文章編輯 | 匯入只加、不刪不改。後台拿掉但原稿還列著，下次更新匯入會加回來 | `ArticleSourceAboutRelationsTest`、`ArticleWorkWriteTest`；加回來沒有測試 |
| `documentReferencedBy`（文件 → 文章） | 文章 | 內文的來源節 | 來源節是唯一依據，拿掉一項就刪那條邊 | `ArticleSourceCitationsTest` |
| `influencesProject`（文章 → 專案） | 文章 | 站主判斷：做法已經被專案採用 | 只在後台手動連 | `ArticleWorkWriteTest` |
| 專案之間的沿革（`descendantOf`、`accompanies`、`precedes`） | 專案 | 站主判斷 | 只由手動 seeder 或資料修正 migration 寫 | `RepoLineageRelationsSeederTest` |

其他述詞沒有自動來源，只有手動寫。`referencesWork`（文章引用文章）已有定義，還沒有程式在寫。同步與文章匯入依名稱取用的述詞列在 `Relation::SYSTEM_PREDICATES`，棄用時要指定改用對象（`DeprecatedSystemPredicateTest`）；`broader`、`related`、`influencesProject` 也用名稱找，但不在裡面。

### 新增與移除

- **新增一種資料或述詞時，逐一檢查讀它的輸出**：圖譜與最短路徑（`GraphController`）、首頁版面（`HomeGraphLayout`）、清單與單筆端點、分類與述詞的計數和邊清單（`ScopeController`、`RelationEdgeQuery`）、訪客看不看得到草稿與不公開的資料（`GuestApiSweepTest`、`VisibleCountsTest`），以及前端的首頁、清單與圖譜頁。同步或文章匯入要依名稱取用的新述詞，加進 `Relation::SYSTEM_PREDICATES`。
- **同步在管的資料不要刪**：同步查詢不看已軟刪除的列，刪掉的專案、技術、官方文件站，下次同步只要還看得到就會另建一筆（沒有測試）。專案改成不公開，技術停用，官方文件站改成草稿（只對同步建的那一筆有效；引文先建的，下次重算會再公開）。
- 同步建的邊刪掉，證據還在通常會補回（沒有測試）。要改專案與技術的關係，在後台指定述詞（`ManualTechniqueEdges`），不要刪邊。
