const log = (...a: any[]) => console.log(a.map(x => typeof x === "string" ? x : JSON.stringify(x)).join(" "))
const o: any = { a: 1, "b c": 2, 3: "three", [`k${1 + 1}`]: 4, nested: { deep: { v: 5 } } }
log(o.a, o["b c"], o[3], o.k2, o.nested.deep.v, o.missing, "a" in o, "z" in o)
o.z = 26; o["new key"] = true; delete o.a
log(Object.keys(o), Object.values({ x: 1, y: [2] }), Object.entries({ x: 1 }), JSON.stringify(o))
const a = 1, b = "two"
const sh = { a, b, f() { return this.a }, g: (x: number) => x + 1 }
log(sh, sh.f(), sh.g(1))
const merged = { ...sh, a: 9, ...{ c: 3 }, ...null }
log(JSON.stringify(merged), Object.assign({}, { x: 1 }, { y: 2 }), Object.fromEntries([["p", 1], ["q", 2]]))
log(o?.nested?.deep?.v, o?.nope?.deep.v.x, o.nope?.(), o.nested?.["deep"], o.fn?.(1), sh.g?.(5))
const ref = sh; ref.a = 100; log(sh.a, ref === sh, { } === { }, [] === [])
const { a: aa, b: bb = "d", zz = "def", ...others } = { a: 1, c: 3, d: 4 } as any
log(aa, bb, zz, others)
let x = 1, y = 2;
[x, y] = [y, x]; ({ x, y } = { x: y, y: x } as any)
log(x, y)
const counts: Record<string, number> = {}
for (const w of ["a", "b", "a"]) counts[w] = (counts[w] ?? 0) + 1
log(counts, Object.keys(counts).length, typeof counts.q)
log(null ?? "d", undefined ?? "d", 0 ?? "d", "" || "d", 0 && "x", 1 && "x")
try { (null as any).x } catch (e: any) { log(e.name, e.message) }
try { (undefined as any).f() } catch (e: any) { log(e instanceof TypeError) }
try { o.missing.x } catch (e: any) { log(e.message) }
try { o.missing() } catch (e: any) { log(e.constructor === TypeError || e instanceof TypeError) }
log(Object.keys("ab"), Object.hasOwn(o, "z"), JSON.stringify({ u: undefined, f() { }, n: null, d: new Date(0), nan: NaN }))
