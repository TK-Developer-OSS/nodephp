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
| 組み込み | Math、JSON、Map、Set、WeakMap、Date、RegExp、Symbol、URL、URLSearchParams、Intl.NumberFormat、`structuredClone` ほか |

非同期は PHP の Fiber で実装しており、`await` の前後の実行順も Node.js と同じになります。

### 対応していないもの

`var`、`String.raw`、デコレーター、BigInt、`Proxy` / `Reflect`、型付き配列、プロトタイプの操作、そして **`eval` と `new Function`(意図して用意していません)**。
対応していない構文は、行番号つきのエラーで止まります。

## 安全のための仕組み

- **呼べるものは登録制。** TypeScript から呼べる PHP の処理は、登録したものだけです。`phpinfo()` も `system()` も見えません。
- **読めるファイルを限定。** `import` できるのは、指定したディレクトリの中の `.ts` ファイルだけです。
- **上限つきで実行。** 実行の手数、呼び出しの深さ、配列や文字列の大きさ、構文の入れ子の深さに上限があります。無限ループは途中で止まり、TypeScript の `try` / `catch` では握りつぶせません。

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
$ php tests/conformance/cli.php     # 適合テスト: 317 項目を Node.js の出力と比べる
$ php tests/run.php                 # 差分テスト: テスト用の .ts を Node.js と NodePHP で実行して比べる
$ php tests/safety.php              # 安全性: 上限、ファイルの範囲、PHP 側へ届かないこと
```

適合テストの合格率は **98.1%(311 / 317)** です。不合格は、上の「対応していないもの」に挙げた機能です。
テストの正解を作るときだけ Node.js(22 以降)を使います(`php tests/conformance/gen.php`)。

## 構成

```
nodephp.php        入口(NodePHP\Engine)
src/               字句解析器と構文解析器(TypeScript → 配列)
logicchain/        実行エンジン(配列 → ノードの木 → 評価、組み込み、Promise とイベントループ)
bin/run.php        コマンドラインから実行する
tests/             差分テスト・安全性テスト・適合テスト
```

`logicchain/` は、ロジックを左右のオペランドを持つノードの連なりとして扱う実行方式「LogicChain」の実装です。
現在は NodePHP に同梱していますが、将来は独立した LogicChain のプロジェクトと統合する予定です。

## 状態

開発中です。CMS「sitepress」の実行基盤として作っています。

## ライセンス

MIT License。詳しくは [LICENSE](LICENSE) を参照してください。
