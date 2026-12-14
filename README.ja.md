# NodePHP

リポジトリ: https://github.com/TK-Developer-OSS/nodephp

**TypeScript を、PHP だけで動かす。**

NodePHP は、TypeScript のコードを PHP の中で読み込んで実行するエンジンです。
Node.js も PHP 拡張も要りません。一般的な LAMP のレンタルサーバーに置くだけで動きます。

```ts
// hello.ts
const greet = async (name: string): Promise<string> => `Hello, ${name}!`

for (const name of ['Kyoto', 'PHP']) {
  console.log(await greet(name))
}
```

```console
$ php bin/run.php hello.ts
Hello, Kyoto!
Hello, PHP!
```

## 目的

- **PHP しか動かない環境でも、TypeScript で書けるようにする。** 書き手は型のある言語で書き、置き場所は今ある PHP のホスティングのまま。
- **安全に動かす。** TypeScript を PHP のコードに変換して `eval` する方式は取りません。PHP のコードを生成せず、`eval` も `exec` も一時ファイルも使いません。
- **Node.js と同じ結果を返す。** 同じコードを Node.js で動かしたときの出力を正解として、継続的に比べています。

## 仕組み

```
TypeScript ──字句解析・構文解析──▶ 多次元の連想配列 ──組み立て──▶ ノードの木 ──評価──▶ 結果
            (src/Lexer, Parser)    ['op' => 'Add', ...]  (logicchain/Builder)  AddNode / IfNode / CallNode ...
```

1. **TypeScript を配列にする。** PHP で書いた字句解析器と構文解析器が、ソースを多次元の連想配列にします。型注釈は読み飛ばします(型チェックはエディタや `tsc` の仕事です)。
2. **配列をノードの木にする。** 配列の `op` に対応するノードクラスだけを組み立てます。対応表に無い名前は受け付けず、配列の中身から PHP のクラス名や関数名を組み立てて呼ぶこともしません。
3. **木をたどって評価する。** `Add` や `And` のような演算ノードが左右のオペランドへの参照を持ち、木をたどって値を求めます(LogicChain 方式)。

解析結果はメモリ上だけで扱います。APCu が使える環境では、解析結果をメモリにキャッシュします。

## 対応している TypeScript

| 分類 | 内容 |
|---|---|
| 基本 | `let` / `const`、演算子一式、`??`、`?.`、テンプレートリテラル(タグつきを含む)、スプレッド、分割代入 |
| 制御 | `if`、`for`、`for-of`、`for-in`、`while`、`switch`、ラベルつき `break` / `continue`、`try` / `catch` / `finally` |
| 関数 | 関数宣言、アロー関数、既定値、残余引数、クロージャ、`call` / `apply` / `bind` |
| クラス | フィールド、引数プロパティ、getter / setter、`static`、継承と `super`、`abstract`、`#private` |
| 非同期 | `async` / `await`、`Promise`(`all` / `allSettled` / `race` / `any`)、`setTimeout`、`for await` |
| ジェネレーター | `function*`、`yield` / `yield*`、async ジェネレーター、`Symbol.iterator` |
| モジュール | `import` / `export`、`import * as`、動的 `import()`、トップレベル `await` |
| 型の構文 | 型注釈、`interface`、`type`、ジェネリクス、`as`、`satisfies`、`enum`、`namespace` |
| 組み込み | BigInt(64 ビットを超える値のビット演算を除く)、Math、JSON、Map、Set、WeakMap、Date、RegExp、Symbol、URL、URLSearchParams、Intl.NumberFormat、`structuredClone`、型付き配列(`Uint8Array` など 9 種)、`TextEncoder` / `TextDecoder` ほか |
| オブジェクト | `Object.create`(`Object.create(null)` を含む)、`Object.getPrototypeOf` / `setPrototypeOf`、クラスと関数の `.prototype`、古い書き方のコンストラクタ関数への `new`、`Proxy`(よく使う罠すべてと `Proxy.revocable`)と `Reflect` |

非同期は PHP の Fiber で実装しており、`await` の前後の実行順も Node.js と同じになります。

### 対応していないもの

`var`、`String.raw`、デコレーター、組み込みのプロトタイプ(`Array.prototype` など)、`ArrayBuffer`(型付き配列はメモリを共有しないので、`subarray` は写しを返します)、そして **`eval` と `new Function`(意図して用意していません)**。
対応していない構文は、行番号つきのエラーで止まります。

## 安全のための仕組み

- **呼べるものは登録制。** TypeScript から呼べる PHP の処理は、登録したものだけです。`phpinfo()` も `system()` も見えません。
- **読めるファイルを限定。** `import` できるのは、指定したディレクトリの中の `.ts` ファイルだけです。
- **上限つきで実行。** 実行の手数、呼び出しの深さ、配列や文字列の大きさ、構文の入れ子の深さ、データの入れ子の深さ(128 段)に上限があります。無限ループは途中で止まり、TypeScript の `try` / `catch` では握りつぶせません。

## DB ドライバ(nodephp:db)

PDO の上に、Prisma と同じ書き方の DB ドライバを組み込んでいます。TypeScript 側は入口だけで、問い合わせの検査・SQL の組み立て・実行は PHP 側で行います。

```ts
import { PrismaClient } from '@prisma/client'      // または import { DB } from 'nodephp:db'

const prisma = new PrismaClient()
const user = await prisma.user.create({ data: { email: 'a@example.com', posts: { create: { title: 'Hello' } } } })
const users = await prisma.user.findMany({
  where: { posts: { some: { published: true } } },
  include: { posts: { orderBy: { id: 'desc' } }, _count: { select: { posts: true } } },
})
const rows = await prisma.$queryRaw`SELECT * FROM "User" WHERE id = ${user.id}`
```

- **2 つの名前。** `nodephp:db` の `DB` と、その別名の `@prisma/client` の `PrismaClient`。中身は同じです。`@prisma/client` は Prisma で書かれたコードを動かすための別名で、Prisma 社とは関係ありません。
- **スキーマ。** アプリの最上位に Prisma の書式の `schema.nodephp` を置きます(`DB` では TS のオブジェクトでも渡せます)。`model`・`enum`・`@id`・`@unique`・`@default`・`@map`・`@updatedAt`・`@relation`・`@@id`・`@@unique`・`@@index`・`@@map` に対応しています。
- **接続。** Prisma の URL(`file:./dev.sqlite`、`mysql://…`、`postgresql://…`)を、スキーマの `datasource` か `new PrismaClient({ datasourceUrl })` で渡します。内部で PDO の DSN に変換して接続するだけで、特定の DB に特化しません。sqlite のファイルは自動では作りません(無ければエラー)。
- **使える操作。** `findMany`・`findFirst`・`findUnique`(`OrThrow` も)・`count`・`aggregate`・`groupBy`・`create`・`createMany`・`update`・`updateMany`・`upsert`・`delete`・`deleteMany`、`where` の演算子一式(`equals`・`not`・`in`・`notIn`・`lt`・`lte`・`gt`・`gte`・`contains`・`startsWith`・`endsWith`・`mode: 'insensitive'`・`AND`・`OR`・`NOT`)、関連(`include`・`select` の入れ子・`some`・`every`・`none`・`is`・`isNot`・`_count`、入れ子の `create`・`connect`・`connectOrCreate`・`disconnect`・`set`・`update`・`updateMany`・`deleteMany`、暗黙の多対多)、`$transaction`(配列と関数)、`$queryRaw`・`$executeRaw`・`Prisma.sql`・`Prisma.join`。
- **型。** 日時は `Date`、`Json` はオブジェクト、`BigInt` は BigInt、`Decimal` は `Prisma.Decimal` で返します。保存形式も Prisma と同じです(sqlite の日時は 1970 年からのミリ秒)。
- **表の作成。** `php bin/db.php push --schema schema.nodephp [--create]`(Prisma の `db push` と同じ。足りない表・列・索引・外部キーを作り、消すことはしません)。
- **安全。** 表名・列名はスキーマにあるものだけ、値はすべて型つきのプレースホルダーで渡します。生の SQL は `$queryRaw` などのタグ付きテンプレートだけで、文字列から SQL を組み立てる `$queryRawUnsafe`・`$executeRawUnsafe`・`Prisma.raw` は、呼ぶと必ず止まります。
- **まだ無いもの。** `cursor`・`distinct`・`having`・関連での並べ替え・`createManyAndReturn`・`$extends`・`$use`・`$on`・migrate。sqlite の `Decimal` は 15 桁を超えると丸められます(sqlite の制約。MySQL・PostgreSQL は正確)。動作確認は sqlite で行っています。

## Web の部品(fetch・html・defer・region)

外部サービスの呼び出しも画面の描画も、TypeScript の async/await で書けます。

```ts
import { html, defer, region } from 'nodephp:html'

export async function render() {
  const page = Number(request.query.page ?? 1)
  return html`<!doctype html>
    <h1>News</h1>
    ${region('list', html`
      <ul>${(await latest(page)).map((n) => html`<li>${n.title}</li>`)}</ul>
      ${defer(async () => html`<p>${(await (await fetch(WEATHER_API)).json()).text}</p>`, html`<p>loading…</p>`)}
      <a href="?page=${page + 1}" data-np-nav="list">next</a>`)}`
}
```

- **`fetch`。** Node.js と同じ使い方です。中身は PHP の curl_multi で、イベントループにつながっているので、`Promise.all` で本当に並列に通信します。呼べる相手は登録制で、PHP 側の `$engine->allowFetch(['https://api.example.com'])` で許可した origin だけです(既定は何も呼べません)。`'*'` を許可しても、内部のアドレス(127.0.0.1・10.x・192.168.x など)は拒みます。リダイレクトの行き先も毎回確かめます。時間・応答の大きさ・同時に走らせる数・回数に上限があります。
- **`html`…``。** 値を自動でエスケープして、安全な HTML の値を作ります。安全な HTML の値は PHP 側だけが作れ、TypeScript からは書き換えられません。
- **`defer(async 関数, 仮の表示)`。** 後から流して出力する部分です。`NodePHP\Web\Stream` がページの骨組みを先に送り、`defer` の部分は終わった順に同じレスポンスへ追記して差し替えます(React の Suspense と同じ考え方)。
- **`region(名前, 中身)`。** 部分差し替えの単位です。`data-np-nav="名前"` を付けたリンク・GET のフォームは、ページ全体を読み直さずに、その region の中身だけを取り替えます。URL・戻るボタンはそのまま効き、マウスが乗った時点で先読みします。View Transitions API があれば切り替えをなめらかにします。ブラウザ側の処理は `.js` のファイルや URL を作らず、最初の region と一緒に流します。JS が動かなくても普通のリンクとして動きます。
- **先読みの要求の見分け方。** 先読みには `X-NodePHP-Prefetch: 1` を付けます。サーバー側は `Stream::isPrefetch()` で見分け、状態を変える処理(セッションの書き込みなど)を拒めます。先読みが失敗しても、クリックのときに普通の要求で取り直します。
- **`defer` の中の失敗は、その部分だけ。** TS のエラーでも、呼び出した PHP の関数の例外でも、その `defer` だけがエラーの表示になり、理由は `onError`(既定はログ)に渡します。

```php
$engine->allowFetch(['https://api.example.com']);
$page = $engine->call($exports['render']);
(new NodePHP\Web\Stream())->send($page, NodePHP\Web\Stream::requestedRegion());
```

## 使い方

PHP 8.1 以降が必要です(Fiber を使うため)。

```php
<?php
require 'nodephp/nodephp.php';

$engine = new NodePHP\Engine(__DIR__ . '/scripts');   // import を許すディレクトリ

// TypeScript から import { now } from 'host' で使える機能を登録する
$engine->registerModule('host', [
    'now' => new LogicPHP\LogicChain\NativeFunction('now', fn() => date('c')),
]);

$exports = $engine->run(__DIR__ . '/scripts/main.ts');      // エクスポートの表が返る
$result  = $engine->call($exports['handler'], ['arg']);      // async 関数なら完了まで待つ
```

コマンドラインからは `php bin/run.php file.ts` で 1 本実行できます。

## テスト

```console
$ php tests/conformance/cli.php     # 適合テスト: 320 項目を Node.js の出力と比べる
$ php tests/run.php                 # 差分テスト: テスト用の .ts を Node.js と NodePHP で実行して比べる
$ php tests/safety.php              # 安全性: 上限、ファイルの範囲、PHP 側へ届かないこと
$ php tests/db.php                  # DB ドライバ: tests/db/*.ts を、db push した空の sqlite で実行する
$ php tests/web.php                 # Web の部品: fetch(テスト用のサーバーを立てて本物の通信で)・html・defer・region・流して出力
```

適合テストの合格率は **98.4%(315 / 320)** です。不合格は、上の「対応していないもの」に挙げた機能です。
テストの正解を作るときだけ Node.js(22 以降)を使います(`php tests/conformance/gen.php`)。

## ドキュメント

詳しい解説は [docs/jp/](docs/jp/README.md) にあります(英語版は [docs/](docs/README.md))。TypeScript がレキサー・パーサー・ビルダー・評価を通って PHP で実行されるまでを、実際のデータの変遷を見せながら説明しています。まず [全体の流れ](docs/jp/01-pipeline.md) から。

## 構成

```
nodephp.php        入口(NodePHP\Engine)
src/               字句解析器と構文解析器(TypeScript → 配列)
logicchain/        実行エンジン(配列 → ノードの木 → 評価、組み込み、Promise とイベントループ)
db/                DB ドライバの PHP 側(スキーマ・問い合わせの組み立て・db push・数の計算)
web/               Web の部品(html・defer・region、fetch、流して出力する Stream と部分差し替え)
lib/               組み込みの TypeScript(nodephp:db、@prisma/client)
types/             組み込みのモジュールの型(db.d.ts、html.d.ts)
bin/run.php        コマンドラインから実行する
bin/db.php         DB ドライバの db push
tests/             差分テスト・安全性テスト・適合テスト・DB ドライバのテスト・Web の部品のテスト
```

`logicchain/` は、ロジックを左右のオペランドを持つノードの連なりとして扱う実行方式「LogicChain」の実装です。
現在は NodePHP に同梱していますが、将来は独立した LogicChain のプロジェクトと統合する予定です。

## 状態

開発中です。CMS「sitepress」の実行基盤として作っています。

sitepress でまだ使っていない機能は、作ってありますが確認が薄い状態です。

- **MySQL・PostgreSQL。** 接続・SQL の組み立て・`db push` は作ってありますが、動作確認は sqlite でだけ行っています。
- **BigInt・Decimal。** 大きい数の計算は、BCMath があれば使い、無ければ純粋な PHP で行います(BCMath は必須ではありません)。BigInt のビット演算は 64 ビットまでです。`Decimal` のメソッドは一部だけです。
- **`@prisma/client` の別名。** Prisma で書かれたコードを動かすための名前です。上の「まだ無いもの」が残っており、本物の Prisma と結果を比べるテストはこれからです。
- **`fetch`。** `Request`・`Response`・`Headers` のコンストラクタ、`arrayBuffer()`・`blob()`・本文のストリーム、`AbortSignal` はまだありません。

## ライセンス

MIT License。詳しくは [LICENSE](LICENSE) を参照してください。
