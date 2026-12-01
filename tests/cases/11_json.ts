const log = (...a: any[]) => console.log(a.map(x => typeof x === "string" ? x : JSON.stringify(x)).join(" "))
const data = { s: "str", n: 1.5, i: 10, b: true, z: null, arr: [1, "two", [3], { four: 4 }], obj: { nested: { deep: [] } }, e: {}, u: undefined }
log(JSON.stringify(data))
log(JSON.stringify(data, null, 2))
log(JSON.stringify([undefined, () => 1, NaN, Infinity, -0, "é\u0001"]), JSON.stringify("x"), JSON.stringify(null), JSON.stringify(undefined), JSON.stringify(5))
const back = JSON.parse('{"a":[1,2,{"b":null}],"c":"d","e":1.5e2,"f":{},"g":[],"h":"\\u3042\\n","1":true}')
log(back.a[2].b, back.c, back.e, Object.keys(back), back.a.length, Array.isArray(back.g), back.h, JSON.stringify(back))
log(JSON.parse("123"), JSON.parse('"s"'), JSON.parse("null"), JSON.parse("[]").length, JSON.parse(" true "))
try { JSON.parse("{bad") } catch (e: any) { log(e.name) }
class P { constructor(public x: number, private y: number) { } toJSON() { return { x: this.x, sum: this.x + this.y } } }
log(JSON.stringify({ p: new P(1, 2), list: [new P(3, 4)] }), JSON.stringify({ a: 1, b: [1, 2] }, null, "\t"))
const deepCopy = JSON.parse(JSON.stringify(data)); deepCopy.arr[3].four = 44
log(data.arr[3], deepCopy.arr[3], deepCopy.u, "u" in deepCopy)
