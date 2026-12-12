# 6. Async: `await`, Promises and the event loop

[← Evaluation](05-evaluation.md) · [Index](README.md) · Next: [Host boundary](07-host-boundary.md)

Source: [`logicchain/Async.php`](../logicchain/Async.php), `Rt::runLoop()` in [`logicchain/Rt.php`](../logicchain/Rt.php)

`await` needs a function to **pause in the middle and resume later**, with its local variables and its position in the tree intact. A tree-walking interpreter keeps that state on the PHP call stack, so pausing means pausing a piece of the PHP stack. PHP 8.1's **Fibers** do exactly that, which is why NodePHP requires PHP 8.1.

## The running example

```ts
const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms))
async function main() {
  console.log('A')
  await sleep(10)
  console.log('C')
}
main()
console.log('B')
```

Real output, matching Node.js:

```
A
B
C
```

`B` prints before `C` even though `main()` was called first, because `await` yields control back to the caller.

## What each piece is

| Piece | Implementation |
|---|---|
| async function call | `Async::invoke` creates a `\Fiber` whose body is `Rt::callBody(...)`, and a pending `Promise` to return |
| `await x` | `AwaitNode::eval` → `Async::await($x)` → `\Fiber::suspend(['await', $promise])` |
| Promise | a `JsObject` of the native class `Promise`; `->in = [state, value, waiters, ...]`, state 0 pending / 1 fulfilled / 2 rejected |
| microtask queue | `Rt::$micro`: a list of PHP closures |
| timers | `Rt::$timers`, with a **virtual clock** (`Rt::$clock`): `setTimeout(f, 10)` does not really sleep |
| event loop | `Rt::runLoop()` |

## Trace of the example

```
(1) main()                          CallNode → Rt::callJs → kind=1 (async) → Async::invoke
        fb = new Fiber(callBody(main));  p = pending Promise
        drive(fb, p): fb->start()
(2)       inside the Fiber:  console.log('A')                      ── prints A
          sleep(10)  → new Promise(executor) → setTimeout(r, 10)    Rt::$timers = [ {due 10, fn r} ]
                                                                   returns pending Promise q
          await q   → AwaitNode → Async::await(q)
                        Fiber::getCurrent() !== null  → Fiber::suspend(['await', q])
(3)     back in drive(): the fiber is not terminated, it yielded ['await', q]
          subscribe(q, onFulfilled = resume fiber, onRejected = throw into fiber)
          return — and main() returns the still-pending Promise p to its caller
(4) console.log('B')                                               ── prints B
(5) end of the script → Engine::run → Rt::runLoop()
        microtasks: none
        timers:     due 10  → clock = 10 (no real waiting) → call r → resolves q
          resolving q queues a microtask: "run q's waiters"
        microtasks: onFulfilled → drive(fb, p, mode 1, value) → fb->resume(value)
(6)       inside the Fiber again:  Fiber::suspend returns,  console.log('C')   ── prints C
          main's body finishes → fb is terminated → resolve(p, return value)
        no microtasks, no timers → loop ends
```

Data at the pause (between steps 3 and 4):

```
Fiber fb         suspended, holding PHP stack frames of: callBody(main) → BlockNode::run → ExprStmt → AwaitNode::eval
Env of main      ['this' => undefined]          (kept alive by the suspended frames)
Promise q        in = [0 pending, undef, [waiter → resume fb], ...]
Promise p        in = [0 pending, ...]          (returned to the caller of main())
Rt::$timers      [ [due 10, seq 1, fn r, args [], interval null] ]
```

Nothing is copied or serialized: the paused function *is* a suspended PHP call stack.

## Why the order matches Node.js

JavaScript defines the order in terms of a microtask queue drained after each task, with timers as separate tasks. `Rt::runLoop()` does the same:

1. Drain **all** microtasks (including ones queued while draining).
2. If a promise the caller is waiting for has settled, return.
3. Give real I/O sources (`fetch`) a chance to progress.
4. Otherwise take the **earliest timer** (ties broken by creation order), advance the virtual clock, run it, and go back to 1.

`Promise.all`, `race`, `allSettled`, `any`, `.then` chains, `async` iterators and `for await` are built from the same two things (a Promise state machine and the Fiber switch). The conformance suite checks the order of many such combinations against real Node.js output.

## Top-level `await` and `Engine::call`

Outside any Fiber (module top level, or a PHP caller using `$engine->call(...)`) there is nothing to suspend. `Async::await` then **runs the loop itself** until the promise settles:

```php
Rt::runLoop($p);          // returns as soon as $p is settled
```

So `$engine->call($exports['handler'], $args)` from ordinary synchronous PHP runs the whole asynchronous chain and returns the final value.

## Generators

`function*` uses the same machinery with a different suspend: `yield` does `Fiber::suspend(['yield', value])` and `gen.next()` resumes the Fiber. Async generators combine both kinds of suspend.

## Real I/O: `fetch`

`fetch` registers an `IoSource` in `Rt::$io`. When the microtask queue is empty, the loop asks each source whether it is busy and lets it wait (`curl_multi_select`) until something completes. This is why `Promise.all([fetch(a), fetch(b)])` really runs the two requests in parallel while still being single-threaded. See [Web and DB pieces](09-web-and-db.md).

## Limits

- At most 50,000 pending Promises (`Rt::MAX_PENDING`).
- Unhandled rejections surface as an error at the end of the loop, like Node.js.
- Call depth is tracked per Fiber, so deep recursion across `await`s still stops at 128.
