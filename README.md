# NodePHP

**Run TypeScript on plain PHP.** [日本語](README.ja.md)

NodePHP reads TypeScript and runs it inside PHP. There is no Node.js process and no PHP extension to install: drop it on ordinary LAMP shared hosting and it works.

> **Development version.** It is the runtime behind a CMS called [sitepress](https://github.com/TK-Developer-OSS/sitepress) and is still a proof of concept. Expect missing features and changes without notice.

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

## Why

- **Write TypeScript where only PHP is available.** The code is typed and modern; the host stays whatever PHP hosting you already have.
- **Run it safely.** NodePHP does not translate TypeScript into PHP and `eval` it. It generates no PHP code, and uses no `eval`, no `exec` and no temporary files.
- **Give the same answers as Node.js.** The output of Node.js is the reference, and the test suite compares against it continuously.
- **One codebase, two runtimes.** The goal is that the same TypeScript runs under PHP (through NodePHP) and under Node.js.

## How it works

```
TypeScript ──lex, parse──▶ nested associative arrays ──build──▶ node tree ──evaluate──▶ result
            (src/Lexer, Parser)   ['op' => 'Add', ...]  (logicchain/Builder)   AddNode / IfNode / CallNode ...
```

1. **TypeScript becomes an array.** A lexer and parser written in PHP turn the source into nested associative arrays. Type annotations are skipped (type checking is the job of your editor or `tsc`).
2. **The array becomes a tree of nodes.** Only node classes listed in a fixed table are built. An unknown name is rejected; no class or function name is ever assembled from the data and called.
3. **The tree is walked to get a value** (the "LogicChain" way: an `Add` node holds references to its operands, and so on).

Parse results live in memory only. When APCu is available they are cached there.

**Want to see the data at every step?** The [documentation](docs/README.md) follows one script through lexer, parser, builder and evaluation with real dumps, then covers `await`, the host boundary, the safety model and the web and DB pieces. Start with [The pipeline at a glance](docs/01-pipeline.md).

## Supported TypeScript

| Area | What works |
|---|---|
| Basics | `let` / `const`, all operators, `??`, `?.`, template literals (tagged too), spread, destructuring |
| Control flow | `if`, `for`, `for-of`, `for-in`, `while`, `switch`, labelled `break` / `continue`, `try` / `catch` / `finally` |
| Functions | declarations, arrows, default values, rest parameters, closures, `call` / `apply` / `bind` |
| Classes | fields, parameter properties, getters / setters, `static`, inheritance and `super`, `abstract`, `#private` |
| Async | `async` / `await`, `Promise` (`all` / `allSettled` / `race` / `any`), `setTimeout`, `for await` |
| Generators | `function*`, `yield` / `yield*`, async generators, `Symbol.iterator` |
| Modules | `import` / `export`, `import * as`, dynamic `import()`, top-level `await` |
| Type syntax | annotations, `interface`, `type`, generics, `as`, `satisfies`, `enum`, `namespace` |
| Built-ins | BigInt (except bitwise operations beyond 64 bits), Math, JSON, Map, Set, WeakMap, Date, RegExp, Symbol, URL, URLSearchParams, Intl.NumberFormat, `structuredClone`, typed arrays (`Uint8Array` and the other 8 kinds), `TextEncoder` / `TextDecoder` and more |
| Objects | `Object.create` (including `Object.create(null)`), `Object.getPrototypeOf` / `setPrototypeOf`, `.prototype` of classes and functions, `new` on old-style constructor functions, `Proxy` (all common traps, `Proxy.revocable`) and `Reflect` |

Async is built on PHP Fibers, and the order of execution around `await` matches Node.js.

**Not supported:** `var`, `String.raw`, decorators, prototypes of the built-ins (`Array.prototype` and so on), `ArrayBuffer` (a typed array does not share memory, so `subarray` returns a copy), and **`eval` / `new Function` (left out on purpose)**. Unsupported syntax stops with an error that names the line.

## Safety

- **Allow-list of host functions.** TypeScript can call only the PHP functions you register. `phpinfo()` and `system()` are not visible.
- **Limited file access.** `import` reads only `.ts` files inside the directory you name.
- **Hard limits.** Steps, call depth, array and string size, syntax nesting and data nesting (128 levels) are capped. An infinite loop is stopped and surfaces as an error you can `try` / `catch`.

## Speed

NodePHP is an interpreter running inside PHP, so it is far slower than Node.js on compute-heavy code. For a content site the cost is small: the sitepress public pages (templates plus SQLite queries, run through NodePHP) take about 40 ms each on a 2-vCPU / 512 MB AWS t3.nano, measured on the machine itself with one request at a time. Put heavy work in PHP and call it from TypeScript.

## Database driver (`nodephp:db`)

A Prisma-style database driver on top of PDO. The TypeScript side is only the entry point; query checking, SQL building and execution happen in PHP.

```ts
import { PrismaClient } from '@prisma/client'      // or: import { DB } from 'nodephp:db'

const prisma = new PrismaClient()
const user = await prisma.user.create({ data: { email: 'a@example.com', posts: { create: { title: 'Hello' } } } })
const users = await prisma.user.findMany({
  where: { posts: { some: { published: true } } },
  include: { posts: { orderBy: { id: 'desc' } }, _count: { select: { posts: true } } },
})
const rows = await prisma.$queryRaw`SELECT * FROM "User" WHERE id = ${user.id}`
```

- **Two names for one thing.** `DB` from `nodephp:db`, and the alias `PrismaClient` from `@prisma/client` so code written for Prisma runs unchanged. It is not affiliated with Prisma.
- **Schema.** Put a Prisma-format `schema.nodephp` at the top of the app (or pass a TS object to `DB`). `model`, `enum`, `@id`, `@unique`, `@default`, `@map`, `@updatedAt`, `@relation` and more are understood.
- **Operations.** `findMany`, `findFirst`, `findUnique`, `count`, `aggregate`, `groupBy`, `create`, `createMany`, `update`, `updateMany`, `upsert`, `delete`, `deleteMany`, and the usual `where` operators, `include`, `select`, `orderBy`.
- **Creating tables.** `php bin/db.php push --schema schema.nodephp [--create]` creates missing tables, columns, indexes and foreign keys, and never drops anything.
- **Safe by construction.** Table and column names must exist in the schema, and every value is a typed placeholder. Raw SQL is possible only through tagged templates such as `$queryRaw`; there is no way to build SQL from a string.
- **Not there yet:** `cursor`, `distinct`, `having`, ordering by relations, `createManyAndReturn`, `$extends`, `$use`, `$on`, migrate. Only SQLite is tested; the MySQL and PostgreSQL paths exist but are unverified.

## Web pieces (`fetch`, `html`, `defer`, `region`)

```ts
import { html, defer, region } from 'nodephp:html'

export async function render() {
  const page = Number(request.query.page ?? 1)
  return html`<!doctype html>
    <h1>News</h1>
    ${region('list', html`
      <ul>${(await latest(page)).map((n) => html`<li>${n.title}</li>`)}</ul>
      ${defer(async () => html`<p>${(await (await fetch(WEATHER_API)).json()).text}</p>`, html`<p>loading…</p>`)}
      <a href="?page=${page + 1}" data-np-nav="list">next</a>`)}`
}
```

- **`fetch`** works like in Node.js, runs on PHP's `curl_multi`, and `Promise.all` really runs requests in parallel. The hosts it may call are an allow-list (`$engine->allowFetch([...])`); private and internal addresses are blocked.
- **`html`…``** escapes every value automatically. A safe-HTML value can only be made on the PHP side and cannot be rewritten from TypeScript.
- **`defer(fn, placeholder)`** is streamed later. The page shell is sent first; each deferred part is appended to the same response when it finishes and swapped in (similar to React Suspense). It works with no JavaScript framework.
- **`region(name, body)`** is the unit of partial updates. A link or GET form with `data-np-nav="name"` replaces only that region, with history and back button support and hover prefetch.
- **A failed `defer` fails alone.** Only that part shows an error; the reason goes to the log.
- **CSP friendly.** Every script that `Stream` inserts is one of three fixed strings, and `Stream::cspHashes()` returns their hashes for `script-src`. No nonce and no `'unsafe-inline'` is needed, and the header can be the same on every response (so pages can be cached).

```php
$engine->allowFetch(['https://api.example.com']);
$page = $engine->call($exports['render']);
(new NodePHP\Web\Stream())->send($page, NodePHP\Web\Stream::requestedRegion());
```

## Usage

PHP 8.1 or later (Fibers are required).

```php
<?php
require 'nodephp/nodephp.php';

$engine = new NodePHP\Engine(__DIR__ . '/scripts');   // the directory import may read from

// Register what TypeScript may import from 'host'
$engine->registerModule('host', [
    'now' => new LogicPHP\LogicChain\NativeFunction('now', fn() => date('c')),
]);

$exports = $engine->run(__DIR__ . '/scripts/main.ts');      // returns the table of exports
$result  = $engine->call($exports['handler'], ['arg']);      // an async function is awaited to completion
```

From the command line: `php bin/run.php file.ts`.

## Tests

```console
$ php tests/conformance/cli.php     # conformance: 320 cases compared with Node.js output
$ php tests/run.php                 # differential: .ts files run on Node.js and NodePHP, outputs compared
$ php tests/safety.php              # safety: limits, file scope, nothing reaches PHP from TS
$ php tests/db.php                  # DB driver: tests/db/*.ts against an empty SQLite
$ php tests/web.php                 # web pieces: fetch (against a local server), html, defer, region, streaming
```

Conformance is **98.4% (315 / 320)**; the failures are the unsupported features listed above. Node.js (22 or later) is needed only to regenerate the expected outputs (`php tests/conformance/gen.php`).

## Documentation

| | |
|---|---|
| [The pipeline at a glance](docs/01-pipeline.md) | the four stages and the data between them |
| [Lexer](docs/02-lexer.md) · [Parser](docs/03-parser.md) · [Builder](docs/04-builder.md) · [Evaluation](docs/05-evaluation.md) | each stage in detail, with real dumps |
| [Async](docs/06-async.md) | `await`, Promises, Fibers and the event loop |
| [Host boundary](docs/07-host-boundary.md) · [Safety](docs/08-safety.md) | how TypeScript reaches PHP, and what stops it |
| [Web and DB pieces](docs/09-web-and-db.md) · [Tests](docs/10-tests.md) | `html` / `defer` / `fetch` / DB, and how we compare with Node.js |

Full index: [docs/README.md](docs/README.md). Japanese: [docs/jp/](docs/jp/README.md).

## Layout

```
nodephp.php        entry point (NodePHP\Engine)
src/               lexer and parser (TypeScript → arrays)
logicchain/        execution engine (arrays → node tree → evaluation, built-ins, Promise and event loop)
db/                PHP side of the DB driver
web/               web pieces (html, defer, region, fetch, streaming Stream)
lib/               built-in TypeScript (nodephp:db, @prisma/client)
types/             type declarations for the built-in modules
bin/               run.php (run a file), db.php (db push)
tests/             all test suites
```

`logicchain/` implements "LogicChain", an execution style that treats logic as chained nodes holding references to their operands. It is bundled for now and is planned to merge into a separate LogicChain project.

## Status

Development version. NodePHP is built as the runtime of the CMS sitepress; features sitepress does not use yet are built but lightly checked: MySQL and PostgreSQL (only SQLite is verified), BigInt and Decimal edge cases, the `@prisma/client` alias (no comparison against real Prisma yet), and parts of `fetch` (`Request`, `Response`, `Headers` constructors, `arrayBuffer()`, `blob()`, streaming bodies, `AbortSignal`).

## License

MIT. See [LICENSE](LICENSE).
