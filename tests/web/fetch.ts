// fetch のテスト。tests/web.php が base(テスト用サーバーの URL)を渡して呼ぶ。
const results: string[] = []
function check(name: string, ok: boolean, detail: unknown = '') {
  results.push((ok ? 'ok  ' : 'NG  ') + name + (ok ? '' : ' :: ' + JSON.stringify(detail)))
}
async function rejects(name: string, p: Promise<unknown>, pattern: RegExp) {
  try {
    await p
    check(name, false, 'did not reject')
  } catch (e: any) {
    const msg = String(e?.message) + ' / ' + String(e?.cause?.message ?? '')
    check(name, e instanceof TypeError || e instanceof RangeError ? pattern.test(msg) : false, msg)
  }
}

export async function denied(base: string): Promise<string[]> {
  await rejects('許可していない相手は呼べない', fetch(base + '/text'), /is not allowed/)
  return results
}

export async function basic(base: string): Promise<string[]> {
  const r = await fetch(base + '/text')
  check('status 200', r.status === 200 && r.ok === true, r.status)
  check('本文(UTF-8)', (await r.text()) === 'こんにちは')
  check('同じ名前のヘッダーはつなぐ', r.headers.get('x-test') === 'a, b', r.headers.get('x-test'))
  check('ヘッダー名は大文字小文字を区別しない', r.headers.get('X-TEST') === 'a, b' && r.headers.has('Content-Type'))
  check('無いヘッダーは null', r.headers.get('x-none') === null)
  check('bodyUsed', r.bodyUsed === true)
  await rejects('本文は 2 回読めない', r.text(), /already been read/)
  const keys: string[] = []
  for (const [k] of r.headers) keys.push(k)
  check('headers を for..of で回せる', keys.includes('x-test') && keys.includes('content-type'), keys)

  const j = await (await fetch(base + '/json')).json()
  check('json()', j.n === 1 && j.list.length === 2 && JSON.stringify(j.empty) === '{}', j)

  const m = await fetch(base + '/missing')
  check('404 は reject しない(ok が false)', m.status === 404 && m.ok === false && (await m.text()) === 'nope')

  const e = await (await fetch(base + '/echo', { method: 'post', body: 'hello', headers: { 'X-Custom': 'v1' } })).json()
  check('POST の本文とヘッダー', e.method === 'POST' && e.body === 'hello' && e.x === 'v1' && e.type.startsWith('text/plain'), e)
  const f = await (await fetch(base + '/echo', { method: 'POST', body: new URLSearchParams({ a: '1', b: 'x y' }) })).json()
  check('URLSearchParams はフォームとして送る', f.body === 'a=1&b=x+y' && f.type.startsWith('application/x-www-form-urlencoded'), f)
  const g = await (await fetch(base + '/echo', { method: 'PUT', body: '{}', headers: [['content-type', 'application/json']] })).json()
  check('ヘッダーは配列でも渡せる', g.method === 'PUT' && g.type === 'application/json', g)

  await rejects('GET に本文は付けられない', fetch(base + '/echo', { body: 'x' }), /GET\/HEAD method cannot have body/)
  await rejects('ヘッダーの改行は拒む', fetch(base + '/echo', { headers: { 'X-A': 'v\r\nX-B: evil' } }), /invalid header/)
  await rejects('ヘッダー名の不正な文字は拒む', fetch(base + '/echo', { headers: { 'X A': 'v' } }), /invalid header/)
  await rejects('http(s) 以外は呼べない', fetch('file:///etc/passwd'), /invalid URL/)
  return results
}

export async function redirects(base: string): Promise<string[]> {
  const r = await fetch(base + '/redirect?to=/text')
  check('リダイレクトをたどる', r.status === 200 && r.redirected === true && r.url === base + '/text', [r.status, r.url])
  const s = await (await fetch(base + '/redirect?code=303&to=/echo', { method: 'POST', body: 'x' })).json()
  check('303 は GET になり本文を捨てる', s.method === 'GET' && s.body === '', s)
  const t = await (await fetch(base + '/redirect?code=307&to=/echo', { method: 'POST', body: 'x' })).json()
  check('307 は POST と本文のまま', t.method === 'POST' && t.body === 'x', t)
  const m = await fetch(base + '/redirect?to=/text', { redirect: 'manual' })
  check("redirect: 'manual' は 302 を返す", m.status === 302 && m.headers.get('location') === '/text', m.status)
  await rejects("redirect: 'error' は失敗", fetch(base + '/redirect', { redirect: 'error' }), /fetch failed \/ unexpected redirect/)
  await rejects('許可していない相手へのリダイレクトは拒む', fetch(base + '/redirect?to=' + encodeURIComponent('http://example.com/')), /is not allowed/)
  let deep = '/text'
  for (let i = 0; i < 6; i++) deep = '/redirect?to=' + encodeURIComponent(deep)
  await rejects('リダイレクトの回数の上限', fetch(base + deep), /redirect count exceeded/)
  return results
}

export async function limits(base: string): Promise<string[]> {
  await rejects('応答の大きさの上限', fetch(base + '/big?n=5000'), /fetch failed \/ response body is larger/)
  const ok = await fetch(base + '/big?n=100')
  check('上限より小さければ読める', (await ok.text()).length === 100)
  await rejects('接続できない相手は fetch failed', fetch('http://127.0.0.1:1/'), /fetch failed/)
  return results
}

export async function anyHost(base: string): Promise<string[]> {
  await rejects("'*' でも内部のアドレスは拒む", fetch(base + '/text'), /internal address/)
  await rejects("'*' でも localhost は拒む", fetch('http://localhost:9/'), /internal address/)
  return results
}

export async function parallel(base: string, bases: string[]): Promise<string[]> {
  // テスト用の php -S は 1 つで並列に答えないことがあるので、4 本を別々のサーバーへ送る
  const rs = await Promise.all([1, 2, 3, 4].map((i) => fetch(bases[i - 1] + '/sleep?ms=400&id=' + i).then((r) => r.text())))
  check('Promise.all で並列に通信する(結果は順番どおり)', rs.join(',') === 'slept 1,slept 2,slept 3,slept 4', rs)
  return results
}
