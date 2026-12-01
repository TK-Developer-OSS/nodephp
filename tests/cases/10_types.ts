import type { Unused } from "./lib/util.ts"
type ID = string | number
type Fn<T> = (x: T, ...rest: T[]) => T | undefined
type Obj = { a: number; b?: string; readonly c: Array<Map<string, number[]>>; [k: string]: unknown }
type Cond<T> = T extends string ? "s" : T extends number ? "n" : never
type Keys = keyof Obj; type Lit = `prefix-${string}`
interface Box<T extends object = {}> extends Iterable<T> { value: T; map<U>(f: (v: T) => U): Box<U> }
const id: ID = 5 as ID
const m: Map<string, Array<number>> = new Map<string, Array<number>>()
const mm: Map<string, Map<string, number>>= new Map()
m.set("a", [1]); mm.set("x", new Map([["y", 2]]))
function gen<T, U extends keyof any = string>(x: T, y?: U): [T, U | undefined] { return [x, y] }
const tuple = gen<number, string>(1, "s")
const assertIsStr: (v: unknown) => asserts v is string = (v) => { if (typeof v !== "string") throw new Error("no") }
function isNum(v: unknown): v is number { return typeof v === "number" }
let maybe: string | undefined = "x"
const len = maybe!.length + (maybe as string).length
const sat = { a: 1 } satisfies Record<string, number>
const fnT: Fn<number> = (x) => x
const arr = [1, 2, 3] as const
const cmp = (a: number, b: number): boolean => a < b && b > a
const g = id < 10 ? "lt" : "ge"
let u: undefined | null | void = undefined
abstract class Q<T> { abstract get(): T; declare ghost: string; opt?: number; def!: string }
class R extends Q<number> implements Box<any> { value: any; get(): number { return 1 } map<U>(f: (v: any) => U): any { return f(this.value) } }
console.log(id, m.get("a"), mm.get("x")!.get("y"), tuple, isNum(3), len, sat.a, fnT(2), arr.length, cmp(1, 2), g, u, new R().get(), Object.keys(new R()))
export type { ID }
export { }
