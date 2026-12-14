# 5. Evaluation: node tree → value

[← Builder](04-builder.md) · [Index](README.md) · Next: [Async](06-async.md)

Source: [`logicchain/Nodes.php`](../logicchain/Nodes.php), [`logicchain/Rt.php`](../logicchain/Rt.php), [`logicchain/Values.php`](../logicchain/Values.php)

> **Not PHP's `eval`.** `eval()` and `exec()` below are methods defined by NodePHP's own node classes. PHP's built-in `eval()`, `exec()`, `shell_exec()` and similar functions are not used anywhere in the engine (the test suite and a source search both confirm it).

Evaluation is a recursive walk. An expression node's `eval(Env $e)` evaluates its children and returns a value; a statement node's `exec(Env $e)` runs and returns `null` (normal), or a control signal (`Break`, `Continue`, a `Ret` for `return`).

## How TypeScript values are represented in PHP

| TypeScript | PHP |
|---|---|
| `number` | `int` or `float` (integers stay `int` while exact; `NaN` / `Infinity` are PHP floats) |
| `string` | `string` (UTF-8). `length` and positions count UTF-16 units as in JavaScript; only a string that contains an astral character (an emoji, for example) is converted to UTF-16 for counting |
| `boolean` | `bool` |
| `null` | `null` |
| `undefined` | `Undef::U` (an enum case, so it is distinct from `null`) |
| `bigint` | `JsBigInt` (a decimal string; uses BCMath for large math when present) |
| array | `JsArray` — holds a PHP list in `->a` |
| plain object | `JsObject` — holds a PHP array in `->p` |
| function / arrow | `JsFunction` (a `FunctionNode` plus the `Env` it was created in) |
| function written in PHP | `NativeFunction` (a name and a PHP closure) |
| class | `JsClass` |
| `Map`, `Set`, `Date`, `Promise`, `RegExp` ... | `JsObject` whose `->c` is the native class and whose `->in` holds the internal state |

`JsArray` and `JsObject` extend `Box`, which tracks nesting depth so that data nested deeper than 128 levels is refused (see [Safety](08-safety.md)).

For the second example from [page 3](03-parser.md#a-second-example-closures-and-objects), after the first line runs, `users` is:

```
JsArray ->a = [
   JsObject ->p = ['name' => 'Ann', 'age' => 30],
   JsObject ->p = ['name' => 'Bob', 'age' => 17],
]
```

and after the second line `adults` is `JsArray ->a = ['Ann']`. `console.log(adults)` then prints `[ 'Ann' ]`, formatted like Node.js's `util.inspect`.

## Scopes: `Env`

Variables live in `Env` objects chained through `up`:

```php
final class Env {
    public array $v = [];     // name => value
    public array $k = [];     // names declared const
    public ?Env $up;          // enclosing scope
}
```

Looking up a name walks `up` until a scope has it, and throws `ReferenceError: x is not defined` if none does (this is also what happens with `phpinfo`, `system` or `eval`: they are simply not in any `Env`). Assigning to a `const` name throws `TypeError: Assignment to constant variable.`

## The running example, step by step

This is a hand-written trace of what the real code does. Bracketed numbers are the node classes in the [tree](04-builder.md).

```
ProgramNode::run(Env g)                         g = new Env(Rt::$global)   (global has console, Math, JSON, ...)
│
├─ LetNode#1  exec
│    init  NumberValue(100)::eval            →  100
│    g.v['price'] = 100        g.k['price'] = true          (const)
│
├─ LetNode#2  exec
│    init  AddNode::eval
│    │      left  MulNode::eval
│    │      │        left   IdentNode('price')::eval   → walks g → 100
│    │      │        right  NumberValue(2)::eval       → 2
│    │      │        is_int && is_int → 100 * 2        → 200
│    │      right NumberValue(5)::eval                  → 5
│    │      is_int && is_int → 200 + 5                  → 205
│    g.v['total'] = 205        g.k['total'] = true
│
└─ ExprStmt exec → CallNode::eval
     callee is a MemberNode:  obj = IdentNode('console')::eval → the console JsObject
     args   = [ TemplateNode::eval ]
                 s = "total="  ·  toStr(IdentNode('total')::eval = 205)  ·  ""   → "total=205"
     Rt::invoke(console, 'log', ["total=205"])
        → NativeFunction 'log' → Rt::console('log', …) → echo "total=205\n"
```

The data in memory at the end:

```
g.v = ['price' => 100, 'total' => 205]       g.k = ['price' => true, 'total' => true]
output: total=205
```

Three details are visible even in this tiny trace:

- `MulNode` and `AddNode` have an integer fast path (`is_int($a) && is_int($b)`). Only when operands are not both small integers does `Rt::add` / `Rt::mul` run the full JavaScript rules (string concatenation, `ToPrimitive`, BigInt, float rounding). Results beyond 2^53 are not kept as exact integers, as in JavaScript.
- `1 + '2'` goes through `Rt::add`, which checks "is either side a string?" before converting, exactly as the language specifies. The semantics live in `Rt`, not in PHP's own operators, because PHP's `+` and JavaScript's `+` differ.
- `console.log` is **not** special syntax. It is a member call on an object that holds a `NativeFunction`.

## Functions and closures

An arrow function in the parse tree is a `FunctionNode`: parameters, a body, no scope. When `FunctionNode::eval($e)` runs it creates:

```php
new JsFunction($this /* the node */, $e /* the current Env */)
```

That pairing of code and scope **is** a closure. Calling it (`Rt::callBody`):

1. Count depth (`maxDepth` = 128; deeper → `RangeError: Maximum call stack size exceeded`) and steps.
2. Create `new Env($f->env)`: a fresh scope whose parent is the scope **where the function was defined**, not where it is called.
3. Bind parameters into `Env.v` (defaults and rest parameters handled).
4. Evaluate `->expr` (expression body), or run `->body` and unwrap a `Ret`.

Tracing `users.filter((u) => u.age >= 18)`:

```
CallNode::eval            callee Member(Ident users, 'filter')
  o = users (JsArray)
  args = [ JsFunction(node=arrow, env=g) ]
  Rt::invoke(users, 'filter', args)
     → isset(ArrayMethods::NAMES['filter'])  → ArrayMethods::call(...)
        for each element x:  Rt::call(fn, undefined, [x])
            callBody: env = new Env(g);  env.v['u'] = x
                      GeNode::eval  →  Member(Ident u,'age') >= Number 18  →  true / false
        keeps elements where the result is truthy → new JsArray
```

`filter` itself is a PHP function from a fixed table (`ArrayMethods::NAMES`), not something found by name at run time. If a name is not in the table, the call fails.

## Control flow

Statements return signals instead of throwing:

- `return x` → `ReturnNode::exec` returns `new Ret(x)`; blocks pass any non-null result upward until the function body unwraps it.
- `break` / `continue` → `Sig::Break` / `Sig::Continue`, interpreted by the nearest loop (`Stmt::loopSignal`). Labelled ones are `LabelSig`.
- `throw` → a PHP exception `JsThrow` carrying the JavaScript value; `try`/`catch`/`finally` catches it.

## Step counting

Every call, every microtask and every timer increments `Rt::$steps`; at `maxSteps` (20,000,000) a `LimitError` stops the script:

```php
$engine->runSource('while (true) {}');   // LimitError: execution step limit exceeded at <src>:1
```

## Modules and caching

`import './other'` goes to `Rt::loadFile($realPath)`:

1. If the file is already in `Rt::$loaded`, return its export table (a circular import gets the empty table, as in other module systems).
2. Otherwise `Rt::$parser` is called, which is `Engine::parseFile()`: it checks APCu for the stage-2 array, keyed by path, mtime, size and the parser/lexer version, and parses on a miss.
3. `Builder::build()` makes the tree, `ProgramNode::run()` executes it in a fresh `Env`, and the exports become a table `name → value`.

So APCu holds the arrays (stage 2). The node tree (stage 3) is rebuilt for each request; it is cheap compared with lexing and parsing.

## Where this stays honest

The conformance suite ([Tests](10-tests.md)) compares the output of this interpreter with Node.js. The known divergences are listed in the README: the prototypes of the built-ins (`Array.prototype` and so on) and `ArrayBuffer` (typed arrays do not share memory). Cutting a string in the middle of a surrogate pair gives `?` instead of a lone surrogate, because UTF-8 cannot hold one.
