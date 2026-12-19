// Worker 的行為測試：直接 import handler，把全域 fetch 換成假的，檢查送給後端的請求與交回的回應。
// 只用 Node 內建的 node:test，不需要安裝任何套件。執行：在這個資料夾跑 `node --test`。
import { afterEach, beforeEach, describe, it } from 'node:test';
import assert from 'node:assert/strict';

import worker, {
  PROXY_CLIENT_IP_HEADER,
  PROXY_SECRET_HEADER,
  buildTargetUrl,
  parseOrigin,
} from '../src/index.js';

// 測試用的假值，不是真的設定
const ORIGIN = 'https://origin.example.test';
const SECRET = 'test-proxy-secret-0123456789abcd';
const ENV = { ORIGIN_URL: ORIGIN, PROXY_SECRET: SECRET };
const PUBLIC_HOST = 'api.jerrylib.com';
const CLIENT_IP = '203.0.113.42';

const realFetch = globalThis.fetch;
const realConsoleError = console.error;
let calls;
let nextResponse;

beforeEach(() => {
  calls = [];
  nextResponse = () => new Response('ok', { status: 200 });
  globalThis.fetch = async (url, init) => {
    calls.push({ url, init });
    return nextResponse();
  };
  // 設定錯誤的測試會寫 console.error，測試輸出不需要看到
  console.error = () => {};
});

afterEach(() => {
  globalThis.fetch = realFetch;
  console.error = realConsoleError;
});

function incoming(path, init = {}) {
  const headers = new Headers(init.headers ?? {});
  if (!headers.has('cf-connecting-ip') && init.withoutClientIp !== true) {
    headers.set('cf-connecting-ip', CLIENT_IP);
  }
  return new Request(`https://${PUBLIC_HOST}${path}`, { method: init.method ?? 'GET', headers, body: init.body });
}

async function proxy(request, env = ENV) {
  const response = await worker.fetch(request, env, {});
  return { response, call: calls[0] };
}

describe('轉發請求', () => {
  it('method、路徑、查詢字串照原樣轉給設定的 origin', async () => {
    const { call } = await proxy(incoming('/api/scopes/3?with=children&q=%E4%B8%AD'));

    assert.equal(calls.length, 1);
    assert.equal(call.url, `${ORIGIN}/api/scopes/3?with=children&q=%E4%B8%AD`);
    assert.equal(call.init.method, 'GET');
    assert.equal(call.init.body, null);
  });

  it('POST 的 body 原樣轉發', async () => {
    const body = JSON.stringify({ email: 'nobody@example.com', password: 'x' });
    const { call } = await proxy(
      incoming('/api/auth/login', { method: 'POST', body, headers: { 'content-type': 'application/json' } }),
    );

    assert.equal(call.init.method, 'POST');
    assert.equal(await new Response(call.init.body).text(), body);
    assert.equal(call.init.headers.get('content-type'), 'application/json');
  });

  for (const method of ['PUT', 'PATCH', 'DELETE']) {
    it(`${method} 的 method 與 body 原樣轉發`, async () => {
      const { call } = await proxy(incoming('/api/scopes/3', { method, body: '{"a":1}' }));

      assert.equal(call.init.method, method);
      assert.equal(await new Response(call.init.body).text(), '{"a":1}');
    });
  }

  it('HEAD 不帶 body', async () => {
    const { call } = await proxy(incoming('/api/scopes', { method: 'HEAD' }));

    assert.equal(call.init.method, 'HEAD');
    assert.equal(call.init.body, null);
  });

  it('一般標頭（Authorization、Cookie、Origin）原樣轉發', async () => {
    const { call } = await proxy(
      incoming('/api/auth/refresh', {
        method: 'POST',
        headers: {
          authorization: 'Bearer test-token',
          cookie: '__Host-refresh=test-cookie',
          origin: 'https://jerrylib.com',
        },
      }),
    );

    assert.equal(call.init.headers.get('authorization'), 'Bearer test-token');
    assert.equal(call.init.headers.get('cookie'), '__Host-refresh=test-cookie');
    assert.equal(call.init.headers.get('origin'), 'https://jerrylib.com');
  });

  it('路徑是 //別的主機 時，仍然只送到設定的 origin', async () => {
    const { call } = await proxy(incoming('//evil.example/steal?x=1'));

    assert.equal(new URL(call.url).origin, ORIGIN);
    assert.equal(call.url, `${ORIGIN}//evil.example/steal?x=1`);
  });

  it('不跟隨轉址、不經過快取', async () => {
    const { call } = await proxy(incoming('/auth/token/google/redirect'));

    assert.equal(call.init.redirect, 'manual');
    assert.equal(call.init.cache, 'no-store');
  });
});

describe('來源相關的標頭', () => {
  it('填入 CF-Connecting-IP 的用戶端 IP、Proto=https、Host=自訂網域與密鑰', async () => {
    const { call } = await proxy(incoming('/api/scopes'));
    const headers = call.init.headers;

    assert.equal(headers.get(PROXY_CLIENT_IP_HEADER), CLIENT_IP);
    assert.equal(headers.get('x-forwarded-for'), CLIENT_IP);
    assert.equal(headers.get('x-forwarded-proto'), 'https');
    assert.equal(headers.get('x-forwarded-host'), PUBLIC_HOST);
    assert.equal(headers.get(PROXY_SECRET_HEADER), SECRET);
  });

  it('用戶端偽造的 X-Forwarded-*、Forwarded、密鑰與用戶端 IP 標頭都被丟掉', async () => {
    const { call } = await proxy(
      incoming('/api/auth/login', {
        method: 'POST',
        headers: {
          'X-Forwarded-For': '192.0.2.1, 192.0.2.2',
          'X-Forwarded-Proto': 'http',
          'X-Forwarded-Host': 'evil.example',
          'X-Forwarded-Port': '8080',
          'X-Forwarded-Prefix': '/evil',
          Forwarded: 'for=192.0.2.3;proto=http',
          'X-Api-Proxy-Secret': 'forged-secret',
          'X-Api-Proxy-Client-Ip': '192.0.2.4',
        },
      }),
    );
    const headers = call.init.headers;

    assert.equal(headers.get('x-forwarded-for'), CLIENT_IP);
    assert.equal(headers.get('x-forwarded-proto'), 'https');
    assert.equal(headers.get('x-forwarded-host'), PUBLIC_HOST);
    assert.equal(headers.get('x-forwarded-port'), null);
    assert.equal(headers.get('x-forwarded-prefix'), null);
    assert.equal(headers.get('forwarded'), null);
    assert.equal(headers.get(PROXY_SECRET_HEADER), SECRET);
    assert.equal(headers.get(PROXY_CLIENT_IP_HEADER), CLIENT_IP);
  });

  it('沒有 CF-Connecting-IP 時，不帶用戶端 IP 也不留用戶端送的值', async () => {
    const { call } = await proxy(
      incoming('/api/scopes', {
        withoutClientIp: true,
        headers: { 'X-Forwarded-For': '192.0.2.1', 'X-Api-Proxy-Client-Ip': '192.0.2.4' },
      }),
    );
    const headers = call.init.headers;

    assert.equal(headers.get(PROXY_CLIENT_IP_HEADER), null);
    assert.equal(headers.get('x-forwarded-for'), null);
    assert.equal(headers.get(PROXY_SECRET_HEADER), SECRET);
  });

  it('Host 標頭不轉發，交給執行環境依目標網址填', async () => {
    const { call } = await proxy(incoming('/api/scopes', { headers: { host: PUBLIC_HOST } }));

    assert.equal(call.init.headers.get('host'), null);
  });
});

describe('回應', () => {
  it('狀態碼、Location、多個 Set-Cookie 與 body 原樣交回', async () => {
    nextResponse = () => {
      const headers = new Headers({ location: 'https://accounts.example.test/o/oauth2/auth?state=abc' });
      headers.append('set-cookie', '__Host-refresh=a; Path=/; Secure; HttpOnly; SameSite=None; Partitioned');
      headers.append('set-cookie', 'laravel_session=b; Path=/; Secure; HttpOnly');
      return new Response('redirecting', { status: 302, headers });
    };

    const { response } = await proxy(incoming('/auth/token/google/redirect'));

    assert.equal(response.status, 302);
    assert.equal(response.headers.get('location'), 'https://accounts.example.test/o/oauth2/auth?state=abc');
    assert.deepEqual(response.headers.getSetCookie(), [
      '__Host-refresh=a; Path=/; Secure; HttpOnly; SameSite=None; Partitioned',
      'laravel_session=b; Path=/; Secure; HttpOnly',
    ]);
    assert.equal(await response.text(), 'redirecting');
  });

  for (const status of [401, 404, 422, 429, 500]) {
    it(`後端回 ${status} 時原樣交回`, async () => {
      nextResponse = () => new Response('{"title":"x"}', { status, headers: { 'retry-after': '30' } });

      const { response } = await proxy(incoming('/api/scopes'));

      assert.equal(response.status, status);
      assert.equal(response.headers.get('retry-after'), '30');
      assert.equal(await response.text(), '{"title":"x"}');
    });
  }

  it('連不到後端時回 502，不丟出例外', async () => {
    globalThis.fetch = async () => {
      throw new TypeError('network error');
    };

    const response = await worker.fetch(incoming('/api/scopes'), ENV, {});

    assert.equal(response.status, 502);
  });
});

describe('設定錯誤時不轉發', () => {
  const badEnvs = {
    '沒設 ORIGIN_URL': { PROXY_SECRET: SECRET },
    'ORIGIN_URL 是 http': { ORIGIN_URL: 'http://origin.example.test', PROXY_SECRET: SECRET },
    'ORIGIN_URL 不是網址': { ORIGIN_URL: 'origin.example.test', PROXY_SECRET: SECRET },
    'ORIGIN_URL 帶路徑': { ORIGIN_URL: `${ORIGIN}/api`, PROXY_SECRET: SECRET },
    'ORIGIN_URL 帶帳密': { ORIGIN_URL: 'https://user:pw@origin.example.test', PROXY_SECRET: SECRET },
    'ORIGIN_URL 帶查詢字串': { ORIGIN_URL: `${ORIGIN}/?x=1`, PROXY_SECRET: SECRET },
    '沒設 PROXY_SECRET': { ORIGIN_URL: ORIGIN },
    'PROXY_SECRET 是空字串': { ORIGIN_URL: ORIGIN, PROXY_SECRET: '' },
    'PROXY_SECRET 短於 32 字元': { ORIGIN_URL: ORIGIN, PROXY_SECRET: SECRET.slice(0, -1) },
  };

  for (const [name, env] of Object.entries(badEnvs)) {
    it(`${name} → 500，不呼叫後端`, async () => {
      const response = await worker.fetch(incoming('/api/scopes'), env, {});

      assert.equal(response.status, 500);
      assert.equal(calls.length, 0);
      assert.equal((await response.text()).includes(SECRET), false);
    });
  }
});

describe('parseOrigin／buildTargetUrl', () => {
  it('結尾斜線與 port 會保留在 origin', () => {
    assert.equal(parseOrigin(`${ORIGIN}/`), ORIGIN);
    assert.equal(parseOrigin('https://origin.example.test:8443'), 'https://origin.example.test:8443');
  });

  it('路徑裡的 .. 不會跑出 origin', () => {
    assert.equal(buildTargetUrl(ORIGIN, `https://${PUBLIC_HOST}/../../x`).origin, ORIGIN);
  });
});
