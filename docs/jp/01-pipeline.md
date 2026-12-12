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

## 実行は結局どこで行われるのか

**PHP 自身が、NodePHP の固定の PHP コードを動かして行います。** ほかのプロセスも、仮想マシンも、生成したプログラムもありません。`logicchain/Nodes.php` と `logicchain/Rt.php` は、あらかじめ書いてあるふつうの PHP です。段階 3 のノード木は、そのコードに何をすべきかを教える *データ* にすぎません。TypeScript の「プログラムカウンター」にあたるものは、PHP 自身の呼び出しスタックです。

例の最後の行が動く瞬間に止めると、それが分かります。ここではスクリプトが、`out` という名前で登録した PHP の関数で出力します([ホストとの境界](07-host-boundary.md)を参照。`console.log` も同じ種類の関数です)。その関数が、PHP の本物の呼び出しスタックを表示します。

```ts
import { out } from 'host'
const price: number = 100
const total = price * 2 + 5
out(`total=${total}`)
```

```
#0 {closure}          out() の裏にある PHP の関数: 副作用が起きるのはここ
#1 Rt::call           Rt.php        NativeFunction を呼ぶ
#2 CallNode::eval     Nodes.php     out(...) を評価: 呼ぶ相手、引数、呼び出しの順
#3 ExprStmt::exec     Nodes.php     `out(...)` という文
#4 BlockNode::run     Nodes.php     プログラムの文を 1 つずつ歩く
#5 ProgramNode::run   Nodes.php     新しい Env でプログラムを始める
#6 Rt::loadFile       Rt.php        解析(かキャッシュ)、木の構築、実行
#7 Engine::run        nodephp.php   あなたの PHP コードが呼んだもの
```

(実際の出力です。下から上へ読みます。`#0` がいちばん内側のフレームです。)

つまり実行とは、*木の形* にそった、ふつうの PHP のメソッド呼び出しの連なりです。`BlockNode` が各文の `exec` を呼び、文が式の `eval` を呼び、式が被演算子の `eval` を呼び、と続きます。コンパイルはなく、実行するたびに木を歩き直します。

### 「実行」が生み出すもの

ノードを評価するだけでは、インタープリターの外には何も起きません。`price * 2 + 5` は、PHP のメモリの中に値 `205` を作るだけです。外の世界から見えることが起きるのは、**`NativeFunction`** というただ 1 種類の場所だけです。あらかじめ登録した PHP のクロージャです。

| TypeScript | 外の世界へ出る入口 | 起きること |
|---|---|---|
| `console.log(x)` | `Rt::console` | 出力に書く(標準出力、または `setConsole` で決めた出力先) |
| `fetch(url)` | `Web\Fetch`(curl_multi) | 許可リストにある相手へのネットワーク要求 |
| `db.user.findMany(...)` | `Db\Native` → PDO | 値を束縛した SQL の実行 |
| `registerModule` で登録したあなたの関数 | あなたの PHP のクロージャ | クロージャがすること |

このクロージャが、インタープリターの *出口* です。上の呼び出しスタックはそこ(`#0`)で終わり、クロージャが戻ると、その戻り値はふつうの値として同じ連なりを上へ戻ります。

### 実行が終わる所

1. ファイルの最後の文が終わり、`ProgramNode::run` が `export` の表を返す。
2. 非同期の処理(`await`・タイマー・`fetch`)が残っていれば、`Rt::runLoop()` が待ち行列が空になるまで続く([非同期](06-async.md))。再開のたびに、今度は Fiber の中から、また PHP がノードのメソッドを呼ぶ。
3. `Engine::run()` が、export の表をあなたの PHP コードに返す。`Engine::call($fn, $args)` は 1 つの関数について同じことをして、結果を返す(`async` なら終わるまで待つ)。

まとめ: **TypeScript を実行するのは PHP だけで、木に導かれて NodePHP の固定のインタープリターのコードを動かしているのが PHP です。** スクリプトが外の世界にできることは、あなたが登録した `NativeFunction` に限られます。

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
