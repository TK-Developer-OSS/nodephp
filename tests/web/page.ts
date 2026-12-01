// html・defer・region と、流して出力するテスト。tests/web.php が Stream で出力して確かめる。
import { html, defer, region } from 'nodephp:html'

let base = ''
let base2 = ''
export function setBase(b: string, b2: string) {
  base = b
  base2 = b2
}

const slow = async (ms: number, id: string, other = false) => (await fetch(`${other ? base2 : base}/sleep?ms=${ms}&id=${id}`)).text()

/** defer なし: そのまま 1 回で出る */
export function plain() {
  return html`<p>${'<b>'}</p>${[html`<i>1</i>`, 2]}`
}

/** 2 つの defer。後ろのほうが先に終わる */
export async function streamed() {
  return html`<main>
    ${defer(async () => html`<p>A:${await slow(600, 'a')}</p>`, html`<p>loading A</p>`)}
    ${defer(async () => html`<p>B:${await slow(100, 'b', true)}</p>`, 'loading <B>')}
  </main>`
}

/** defer の中に defer。失敗する defer。Promise をそのまま埋め込む */
export function nested() {
  return html`<div>
    ${defer(async () => html`<section>outer ${defer(async () => html`<em>inner</em>`)}</section>`)}
    ${defer(async () => { throw new Error('secret detail') })}
    ${slow(50, 'p')}
  </div>`
}

/** 一覧の region。部分の要求ではこの中身だけを返す */
export function listPage(page: number) {
  return html`<!doctype html><title>list</title><h1>header</h1>
    ${region('list', html`<ul><li>page ${page}</li></ul>${defer(async () => html`<p>count ${await slow(50, 'c')}</p>`, 'counting')}<a href="?page=${page + 1}" data-np-nav="list">next</a>`)}
    <footer>${defer(async () => html`<p>footer ${await slow(50, 'f')}</p>`)}</footer>`
}

export function bad(kind: string) {
  if (kind === 'name') return region('Bad Name', html``)
  if (kind === 'defer') return defer('not a function' as any)
  if (kind === 'string') return (html as any)(['<p>', '</p>'], 'x')
  return null
}

/** defer の関数の同期の部分(最初の await まで)が重くても、骨組みは先に出る */
export function syncHeavy() {
  const busy = (ms: number) => { const t = Date.now(); while (Date.now() - t < ms) { /* 計算 */ } }
  return html`<p>shell</p>${defer(async () => { busy(300); return html`<p>late</p>` })}`
}
