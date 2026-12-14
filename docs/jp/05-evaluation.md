# 5. 評価: ノード木 → 値

[← ビルダー](04-builder.md) · [目次](README.md) · 次: [非同期](06-async.md)

ソース: [`logicchain/Nodes.php`](../../logicchain/Nodes.php)、[`logicchain/Rt.php`](../../logicchain/Rt.php)、[`logicchain/Values.php`](../../logicchain/Values.php)

> **PHP の `eval` ではありません。** 以下の `eval()` と `exec()` は、NodePHP 自身のノードのクラスが定義したメソッドです。PHP 組み込みの `eval()`・`exec()`・`shell_exec()` などは、エンジンのどこでも使っていません(テストとソースの検索で確認しています)。

評価は再帰的な歩き回りです。式ノードの `eval(Env $e)` は子を評価して値を返し、文ノードの `exec(Env $e)` は実行して、`null`(正常)か制御信号(`Break`・`Continue`・`return` を表す `Ret`)を返します。

## TypeScript の値は PHP でどう表されるか

| TypeScript | PHP |
|---|---|
| `number` | `int` か `float`(正確な間は整数のまま `int`。`NaN`・`Infinity` は PHP の float) |
| `string` | `string`(UTF-8)。`length` と位置は JavaScript と同じく UTF-16 の単位で数える。UTF-16 に直して数えるのは、補助面の文字(絵文字など)を含む文字列のときだけ |
| `boolean` | `bool` |
| `null` | `null` |
| `undefined` | `Undef::U`(enum の値なので `null` と区別できる) |
| `bigint` | `JsBigInt`(10 進の文字列。大きい計算は BCMath があれば使う) |
| 配列 | `JsArray`: `->a` に PHP のリストを持つ |
| 普通のオブジェクト | `JsObject`: `->p` に PHP の配列を持つ |
| 関数・アロー関数 | `JsFunction`(`FunctionNode` と、作られたときの `Env`) |
| PHP で書いた関数 | `NativeFunction`(名前と PHP のクロージャ) |
| クラス | `JsClass` |
| `Map`・`Set`・`Date`・`Promise`・`RegExp` など | `->c` がネイティブクラス、`->in` が内部状態の `JsObject` |

`JsArray` と `JsObject` は `Box` を継承し、`Box` が入れ子の深さを数えるので、128 段より深いデータは拒否されます([安全の仕組み](08-safety.md))。

[3 ページ目の 2 つ目の例](03-parser.md#2-つ目の例-クロージャとオブジェクト)で、1 行目が動いた後の `users` は次のとおりです。

```
JsArray ->a = [
   JsObject ->p = ['name' => 'Ann', 'age' => 30],
   JsObject ->p = ['name' => 'Bob', 'age' => 17],
]
```

2 行目の後、`adults` は `JsArray ->a = ['Ann']` です。`console.log(adults)` は `[ 'Ann' ]` と表示します。表示は Node.js の `util.inspect` に合わせてあります。

## スコープ: `Env`

変数は、`up` でつながった `Env` オブジェクトに入ります。

```php
final class Env {
    public array $v = [];     // 名前 => 値
    public array $k = [];     // const で宣言した名前
    public ?Env $up;          // 外側のスコープ
}
```

名前の検索は、持っているスコープが見つかるまで `up` をたどり、どこにもなければ `ReferenceError: x is not defined` を投げます。`phpinfo`・`system`・`eval` で起きるのもこれです。どの `Env` にも入っていないからです。`const` の名前に代入すると `TypeError: Assignment to constant variable.` になります。

## 例を 1 歩ずつ

これは、実際のコードがすることを手で書いた追跡です。

```
ProgramNode::run(Env g)                         g = new Env(Rt::$global)   (global には console, Math, JSON, ... がある)
│
├─ LetNode#1  exec
│    init  NumberValue(100)::eval            →  100
│    g.v['price'] = 100        g.k['price'] = true          (const)
│
├─ LetNode#2  exec
│    init  AddNode::eval
│    │      left  MulNode::eval
│    │      │        left   IdentNode('price')::eval   → g をたどって 100
│    │      │        right  NumberValue(2)::eval       → 2
│    │      │        is_int && is_int → 100 * 2        → 200
│    │      right NumberValue(5)::eval                  → 5
│    │      is_int && is_int → 200 + 5                  → 205
│    g.v['total'] = 205        g.k['total'] = true
│
└─ ExprStmt exec → CallNode::eval
     callee は MemberNode:  obj = IdentNode('console')::eval → console の JsObject
     args   = [ TemplateNode::eval ]
                 s = "total="  ·  toStr(IdentNode('total')::eval = 205)  ·  ""   → "total=205"
     Rt::invoke(console, 'log', ["total=205"])
        → NativeFunction 'log' → Rt::console('log', …) → echo "total=205\n"
```

最後にメモリにあるデータ:

```
g.v = ['price' => 100, 'total' => 205]       g.k = ['price' => true, 'total' => true]
出力: total=205
```

この小さな追跡からも、次の 3 点が分かります。

- `MulNode` と `AddNode` には整数の近道(`is_int($a) && is_int($b)`)があります。両方が小さな整数でないときだけ、`Rt::add` / `Rt::mul` が JavaScript の完全な規則(文字列連結、`ToPrimitive`、BigInt、浮動小数点の丸め)で計算します。2^53 を超える結果は、JavaScript と同じく正確な整数としては保ちません。
- `1 + '2'` は `Rt::add` を通り、「どちらかが文字列か」を、仕様のとおりに変換の前に調べます。意味論が PHP の演算子でなく `Rt` にあるのは、PHP の `+` と JavaScript の `+` が違うからです。
- `console.log` は特別な構文では **ありません**。`NativeFunction` を持つオブジェクトへのメンバー呼び出しです。

## 関数とクロージャ

パース結果のアロー関数は `FunctionNode` です。引数と本体を持ち、スコープは持ちません。`FunctionNode::eval($e)` が動くと、次のものができます。

```php
new JsFunction($this /* ノード */, $e /* いまの Env */)
```

コードとスコープの組、これが **クロージャ** です。呼ぶとき(`Rt::callBody`)の手順は次のとおりです。

1. 深さ(`maxDepth` = 128。超えると `RangeError: Maximum call stack size exceeded`)と回数を数える。
2. `new Env($f->env)`: 新しいスコープを作る。親は、呼ばれた場所でなく **関数が定義された場所** のスコープ。
3. 引数を `Env.v` に束縛する(既定値・残余引数も)。
4. `->expr`(式の本体)を評価するか、`->body` を実行して `Ret` を取り出す。

`users.filter((u) => u.age >= 18)` の追跡:

```
CallNode::eval            callee は Member(Ident users, 'filter')
  o = users (JsArray)
  args = [ JsFunction(node=arrow, env=g) ]
  Rt::invoke(users, 'filter', args)
     → isset(ArrayMethods::NAMES['filter'])  → ArrayMethods::call(...)
        各要素 x について:  Rt::call(fn, undefined, [x])
            callBody: env = new Env(g);  env.v['u'] = x
                      GeNode::eval  →  Member(Ident u,'age') >= Number 18  →  true / false
        結果が真の要素だけを集めて新しい JsArray に
```

`filter` 自体は、実行時に名前で探したものではなく、固定の表(`ArrayMethods::NAMES`)にある PHP の関数です。表にない名前の呼び出しは失敗します。

## 制御フロー

文は、例外を投げる代わりに信号を返します。

- `return x` → `ReturnNode::exec` が `new Ret(x)` を返す。ブロックは null でない結果を上へ渡し、関数の本体が取り出す。
- `break` / `continue` → `Sig::Break` / `Sig::Continue`。いちばん近いループが解釈する(`Stmt::loopSignal`)。ラベルつきは `LabelSig`。
- `throw` → JavaScript の値を持つ PHP の例外 `JsThrow`。`try`/`catch`/`finally` が捕まえる。

## 回数の上限

呼び出し・マイクロタスク・タイマーのたびに `Rt::$steps` が増え、`maxSteps`(20,000,000)に達すると `LimitError` で止まります。

```php
$engine->runSource('while (true) {}');   // LimitError: execution step limit exceeded at <src>:1
```

## モジュールとキャッシュ

`import './other'` は `Rt::loadFile($realPath)` に進みます。

1. すでに `Rt::$loaded` にあれば、そのエクスポート表を返す(循環 import は、ほかのモジュールシステムと同じく空の表になる)。
2. なければ `Rt::$parser`、つまり `Engine::parseFile()` を呼ぶ。APCu に段階 2 の配列があるかを、パス・更新時刻・サイズ・パーサーとレキサーの版をキーに調べ、なければ解析する。
3. `Builder::build()` が木を作り、`ProgramNode::run()` が新しい `Env` で実行し、エクスポートが `名前 → 値` の表になる。

つまり APCu に入るのは配列(段階 2)です。ノード木(段階 3)はリクエストごとに作り直しますが、字句解析と構文解析に比べれば軽い処理です。

## 正直さを保つ所

適合テスト([テスト](10-tests.md))で、このインタープリターの出力を Node.js と比べています。既知の違いは README に挙げてあります。組み込みのプロトタイプ(`Array.prototype` など)と、`ArrayBuffer`(型付き配列はメモリを共有しない)です。また、サロゲートの対の途中で文字列を切ると、孤立したサロゲートの代わりに `?` になります。UTF-8 では孤立したサロゲートを表せないからです。
