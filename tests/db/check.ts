// DB ドライバのテストの道具。check(名前, 実際, 期待) を JSON で比べて ok / NG を出す。
let n = 0
let ng = 0
export function check(name: string, got: unknown, want: unknown): void {
  n++
  const g = JSON.stringify(got)
  const w = JSON.stringify(want)
  if (g === w) {
    console.log(`ok  ${name}`)
  } else {
    ng++
    console.log(`NG  ${name}\n      got:  ${g}\n      want: ${w}`)
  }
}
export async function throws(name: string, f: () => Promise<unknown> | unknown, want: (e: any) => unknown, expected: unknown): Promise<void> {
  try {
    await f()
    check(name, 'no error', expected)
  } catch (e) {
    check(name, want(e), expected)
  }
}
export function done(): void {
  console.log(`-- ${n - ng} / ${n}`)
}
