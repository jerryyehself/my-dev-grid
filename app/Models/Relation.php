<?php

namespace App\Models;

use App\Exceptions\RelationLockedException;
use App\Traits\ResolvesPositiveIntegerRouteKeys;
use App\Traits\SetCURIEAttribute;
use Closure;
use Database\Factories\RelationFactory;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @property Carbon|null $deprecated_at 棄用時間，null 代表仍在使用（見 deprecate()）
 */
class Relation extends Model
{
    /** @use HasFactory<RelationFactory> */
    use HasFactory, ResolvesPositiveIntegerRouteKeys, SetCURIEAttribute, SoftDeletes;

    protected $fillable = [
        'subject_id',
        'object_id',
        'parent_class',
        'class_number',
        'call_number',
        'name',
        'note',
        'source_vocabulary',
        'source_term',
        'reverse_id',
    ];

    protected $dateFormat = 'Y-m-d H:i:s';

    protected $appends = ['ReferenceCode', 'NewChildCallNumber'];

    /**
     * 同步與文章匯入依名稱取用的述詞。
     *
     * `isBasisFor` 不是同步寫的，是同步讀的：專案有這條連結（改作自外部 repo）就不寫技術邊。
     *
     * `references` 是文章存成文件時引文要寫的：文章 references 它來源節列的單頁（見 `ArticleCitationLinker`）。
     *
     * `techniqueDiscussedBy`、`discussesProject`、`documentReferencedBy`、`referencesWork` 是文章存成
     * 作品時要寫的（`referencesWork` 還沒有程式在寫），列的是連線實際存的那個方向；反向由 isUsedByProgram() 一併算進去。
     * `influencesProject` 由後台手動連，不在這裡。
     *
     * 這幾條可以棄用；棄用後程式改用它的改用對象（見 resolveByName()），所以棄用時一定要指定
     * 改用對象（見 isUsedByProgram()）。新增依名稱取用的述詞時要加進這裡。
     *
     * @var list<string>
     */
    public const SYSTEM_PREDICATES = ['usedBy', 'subjectOfProject', 'requires', 'specs', 'isVersionOf', 'about', 'aboutProject', 'isBasisFor', 'references', 'techniqueDiscussedBy', 'discussesProject', 'documentReferencedBy', 'referencesWork'];

    /** resolveByName() 沿「改用」往下找的步數上限。正常資料不會有環（見 ReplacementIsCompatible），這是防直接改資料庫的情況。 */
    private const MAX_REPLACEMENT_HOPS = 10;

    /**
     * deprecated_at 與 replaced_by_id 刻意不在 $fillable 裡：只有 deprecate()／undeprecate() 會寫，
     * `PUT /api/relations/{relation}` 的 update($validated) 碰不到，舊版前端送整份表單也不會把棄用清掉。
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['deprecated_at' => 'datetime'];
    }

    /**
     * 一旦 Relation 被既有的 pivot 連結參照，它的身分欄位
     * （subject_id／object_id／name／class_number／call_number／parent_class）就會
     * 鎖定為唯讀，只有 note 還能修改。語意只會往前演進（新增子關係）或消失（軟刪除），
     * 不會原地修改。
     *
     * `parent_class` 的語意鎖死為「且僅為 rdfs:subPropertyOf」（真正的子謂詞：
     * 這個關係的每一筆事實都必然蘊含父關係成立）。明確排除兩種常見誤用：
     * - 反向關係（A 的 reverse 是 B）——用 reverse_id 表達，不是 parent_class。
     * - 同組代表／群組聚合——用 class_number（+ call_number 當純流水號）表達，
     *   不是 parent_class。
     * 只有在「同一個既有謂詞真的出現 2 個以上子變體，且每個子變體的每一筆
     * 事實都確實蘊含父謂詞，且確實有查詢需要一次撈出父謂詞下所有子變體」
     * 三個條件同時成立時，才用 parent_class 建立真正的子謂詞；否則優先維持
     * 平輩，在 note 裡用散文交叉引用（比照 SPDX RelationshipType 的做法）。
     */
    /** isReferenced() 要查的四張連結表,同時也是 scopeWithReferenceCounts() 預載的對象。 */
    public const LINK_RELATIONS = [
        'documentationImplementationLinks',
        'documentationTechniqueLinks',
        'techniqueImplementationLinks',
        'entityRelations',
    ];

    /** 另外預載的「看得到的邊數」（跟邊清單同一套規則），欄位名是在原本的 `*_count` 前面加這個前綴。 */
    public const VISIBLE_COUNT_PREFIX = 'visible_';

    /**
     * 三張 pivot 連結表的兩端：外鍵欄位 => 實體型別。`entity_relations` 兩端同型別，由 `onlyEdgesVisibleToViewer()` 另外處理。
     */
    private const PIVOT_ENDPOINTS = [
        'documentationImplementationLinks' => ['documentation_id' => 'documentation', 'implementation_id' => 'implementation'],
        'documentationTechniqueLinks' => ['documentation_id' => 'documentation', 'technique_id' => 'technique'],
        'techniqueImplementationLinks' => ['technique_id' => 'technique', 'implementation_id' => 'implementation'],
    ];

    public const LOCKED_FIELDS = ['subject_id', 'object_id', 'name', 'class_number', 'call_number', 'parent_class'];

    /**
     * Relation 互斥性檢查——尚未實作，研究依據記在這裡（2026-09-14）。
     * 待決項目：要不要做「幫每個 relation 標互斥分組、儲存時
     * 驗證」（例如 descendantOf/accompanies/precedes 三選一，理論上不該同時成立）。
     *
     * 查過的理論依據：
     * - OWL 2 有正式機制 owl:propertyDisjointWith／owl:AllDisjointProperties，
     *   宣告屬性互斥（同一對實體不能同時具備兩個互斥屬性）。
     *   https://www.w3.org/TR/owl-ref/
     *   https://www.w3.org/2007/OWL/wiki/FullSemanticsDisjointProperties
     *   （查不到這個機制在實際 production ontology 裡的普及率統計，不編造數字）
     * - 索引典標準（ISO 25964、SKOS）只定義等同／層級／關聯三大類關係，
     *   沒有找到「互斥關係類型」被正式定義過。
     *   https://en.wikipedia.org/wiki/Thesaurus_(information_retrieval)
     * - 結論：本體論有正式概念可參照命名/語意，但沒有「大家都這樣做」的
     *   普及先例可以直接抄；索引典完全沒有對應概念。
     *
     * 查過的「客觀判斷互斥性」方法論（不是純人工主觀貼標籤）：
     * - Enriching Ontologies with Disjointness Axioms using LLMs
     *   https://arxiv.org/html/2410.03235v1
     *   邏輯推理＋LLM 混合，三層：(1) 既有類別層級關係推導（子類的子類也互斥）
     *   (2) 查資料庫是否存在「同時具備兩者」的真實個體 (3) 前兩者都無法確定
     *   才調用 LLM 語意判斷。DBpedia 實驗：51 萬個互斥軸，約 98% 類別參與。
     * - Learning Disjointness Axioms With Association Rule Mining
     *   https://link.springer.com/chapter/10.1007/978-3-662-45495-4_3
     *
     * 對照這個專案現況，兩個方法目前都證據力不足，不是方法本身有問題：
     * - 「邏輯推導」用不上：目前沒有任何一筆真實 relation 設定非 null 的
     *   parent_class（唯一有賦值的地方是 RelationSeeder.php 裡一段被註解掉、
     *   從未執行的隨機測試資料生成函式），沒有階層資料可以推。
     * - 「資料共現檢查」證據力弱：這個專案只有 14 條 relation 定義，資料規模
     *   遠小於論文用的 DBpedia，「沒觀察到共存」在這種樣本數下大機率只是
     *   資料太少還沒遇到，不是真的互斥的可靠證據。
     * - LLM 語意判斷因成本考量，使用者選擇先不掛。
     *
     * 尚未定案是否要做；若要做，先從資料共現檢查起步（唯一目前有材料可用的
     * 方法），明確標註其證據力弱、僅供參考，不當作確定結論。
     */
    protected static function booted()
    {
        static::updating(function (Relation $relation) {
            if (! $relation->isReferenced()) {
                return;
            }

            $lockedChanges = array_intersect(array_keys($relation->getDirty()), self::LOCKED_FIELDS);

            if (! empty($lockedChanges)) {
                throw new RelationLockedException($lockedChanges);
            }
        });

        // reverse_id 一定要雙向。見下方 syncReverse() 的註解。
        static::saved(function (Relation $relation) {
            $relation->syncReverse();
        });
    }

    /**
     * 把 reverse_id 的配對補成雙向。
     *
     * 這張表的不變量是：**reverse_id 要嘛是 null，要嘛指向一條回指自己的關係**，
     * 不存在「A 指向 B、但 B 指向別人（或誰都不指）」這種單向狀態。圖譜的每一條邊
     * 都必須帶述詞（三張 pivot 表與 entity_relations 都有 relation_id），述詞的反向
     * 壞掉，圖就會變成單向的。
     *
     * 在此之前，這個不變量**沒有任何東西在維護**——15 條之所以全部成對，純粹是因為
     * RelationSeeder 剛好寫對了。StoreRelationRequest 的 reverse_id 只有
     * `nullable|exists:relations,id`，可以建出單向指過去的關係；booted() 原本只在
     * updating 時擋 LOCKED_FIELDS，跟配對無關。開放 CRUD 介面讓人手動建 relation 之後，
     * 這個洞就會被踩到，所以在介面上線之前補（2026-09-16）。
     *
     * 對稱關係（reverse_id 指向自己）是合法的、而且實際存在：`accompanies`
     * （id 13，Impl→Impl，class 22 call 20）的 reverse_id 就是它自己——
     * A accompanies B 等價於 B accompanies A，不需要第二條。這種情況直接跳過，
     * 因為它本來就已經滿足不變量。
     *
     * 用 saveQuietly() 寫回去，避免再觸發一次 saved 造成無限遞迴；reverse_id 不在
     * LOCKED_FIELDS 裡，所以即使對方已被引用（isReferenced）也允許補上配對。
     *
     * **解除配對也必須是雙向的**（2026-09-17 補）。原本這個方法遇到 reverse_id 為 null
     * 就直接 return，結果是把 A 的反向清空之後，B 還指著 A——正是這個方法存在要消滅的
     * 單向狀態。編輯介面上「有沒有反向關係」是一個 checkbox，勾掉就是把 reverse_id 設回
     * null，所以這條路徑是日常操作，不是邊角案例。
     */
    public function syncReverse(): void
    {
        // 先解除舊伴侶：任何「指著我、但我已經不指它」的關係都要斷開，
        // 否則清空或改指別人之後會留下單向的殘骸。
        static::where('reverse_id', $this->id)
            ->where('id', '!=', $this->id)
            ->when($this->reverse_id, fn ($q) => $q->where('id', '!=', $this->reverse_id))
            ->get()
            ->each(function (self $orphan) {
                $orphan->reverse_id = null;
                $orphan->saveQuietly();
            });

        if (is_null($this->reverse_id) || $this->reverse_id === $this->id) {
            return;
        }

        $reverse = static::find($this->reverse_id);

        if ($reverse && $reverse->reverse_id !== $this->id) {
            $reverse->reverse_id = $this->id;
            $reverse->saveQuietly();
        }
    }

    /**
     * 反向關係本身。
     *
     * 在此之前只有裸的 reverse_id 欄位，於是 syncReverse()、ReverseIsAvailable
     * 各自手動 find() 一次，而 RelationResource 也只吐得出 id——前端要顯示
     * 「這條的反向是 specifiedBy」就得自己再查一次。清單頁 ->with('reverse')
     * 也能一併避開 N+1。
     *
     * belongsTo 會套用 Relation 自己的 SoftDeletes，所以指向一筆已軟刪除的關係時
     * 這裡解析成 null，而不是回傳一筆前端看不到的資料。
     */
    public function reverse()
    {
        return $this->belongsTo(self::class, 'reverse_id');
    }

    /**
     * 棄用後改用的述詞。跟 reverse() 一樣會套 SoftDeletes，指到已軟刪除的述詞時解析成 null；
     * 被設為改用對象的述詞不能刪（見 referenceCountsForBatchDeletion()），正常不會發生。
     */
    /** @return BelongsTo<self, $this> */
    public function replacedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaced_by_id');
    }

    public function isDeprecated(): bool
    {
        return $this->deprecated_at !== null;
    }

    /**
     * 標為棄用，可指定改用對象；反向那條一起棄用。
     *
     * 不變量：有反向的述詞，兩邊的 deprecated_at 同為 null 或同為非 null；replaced_by_id 兩邊
     * 要嘛都是 null，要嘛互為反向（A 改用 X，A 的反向就改用 X 的反向）。邊只存單向，反著讀時
     * 顯示的是反向的名字，只棄用一邊等於同一批事實正著讀是棄用、反著讀是使用中。
     * 改用對象的形狀（有沒有反向、是不是對稱）由 ReplacementIsCompatible 先檢查過。
     *
     * 已經棄用的再送一次，保留原本的棄用時間，只更新改用對象。兩筆都用 save()，不用 saveQuietly()：
     * 稽核紀錄（AdminAudit）是 model observer，saveQuietly() 會讓反向那筆的紀錄消失。
     */
    public function deprecate(?self $replacement): void
    {
        DB::transaction(function () use ($replacement) {
            $this->lockForDeprecation($replacement);
            $now = now();
            $this->markDeprecation($this->deprecated_at ?? $now, $replacement?->id);

            $reverse = $this->pairedReverse();
            if ($reverse) {
                $reverse->markDeprecation($reverse->deprecated_at ?? $now, $replacement?->reverse_id);
            }
        });
    }

    /** 取消棄用，連同改用對象一起清掉；反向那條一起取消。理由同 deprecate()。 */
    public function undeprecate(): void
    {
        DB::transaction(function () {
            $this->lockForDeprecation(null);
            $this->markDeprecation(null, null);
            $this->pairedReverse()?->markDeprecation(null, null);
        });
    }

    /**
     * 寫入之前，依 id 順序一次鎖住這次會改到或指到的述詞：自己、反向、改用對象與它的反向。
     *
     * 後台新增、刪除技術之間的上下位與相關、合併技術，都依 id 順序鎖住 broader／narrower／related
     * （`SemanticTechniqueEdges::lockPredicates()`）。這裡如果照「先存自己、再存反向」各自上鎖，棄用 narrower
     * 時會先鎖 narrower、再鎖 broader，跟那邊的順序相反，PostgreSQL 上兩邊同時進行可能死結。
     * 改用對象也要一起鎖：`replaced_by_id` 有外鍵，寫入時 PostgreSQL 會對被指到的那列拿 FOR KEY SHARE。
     * SQLite 沒有列鎖，`lockForUpdate()` 不起作用；SQLite 的寫入本來就一次只有一個。
     */
    private function lockForDeprecation(?self $replacement): void
    {
        $ids = array_values(array_unique(array_map('intval', array_filter([$this->id, $this->reverse_id, $replacement?->id, $replacement?->reverse_id]))));

        static::withTrashed()->whereKey($ids)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    private function markDeprecation(mixed $deprecatedAt, ?int $replacedById): void
    {
        $this->deprecated_at = $deprecatedAt;
        $this->replaced_by_id = $replacedById;
        $this->save();
    }

    /** 反向那一條；沒有反向、反向是自己（對稱），或反向已軟刪除時是 null。 */
    private function pairedReverse(): ?self
    {
        if (is_null($this->reverse_id) || $this->reverse_id === $this->id) {
            return null;
        }

        return static::find($this->reverse_id);
    }

    /**
     * 依名稱取程式要用的述詞：名稱對應的述詞已棄用、而且有改用對象時，沿「改用」往下找到
     * 仍在使用的那一條。同步與文章匯入都透過這裡取 SYSTEM_PREDICATES 裡的述詞。
     *
     * 找不到名稱回 null。回傳的述詞仍是棄用狀態，代表沒辦法往下走（沒有改用對象、改用對象
     * 已被刪除，或改用形成環），由呼叫端決定怎麼處理。
     */
    public static function resolveByName(string $name): ?self
    {
        $path = self::resolutionPathByName($name);

        return $path === [] ? null : $path[array_key_last($path)];
    }

    /**
     * 名稱對應的述詞，以及從它沿「改用」走過的每一條（含終點）。名稱不存在時是空陣列。
     *
     * @return list<self>
     */
    private static function resolutionPathByName(string $name): array
    {
        $start = static::where('name', $name)->first();

        return $start === null ? [] : self::replacementPath($start, fn (int $id) => static::find($id));
    }

    /**
     * 從 $relation 沿「改用」往下走過的述詞，第一個是 $relation 自己。
     *
     * 停在：仍在使用的、已棄用但沒有改用對象的、改用對象找不到的（已刪除），或走滿 MAX_REPLACEMENT_HOPS 步。
     *
     * @param  callable(int): (self|null)  $find  依 id 取述詞；可以傳查資料庫的，也可以傳查已載入清單的
     * @return non-empty-list<self>
     */
    public static function replacementPath(self $relation, callable $find): array
    {
        $path = [$relation];

        for ($hops = 0; $relation->isDeprecated() && $relation->replaced_by_id !== null && $hops < self::MAX_REPLACEMENT_HOPS; $hops++) {
            $relation = $find((int) $relation->replaced_by_id);
            if ($relation === null) {
                break;
            }
            $path[] = $relation;
        }

        return $path;
    }

    /**
     * 建議改用的述詞：沿「改用」往下找到仍在使用的那一條。直接的改用對象後來也棄用時，
     * 建議它的改用對象，不建議一條同樣用不了的。沒有改用對象，或一路都是棄用的，回 null。
     *
     * @param  callable(int): (self|null)|null  $find  同 replacementPath()；不給就查資料庫
     */
    public function finalReplacement(?callable $find = null): ?self
    {
        if (! $this->isDeprecated() || $this->replaced_by_id === null) {
            return null;
        }

        $path = self::replacementPath($this, $find ?? fn (int $id) => static::find($id));
        $last = $path[array_key_last($path)];

        return $last->id !== $this->id && ! $last->isDeprecated() ? $last : null;
    }

    /**
     * 沿「改用」解析後會落在 $targetId 的述詞 id（含它自己）。
     *
     * 同步判斷「這一對節點是不是已經有這種邊」用：棄用前用舊述詞建的邊，跟改用對象是同一件事，
     * 不要再長一條，也不要把舊的那條改寫掉。
     *
     * @return list<int>
     */
    public static function idsResolvingTo(int $targetId): array
    {
        $byId = static::all()->keyBy('id');

        return $byId
            ->filter(function (self $relation) use ($byId, $targetId) {
                $path = self::replacementPath($relation, fn (int $id) => $byId->get($id));

                return $path[array_key_last($path)]->id === $targetId;
            })
            ->keys()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * 這條述詞（或它的反向）在不在程式依名稱取用的解析路徑上：起點（SYSTEM_PREDICATES 本身）、
     * 中間被改用過的，以及終點（同步此刻實際寫的那條）。
     *
     * 這些述詞棄用時一定要指定改用對象：終點沒有改用對象，同步就沒有述詞可寫；起點或中間的改用對象
     * 被清掉，路徑就斷在一條棄用的述詞上。已經棄用的再送一次、把改用對象清成 null，一樣要擋。
     */
    public function isUsedByProgram(): bool
    {
        $ids = collect(self::SYSTEM_PREDICATES)
            ->flatMap(fn (string $name) => array_map(fn (self $relation) => $relation->id, self::resolutionPathByName($name)))
            ->all();

        return in_array($this->id, $ids, true)
            || ($this->reverse_id !== null && in_array((int) $this->reverse_id, $ids, true));
    }

    public function subject()
    {
        return $this->belongsTo(Scope::class, 'subject_id');
    }

    public function object()
    {
        return $this->belongsTo(Scope::class, 'object_id');
    }

    public function documentationImplementationLinks()
    {
        return $this->hasMany(DocumentationImplementationLink::class);
    }

    public function documentationTechniqueLinks()
    {
        return $this->hasMany(DocumentationTechniqueLink::class);
    }

    public function techniqueImplementationLinks()
    {
        return $this->hasMany(TechniqueImplementationLink::class);
    }

    public function entityRelations()
    {
        return $this->hasMany(EntityRelation::class);
    }

    /**
     * 這條關係是否已經被真實的邊引用——**包含反向那條的引用**。
     *
     * 邊只存單向，反向是靠 reverse_id 推出來的：`GraphController` 在路徑反著走的時候，
     * 回傳的 `predicate` 是**反向關係的名字**（見該檔 291-296 行）。實際驗證過，
     * `/api/graph/path?start=technique-1&end=documentation-1` 回的是
     * `{"predicate":"specifiedBy","relation_id":3,"storedDirection":"reverse"}`。
     *
     * 所以在 2026-09-17 之前這個方法是**單向的、因此是錯的**：只看自己那四張連結表，
     * 於是每一對關係都剛好一半鎖定、一半可改——`specs` 有 5 筆邊所以鎖定，而它的反向
     * `specifiedBy` 是 0 筆所以完全可改，儘管那 5 筆邊反著讀顯示的正是 `specifiedBy`。
     * 最誇張的是 `uses`(84 筆) 與 `used`(0 筆)（當時的名字，2026-09-30 改名為 `usedBy`／`uses`）：`used` 的名字正在被 84 筆邊使用，卻
     * 可以隨意改名、改主詞受詞、改分類號，追溯改變那些邊在使用者眼中的意義——正是
     * LOCKED_FIELDS 存在要防的事，只是從另一個方向進來。
     *
     * 修正後鎖定數從 6 條變成 11 條（共 15）；剩下可改的 4 條是 documents、
     * documentedBy、assists、assisted-by，那兩對確實兩邊都沒有任何邊。
     *
     * 只往下追一層就夠：反向的反向就是自己（不變量由 syncReverse() 與
     * ReverseIsSwapped 維護），再往下會繞回原點。
     */
    public function isReferenced(): bool
    {
        // RelationResource 一列會問三次(is_referenced / referenced_via /
        // locked_fields),沒有記憶化就是三倍的查詢。
        if (! is_null($this->isReferencedMemo)) {
            return $this->isReferencedMemo;
        }

        return $this->isReferencedMemo = $this->resolveIsReferenced();
    }

    protected ?bool $isReferencedMemo = null;

    protected function resolveIsReferenced(): bool
    {
        if ($this->hasOwnReferences()) {
            return true;
        }

        // 對稱關係（自己就是自己的反向）上面那一步已經涵蓋，不用再查一次。
        if (is_null($this->reverse_id) || $this->reverse_id === $this->id) {
            return false;
        }

        // relationLoaded() 時直接用預載的那筆,沒預載才退回查一次。
        $reverse = $this->relationLoaded('reverse') ? $this->reverse : static::find($this->reverse_id);

        return (bool) $reverse?->hasOwnReferences();
    }

    /**
     * 只看這一筆自己的四張連結表，不看反向。
     *
     * 公開而非 protected，是因為前端需要分辨「被自己的邊鎖住」與「被反向的邊鎖住」
     * ——鎖定欄位的畫面要能說明理由（規格的 G5），而「這條的反向 `usedBy` 有 84 筆邊」
     * 跟「這條自己有 84 筆邊」對使用者是兩件不同的事。
     */
    public function hasOwnReferences(): bool
    {
        foreach (self::LINK_RELATIONS as $relation) {
            $countKey = Str::snake($relation).'_count';

            // 已經用 withReferenceCounts() 預載過就直接讀,不要再打一次資料庫。
            // 沒有這一步的話 /api/relations 從 11 次查詢暴增到 344 次(實測)。
            if (array_key_exists($countKey, $this->attributes)) {
                if ($this->attributes[$countKey] > 0) {
                    return true;
                }

                continue;
            }

            if ($this->{$relation}()->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * 刪除這條述詞前要檢查的三種引用數量。
     *
     * - `links`：四張連結表裡用到它的列數。連結表沒有 `deleted_at`，所以全部都算；
     *   連到已軟刪除實體的邊也算，跟 isReferenced() 一致。
     * - `inverse_of`：把它設為 reverse_id 的其他述詞數，不含已軟刪除的。對稱關係
     *   （reverse_id 指向自己）排除自己，不然它永遠刪不掉。
     * - `replacement_of`：把它設為改用對象（replaced_by_id）的其他述詞數，不含已軟刪除的。
     *   刪掉的話，那些已棄用的述詞就查不到該改用誰。
     *
     * 注意 reverse_id 一定是雙向的（見 syncReverse()），所以有配對的述詞，對方
     * 一定會被算進 `inverse_of`，要先解除配對才能刪。
     *
     * @return array{links: int, inverse_of: int, replacement_of: int}
     */
    public function referenceCountsForDeletion(): array
    {
        return static::referenceCountsForBatchDeletion([$this->id]);
    }

    /**
     * 一批述詞一起刪除前要檢查的三種引用數量（刪分類時連帶軟刪除它的述詞用）。
     *
     * 跟 referenceCountsForDeletion() 同一套規則，只是對象是一整批：
     * - `links`：四張連結表裡用到這批述詞任何一條的列數加總。
     * - `inverse_of`：把這批述詞任何一條設為 reverse_id、而且**自己不在這批裡**的
     *   述詞數（不含已軟刪除的）。同一批裡配成一對（或反向是自己）的互相指著，
     *   會跟著一起刪，不算外部引用；只有批次外的述詞指進來才會留下指著已刪述詞的 reverse_id。
     * - `replacement_of`：把這批述詞任何一條設為 replaced_by_id、而且自己不在這批裡的述詞數
     *   （不含已軟刪除的）。理由同 `inverse_of`。
     *
     * @param  array<int, int>  $ids  要一起刪除的述詞 id
     * @return array{links: int, inverse_of: int, replacement_of: int}
     */
    public static function referenceCountsForBatchDeletion(array $ids): array
    {
        if ($ids === []) {
            return ['links' => 0, 'inverse_of' => 0, 'replacement_of' => 0];
        }

        // 連結表的清單沿用 LINK_RELATIONS，新增連結表時只要改一處。
        $links = 0;
        foreach (self::LINK_RELATIONS as $relation) {
            $links += (new static)->{$relation}()->getRelated()->newQuery()->whereIn('relation_id', $ids)->count();
        }

        return [
            'links' => $links,
            'inverse_of' => static::whereIn('reverse_id', $ids)
                ->whereNotIn('id', $ids)
                ->count(),
            'replacement_of' => static::whereIn('replaced_by_id', $ids)
                ->whereNotIn('id', $ids)
                ->count(),
        ];
    }

    /**
     * 這條述詞自己有幾筆邊——四張連結表的總和，**不含反向那條的**。
     *
     * 跟 isReferenced() 的差別要講清楚，因為兩者故意不一樣：isReferenced() 把反向的
     * 引用也算進來（鎖不鎖定看的是「這個名字有沒有正在被邊使用」，而邊只存單向），
     * 這裡要的是**這條述詞自己的邊有幾筆**，也就是詳情頁那份清單的長度。
     * `usedBy` 是 84、它的反向 `uses` 是 0——兩者都 is_referenced=true，但清單長度不同。
     *
     * 跟 hasOwnReferences() 一樣，預載過（withReferenceCounts）就直接讀，沒預載才
     * 退回查一次；清單頁一定要預載，否則每一列各查四次。
     *
     * 數字要跟 `GET /relations/{relation}/edges` 的 `total` 一致（見 `RelationEdgeQuery`）：
     * 任一端已軟刪除的邊不數（不論有沒有登入）；沒登入時再加上不數連到草稿文件或不公開之實作的邊。
     */
    public function ownEdgesCount(): int
    {
        return collect(self::LINK_RELATIONS)->sum(function (string $relation) {
            $countKey = Str::snake($relation).'_count';
            $visibleKey = self::VISIBLE_COUNT_PREFIX.$countKey;

            // 預載的 visible_ 版本是濾掉看不到之端點（已軟刪除、訪客看不到的草稿與不公開專案）
            // 的邊數，要跟邊清單一致。兩者不能混用：isReferenced() 讀的 *_count 一定要是
            // 未過濾的，鎖定看的是「有沒有邊用到這個名字」，不是此刻數得到幾筆。
            if (array_key_exists($visibleKey, $this->attributes)) {
                return (int) $this->attributes[$visibleKey];
            }

            // 沒預載才退回查一次；一樣套用 visible_ 版本的過濾，不讀未過濾的 *_count。
            $query = $this->{$relation}();
            self::onlyEdgesVisibleToViewer($relation)($query);

            return $query->count();
        });
    }

    /**
     * 反向那條自己有幾筆邊。沒有反向（或反向是自己）就是 0——對稱關係的邊
     * 已經算在 ownEdgesCount() 裡，再加一次會變兩倍。
     */
    public function reverseEdgesCount(): int
    {
        if (is_null($this->reverse_id) || $this->reverse_id === $this->id) {
            return 0;
        }

        $reverse = $this->relationLoaded('reverse') ? $this->reverse : static::find($this->reverse_id);

        return $reverse ? $reverse->ownEdgesCount() : 0;
    }

    /**
     * 把 isReferenced() 需要的計數一次載齊——自己的四張連結表,加上反向那條的四張。
     *
     * 清單頁一定要用這個,否則每一列都會各自去查 8 次。實測 /api/relations:
     * 不預載 344 次查詢,預載後 20 次。
     */
    public function scopeWithReferenceCounts($query)
    {
        return $query
            ->withCount(self::referenceCounts())
            ->with(['reverse' => fn ($q) => $q->withCount(self::referenceCounts())]);
    }

    /**
     * `withCount()`／`loadCount()` 要數的連結表。
     *
     * 未過濾的四個 `*_count` 一定要有（`isReferenced()` 靠它們判斷鎖定，連到已軟刪除之實體的
     * 邊也算「有用到這個名字」）。另外四個 `visible_*_count` 是跟邊清單同一套規則的版本，
     * 給 `ownEdgesCount()` 用；已軟刪除的端點不分登入與否都要濾，所以登入後也要載。
     *
     * @return array<int|string, string|Closure>
     */
    public static function referenceCounts(): array
    {
        $visible = [];
        foreach (self::LINK_RELATIONS as $relation) {
            $visible[$relation.' as '.self::VISIBLE_COUNT_PREFIX.Str::snake($relation).'_count'] = self::onlyEdgesVisibleToViewer($relation);
        }

        return [...self::LINK_RELATIONS, ...$visible];
    }

    /**
     * 只留兩端都「此刻看得到」的邊：沒有軟刪除，而且沒登入時不是草稿文件、不是不公開的專案。
     *
     * 規則跟 `RelationEdgeQuery` 是同一條（它 join 兩端、要求 `deleted_at IS NULL`，再
     * 套 `hideFromViewer()`），只是那邊是裸的 query builder 的 UNION，這裡要塞進
     * `withCount()` 的相關子查詢。兩端各用「id 在看得到的實體裡」的子查詢（`IN`），不先撈出來
     * 再丟進 PHP，筆數多也還是同一句 SQL。子查詢走 Eloquent，軟刪除的全域 scope 會自動
     * 排除已刪除的實體；已軟刪除的草稿因此也不在裡面，不會因為刪了就讓邊冒出來。連到
     * 不存在之實體的邊也一併排除，跟邊清單的 join 一致。
     *
     * `entity_relations` 的兩端沒有 Eloquent 關聯，型別由 `entity_type` 決定，所以另外處理。
     */
    private static function onlyEdgesVisibleToViewer(string $linkRelation): Closure
    {
        return function ($query) use ($linkRelation) {
            $table = $query->getModel()->getTable();

            // 每次呼叫回傳新的子查詢。
            $visibleIds = fn (string $type): EloquentBuilder => match ($type) {
                'documentation' => Documentation::query()->visibleToViewer()->select('id'),
                'technique' => Technique::query()->select('id'),
                'implementation' => Implementation::query()->visibleToViewer()->select('id'),
            };

            if ($linkRelation === 'entityRelations') {
                $query->where(function ($edges) use ($table, $visibleIds) {
                    foreach (array_keys(EntityRelation::ENTITY_TYPES) as $type) {
                        $edges->orWhere(fn ($edge) => $edge
                            ->where($table.'.entity_type', $type)
                            ->whereIn($table.'.subject_id', $visibleIds($type))
                            ->whereIn($table.'.object_id', $visibleIds($type)));
                    }
                });

                return;
            }

            foreach (self::PIVOT_ENDPOINTS[$linkRelation] as $column => $type) {
                $query->whereIn($table.'.'.$column, $visibleIds($type));
            }
        };
    }
}
