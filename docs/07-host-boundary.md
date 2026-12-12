# 7. The host boundary: TypeScript ↔ PHP

[← Async](06-async.md) · [Index](README.md) · Next: [Safety](08-safety.md)

Source: [`src/Bridge.php`](../src/Bridge.php), `Rt::import()` in [`logicchain/Rt.php`](../logicchain/Rt.php), `Engine` in [`nodephp.php`](../nodephp.php)

A script that can only compute is not much use: it must read your data and call your code. NodePHP gives TypeScript exactly **three** ways to touch PHP, and all three are explicit and registered in advance.

| Way | Direction | Who decides what is reachable |
|---|---|---|
| `registerModule()` + `import … from 'name'` | TS → PHP | The PHP application, name by name |
| `$engine->run()` / `$engine->call()` | PHP → TS | The PHP application |
| Built-in globals (`console`, `Math`, `JSON`, `fetch` …) | TS → PHP | NodePHP itself; `fetch` additionally by `allowFetch()` |

There is no way for TypeScript to name an arbitrary PHP function or class.

## TS → PHP: registering a module

PHP side:

```php
$engine = new NodePHP\Engine(__DIR__ . '/scripts');

$engine->registerModule('host', [
    'now' => new LogicPHP\LogicChain\NativeFunction('now', fn() => date('c')),
]);
```

TypeScript side:

```ts
import { now } from 'host'
export const d = now()
```

What the data looks like:

```
registerModule('host', [...])           Rt::$modules['host'] = ['now' => NativeFunction{name:'now', fn: Closure}]

import { now } from 'host'             ImportNode::exec
   → Rt::import('host', $fromFile)
        'host' does not start with './' or '../'  →  look in Rt::$modules  → found → the export table
   → Env.v['now'] = NativeFunction                                       (the closure itself)

now()                                  CallNode → Rt::call(NativeFunction, …)
   → ($f->fn)($args, $this)            the PHP closure runs, returns '2026-12-12'
   → the PHP string is already a TS string: no conversion needed
```

Real output of this snippet: `$ex['d']` is `string(10) "2026-12-12"`.

If `import { x } from 'something-else'` names a module that was not registered, the result is `Error: Cannot find module 'something-else'`. The lookup is a plain array key check: `isset(Rt::$modules[$spec])`.

## The three kinds of module specifier

`Rt::import()` resolves a specifier in a fixed order:

1. **Bare name** (`'host'`, `'nodephp:html'`):
   1. `Rt::$modules[$spec]`: PHP-implemented modules (registered by the application, or built in like `nodephp:html`).
   2. `Rt::$builtinFiles[$spec]`: built-in *TypeScript* files shipped in `lib/` (`nodephp:db`, `@prisma/client`).
   3. `Rt::$internalModules[$spec]`: internal PHP modules (`nodephp:db/native`), which can be imported **only** from files under `lib/`. A user script that imports it gets "Cannot find module".
2. **Relative path** (`'./util'`, `'../x'`): tries `base`, `base.ts`, `base/index.ts`; the `realpath` must be inside the `Engine` root and end in `.ts`. Anything else is "Cannot find module". `..` and symlinks cannot escape the root because the check is done on the resolved real path.
3. Anything else: "Cannot find module".

## PHP → TS: calling what the script exports

```php
$exports = $engine->run(__DIR__ . '/scripts/main.ts');
$result  = $engine->call($exports['add'], [2, 3]);
```

```
$exports      = ['d' => '2026-12-12', 'add' => JsFunction{...}]      ← the table built by ProgramNode::run
$exports['add'] is a JsFunction, an opaque handle. PHP can hold it and pass it back to call(), nothing more.
$engine->call($fn, [2, 3]):
    Rt::call($fn, undefined, [2, 3])          args are already PHP ints
    → the TS function runs                    → 5
    Rt::settleValue(...)                      if it returned a Promise, run the loop until it settles
    → int(5)
```

Numbers, strings, booleans and `null` cross as the same PHP values. Arrays and objects are different, which is what `Bridge` is for.

## Converting arrays and objects: `Bridge`

Inside NodePHP a TS array is `JsArray` and an object is `JsObject`; PHP code that wants ordinary arrays needs a conversion.

`Bridge::from($phpValue)` (PHP → TS):

```
PHP                                         TS value
[1, 2, 3]                  list             JsArray(a: [1,2,3])
['id' => 7, 'name' => 'A'] assoc array      JsObject(p: ['id'=>7,'name'=>'A'])
stdClass                                    JsObject
scalars / null                              unchanged
```

`Bridge::to($tsValue)` (TS → PHP) accepts only **plain data**:

```
TS value                                    PHP
JsArray                                     list (recursively)
JsObject without a class (a plain {})       associative array; undefined-valued and hidden props skipped
string, int, float, bool, null              unchanged
undefined                                   null
NaN / Infinity                              TypeError
function, class instance, Map, Promise …    TypeError: only plain objects, arrays, strings, numbers, booleans and null can be passed
deeper than 32 levels                       RangeError
```

So a TS function cannot smuggle a closure, an object with behaviour, or a self-referential structure into PHP code. The DB driver uses exactly this to receive query arguments (see [page 9](09-web-and-db.md)).

## Why the boundary looks like this

Nothing in the TS→PHP direction is *looked up by name from a string the script controls* except the registered tables, and those tables hold `NativeFunction` objects that the PHP application itself created. A script that builds a string like `"sys"+"tem"` and indexes with it finds nothing:

```
globalThis["sys"+"tem"]("id")   →   TypeError: system is not a function
phpinfo()                       →   ReferenceError: phpinfo is not defined
eval("1")                       →   ReferenceError: eval is not defined
```

(All three are real outputs.)
