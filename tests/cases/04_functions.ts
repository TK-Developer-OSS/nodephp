function add(a: number, b: number = 10, ...rest: number[]): number { return a + b + rest.length }
console.log(add(1), add(1, 2), add(1, 2, 3, 4), add(1, undefined, 5))
console.log(hoisted(2))
function hoisted(n: number) { return n * 2 }
const sq = (x: number) => x * x
const obj = (x: number) => ({ x })
const idf = <T,>(x: T): T => x
console.log(sq(4), obj(1).x, idf("g"), ((a, b) => a - b)(5, 3))
function counter() { let c = 0; return { inc: () => ++c, get: () => c } }
const c1 = counter(), c2 = counter()
c1.inc(); c1.inc(); c2.inc()
console.log(c1.get(), c2.get())
const fact = function f(n: number): number { return n <= 1 ? 1 : n * f(n - 1) }
console.log(fact(10), fact.name, sq.length)
function fib(n: number): number { return n < 2 ? n : fib(n - 1) + fib(n - 2) }
console.log(fib(20))
const o = { v: 5, m() { return this.v }, arrow: () => typeof this, n: function () { return [1].map(() => this.v)[0] } }
console.log(o.m(), o.n())
function who(this: any, greeting: string) { return greeting + " " + this.name }
console.log(who.call({ name: "A" }, "hi"), who.apply({ name: "B" }, ["yo"]), who.bind({ name: "C" })("hey"))
const compose = (...fs: Function[]) => (x: any) => fs.reduceRight((acc, f) => f(acc), x)
console.log(compose((x: number) => x + 1, (x: number) => x * 2)(5))
function noReturn() { }
console.log(noReturn(), (function () { return })())
function defaults({ a = 1, b = 2 }: { a?: number, b?: number } = {}, [c, d = 9]: number[] = [7]) { return [a, b, c, d] }
console.log(defaults(), defaults({ b: 5 }, [1, 2]))
function over(a: string): string
function over(a: number): number
function over(a: any): any { return a }
console.log(over(1), over("s"))
let depth = 0
function deep(): number { depth++; return deep() }
try { deep() } catch (e) { console.log(e instanceof RangeError, depth > 100) }
async function later(x: number): Promise<number> { return x + 1 }
async function main() { const v = await later(1); console.log("async", v) }
main()
