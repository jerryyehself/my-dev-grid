# API 轉發 Worker（api-proxy）

讓瀏覽器連 `https://api.jerrylib.com`，由 Cloudflare Worker 把請求原樣轉給 Cloud Run 的 `*.run.app` 網址。選 Worker 的原因：Cloud Run 的網域對應在這個區域還是 preview，負載平衡器要另外計費；之後後端搬家也只要改轉發目標。

## 做什麼

- 請求的 method、路徑、查詢字串、body、標頭照原樣轉給 `ORIGIN_URL`；回應（狀態碼、`Location`、`Set-Cookie`、body）原樣交回。
- 不跟隨轉址（`redirect: 'manual'`），OAuth 的 302 會原樣交給瀏覽器。
- 不經過 Cloudflare 快取（`cache: 'no-store'`）。
- 丟掉用戶端自己送來的 `X-Forwarded-*`、`Forwarded`、`Host`、`X-Api-Proxy-Secret`、`X-Api-Proxy-Client-Ip`，再由 Worker 填：
  - `X-Api-Proxy-Client-Ip`、`X-Forwarded-For`：Cloudflare 填的 `CF-Connecting-IP`（真實用戶端 IP）
  - `X-Forwarded-Proto: https`、`X-Forwarded-Host`：瀏覽器連的主機
  - `X-Api-Proxy-Secret`：Worker 與後端共用的密鑰（`PROXY_SECRET`）
- `ORIGIN_URL` 不是不帶路徑的 https 網址，或 `PROXY_SECRET` 短於 32 字元時，回 500、不轉發。連不到後端時回 502。

後端收到密鑰相符的請求時，rate limit 改用 `X-Api-Proxy-Client-Ip`（`app/Providers/AppServiceProvider.php` 的 `clientIp()`）。沒有這一步的話，連到 Cloud Run 的都是 Cloudflare，`X-Forwarded-For` 最右邊是 Cloudflare 的 IP，所有訪客會共用同一個 rate limit 桶子。直接打 `run.app` 的人不知道密鑰，偽造這兩個標頭不會改變自己的限流 IP。

## 要設定的值

| 名稱 | 放在哪 | 內容 |
| --- | --- | --- |
| `ORIGIN_URL` | Worker secret | Cloud Run 服務網址，例如 `https://<SERVICE>-<PROJECT_NUMBER>.<REGION>.run.app`，不帶路徑與結尾的 `/api` |
| `PROXY_SECRET` | Worker secret | 共享密鑰，至少 32 字元，例如 `openssl rand -hex 32` 的輸出 |
| `API_PROXY_SECRET` | 後端（Cloud Run）環境變數，放 Secret Manager | 跟 `PROXY_SECRET` 同一個值 |

兩個值都不寫進 repo。`wrangler.jsonc` 的 `secrets.required` 會讓 `wrangler deploy` 在缺 secret 時拒絕部署。

## 部署

需要 Node.js 與 Cloudflare 帳號權限（`jerrylib.com` 這個 zone）。wrangler 不是這個資料夾的相依套件，用 `npx` 執行。

1. 產生密鑰：`openssl rand -hex 32`。
2. 後端：把密鑰放進 Secret Manager，接到 Cloud Run 的 `API_PROXY_SECRET`，重新部署後端。只設後端、Worker 還沒上線時，後端行為不變。
3. 在這個資料夾以外的地方建一個暫存檔（例如 `secrets.json`），內容：
   ```json
   { "ORIGIN_URL": "https://<SERVICE>-<PROJECT_NUMBER>.<REGION>.run.app", "PROXY_SECRET": "<PROXY_SECRET>" }
   ```
4. 在這個資料夾執行 `npx wrangler login`，再執行 `npx wrangler deploy --secrets-file <暫存檔路徑>`。第一次部署會一起建立 `api.jerrylib.com` 的自訂網域與 DNS 紀錄。部署完刪掉暫存檔。
5. 確認：`curl -i https://api.jerrylib.com/up` 回 200；後端日誌裡這個請求的 IP 是自己的 IP，不是 Cloudflare 的。

之後只換密鑰或轉發目標時，用 `npx wrangler secret put PROXY_SECRET`（或 `ORIGIN_URL`），貼上新值即可，這個指令會立刻部署。換密鑰時兩邊要一起換：只換一邊的期間，後端會退回取 `X-Forwarded-For` 最右邊（所有走 Worker 的訪客共用一個桶子），不會讓人繞過限制。

## 退回

- Worker 本身：`npx wrangler rollback` 回到上一版。
- 整個不用 Worker：前端與後端的 API 網址改回 `run.app`；要讓 `api.jerrylib.com` 不再接流量，到 Cloudflare 主控台的 Worker 設定移除自訂網域。後端的 `API_PROXY_SECRET` 可以留著，沒有請求帶密鑰時行為跟沒設一樣。

## 測試

不需要安裝套件，在這個資料夾執行：

```sh
node --test
```

測試直接 import `src/index.js` 的 handler，把全域 `fetch` 換成假的，檢查送給後端的請求與交回的回應。
