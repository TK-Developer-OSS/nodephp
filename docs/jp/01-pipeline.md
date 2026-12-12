# 1. 全体の流れ

[← 目次](README.md) · 次: [レキサー](02-lexer.md)

NodePHP は PHP のソースを作りません。TypeScript を読み、データ構造を作り、それを歩きます。段階は 4 つあり、隣り合う段階の間には、それぞれ決まった種類のデータがあります。

```
 ソース文字列
     │  Lexer (src/Lexer.php)
     ▼
 トークン列         [種類, 値, 行, 直前に改行があったか] の並び
     │  Parser (src/Parser.php)
     ▼
 ロジックチェーン配列  入れ子の連想配列   ['op' => 'Add', 'left' => [...], ...]
     │  Builder (logicchain/Builder.php)
     ▼
 ノード木           PHP のオブジェクト: AddNode, MulNode, IdentNode, CallNode ...
     │  各ノードの eval() / exec() (logicchain/Nodes.php, Rt.php)
     ▼
 値                 PHP の int, float, string, bool, null, JsArray, JsObject, JsFunction ...
```

> **`eval()` と `exec()` という名前について。** このドキュメントの `eval()` / `exec()` は、ノードのクラスが **自分で定義したメソッドの名前** です(`AddNode::eval`、`IfNode::exec` など)。PHP 組み込みの `eval()`(言語構造)とは無関係で、NodePHP はそれを一切使いません。呼び出しは、ふつうのオブジェクトのメソッド呼び出し(`$this->left->eval($e)`)です。

「ロジックチェーン配列」がこの設計の核です。ただのデータで、オブジェクトも、クロージャも、クラス名も入っていません。表示でき、比較でき、メモリ上にキャッシュ(APCu)でき、中身を調べられます。これを何に変えてよいかを決めるのは Builder だけです。

## 例を最後まで追う

```ts
const price: number = 100
const total = price * 2 + 5
console.log(`total=${total}`)
```

### 段階 1 — トークン列

```
["id","const",1,false]   ["id","price",1,false]   ["p",":",1,false]   ["id","number",1,false]
["p","=",1,false]        ["num",100,1,false]
["id","const",2,true]    ["id","total",2,false]   ["p","=",2,false]   ["id","price",2,false]
["p","*",2,false]        ["num",2,2,false]        ["p","+",2,false]   ["num",5,2,false]
["id","console",3,true]  ["p",".",3,false]        ["id","log",3,false] ["p","(",3,false]
["tpl", [["total=",""], [[["id","total",3,false],["eof",null,3,false]]]], 3, false]
["p",")",3,false]        ["eof",null,4,true]
```

平らな列です。`: number` の注釈はまだ残っています。レキサーはそれが型だと知らないからです。→ [詳細](02-lexer.md)

### 段階 2 — ロジックチェーン配列

```
Program
└─ body
   ├─ Let(const)  price  = Number 100                       ← ": number" は消えた
   ├─ Let(const)  total  = Add
   │                        ├─ left : Mul ( Ident price , Number 2 )
   │                        └─ right: Number 5
   └─ Expr
      └─ Call  callee: Member(Ident console, "log")
               args  : [ Template quasis ["total=",""] exprs [Ident total] ]
```

同じものを PHP の配列で書くと次のとおりです(省略版。実際のダンプは[3 ページ目](03-parser.md))。

```php
['op' => 'Add', 'line' => 2,
 'left'  => ['op' => 'Mul', 'line' => 2,
              'left'  => ['op' => 'Ident',  'name'  => 'price', 'line' => 2],
              'right' => ['op' => 'Number', 'value' => 2,       'line' => 2]],
 'right' => ['op' => 'Number', 'value' => 5, 'line' => 2]]
```

起きたことは 2 つです。トークンが演算子の優先順位でまとめられ(`*` は `+` より強く結びつくので `Mul` が `Add` の下に来ます)、型注釈が捨てられました。→ [詳細](03-parser.md)

### 段階 3 — ノード木

`Builder` が配列を歩いてオブジェクトを作ります。`'op'` の文字列は、固定の `match` 表で引かれます。

```
LetNode(const)  [IdentNode price , NumberValue 100]
LetNode(const)  [IdentNode total , AddNode( MulNode( IdentNode price , NumberValue 2 ), NumberValue 5 )]
ExprStmt( CallNode( MemberNode(IdentNode console, "log"), [ TemplateNode(["total=",""], [IdentNode total]) ] ) )
```

表にない `'op'`(たとえば `'system'`)は関数呼び出しではなくエラーです。→ [詳細](04-builder.md)

### 段階 4 — 評価

各ノードに `eval()`(式)か `exec()`(文)があります。`AddNode::eval` は左の子、右の子を評価し、結果を足します。変数は `Env`(PHP 配列の連なり)に入ります。

```
1 行目の後:   Env.v = ['price' => 100]                  Env.k = ['price' => true]   (k = const)
2 行目の後:   Env.v = ['price' => 100, 'total' => 205]
3 行目:       CallNode → console.log("total=205")       → total=205 を表示
```

→ [詳細](05-evaluation.md)

## 流れの中に「ない」もの

- **PHP コードは生成しません。** 「TypeScript → PHP ソース」の段階がないので、`eval` や `include` の対象も、一時ファイルもありません。
- **型チェックはしません。** 型はパーサーが読み飛ばします。型の検査は `tsc` かエディタの仕事で、NodePHP は型として正しいプログラムが来る前提です。
- **バイトコードはありません。** 木をそのまま解釈します。

## 時間のかかる所

大きなファイルでは構文解析が一番重いので、解析結果(段階 2)をキャッシュします。`Engine::parseFile()` は APCu が使えれば、パス・更新時刻・サイズ・パーサーの版をキーにして保存します。段階 3 と 4 は軽く、毎回やり直します。→ [評価](05-evaluation.md#モジュールとキャッシュ)

## 公開の入口

| 呼び出し | 働き |
|---|---|
| `new NodePHP\Engine($root)` | 実行環境を作る。`import` は `$root` の中の `.ts` だけ読める |
| `$engine->run($file)` | ファイルを段階 1〜4 で実行し、`export` の表を返す |
| `$engine->call($fn, $args)` | export された TypeScript 関数を PHP から呼ぶ。`async` 関数は終わるまで待つ |
| `$engine->runSource($src)` | 文字列を実行する(テスト用) |
| `$engine->registerModule($name, $exports)` | PHP 実装の関数を TypeScript から `import` できるようにする。[境界](07-host-boundary.md)を参照 |
| `$engine->allowFetch([...])` | `fetch` が届いてよい相手の許可リスト |
| `php bin/run.php file.ts` | コマンドラインの実行 |
