# 7. ホストとの境界: TypeScript ↔ PHP

[← 非同期](06-async.md) · [目次](README.md) · 次: [安全の仕組み](08-safety.md)

ソース: [`src/Bridge.php`](../../src/Bridge.php)、[`logicchain/Rt.php`](../../logicchain/Rt.php) の `Rt::import()`、[`nodephp.php`](../../nodephp.php) の `Engine`

計算しかできないスクリプトは役に立ちません。データを読み、あなたのコードを呼べなければなりません。NodePHP が TypeScript に与える PHP への触れ方は、ちょうど **3 つ** で、どれも明示的で、あらかじめ登録されたものだけです。

| 方法 | 向き | 何に届くかを決める人 |
|---|---|---|
| `registerModule()` と `import … from 'name'` | TS → PHP | PHP のアプリケーション(名前ごと) |
| `$engine->run()` / `$engine->call()` | PHP → TS | PHP のアプリケーション |
| 組み込みのグローバル(`console`・`Math`・`JSON`・`fetch` など) | TS → PHP | NodePHP 自身。`fetch` はさらに `allowFetch()` |

TypeScript が、任意の PHP の関数やクラスを名前で指す方法はありません。

## TS → PHP: モジュールの登録

PHP 側:

```php
$engine = new NodePHP\Engine(__DIR__ . '/scripts');

$engine->registerModule('host', [
    'now' => new LogicPHP\LogicChain\NativeFunction('now', fn() => date('c')),
]);
```

TypeScript 側:

```ts
import { now } from 'host'
export const d = now()
```

データの動き:

```
registerModule('host', [...])           Rt::$modules['host'] = ['now' => NativeFunction{name:'now', fn: Closure}]

import { now } from 'host'             ImportNode::exec
   → Rt::import('host', $fromFile)
        'host' は './' や '../' で始まらない  →  Rt::$modules を探す  → 見つかった → エクスポート表
   → Env.v['now'] = NativeFunction                                       (クロージャそのもの)

now()                                  CallNode → Rt::call(NativeFunction, …)
   → ($f->fn)($args, $this)            PHP のクロージャが動き、'2026-12-12' を返す
   → PHP の文字列はそのまま TS の文字列: 変換は要らない
```

このコード片の実際の出力: `$ex['d']` は `string(10) "2026-12-12"` でした。

登録していないモジュール(`import { x } from 'something-else'`)は `Error: Cannot find module 'something-else'` になります。検索は配列のキーの確認、`isset(Rt::$modules[$spec])` だけです。

## モジュール指定の 3 種類

`Rt::import()` は、指定を決まった順序で解決します。

1. **名前だけ**(`'host'`・`'nodephp:html'`):
   1. `Rt::$modules[$spec]`: PHP 実装のモジュール(アプリケーションが登録したもの、または `nodephp:html` のような組み込み)。
   2. `Rt::$builtinFiles[$spec]`: `lib/` に入っている組み込みの *TypeScript* ファイル(`nodephp:db`・`@prisma/client`)。
   3. `Rt::$internalModules[$spec]`: 内部の PHP モジュール(`nodephp:db/native`)。`lib/` の下のファイルからだけ import できる。利用者のスクリプトが import すると「Cannot find module」。
2. **相対パス**(`'./util'`・`'../x'`): `base`・`base.ts`・`base/index.ts` を試す。`realpath` が `Engine` の root の中にあり、`.ts` で終わらなければならない。そうでなければ「Cannot find module」。検査は解決後の実パスに対して行うので、`..` やシンボリックリンクで root の外へは出られない。
3. それ以外: 「Cannot find module」。

## PHP → TS: スクリプトの export を呼ぶ

```php
$exports = $engine->run(__DIR__ . '/scripts/main.ts');
$result  = $engine->call($exports['add'], [2, 3]);
```

```
$exports      = ['d' => '2026-12-12', 'add' => JsFunction{...}]      ← ProgramNode::run が作る表
$exports['add'] は JsFunction で、中身の見えない取っ手。PHP は持って call() に渡し返せるだけ。
$engine->call($fn, [2, 3]):
    Rt::call($fn, undefined, [2, 3])          引数はすでに PHP の int
    → TS の関数が動く                         → 5
    Rt::settleValue(...)                      Promise を返したら、決着するまでループを回す
    → int(5)
```

数値・文字列・真偽値・`null` は、同じ PHP の値のまま行き来します。配列とオブジェクトは違い、そのための `Bridge` があります。

## 配列とオブジェクトの変換: `Bridge`

NodePHP の中では、TS の配列は `JsArray`、オブジェクトは `JsObject` です。ふつうの配列がほしい PHP のコードには変換が要ります。

`Bridge::from($phpValue)`(PHP → TS):

```
PHP                                         TS の値
[1, 2, 3]                  リスト           JsArray(a: [1,2,3])
['id' => 7, 'name' => 'A'] 連想配列         JsObject(p: ['id'=>7,'name'=>'A'])
stdClass                                    JsObject
スカラー / null                             そのまま
```

`Bridge::to($tsValue)`(TS → PHP)は **ただのデータ** だけを受け付けます。

```
TS の値                                     PHP
JsArray                                     リスト(再帰的に)
クラスなしの JsObject(ふつうの {})          連想配列。値が undefined のものと隠しプロパティは除く
string, int, float, bool, null              そのまま
undefined                                   null
NaN / Infinity                              TypeError
関数・クラスのインスタンス・Map・Promise など  TypeError: only plain objects, arrays, strings, numbers, booleans and null can be passed
32 段より深い入れ子                         RangeError
```

そのため TS の関数は、クロージャも、振る舞いを持つオブジェクトも、自分自身を指す構造も、PHP のコードに紛れ込ませられません。DB ドライバは、これをそのまま使ってクエリの引数を受け取ります([9 ページ目](09-web-and-db.md))。

## 境界がこの形である理由

TS → PHP の向きで、スクリプトが操れる文字列から名前で引かれるのは、登録された表だけです。その表には、PHP アプリケーション自身が作った `NativeFunction` だけが入っています。`"sys"+"tem"` のような文字列を組み立てて添字にしても、何も見つかりません。

```
globalThis["sys"+"tem"]("id")   →   TypeError: system is not a function
phpinfo()                       →   ReferenceError: phpinfo is not defined
eval("1")                       →   ReferenceError: eval is not defined
```

(3 つとも実際の出力です。)
