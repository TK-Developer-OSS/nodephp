# 8. Safety model

[← Host boundary](07-host-boundary.md) · [Index](README.md) · Next: [Web and DB pieces](09-web-and-db.md)

NodePHP is designed so that running TypeScript you do not fully trust cannot take over the PHP process. This page lists the mechanisms and where each lives in the pipeline. It describes design intent and what the test suite covers; it is not a formal guarantee.

## The starting point: no code generation

The simple way to run TypeScript on PHP is to translate it to PHP source and `eval()` or `include` it. That makes every translation bug and every unescaped string a code-injection hole. NodePHP avoids the whole class:

| Not used | So |
|---|---|
| `eval`, `include` / `require` of generated code | No generated PHP exists. (The `eval()` methods on node classes are NodePHP's own methods, not PHP's `eval`.) |
| `exec`, `shell_exec`, `proc_open`, backticks | No process is started. |
| temporary files | Parse results live in memory (and APCu). |
| `$name()`, `new $name`, `call_user_func($fromData)` | No function or class is chosen by data. |

Data goes through the stages as arrays, then as objects built from a fixed table, then as values; at no point is it interpreted as PHP.

## Where each protection sits

| Stage | Protection |
|---|---|
| Lexer | Source ≤ 1 MiB, ≤ 300,000 tokens, templates nested ≤ 32 |
| Parser | Nesting ≤ 300 (`code is nested too deeply`); unsupported syntax is a `SyntaxError` before anything runs |
| Builder | `'op'` is matched against a fixed list; unknown → `InvalidArgumentException`. No dynamic class names. |
| Evaluation | Step limit (20,000,000), call depth 128, array length 2,000,000, string length 32 MiB, data nesting 128, prototype chain 128, nested `Proxy` 128 |
| Scope | `Env` lookup only; the global scope contains JavaScript built-ins and nothing from PHP |
| Boundary | Only `registerModule`d functions are reachable; values cross as plain data ([page 7](07-host-boundary.md)) |
| Import | Only `.ts` files whose real path is inside the `Engine` root |
| `fetch` | Off by default; only allow-listed origins; private and internal addresses refused |

## Limits in action

```php
$engine->runSource('while (true) {}');
// LimitError: execution step limit exceeded at <src>:1

$engine->runSource('const f = () => f(); f()');
// RangeError: Maximum call stack size exceeded
```

An infinite loop, runaway recursion, a string doubled until it is enormous, or data nested thousands of levels deep ends with an error, not a crashed worker. The nesting limit is not cosmetic: PHP frees nested arrays recursively in C, and a structure deep enough overflows the C stack and kills the process with a segfault, so `Box` counts the depth when a value is stored (`Box::put`) and refuses the 129th level.

The limits are deliberately uniform and modest ("practical range only"): they protect the host without slowing normal code.

## Import and file scope

```
import './util'      → candidates: …/util, …/util.ts, …/util/index.ts
                        realpath() → must start with "<root>/" and end with ".ts"
import '../../etc/passwd'   → resolves outside the root → "Cannot find module"
```

The check is made on the **resolved** path, so `..` segments and symlinks pointing out of the root are refused.

## `fetch`

`fetch` exists in the global scope but can call nothing until the application allows it:

```php
$engine->allowFetch(['https://api.example.com'], ['timeout' => 5000, 'maxBytes' => 1 << 20]);
```

- Only listed origins (scheme + host + port); `'*'` means "any public address".
- Addresses are resolved and checked **after** DNS, and refused when private or internal: loopback, link-local, RFC 1918, CGNAT, and IPv4 addresses hidden inside IPv6 forms (IPv4-mapped, 6to4, NAT64, Teredo).
- Request count, concurrency, body size and time are capped.

## HTML output

`html` tagged templates escape every interpolated value. A "safe HTML" value can be created only by PHP-side code and cannot be forged from TypeScript, because the tag checks that the literal parts of the template come straight from the script source (`TemplateStringsNode::isSite`). See [page 9](09-web-and-db.md).

## What is not protected

- **Type safety.** Types are skipped; they are not a security boundary.
- **Anything you register.** A `NativeFunction` you write runs with full PHP privileges. Register narrow, validated functions, not "run this string".
- **Memory is limited by counts, not bytes**, so choose `memory_limit` and time limits for your PHP environment as usual.
- **Side channels, timing.** Not addressed.

The safety tests live in `tests/safety.php`; see [Tests](10-tests.md).
