# NodePHP documentation

[日本語](jp/README.md)

NodePHP runs TypeScript inside plain PHP. These pages explain **how**: what happens to a piece of TypeScript from the moment it is read until a value comes out, and what the data looks like at every step.

Every dump in these pages was produced by running the real code in this repository (`Lexer`, `Parser`, `Builder`, `Rt`), not written by hand. Where a page shows a simplified trace, it says so.

## Reading order

| # | Page | The question it answers |
|---|---|---|
| 1 | [The pipeline at a glance](01-pipeline.md) | What are the stages, and what is the data between them? |
| 2 | [Lexer: text → tokens](02-lexer.md) | How does a string of source become a list of tokens? |
| 3 | [Parser: tokens → arrays](03-parser.md) | How do tokens become nested associative arrays? What happens to type annotations? |
| 4 | [Builder: arrays → node tree](04-builder.md) | How does an array turn into objects, and why can't it call anything it should not? |
| 5 | [Evaluation: node tree → value](05-evaluation.md) | How is a tree walked? How are TypeScript values represented in PHP? |
| 6 | [Async: `await`, Promises and the event loop](06-async.md) | How does `await` work without threads? Why is the output order the same as Node.js? |
| 7 | [The host boundary](07-host-boundary.md) | How does TypeScript call PHP, and how do values cross over? |
| 8 | [Safety model](08-safety.md) | What stops a script from reaching PHP, the file system or the CPU? |
| 9 | [Web and DB pieces](09-web-and-db.md) | How do `html`, `defer`, `region`, `fetch` and the DB driver plug into the same machinery? |
| 10 | [Tests](10-tests.md) | How do we know the answers are the same as Node.js? |

If you only read one page, read [1](01-pipeline.md).

## The running example

Most pages follow this three-line script:

```ts
const price: number = 100
const total = price * 2 + 5
console.log(`total=${total}`)
```

Its result is `total=205`.
