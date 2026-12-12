# 3. パーサー: トークン → ロジックチェーン配列

[← レキサー](02-lexer.md) · [目次](README.md) · 次: [ビルダー](04-builder.md)

ソース: [`src/Parser.php`](../../src/Parser.php)

パーサーはトークン列を読み、**入れ子の連想配列** を作ります。これは NodePHP の中心になるデータ形式なので、このページで詳しく見ます。

## ノードの形

どのノードも PHP の配列で、決まった 2 つのキーと、ノードごとのキーを持ちます。

```php
[ ...フィールド..., 'op' => 'Add', 'line' => 2 ]
```

- `'op'` はノードの種類(`Add`、`Ident`、`Call`、`If`、`Function` など)です。
- `'line'` はソースの行で、エラーメッセージ(`file.ts:2`)に使います。
- 子ノードは `left`・`right`・`args`・`body` などのフィールドに入る配列です。
- それ以外は入りません。`string`・`int`・`float`・`bool`・`null` と配列だけです。**オブジェクトもクロージャもありません。**

## 例

```ts
const price: number = 100
const total = price * 2 + 5
console.log(`total=${total}`)
```

`Parser::parse($src, 't.ts')` の戻り値です(実際の出力を `JSON_PRETTY_PRINT` で整形し、詰めて書いたもの)。

```jsonc
{
  "op": "Program", "file": "t.ts", "line": 1,
  "body": [
    // const price: number = 100
    { "op": "Let", "const": true, "line": 1,
      "decls": [ { "target": { "op": "Ident",  "name": "price", "line": 1 },
                   "init":   { "op": "Number", "value": 100,    "line": 1 } } ] },

    // const total = price * 2 + 5
    { "op": "Let", "const": true, "line": 2,
      "decls": [ { "target": { "op": "Ident", "name": "total", "line": 2 },
                   "init": { "op": "Add", "line": 2,
                             "left":  { "op": "Mul", "line": 2,
                                        "left":  { "op": "Ident",  "name": "price", "line": 2 },
                                        "right": { "op": "Number", "value": 2,       "line": 2 } },
                             "right": { "op": "Number", "value": 5, "line": 2 } } } ] },

    // console.log(`total=${total}`)
    { "op": "Expr", "line": 3,
      "expr": { "op": "Call", "line": 3,
                "callee": { "op": "Member", "name": "log", "line": 3,
                            "object": { "op": "Ident", "name": "console", "line": 3 } },
                "args": [ { "op": "Template", "line": 3,
                            "quasis": ["total=", ""],
                            "exprs":  [ { "op": "Ident", "name": "total", "line": 3 } ] } ] } }
  ]
}
```

### トークンから何が変わったか

| トークン列 | 配列 |
|---|---|
| `price` `:` `number` `=` `100` | 対象が `Ident price`、初期値が `Number 100` の `Let`。**`: number` は消えた** |
| `price` `*` `2` `+` `5`(平らな並び) | **木**: `Add( Mul(price, 2), 5 )` |
| `console` `.` `log` `(` ... `)` | 呼ぶ相手が `Member(Ident console, "log")` の `Call` |
| `tpl` トークンの中の入れ子のトークン列 | `quasis`(文字列)と `exprs`(解析済みの式)を持つ `Template` |
| 文の終わりを決めていた改行 | `body` の中の別々の要素 |

## `price * 2 + 5` が木になるまで

パーサーは **再帰下降** で、式は表で動く **優先順位法**(Pratt 方式の繰り返し)で読みます。

```php
'+' => [10, 'Add'],  '-' => [10, 'Sub'],
'*' => [11, 'Mul'],  '/' => [11, 'Div'],  '%' => [11, 'Mod'],
'**' => [12, 'Pow'],     // 右結合
```

`binary($minPrec)` は被演算子を 1 つ読み、次を繰り返します。*次の演算子の強さが `$minPrec` 以上なら、それを消費し、より高い下限で右側を読み、両方を 1 つのノードで包む。*

```
binary(0)
  left  = Ident price
  '*' を見る(優先順位 11 ≥ 0)  → right = binary(12) = Number 2   → left = Mul(price, 2)
  '+' を見る(優先順位 10 ≥ 0)  → right = binary(11) = Number 5   → left = Add(Mul(price, 2), 5)
  ')' か改行を見る             → 終わり
```

ソースが `price + 2 * 5` だったなら、`+` の後の右側は `binary(11)` で読まれ、そこで `*`(11 ≥ 11)が見つかるので `2 * 5` を先にまとめ、`Add(price, Mul(2, 5))` になります。「演算子の優先順位」とはこれだけのことです。

## 型はどうなるか

型は **解析せず、読み飛ばします**。TypeScript が型を書ける場所では、パーサーは `skipType()`・`skipTypeArgs()`・`skipBalanced()` を呼び、型が終わるまでトークンを進めて、そのトークンを捨てます。

```ts
const price: number = 100                       // ": number"       読み飛ばし
function f<T>(x: T[], y?: number): Promise<T> {}  // "<T>", ": T[]", "?", ": number", ": Promise<T>"  読み飛ばし
const a = b as Record<string, unknown>          // "as ..."         読み飛ばし
interface User { name: string }                 // 文全体 → ['op' => 'Empty']
type Id = string | number                       // 文全体 → ['op' => 'Empty']
```

型の構文はトークンを数歩進めるだけの費用で、配列には何も残りません。知っておくべき結果は次のとおりです。

- NodePHP は **型チェックをしません**。`tsc` が拒否するプログラムでも動くことがあります。
- 実行時に意味を持つ型まわりの構文は読み飛ばしません。`enum` と `namespace` は本物のノード(`Enum`、`Namespace`)になり、コンストラクタの引数プロパティ(`constructor(private x: number)`)は `prop` の印を残します。
- `import type` と `export type` は捨てられます。

## 先を見ないと決められない文

TypeScript の構文には曖昧な所があります。`(a, b) => a + b` は `=>` に着くまで括弧つきのカンマ式に見え、`f<T>(x)` は `>(` に着くまで比較に見えます。パーサーは `attempt()` で対処します。ひとつの読み方を試し、`SyntaxError` になったら **読み位置を巻き戻し**(書き換えたトークンも元に戻し)、別の読み方を試します。

## 2 つ目の例: クロージャとオブジェクト

```ts
const users = [{ name: 'Ann', age: 30 }, { name: 'Bob', age: 17 }]
const adults = users.filter((u) => u.age >= 18).map((u) => u.name)
```

2 行目は呼び出しの連鎖になります。実際の出力を省略したものです。

```jsonc
{ "op": "Call",                                   // .map( ... )
  "callee": { "op": "Member", "name": "map",
              "object": { "op": "Call",           // users.filter( ... )
                          "callee": { "op": "Member", "name": "filter",
                                      "object": { "op": "Ident", "name": "users" } },
                          "args": [ { "op": "Function", "arrow": true, "async": false, "generator": false,
                                      "name": null, "body": null,
                                      "params": [ { "target": { "op": "Ident", "name": "u" },
                                                    "default": null, "rest": false, "prop": false } ],
                                      "expr": { "op": "Ge",
                                                "left":  { "op": "Member", "name": "age",
                                                           "object": { "op": "Ident", "name": "u" } },
                                                "right": { "op": "Number", "value": 18 } } } ] } },
  "args": [ { "op": "Function", "arrow": true, "params": [ ...u... ],
              "expr": { "op": "Member", "name": "name", "object": { "op": "Ident", "name": "u" } } } ] }
```

アロー関数がただのデータであることに注目してください。`Function` ノードが `params` と `expr`(`{ ... }` の本体なら `body`)を持つだけで、まだ呼べるものではありません。呼べるようになるのは実行時に、スコープと組になったときです([5 ページ目](05-evaluation.md#関数とクロージャ))。

## エラー

パーサーはファイル・行・期待していたものを報告します。

```
t.ts:1: type expected but found '='         ← const x: = 1 から
t.ts:1: unterminated comment
```

NodePHP が対応していない構文(`var`、デコレーターなど)はここで、行を示すエラーとして拒否されるので、対応外のプログラムは何も実行される前に失敗します。

## 上限

`Parser::MAX_DEPTH = 300`: 式と文の入れ子がこれより深いと `code is nested too deeply` で拒否されます。パーサーは再帰するので、悪意のある入力や機械生成の入力で PHP のスタックを使い切らないための上限です。

## なぜオブジェクトでなく配列か

配列はデータしか持てません。パーサーの出力に振る舞いがないので、何も実行せずにキャッシュ(`apcu_store`)・表示・比較・単体テストができます。そして、それを実行できるものに変える[ビルダー](04-builder.md)は 1 つの小さなファイルなので、そこだけを単独で監査できます。
