// API 自訂網域的轉發 Worker：把瀏覽器打到自訂網域（例如 api.jerrylib.com）的請求，
// 原樣轉給 Cloud Run 的 run.app 網址，回應也原樣交回瀏覽器。
//
// 為什麼用 Worker：Cloud Run 的網域對應在這個區域還是 preview，負載平衡器要另外
// 計費；Worker 只做轉發，之後後端搬家也只要改轉發目標。
//
// 後端那一側的對應程式在 app/Providers/AppServiceProvider.php 的 clientIp()：
// 連到 Cloud Run 的是 Cloudflare，X-Forwarded-For 最右邊會是 Cloudflare 的 IP，
// 所以 Worker 另外帶「真實用戶端 IP」與「只有 Worker 和後端知道的密鑰」兩個標頭，
// 後端比對密鑰相符才採用這個 IP。兩邊的標頭名稱要一致。

// Headers 的名稱不分大小寫，這裡統一寫小寫，比對時才不用另外轉換
export const PROXY_SECRET_HEADER = 'x-api-proxy-secret';
export const PROXY_CLIENT_IP_HEADER = 'x-api-proxy-client-ip';

// 跟後端 AppServiceProvider::PROXY_SECRET_MIN_LENGTH 相同，太短的密鑰後端也不會採用
export const PROXY_SECRET_MIN_LENGTH = 32;

// 用戶端自己送來、後端可能拿去判斷來源的標頭，一律丟掉再由 Worker 重填。
// x-forwarded-* 整組（For、Proto、Host、Port……）用前綴比對，不怕漏掉一個。
// host 也丟掉：讓執行環境依轉發目標的網址填，Cloud Run 才認得是哪個服務。
const DROPPED_HEADERS = new Set(['forwarded', 'host', PROXY_SECRET_HEADER, PROXY_CLIENT_IP_HEADER]);
const DROPPED_PREFIX = 'x-forwarded-';

/**
 * 讀出轉發目標的 origin（scheme＋主機＋port）。不是 https、帶帳密或帶路徑的設定都不收，
 * 回 null，免得密鑰被送到不該去的地方。
 */
export function parseOrigin(value) {
  if (typeof value !== 'string' || value === '') {
    return null;
  }

  let url;
  try {
    url = new URL(value);
  } catch {
    return null;
  }

  if (url.protocol !== 'https:' || url.username !== '' || url.password !== '') {
    return null;
  }

  if ((url.pathname !== '/' && url.pathname !== '') || url.search !== '' || url.hash !== '') {
    return null;
  }

  return url.origin;
}

/**
 * 組出轉給後端的網址。路徑與查詢字串用設定屬性的方式放進 origin，不用 new URL(path, origin)：
 * 路徑是 `//別的主機/...` 時，後者會把它當成另一個主機。
 */
export function buildTargetUrl(origin, incomingUrl) {
  const incoming = new URL(incomingUrl);
  const target = new URL(origin);
  target.pathname = incoming.pathname;
  target.search = incoming.search;

  return target;
}

/**
 * 組出轉給後端的標頭：複製用戶端的標頭，丟掉可以偽造來源的那些，再填入 Worker 自己確認過的值。
 */
export function buildForwardHeaders(request, secret) {
  const headers = new Headers(request.headers);

  for (const name of [...headers.keys()]) {
    if (DROPPED_HEADERS.has(name) || name.startsWith(DROPPED_PREFIX)) {
      headers.delete(name);
    }
  }

  // CF-Connecting-IP 由 Cloudflare 在請求進來時填寫，用戶端送的同名標頭會被覆蓋，可以信任。
  // 沒有這個值（不是經 Cloudflare 進來）就不帶用戶端 IP，後端會退回原本的判斷。
  const clientIp = (request.headers.get('cf-connecting-ip') ?? '').trim();
  if (clientIp !== '') {
    headers.set(PROXY_CLIENT_IP_HEADER, clientIp);
    headers.set('x-forwarded-for', clientIp);
  }

  headers.set('x-forwarded-proto', 'https');
  headers.set('x-forwarded-host', new URL(request.url).host);
  headers.set(PROXY_SECRET_HEADER, secret);

  return headers;
}

function misconfigured(reason) {
  // 只記哪一項設定有問題，不記設定值本身
  console.error(`api-proxy 設定錯誤：${reason}`);

  return new Response('Service misconfigured', { status: 500 });
}

export default {
  async fetch(request, env) {
    const origin = parseOrigin(env.ORIGIN_URL);
    if (origin === null) {
      return misconfigured('ORIGIN_URL 沒設定，或不是不帶路徑的 https 網址');
    }

    const secret = env.PROXY_SECRET;
    if (typeof secret !== 'string' || secret.length < PROXY_SECRET_MIN_LENGTH) {
      return misconfigured(`PROXY_SECRET 沒設定，或短於 ${PROXY_SECRET_MIN_LENGTH} 字元`);
    }

    const method = request.method;
    const init = {
      method,
      headers: buildForwardHeaders(request, secret),
      body: method === 'GET' || method === 'HEAD' ? null : request.body,
      // 不跟隨轉址：後端回的 302（例如 OAuth 導向）要原樣交給瀏覽器，含 Location
      redirect: 'manual',
      // API 回應因人而異（登入狀態、cookie），不經過 Cloudflare 的快取
      cache: 'no-store',
    };

    let response;
    try {
      response = await fetch(buildTargetUrl(origin, request.url).toString(), init);
    } catch (error) {
      console.error(`api-proxy 轉發失敗：${error instanceof Error ? error.name : 'unknown'}`);

      return new Response('Bad Gateway', { status: 502 });
    }

    // 狀態碼、Set-Cookie、Location 等回應內容一律不改
    return response;
  },
};
