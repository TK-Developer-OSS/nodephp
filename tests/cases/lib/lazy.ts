// 動的 import() の相対パスは、await の後でも、この式を書いたファイルを基準にする(適合テスト用)
export async function lazyPlusOne(n: number) {
  await null
  const m = await import("./util.ts")
  return m.plusOne(n)
}
