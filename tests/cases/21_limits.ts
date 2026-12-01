// 実行時エラーが TS 側で捕まえられること
const tests: [string, () => unknown][] = [
  ["undefined call", () => (undefined as any)()],
  ["not a function", () => ({} as any).nope()],
  ["str method", () => ("s" as any).nope()],
  ["new non-class", () => new (5 as any)()],
  ["const assign", () => { const c = 1; (c as any)++ }],
  ["undeclared", () => (missing as any)],
  ["bad regex", () => new RegExp("(")],
  ["bad array length", () => new Array(-1)],
  ["repeat neg", () => "x".repeat(-1)],
  ["reduce empty", () => [].reduce((a, b) => a)],
  ["destructure null", () => { const { a } = null as any }],
  ["not iterable", () => { const [a] = 5 as any }],
  ["spread non-iterable", () => [...(5 as any)]],
  ["in on primitive", () => "a" in (5 as any)],
  ["instanceof non-callable", () => ({}) instanceof ({} as any)],
  ["class without new", () => (Map as any)()],
  ["toFixed range", () => (1).toFixed(101)],
  ["JSON cycle", () => { const o: any = {}; o.self = o; return JSON.stringify(o) }],
  ["super missing", () => { class A { m() { return (this as any).zz() } } return new A().m() }],
  ["stack", () => { const f = (): number => f(); return f() }],
]
for (const [name, fn] of tests) {
  try { fn(); console.log(name, "-> no error") } catch (e: any) { console.log(name, "->", e instanceof Error ? e.name : typeof e) }
}
