---
slug: agent-memory-staleness
title: AI agent 的跨 session 記憶與記憶過時：研究與做法整理
import: true
creation_date: 2026-10-21
about_techniques:
  - "Claude Code"
---
整理AI agent做長期工作時的兩個問題：context越長品質越差、模型本身沒有跨session記憶，以及業界保存記憶的四類做法，各自怎麼處理「後來的事實讓舊記憶失效」。

> 論文與官方文件的引述於2026-11-17打開原文（arXiv摘要頁或全文、官方頁面）核對。

## 長context的品質 {#s1}

context還沒超過上限，品質就會隨長度下降：

| 來源 | 結果 |
|---|---|
| Lost in the Middle（Liu等，2023） | 相關資訊在輸入開頭或結尾時表現最好，在長context中段時「significantly degrades」，明確標榜長context的模型也一樣 |
| Context Rot（Chroma技術報告，2025-07-14） | 測了18個模型，「performance grows increasingly unreliable as input length grows」 |
| NoLiMa（2025） | 「At 32K, for instance, 11 models drop below 50% of their strong short-length baselines」；表現最好的例外之一，也從接近滿分的99.3%降到69.7% |
| Anthropic〈Effective context engineering for AI agents〉（2025-09-29） | context是「a finite resource with diminishing marginal returns」，模型有一份「attention budget」，每多一個token就消耗一些 |

Anthropic同一篇文章列出的對策是壓縮（compaction）、結構化筆記（structured note-taking）與多agent架構，也就是把不同工作分到不同的context。

## 跨session記憶 {#s2}

- 模型本身不帶記憶到下一次對話。Anthropic的memory tool文件寫：「Memory lives entirely in your application.」記憶存在哪、下次怎麼讀回來，是應用程式的責任。
- LongMemEval（2024）：商用聊天助理與長context模型在持續互動中記住資訊時，準確率下降30%（「a 30% accuracy drop」）。
- 長任務能力在進步：METR（2025）量到前沿模型能完成的任務長度「has been doubling approximately every seven months since 2019」。這是單次任務的長度，跨session延續決定仍然靠外部紀錄。

## 成本 {#s3}

成本是真實的限制，但不是唯一的原因：重複送進context的內容可以用prompt caching，快取讀取的單價是基本輸入的0.1倍（Anthropic定價文件；2026-11時部分新模型是0.05倍）。

## 保存記憶的四類做法 {#s4}

| 類型 | 代表 | 怎麼處理記憶過時 |
|---|---|---|
| 檔案＋git | Anthropic〈Effective harnesses for long-running agents〉（2025-11-26）：第一個session建立`init.sh`、記錄進度的`claude-progress.txt`與第一個git commit，之後每個session先讀進度檔和git紀錄；Claude Code的`CLAUDE.md`與自動記憶 | 沒有自動機制，靠人定期整理。Claude Code文件：兩條指示互相矛盾時「Claude may pick one arbitrarily」，要定期「remove outdated or conflicting instructions」 |
| 自動更新的記憶庫 | Mem0、A-MEM、MemGPT／Letta | 由LLM判斷改寫或刪除。Mem0論文（2025）描述對每個新事實選ADD、UPDATE、DELETE或NOOP，DELETE用在「removal of memories contradicted by new information」，但Mem0現行文件寫自動擷取只新增（「The automatic extraction path is additive」），並提供查詢單筆記憶變更歷史的API；A-MEM的新記憶會更新舊記憶的描述；MemGPT像作業系統一樣在不同層級的記憶之間搬資料 |
| 有時效的知識圖譜 | Zep／Graphiti（2025） | 每條事實邊記錄有效期間；新事實跟舊事實矛盾時，把舊邊的失效時間設成新邊的生效時間，舊邊保留不刪 |
| 決策紀錄 | ADR（Michael Nygard，2011） | 決定被推翻時「we will keep the old one around, but mark it as superseded」 |

## 記憶過時 {#s5}

- STALE（2026-05）測agent能不能發現「記憶已經不成立」：即使是表現最好的模型，整體準確率也只有55.2%。模型常接受使用者問題裡夾帶的過時假設，也很難察覺某一項狀態改變應該讓相關記憶跟著失效。
- Drew Breunig〈How Contexts Fail〉（2025-06-22）把context出錯分成四種：poisoning（幻覺或錯誤進了context，之後一再被引用）、distraction（context太長，模型過度依賴context、忽略訓練學到的東西）、confusion（多餘的內容影響回答）、clash（context的不同部分互相矛盾）。
- Cognition〈Don't Build Multi-Agents〉（2025-06-12）的原則之一是「Actions carry implicit decisions」：分工的agent如果沒有共享完整的軌跡，各自的行動會建立在互相衝突的假設上。

## 結論 {#s6}

- AI agent不適合把長期工作放在同一個context裡，主因是品質：context越長表現越不穩，即使沒超過上限（Lost in the Middle、Context Rot、NoLiMa）。成本是次要原因，快取讓重複內容便宜很多。
- 跨session的延續要靠外部紀錄，這是應用程式的責任（Anthropic memory tool文件）。
- 四類做法裡，保留舊記憶並標出失效時間的只有有時效的知識圖譜；檔案＋git與一般規則檔靠人整理；ADR有狀態欄，但只涵蓋決策；自動記憶庫依論文描述由LLM判斷改寫或刪除，現行的Mem0改成只新增並保留變更歷史，各家做法在變，採用前要看當時的文件。
- 用檔案＋git保存記憶時，「有效期間」的概念可以借用：例如接手時列出交接文件寫好之後又發生的commit，提醒接手者文件可能已經過時。需要追溯決定的專案，不適合直接換成會自行刪改的記憶庫。
- 最好的模型在記憶失效判斷上只有55.2%的準確率（STALE），記憶過時目前還要靠紀錄格式與流程處理，不能交給模型自己察覺。

## 來源 {#s7}

- Liu等〈Lost in the Middle〉：https://arxiv.org/abs/2307.03172
- Chroma〈Context Rot〉：https://www.trychroma.com/research/context-rot
- NoLiMa：https://arxiv.org/abs/2502.05167
- Anthropic〈Effective context engineering for AI agents〉：https://www.anthropic.com/engineering/effective-context-engineering-for-ai-agents
- Anthropic memory tool文件：https://platform.claude.com/docs/en/agents-and-tools/tool-use/memory-tool
- LongMemEval：https://arxiv.org/abs/2410.10813
- METR：https://arxiv.org/abs/2503.14499
- Anthropic prompt caching文件：https://platform.claude.com/docs/en/build-with-claude/prompt-caching
- Anthropic〈Effective harnesses for long-running agents〉：https://www.anthropic.com/engineering/effective-harnesses-for-long-running-agents
- Claude Code記憶文件：https://code.claude.com/docs/en/memory
- Mem0論文：https://arxiv.org/abs/2504.19413 ；Mem0文件：https://docs.mem0.ai/core-concepts/how-it-works
- A-MEM：https://arxiv.org/abs/2502.12110
- MemGPT：https://arxiv.org/abs/2310.08560
- Zep／Graphiti：https://arxiv.org/abs/2501.13956
- STALE：https://arxiv.org/abs/2605.06527
- Michael Nygard〈Documenting Architecture Decisions〉：https://www.cognitect.com/blog/2011/11/15/documenting-architecture-decisions
- Drew Breunig〈How Contexts Fail〉：https://www.dbreunig.com/2025/06/22/how-contexts-fail-and-how-to-fix-them.html
- Cognition〈Don't Build Multi-Agents〉：https://cognition.ai/blog/dont-build-multi-agents
