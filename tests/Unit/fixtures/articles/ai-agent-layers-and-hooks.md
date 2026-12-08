---
slug: ai-agent-layers-and-hooks
title: AI agent 的四層與 hook：概念問答整理
import: true
creation_date: 2026-10-04
about_techniques:
  - "Claude Code"
---
以Claude Code為例，整理AI agent設定裡各種東西屬於哪一層（memory、skill、subagent、工具、hook），hook的兩種強度，以及判斷一條規則該不該做成hook的三個條件。

> Claude Code的hook事件與欄位於2026-11-17對照官方文件〈Hooks reference〉；功能名稱以當時版本為準。

## hook、memory、skill、subagent是同一層嗎 {#s1}

不是。依「誰決定要不要照做」可以分成四層：

| 層 | 回答的問題 | Claude Code裡的東西 | 會不會被模型忽略 |
|---|---|---|---|
| 知識／脈絡層 | 模型知道什麼 | CLAUDE.md、memory、skill、專案文件 | 會：讀進context後，由模型判斷要不要照做 |
| 執行層 | 誰來做、在哪個context做 | subagent、另開的session | 派不派、派給誰，由模型判斷 |
| 工具層 | 能做什麼 | Bash、檔案編輯、MCP工具 | 何時用，由模型判斷 |
| 控制層（harness） | 環境強制什麼 | hook、權限設定、沙箱 | 不會：由Claude Code本身執行，不經過模型判斷 |

- memory和skill同一層，都是放進context的知識。memory是累積的事實與偏好，skill是需要時才載入的操作手冊。
- subagent負責分工與隔離context：subagent讀過的檔案不會進到派工那一方的context，回來的只有結果。
- hook是一段程式，由Claude Code在固定時間點執行。官方文件列出的時間點包括使用工具前後（PreToolUse、PostToolUse）、使用者送出訊息時（UserPromptSubmit）、壓縮前後（PreCompact、PostCompact）、session開始與結束（SessionStart、SessionEnd）、回合結束（Stop）等。
- 比喻：memory是筆記本，skill是SOP手冊，subagent是把工作交給同事，hook是門禁卡和自動檢查站。

Claude Code內建的設定說明也這樣劃分：「每次X時自動做Y」這類行為要用hook，原文是「the harness executes these, not Claude, so memory/preferences cannot fulfill them」。

其他agent框架也有同類的機制：OpenAI Agents SDK的lifecycle hooks（RunHooks、AgentHooks）與guardrails、LangChain的middleware、Claude Agent SDK的hooks[^1]。

## hook有哪幾種強度 {#s2}

| 強度 | 做法 | 適合 |
|---|---|---|
| 擋下 | PreToolUse回傳`permissionDecision: "deny"`，這次工具呼叫直接失敗 | 條件可以精確判斷、誤擋代價低的規則 |
| 提醒 | 回傳`additionalContext`，把一段文字放進模型的context，不阻擋 | 有例外、需要判斷、腳本分辨不出來的規則 |

官方文件對`additionalContext`的說明：Claude Code把字串包成system reminder，插在hook觸發的那個位置；每則上限10,000字元。

提醒仍然可能被忽略，它解決的是時間點：規則在session一開始讀過，到真正用得上時已經隔了很久，中間就是被忘掉的地方。提醒讓規則在動手的那一刻出現。

## 什麼規則該做成hook {#s3}

不是每條規則都該做。提醒太多時，每一則的份量都會下降（我的判斷，類似人的警示疲勞），每次注入也要花token。三個條件都成立才做：

| 條件 | 說明 |
|---|---|
| 寫下來了，但有紀錄顯示一再違反 | 只違反一次可能是個案 |
| 有可以偵測的時間點 | 規則適用的那一刻，對得上某個工具呼叫或事件，例如「要編輯某個repo的檔案」「要派subagent」「使用者送出很短的訊息」 |
| 誤報代價低，或偵測很精確 | 用提醒時誤報可以接受；要擋下，偵測就必須準 |

## 條件對得上時，長什麼樣子 {#s4}

| 規則 | 時間點 | 強度 | 內容 |
|---|---|---|---|
| context太長時只做交接 | PreToolUse | 擋下 | 超過門檻後，只放行交接相關的操作 |
| 改畫面前要有選定的設計稿 | 派subagent時（PreToolUse攔Agent工具，看prompt是不是要改頁面、版面、樣式） | 提醒 | 這個改動有選定的設計稿嗎？有的話附在prompt裡、做完要比對；沒有就先回去畫 |
| 口頭決定要記錄 | 使用者送出很短的訊息時（UserPromptSubmit） | 提醒 | 這句是不是一個決定？動手前先記下來 |

第三條的誤報很多，短訊息大多不是決定，但提醒很便宜，所以仍然成立。

## 偵測不到時間點的規則怎麼辦 {#s5}

hook做不到，要靠其他機制：

- 把檢查清單交給另一個agent執行，例如交接時派一個專門核對清單的subagent。
- 排程確認，例如交接後過一段時間由排程觸發一次檢查。
- 在流程上設關卡，例如沒有某個檔案就不能進下一步。

## 結論 {#s6}

- hook跟memory、skill、subagent不在同一層：前三者的效果都要經過模型判斷，hook由執行環境強制。
- 一條規則要做成hook，三個條件要同時成立：一再違反、有可偵測的時間點、誤報代價低或偵測精確。依據是提醒的成本（每次注入的token、提醒過多時份量下降）。
- 能精確判斷的做成擋下，需要判斷的做成提醒；提醒的價值在把規則帶到動手的那一刻。
- 對不上時間點的規則，改用agent執行的檢查清單、排程確認或流程關卡。

## 來源 {#s7}

- Claude Code〈Hooks reference〉：https://code.claude.com/docs/en/hooks
- Claude Code〈Subagents〉：https://code.claude.com/docs/en/sub-agents
- Claude Agent SDK〈Hooks〉：https://code.claude.com/docs/en/agent-sdk/hooks
- OpenAI Agents SDK〈Agents〉（Lifecycle events）：https://openai.github.io/openai-agents-python/agents/
- OpenAI Agents SDK〈Guardrails〉：https://openai.github.io/openai-agents-python/guardrails/
- LangChain〈Middleware overview〉：https://docs.langchain.com/oss/python/langchain/middleware/overview

[^1]: 依各框架官方文件（2026-11-17核對）。這些機制都在固定時間點執行程式，但能不能擋下動作、涵蓋哪些時間點，各家不同。
