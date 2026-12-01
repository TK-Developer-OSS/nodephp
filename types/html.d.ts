// NodePHP の HTML の部品(nodephp:html)と fetch の型。実体は web/Html.php・web/Fetch.php。
declare module 'nodephp:html' {
  /** 安全な HTML の値。html`...` などだけが作れる。 */
  export interface SafeHtml {
    readonly __nodephpSafeHtml: never
  }
  /**
   * ソースに書いた HTML に値を埋め込んで、安全な HTML を作るタグ。値は自動でエスケープする。
   * SafeHtml はそのまま、配列は中身を順に、null・undefined・false は空、Promise は後から流す部分になる。
   * 属性の値は必ず引用符で囲むこと: html`<a href="${url}">`
   */
  export function html(strings: TemplateStringsArray, ...values: unknown[]): SafeHtml
  /** 後から流して出力する部分。fallback は終わるまでの仮の表示。 */
  export function defer(render: () => Promise<unknown> | unknown, fallback?: unknown): SafeHtml
  /** 部分差し替えの単位。data-np-nav="名前" のリンク・フォームで、この中身だけを取り替える。名前は /^[a-z][a-z0-9_-]{0,31}$/ */
  export function region(name: string, content: unknown): SafeHtml
  export function escapeHtml(text: unknown): string
  export function isSafeHtml(value: unknown): value is SafeHtml
}
