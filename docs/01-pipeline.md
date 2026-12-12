# 1. The pipeline at a glance

[← Index](README.md) · Next: [Lexer](02-lexer.md)

NodePHP never produces PHP source. It reads TypeScript, builds data structures, and walks them. There are four stages, and between each pair of stages there is one well-defined kind of data.

```
 source text
     │  Lexer (src/Lexer.php)
     ▼
 tokens            list of [kind, value, line, newlineBefore]
     │  Parser (src/Parser.php)
     ▼
 logic-chain array nested associative arrays   ['op' => 'Add', 'left' => [...], ...]
     │  Builder (logicchain/Builder.php)
     ▼
 node tree         PHP objects: AddNode, MulNode, IdentNode, CallNode ...
     │  eval() / exec() on each node (logicchain/Nodes.php, Rt.php)
     ▼
 value             PHP int, float, string, bool, null, JsArray, JsObject, JsFunction ...
```

> **A note on the names `eval()` and `exec()`.** In this documentation `eval()` / `exec()` are the names of **methods that the node classes define themselves** (`AddNode::eval`, `IfNode::exec`, ...). They have nothing to do with PHP's built-in `eval()` language construct, which NodePHP never uses. The methods are called as ordinary object methods (`$this->left->eval($e)`).

The "logic-chain array" is the heart of the design. It is plain data: no objects, no closures, no class names. It can be printed, compared, cached in memory (APCu), and inspected. Only the Builder decides what that data may turn into.

## The running example, end to end

```ts
const price: number = 100
const total = price * 2 + 5
console.log(`total=${total}`)
```

### Stage 1 — tokens

```
["id","const",1,false]   ["id","price",1,false]   ["p",":",1,false]   ["id","number",1,false]
["p","=",1,false]        ["num",100,1,false]
["id","const",2,true]    ["id","total",2,false]   ["p","=",2,false]   ["id","price",2,false]
["p","*",2,false]        ["num",2,2,false]        ["p","+",2,false]   ["num",5,2,false]
["id","console",3,true]  ["p",".",3,false]        ["id","log",3,false] ["p","(",3,false]
["tpl", [["total=",""], [[["id","total",3,false],["eof",null,3,false]]]], 3, false]
["p",")",3,false]        ["eof",null,4,true]
```

A flat list. The `: number` annotation is still here; the lexer does not know it is a type. → [details](02-lexer.md)

### Stage 2 — logic-chain array

```
Program
└─ body
   ├─ Let(const)  price  = Number 100                       ← ": number" is gone
   ├─ Let(const)  total  = Add
   │                        ├─ left : Mul ( Ident price , Number 2 )
   │                        └─ right: Number 5
   └─ Expr
      └─ Call  callee: Member(Ident console, "log")
               args  : [ Template quasis ["total=",""] exprs [Ident total] ]
```

The same thing as a PHP array (abbreviated; the real dump is in [page 3](03-parser.md)):

```php
['op' => 'Add', 'line' => 2,
 'left'  => ['op' => 'Mul', 'line' => 2,
              'left'  => ['op' => 'Ident',  'name'  => 'price', 'line' => 2],
              'right' => ['op' => 'Number', 'value' => 2,       'line' => 2]],
 'right' => ['op' => 'Number', 'value' => 5, 'line' => 2]]
```

Two things happened: tokens were grouped by operator precedence (`*` binds tighter than `+`, so `Mul` sits below `Add`), and the type annotation was discarded. → [details](03-parser.md)

### Stage 3 — node tree

The `Builder` walks the array and creates objects. Each `'op'` string is looked up in a fixed `match` table:

```
LetNode(const)  [IdentNode price , NumberValue 100]
LetNode(const)  [IdentNode total , AddNode( MulNode( IdentNode price , NumberValue 2 ), NumberValue 5 )]
ExprStmt( CallNode( MemberNode(IdentNode console, "log"), [ TemplateNode(["total=",""], [IdentNode total]) ] ) )
```

An `'op'` that is not in the table, such as `'system'`, is an error, not a function call. → [details](04-builder.md)

### Stage 4 — evaluation

Each node has `eval()` (expressions) or `exec()` (statements). `AddNode::eval` evaluates its left child, its right child, and adds the results. Variables live in an `Env` (a chain of PHP arrays):

```
after line 1:   Env.v = ['price' => 100]                  Env.k = ['price' => true]   (k = const)
after line 2:   Env.v = ['price' => 100, 'total' => 205]
line 3:         CallNode → console.log("total=205")       → prints  total=205
```

→ [details](05-evaluation.md)

## Where does the execution actually happen?

**In PHP itself, running NodePHP's own fixed PHP code.** There is no other process, no virtual machine and no generated program. The files `logicchain/Nodes.php` and `logicchain/Rt.php` are ordinary PHP that was written ahead of time; the node tree from stage 3 is only *data* that tells that code what to do. The "program counter" of your TypeScript is simply PHP's own call stack.

You can see this by stopping at the moment the last line of the example runs. Here the script prints through a PHP function registered as `out` (see the [host boundary](07-host-boundary.md); `console.log` is the same kind of function), and the function prints PHP's real call stack:

```ts
import { out } from 'host'
const price: number = 100
const total = price * 2 + 5
out(`total=${total}`)
```

```
#0 {closure}          the PHP function behind out(): the side effect happens here
#1 Rt::call           Rt.php        calls a NativeFunction
#2 CallNode::eval     Nodes.php     evaluates out(...): callee, then arguments, then the call
#3 ExprStmt::exec     Nodes.php     the statement `out(...)`
#4 BlockNode::run     Nodes.php     walks the statements of the program one by one
#5 ProgramNode::run   Nodes.php     starts the program with a fresh Env
#6 Rt::loadFile       Rt.php        parse (or cache), build the tree, run it
#7 Engine::run        nodephp.php   what your PHP code called
```

(Real output, read from the bottom up. `#0` is the innermost frame.)

So execution is a chain of ordinary PHP method calls that follows the *shape of the tree*: `BlockNode` calls each statement's `exec`, a statement calls its expression's `eval`, an expression calls the `eval` of its operands, and so on. Nothing is compiled; the tree is walked again each time it runs.

### What "running" produces

Evaluating nodes by itself changes nothing outside the interpreter: `price * 2 + 5` only produces the value `205` inside PHP memory. Anything the outside world can see happens in exactly one kind of place, a **`NativeFunction`**: a PHP closure that was registered ahead of time.

| TypeScript | Reaches the outside world through | Effect |
|---|---|---|
| `console.log(x)` | `Rt::console` | writes to the output (stdout, or the sink set by `setConsole`) |
| `fetch(url)` | `Web\Fetch` (curl_multi) | a network request to an allow-listed host |
| `db.user.findMany(...)` | `Db\Native` → PDO | a SQL query with bound parameters |
| a function you registered with `registerModule` | your own PHP closure | whatever your closure does |

These closures are the *exit* of the interpreter. The call stack above ends there (`#0`), and when the closure returns, its return value goes back up the same chain as an ordinary value.

### Where the run ends

1. The last statement of the file finishes, and `ProgramNode::run` returns the table of `export`s.
2. If `async` work is pending (`await`, timers, `fetch`), `Rt::runLoop()` keeps going until the queue is empty ([Async](06-async.md)). Each resumption is again PHP calling the node methods, now from inside a Fiber.
3. `Engine::run()` returns to your PHP code with the export table. `Engine::call($fn, $args)` does the same for one function and returns its result, waiting for it if it is `async`.

Summary: **the TypeScript is never executed by anything except PHP, and it is PHP executing NodePHP's fixed interpreter code, guided by the tree.** What the script can do to the outside world is limited to the `NativeFunction`s you registered.

## What is *not* in the pipeline

- **No PHP code is generated.** There is no `TypeScript → PHP source` step, so there is nothing to `eval`, `include` or write to a temporary file.
- **No type checking.** Types are skipped by the parser. Run `tsc` or your editor for that; NodePHP assumes the program is already type-correct.
- **No bytecode.** The tree is interpreted directly.

## Where the time goes

Parsing is the expensive part for a large file, so the parse result (stage 2) is cached. `Engine::parseFile()` stores it in APCu when APCu is available, keyed by path, modification time, size and the version of the parser. Stages 3 and 4 are cheap and run every time. See [Evaluation](05-evaluation.md#modules-and-caching).

## Public entry points

| Call | What it does |
|---|---|
| `new NodePHP\Engine($root)` | Creates the runtime. `import` may read only `.ts` files inside `$root`. |
| `$engine->run($file)` | Stages 1–4 for a file; returns the table of `export`s. |
| `$engine->call($fn, $args)` | Calls an exported TypeScript function from PHP. `async` functions are awaited. |
| `$engine->runSource($src)` | Same as `run`, for a string (used by the tests). |
| `$engine->registerModule($name, $exports)` | Lets TypeScript `import` PHP-implemented functions. See [host boundary](07-host-boundary.md). |
| `$engine->allowFetch([...])` | Allow-list of hosts `fetch` may reach. |
| `php bin/run.php file.ts` | Command-line runner. |
