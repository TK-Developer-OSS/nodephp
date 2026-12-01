// BigInt: リテラル・演算・比較・変換・Map のキー・エラーの文言を Node.js と比べる
const b = 10n ** 20n
console.log(String(b), typeof b, b)
console.log(2n ** 64n, -(2n ** 63n), 7n / 2n, -7n / 2n, 7n % 3n, -7n % 3n)
console.log(0xffn, 0b101n, 0o17n, 1_000n)
console.log(1n === 1n, 1n == 1, 1n < 2, 2n > 1.5, 1n < 1.5, 10n > 9.99, 1n == '1', 0n ? 'y' : 'n', !0n)
console.log(BigInt(42), BigInt('0x10'), BigInt(' 123 '), BigInt(true), Number(123n), parseInt('5') + Number(5n))
console.log((255n).toString(16), (255n).toString(2), (1234567n).toLocaleString(), `${12n}`)
let x = 5n; x++; x += 10n; x *= 2n; console.log(x, ~5n, 6n & 3n, 6n | 1n, 6n ^ 3n, 1n << 70n, -9n >> 1n)
const m = new Map([[1n, 'a']]); console.log(m.get(1n), new Set([1n, 1n, 2n]).size, [3n, 1n, 2n].sort().join(','))
console.log(BigInt.asIntN(8, 255n), BigInt.asUintN(8, -1n), 123456789012345678901234567890n * 987654321098765432109876543210n)
for (const f of [() => 1n + 1, () => +1n, () => JSON.stringify({ a: 1n }), () => 1n / 0n, () => BigInt(1.5), () => BigInt('x'), () => Math.max(1n), () => 1n >>> 0n]) {
  try { f(); console.log('no error') } catch (e: any) { console.log(e.constructor.name, e.message) }
}
console.log([1n, 2n], { a: 3n })
