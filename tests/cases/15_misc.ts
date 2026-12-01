// コメント /* nested-looking */ and unicode 識別子
const 変数 = 1; let $d = 2, _u = 3
/* block
   comment */ console.log(変数 + $d + _u)
const a = 1
const b = a
  + 2
const c = [1, 2, 3]
  .map(x => x * 2)
  .filter(x => x > 2)
console.log(b, c)
let i = 0
i
++
i
console.log(i)
const f = () => {
  return (
    1 + 1
  )
}
function g() {
  return
  1
}
console.log(f(), g())
const t = true ? false ? 1 : 2 : 3
const cond = a ? (b) : c
const arrowInCond = a ? (x: number) => x + 1 : (x: number): number => x - 1
console.log(t, cond, arrowInCond(1), a ? { k: 1 }.k : [0][0])
const o = { if: 1, class: 2, new: 3, function: 4, get: 5, set: 6, async: 7, static: 8, type: 9, of: 10 }
console.log(o.if + o.class + o.new + o.function + o.get + o.set + o.async + o.static + o.type + o.of)
const type = 1, of = 2, async = 3, get = 4, as = 5, from = 6, declare = 7, readonly = 8
console.log(type + of + async + get + as + from + declare + readonly, type < of, (as as number) > 1)
console.log(0x1F, 0b101, 0o17, 1_000_000, .5, 5., 1e3, 0.1e-2)
console.log(1 < 2 && 3 > 2, a < b, [1, 2].length < 3)
const lt = (x: number, y: number) => x < y; console.log(lt(1, 2))
const tpl = `a${1}b${`c${2}d${[3].map(n => `<${n}>`)}`}e${{ k: "}" }.k}`; console.log(tpl)
const big = `<div class="x">
  <p>${"<b>"} ${a > 0 ? `yes ${a}` : "no"}</p>
</div>`
console.log(big)
console.log(typeof void 0, !(1 > 2), -(-1), +"3" + +"4", - -1, !!"s", typeof typeof 1)
console.log(((x) => x)(1), (function () { return 2 })(), (() => ({}))(), [() => 1][0](), ((a, b = 2) => a + b)(1))
let und; console.log(und, und ?? "dflt", und?.x, typeof und)
const re = 10 / 2 / 5, re2 = "a/b".split("/").length / 2; console.log(re, re2)
if (a) { } else { }
; ;
{ const scoped = 1; { const scoped = 2; console.log(scoped) } console.log(scoped) }
console.log([1, 2, 3,].length, { a: 1, }.a, ((a, b,) => a + b)(1, 2,), [, 1].length)
console.log("in" in { in: 1 }, 1 in [0, 1], !("x" in {}), a instanceof Object, [] instanceof Array, [] instanceof Object)
