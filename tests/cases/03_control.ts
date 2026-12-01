let out: string[] = []
for (let i = 0; i < 5; i++) { if (i === 1) continue; if (i === 4) break; out.push("i" + i) }
for (const x of [10, 20, 30]) out.push("x" + x)
for (const k in { a: 1, b: 2 }) out.push("k" + k)
for (const k in ["p", "q"]) out.push("idx" + k + typeof k)
for (const ch of "añ") out.push(ch)
let w = 0; while (w < 3) w++
do { w += 10 } while (w < 0)
out.push("w" + w)
console.log(out.join(" "))

function classify(n: number): string {
  switch (true) { case n < 0: return "neg"; case n === 0: return "zero" }
  switch (n) {
    case 1:
    case 2: return "small"
    case 3: { const r = "three"; return r }
    default: return "big"
  }
}
console.log(classify(-1), classify(0), classify(2), classify(3), classify(9))

function fall(n: number) { let r = ""; switch (n) { case 1: r += "1"; case 2: r += "2"; break; default: r += "d"; case 3: r += "3" } return r }
console.log(fall(1), fall(2), fall(3), fall(7))

const fns: (() => number)[] = []
for (let i = 0; i < 3; i++) fns.push(() => i * 10)
for (const v of [7, 8]) fns.push(() => v)
console.log(fns.map(f => f()))

let count = 0
for (let i = 0; i < 3; i++) for (let j = 0; j < 3; j++) { if (j === 2) break; count++ }
console.log(count)
if (count > 5) console.log("gt"); else if (count === 6) console.log("eq"); else console.log("else")
let x = 0
for (;;) { if (++x > 3) break }
for (x = 10; x < 12; x++);
console.log(x)
const a = [1, 2, 3]; let sum = 0
for (let i = 0, n = a.length; i < n; i++) sum += a[i]
console.log(sum)
