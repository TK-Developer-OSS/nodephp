# 3. Parser: tokens → logic-chain arrays

[← Lexer](02-lexer.md) · [Index](README.md) · Next: [Builder](04-builder.md)

Source: [`src/Parser.php`](../src/Parser.php)

The parser reads the token list and produces **nested associative arrays**. This is the central data format of NodePHP, so this page looks at it closely.

## The shape of a node

Every node is a PHP array with two fixed keys and some node-specific keys:

```php
[ ...fields..., 'op' => 'Add', 'line' => 2 ]
```

- `'op'` names the kind of node (`Add`, `Ident`, `Call`, `If`, `Function` ...).
- `'line'` is the source line, used in error messages (`file.ts:2`).
- Child nodes are arrays in fields such as `left`, `right`, `args`, `body`.
- Nothing else lives in it: only `string`, `int`, `float`, `bool`, `null` and arrays. **No objects, no closures.**

## The running example

```ts
const price: number = 100
const total = price * 2 + 5
console.log(`total=${total}`)
```

`Parser::parse($src, 't.ts')` returns (real output, `JSON_PRETTY_PRINT` flattened):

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

### What changed from the tokens

| In the tokens | In the array |
|---|---|
| `price` `:` `number` `=` `100` | `Let` with target `Ident price` and init `Number 100`. **`: number` is gone.** |
| `price` `*` `2` `+` `5` (a flat run) | A **tree**: `Add( Mul(price, 2), 5 )` |
| `console` `.` `log` `(` ... `)` | `Call` whose callee is `Member(Ident console, "log")` |
| the nested token list in the `tpl` token | `Template` with `quasis` (strings) and `exprs` (already parsed expressions) |
| newlines deciding where statements end | statements are separate entries in `body` |

## How `price * 2 + 5` becomes a tree

The parser is a **recursive descent** parser; expressions use **precedence climbing** (a Pratt-style loop) driven by a table:

```php
'+' => [10, 'Add'],  '-' => [10, 'Sub'],
'*' => [11, 'Mul'],  '/' => [11, 'Div'],  '%' => [11, 'Mod'],
'**' => [12, 'Pow'],     // right-associative
```

`binary($minPrec)` reads one operand, then loops: *if the next operator binds at least as tightly as `$minPrec`, consume it, read the right side with a higher minimum, and wrap both in a node.*

```
binary(0)
  left  = Ident price
  see '*' (prec 11 ≥ 0)  → right = binary(12) = Number 2   → left = Mul(price, 2)
  see '+' (prec 10 ≥ 0)  → right = binary(11) = Number 5   → left = Add(Mul(price, 2), 5)
  see ')' or newline     → stop
```

If the source had been `price + 2 * 5`, then after `+` the right side is read with `binary(11)`, which sees `*` (11 ≥ 11) and swallows `2 * 5` first, giving `Add(price, Mul(2, 5))`. That is all "operator precedence" is.

## What happens to types

Types are **skipped, not parsed**. Wherever TypeScript allows a type, the parser calls `skipType()` / `skipTypeArgs()` / `skipBalanced()`, which walk over the tokens until the type ends, and throw the tokens away:

```ts
const price: number = 100                       // ": number"       skipped
function f<T>(x: T[], y?: number): Promise<T> {}  // "<T>", ": T[]", "?", ": number", ": Promise<T>"  skipped
const a = b as Record<string, unknown>          // "as ..."         skipped
interface User { name: string }                 // whole statement  → ['op' => 'Empty']
type Id = string | number                       // whole statement  → ['op' => 'Empty']
```

So type syntax costs a few token steps and leaves no trace in the array. The consequences are worth knowing:

- NodePHP does **no type checking**. A program that `tsc` rejects may still run.
- Type-only syntax that has runtime meaning is *not* skipped: `enum` and `namespace` are real nodes (`Enum`, `Namespace`), and constructor parameter properties (`constructor(private x: number)`) keep their `prop` flag.
- `import type` and `export type` are dropped.

## Statements that need guessing

TypeScript syntax is ambiguous in a few places: `(a, b) => a + b` looks like a parenthesized comma expression until you reach `=>`, and `f<T>(x)` looks like a comparison until you reach `>(`. The parser handles this with `attempt()`: try the reading, and if it throws a `SyntaxError`, **rewind the position** (and undo any tokens it rewrote) and try the other reading.

## A second example: closures and objects

```ts
const users = [{ name: 'Ann', age: 30 }, { name: 'Bob', age: 17 }]
const adults = users.filter((u) => u.age >= 18).map((u) => u.name)
```

The second line becomes a chain of calls. Real output, abbreviated:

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

Notice that the arrow function is just data: a `Function` node holding `params` and an `expr` (or a `body` for `{ ... }` bodies). It is not yet something that can be called; it becomes callable at run time when it is paired with a scope ([page 5](05-evaluation.md#functions-and-closures)).

## Errors

The parser reports the file, line and what it expected:

```
t.ts:1: type expected but found '='         ← from  const x: = 1
t.ts:1: unterminated comment
```

Syntax NodePHP does not support (`var`, decorators, ...) is rejected here with an error naming the line, so an unsupported program fails before anything runs.

## Limits

`Parser::MAX_DEPTH = 300`: expression and statement nesting deeper than that is rejected with `code is nested too deeply`. The parser is recursive, and PHP's own stack must not be exhausted by a hostile or generated input.

## Why arrays and not objects

An array can only hold data. Because the parser's output has no behaviour, it can be cached (`apcu_store`), dumped, diffed and unit-tested without running anything. And the step that turns it into something executable, the [Builder](04-builder.md), is a single small file that can be audited on its own.
