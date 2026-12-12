# 2. Lexer: text → tokens

[← Pipeline](01-pipeline.md) · [Index](README.md) · Next: [Parser](03-parser.md)

Source: [`src/Lexer.php`](../src/Lexer.php)

The lexer turns a string into a flat list of tokens. It knows nothing about grammar: it does not know that `: number` is a type, or that `const` is special. It only splits the text.

## Token format

```php
[ kind, value, line, newlineBefore ]
```

| kind | meaning | value |
|---|---|---|
| `id` | identifier **or keyword** (`const`, `if`, `async`, `price` — the parser tells them apart) | the name |
| `num` | number literal | PHP `int` or `float` |
| `str` | string literal | decoded string (escapes resolved) |
| `tpl` | template literal | `[quasis, exprs]`, see below |
| `re` | regular-expression literal | pattern and flags |
| `p` | punctuation / operator | `"="`, `"*"`, `"=>"`, `"?."` ... |
| `eof` | end of input | `null` |

`newlineBefore` is `true` when a line break came before the token. The parser needs it for automatic semicolon insertion: `const a = 1⏎const b = 2` is valid because the second `const` starts a new line.

## The running example, tokenized

```ts
const price: number = 100
const total = price * 2 + 5
console.log(`total=${total}`)
```

Real output of `(new NodePHP\Lexer($src, 't.ts'))->tokenize()`:

```
 #  token                         what the lexer saw
 0  ["id","const",1,false]        word
 1  ["id","price",1,false]        word
 2  ["p",":",1,false]             punctuation
 3  ["id","number",1,false]       word       ← still here: the lexer has no idea this is a type
 4  ["p","=",1,false]
 5  ["num",100,1,false]           the text "100" is now the PHP int 100
 6  ["id","const",2,true]         newline before this token → `true`
 7  ["id","total",2,false]
 8  ["p","=",2,false]
 9  ["id","price",2,false]
10  ["p","*",2,false]
11  ["num",2,2,false]
12  ["p","+",2,false]
13  ["num",5,2,false]
14  ["id","console",3,true]
15  ["p",".",3,false]
16  ["id","log",3,false]
17  ["p","(",3,false]
18  ["tpl",[["total=",""],[[["id","total",3,false],["eof",null,3,false]]]],3,false]
19  ["p",")",3,false]
20  ["eof",null,4,true]
```

Data change from text to tokens: an 84-byte string becomes 21 small arrays. Whitespace, comments and line breaks are gone, but line numbers survive in every token so that errors can say `file.ts:2`.

## Template literals are tokenized recursively

Token 18 is the interesting one:

```
["tpl", [ ["total=", ""],  [ [ ["id","total",3,false], ["eof",null,3,false] ] ] ], 3, false]
          └─ quasis ─┘       └────────────── exprs ───────────────────────────┘
```

A template `` `total=${total}` `` has two kinds of parts: the literal pieces between the substitutions (`"total="` and `""`) and the code inside each `${ }`. The lexer extracts the literal pieces as strings and **runs itself again** on the code inside `${ }`, producing a nested token list that ends with its own `eof`. The parser later parses each nested list as an expression. Nesting is limited (`MAX_TEMPLATE_DEPTH = 32`).

## Why the lexer is not just "split on spaces"

- A `/` is a division after `price` but the start of a regular expression after `return`. The lexer keeps the previous token and a small table (`RE_AFTER`) to decide.
- Operators are matched longest-first (`>>>=` before `>>>` before `>>` before `>`).
- Non-ASCII identifiers, `\u{...}` escapes, BOM, `\r\n`, no-break and full-width spaces are all handled.

## Limits

| Limit | Value | Error |
|---|---|---|
| Source size | 1 MiB (`MAX_SOURCE`) | `source too large` |
| Token count | 300,000 (`MAX_TOKENS`) | `too many tokens` |
| Template nesting | 32 | `template literals nested too deeply` |

Errors are `NodePHP\SyntaxError` with the file name and line, for example `t.ts:1: unterminated comment`.
