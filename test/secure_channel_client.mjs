// 加密通道联调脚本（Node 18+，无依赖）：模拟前端走完 握手 → 交换密钥 → 加密请求 → 解密响应。
// 用法：node test/secure_channel_client.mjs [baseUrl] [authorization]
//   node test/secure_channel_client.mjs http://127.0.0.1:8501 "Bearer xxx"

const { subtle } = globalThis.crypto;
const base = (process.argv[2] || 'http://127.0.0.1:8501').replace(/\/$/, '');
const authorization = process.argv[3] || '';

const enc = new TextEncoder();
const dec = new TextDecoder();
const b64 = (buf) => Buffer.from(buf).toString('base64');
const unb64 = (s) => new Uint8Array(Buffer.from(s, 'base64'));

async function post(path, body, headers = {}) {
  const res = await fetch(base + path, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', ...headers },
    body: JSON.stringify(body ?? {}),
  });
  const text = await res.text();
  let json;
  try {
    json = JSON.parse(text);
  } catch {
    json = { raw: text };
  }
  return { status: res.status, json };
}

function check(name, ok, detail) {
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}`);
  if (!ok) {
    console.log('      ', JSON.stringify(detail));
    process.exitCode = 1;
  }
}

// 1. 握手：拿公钥
const hs = await post('/api/channel/handshake');
check('handshake 返回公钥', hs.status === 200 && hs.json.data?.public_key, hs);
if (!hs.json.data?.public_key) process.exit(1);
const { key_id, public_key } = hs.json.data;

// 2~3. 生成 reqKey / resKey，用 RSA-OAEP(SHA-1) 包裹
const pub = await subtle.importKey('spki', unb64(public_key), { name: 'RSA-OAEP', hash: 'SHA-1' }, false, ['encrypt']);
const reqRaw = crypto.getRandomValues(new Uint8Array(32));
const resRaw = crypto.getRandomValues(new Uint8Array(32));
const wrap = async (raw) => b64(await subtle.encrypt({ name: 'RSA-OAEP' }, pub, raw));

// 4~5. 交换密钥，拿 sid；原始密钥导入为不可导出的 CryptoKey
const ex = await post('/api/channel/exchange', { key_id, req_key: await wrap(reqRaw), res_key: await wrap(resRaw) });
check('exchange 返回 sid', ex.status === 200 && /^[a-f0-9]{32}$/.test(ex.json.data?.sid ?? ''), ex);
if (!ex.json.data?.sid) process.exit(1);
const { sid } = ex.json.data;
const aad = enc.encode(sid);
const reqKey = await subtle.importKey('raw', reqRaw, 'AES-GCM', false, ['encrypt']);
const resKey = await subtle.importKey('raw', resRaw, 'AES-GCM', false, ['decrypt']);

async function seal(obj) {
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const ct = await subtle.encrypt({ name: 'AES-GCM', iv, additionalData: aad }, reqKey, enc.encode(JSON.stringify(obj)));
  return { iv: b64(iv), ct: b64(ct) };
}

async function open(data) {
  const pt = await subtle.decrypt({ name: 'AES-GCM', iv: unb64(data.iv), additionalData: aad }, resKey, unb64(data.ct));
  return JSON.parse(dec.decode(pt));
}

const headers = { 'X-SC-Session-Id': sid, ...(authorization ? { Authorization: authorization } : {}) };

// 6~9. 加密请求 → 解密响应 data
const payload = { hello: '世界', n: 42, at: Date.now() };
const r = await post('/api/channel/echo', await seal(payload), headers);
check('响应 data 已加密，code/message 明文', r.status === 200 && r.json.encrypted === true && typeof r.json.data?.ct === 'string', r);
if (r.json.encrypted) {
  const data = await open(r.json.data);
  console.log('      解密后 data:', JSON.stringify(data));
  check('后端看到的 body 与发送一致', JSON.stringify(data.body) === JSON.stringify(payload), data);
  check('后端识别到会话', data.secure === true && data.sid === sid, data);
}

// 异常分支
const tampered = await seal(payload);
const bytes = unb64(tampered.ct);
bytes[0] ^= 0xff;
tampered.ct = b64(bytes);
const t = await post('/api/channel/echo', tampered, headers);
check('篡改密文 → 400', t.status === 400, t);

const plain = await post('/api/channel/echo', payload, headers);
check('带 sid 发明文 → 400（防降级）', plain.status === 400, plain);

const fake = await post('/api/channel/echo', await seal(payload), { 'X-SC-Session-Id': 'f'.repeat(32) });
check('不存在的 sid → 428', fake.status === 428, fake);

const badKeyId = await post('/api/channel/exchange', { key_id: 'stale', req_key: await wrap(reqRaw), res_key: await wrap(resRaw) });
check('过期 key_id → 428', badKeyId.status === 428, badKeyId);
