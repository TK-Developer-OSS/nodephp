# 9. Web と DB の部品

[← 安全の仕組み](08-safety.md) · [目次](README.md) · 次: [テスト](10-tests.md)

ソース: [`web/`](../../web)、[`db/`](../../db)、[`lib/`](../../lib)

Web の部品と DB ドライバは、インタープリターの特別扱いではありません。前のページの仕組み(登録した PHP のモジュール、`NativeFunction` の境界、イベントループ、`Bridge`)を使う、ふつうのモジュールです。

## `nodephp:html` — `html`・`defer`・`region`

```ts
import { html, defer, region } from 'nodephp:html'

export async function render() {
  return html`<h1>News</h1>
    ${region('list', html`<ul>${items.map((n) => html`<li>${n.title}</li>`)}</ul>
      ${defer(async () => html`<p>${await weather()}</p>`, html`<p>loading…</p>`)}`)}`
}
```

### データの流れ

```
TS:  html`<li>${title}</li>`
        │  タグつきテンプレート: タグは (strings, ...values) を受け取る
        ▼
TaggedTemplateNode::eval  →  Rt::call(htmlTag, undefined, [TemplateStrings, title])
        │                    TemplateStrings はソースに書かれた文字列からだけ作られる
        ▼
Web\Html (PHP): strings がスクリプトのソース由来であることを確かめ、
        各 value をエスケープ(htmlspecialchars)する。ただし value がすでに「安全な HTML」のオブジェクトなら、そのまま
        ▼
「安全な HTML」の値  (PHP 側のオブジェクト。TS は持ち回せるが、作れない)
```

そのため `title = '<script>…'` は自動的に `&lt;script&gt;…` になり、TS のスクリプトが文字列を組み立てて、それを信頼された HTML として扱わせることはできません。

### `defer` のストリーミング

`render()` は、`defer` の置き場所を含む安全な HTML の木を返します。`Web\Stream::send()` がそれを出力します。

```
1. 骨組みを先に送る:   <h1>News</h1> … <np-slot id="np-d1">loading…</np-slot> …     (flush)
2. すべての defer の関数を走らせる(async。中の fetch() はイベントループで並列に走る)。
3. 1 つ終わるたびに追記する:
     <template id="np-t-d1"> <p>Sunny</p> </template>
     <script>(function(){ var t = document.currentScript.previousElementSibling; … __np(id) })()</script>
   ブラウザが template の中身を slot に差し替える。
4. 例外を投げた defer はエラーの表示に差し替える。理由は `error_log` に出し、ページには出さない。
```

`Stream` が出せる script は 3 種類の固定の文字列なので、`Stream::cspHashes()` がその SHA-256 を `script-src` 用に返します。nonce も `'unsafe-inline'` も要りません。

### `region` と部分更新

`region('list', body)` はページの一部に名前をつけます。`data-np-nav="list"` のついたリンクは、リクエストヘッダー `X-NodePHP-Region: list` つきで取得され、`Stream` は同じページを描いて、その region の中身(と、境界の印をつけた `defer` の結果)だけを返します。ブラウザ側のコードは最初の `region` と一緒にストリームで流します。`.js` のファイルも URL もありません。

## `fetch`

`fetch` は `NativeFunction` として `Rt::$global` に登録され、その `Web\Fetch` オブジェクトは `Rt::$io` に `IoSource` としても登録されます。

```
await fetch(url)
   NativeFunction → allowFetch() で origin を確認 → curl_multi_add_handle → 未決の Promise を返す
   AwaitNode → Fiber::suspend
   Rt::runLoop: マイクロタスクが空 → $io のソースが忙しい → Fetch::wait() = curl_multi_select / exec
   転送が終わる → Promise が Response オブジェクトで決着 → マイクロタスク → Fiber 再開
```

`Promise.all([fetch(a), fetch(b)])` は同じ `curl_multi` に 2 つのハンドルを足すので、2 つの転送が同時に進みます。

## DB ドライバ — `nodephp:db` と `@prisma/client`

層の構成:

```
あなたのスクリプト   import { DB } from 'nodephp:db'          (または '@prisma/client': 別名のファイル)
                     await db.user.findMany({ where: { age: { gte: 18 } } })
                          │
lib/db.ts            TypeScript: Prisma の形の API、クラスとしてのエラー
                          │   import * as native from 'nodephp:db/native'     ← 内部モジュール。lib/ からだけ使える
                          ▼
db/Native.php        NativeFunction: open, models, run, …
                          │   Bridge::to(args)       ただのデータだけ
                          ▼
db/Client.php        (モデル, 操作, 引数) とスキーマから SQL を組み立てる
db/Schema.php        schema.nodephp(Prisma のスキーマ書式)を解析する
                          │   PDO のプリペアドステートメント。値はパラメータとして束縛
                          ▼
                     行 → Bridge::from → JsArray / JsObject → スクリプトへ戻る
```

1 回の呼び出しの旅:

```
TS    db.user.findMany({ where: { age: { gte: 18 } } })
 ↓ lib/db.ts
TS    native.run(handle, 'user', 'findMany', { where: { age: { gte: 18 } } })
 ↓ Bridge::to
PHP   ['where' => ['age' => ['gte' => 18]]]
 ↓ Client::run
SQL   SELECT … FROM user WHERE age >= ?              束縛: [18]     (例示。引用符の付け方はデータベースによる)
 ↓ PDO
PHP   [['id' => 1, 'name' => 'Ann', 'age' => 30], …]
 ↓ Bridge::from
TS    [ { id: 1, name: 'Ann', age: 30 }, … ]
```

大事な性質:

- フィールド名とモデル名は、スクリプトではなく **スキーマ** から来ます。未知の列は検証エラーです。
- 値は必ず束縛パラメータです。生の SQL は、タグつきテンプレート(`$queryRaw`\`…${x}…\`)だけで使え、各 `${}` がプレースホルダーになります。SQL 文字列を受け取る関数はありません。
- 表は `php nodephp/bin/db.php push --schema schema.nodephp [--create]` で作ります。
- 動作を確認したのは SQLite だけです。MySQL と PostgreSQL の経路はありますが、未検証です。
