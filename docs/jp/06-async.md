# 6. 非同期: `await`・Promise・イベントループ

[← 評価](05-evaluation.md) · [目次](README.md) · 次: [ホストとの境界](07-host-boundary.md)

ソース: [`logicchain/Async.php`](../../logicchain/Async.php)、[`logicchain/Rt.php`](../../logicchain/Rt.php) の `Rt::runLoop()`

`await` には、関数が **途中で止まり、後で、ローカル変数も木の中の位置もそのままで再開する** ことが必要です。木を歩くインタープリターは、その状態を PHP の呼び出しスタックに持っているので、止めるとは PHP のスタックの一部を止めることです。PHP 8.1 の **Fiber** がちょうどそれをするので、NodePHP は PHP 8.1 を必要とします。

## 例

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

Node.js と一致する実際の出力:

```
A
B
C
```

`main()` を先に呼んだのに `B` が `C` より先に出るのは、`await` が呼び出し元に制御を返すからです。

## 部品

| 部品 | 実装 |
|---|---|
| async 関数の呼び出し | `Async::invoke` が、本体が `Rt::callBody(...)` の `\Fiber` と、返すための未決の `Promise` を作る |
| `await x` | `AwaitNode::eval` → `Async::await($x)` → `\Fiber::suspend(['await', $promise])` |
| Promise | ネイティブクラス `Promise` の `JsObject`。`->in = [状態, 値, 待ち手, ...]`、状態は 0 未決 / 1 成功 / 2 失敗 |
| マイクロタスクの待ち行列 | `Rt::$micro`: PHP のクロージャの並び |
| タイマー | `Rt::$timers`。**仮想の時計**(`Rt::$clock`)を使うので、`setTimeout(f, 10)` は実際には眠らない |
| イベントループ | `Rt::runLoop()` |

## 例の追跡

```
(1) main()                          CallNode → Rt::callJs → kind=1 (async) → Async::invoke
        fb = new Fiber(callBody(main));  p = 未決の Promise
        drive(fb, p): fb->start()
(2)       Fiber の中:  console.log('A')                            ── A を表示
          sleep(10)  → new Promise(executor) → setTimeout(r, 10)    Rt::$timers = [ {due 10, fn r} ]
                                                                   未決の Promise q を返す
          await q   → AwaitNode → Async::await(q)
                        Fiber::getCurrent() !== null  → Fiber::suspend(['await', q])
(3)     drive() に戻る: Fiber は終わっておらず、['await', q] を返して止まっている
          subscribe(q, 成功時 = Fiber を再開, 失敗時 = Fiber に例外を投げる)
          return — main() は、まだ未決の Promise p を呼び出し元に返す
(4) console.log('B')                                               ── B を表示
(5) スクリプトの終わり → Engine::run → Rt::runLoop()
        マイクロタスク: なし
        タイマー:       due 10 → clock = 10 (実際には待たない) → r を呼ぶ → q が決着
          q の決着が「q の待ち手を動かす」マイクロタスクを積む
        マイクロタスク: 成功時の処理 → drive(fb, p, mode 1, value) → fb->resume(value)
(6)       再び Fiber の中:  Fiber::suspend が戻り、console.log('C')   ── C を表示
          main の本体が終わる → fb は終了 → resolve(p, 戻り値)
        マイクロタスクもタイマーもない → ループ終了
```

止まっている間(3 と 4 の間)のデータ:

```
Fiber fb         停止中。PHP のスタックフレームを抱えている: callBody(main) → BlockNode::run → ExprStmt → AwaitNode::eval
Env of main      ['this' => undefined]          (停止中のフレームが生かしている)
Promise q        in = [0 未決, undef, [待ち手 → fb を再開], ...]
Promise p        in = [0 未決, ...]             (main() の呼び出し元に返した)
Rt::$timers      [ [due 10, seq 1, fn r, args [], interval null] ]
```

コピーも直列化もしていません。止まった関数は、停止した PHP の呼び出しスタックそのものです。

## なぜ Node.js と順序が同じか

JavaScript は順序を、「タスクのたびに空にするマイクロタスクの待ち行列と、別のタスクとしてのタイマー」で定めています。`Rt::runLoop()` は同じことをします。

1. マイクロタスクを **すべて** 空にする(空にしている間に積まれたものも)。
2. 呼び出し側が待っている Promise が決着していれば戻る。
3. 本物の入出力(`fetch`)に進む機会を与える。
4. そうでなければ **いちばん早いタイマー**(同時刻なら作った順)を取り、仮想時計を進めて実行し、1 に戻る。

`Promise.all`・`race`・`allSettled`・`any`、`.then` の連鎖、非同期イテレーター、`for await` は、同じ 2 つのもの(Promise の状態機械と Fiber の切り替え)でできています。こうした組み合わせの順序を、適合テストが本物の Node.js の出力と照らして確かめています。

## 最上位の `await` と `Engine::call`

Fiber の外(モジュールの最上位や、`$engine->call(...)` で呼ぶ PHP 側)には止める相手がいません。そこでの `Async::await` は、Promise が決着するまで **自分でループを回します**。

```php
Rt::runLoop($p);          // $p が決着したらすぐ戻る
```

そのため、ふつうの同期的な PHP から `$engine->call($exports['handler'], $args)` を呼ぶと、非同期の連鎖を全部走らせて最終的な値を返します。

## ジェネレーター

`function*` は同じ仕組みで、止め方だけが違います。`yield` が `Fiber::suspend(['yield', value])` をし、`gen.next()` が Fiber を再開します。非同期ジェネレーターは両方の止め方を合わせます。

## 本物の入出力: `fetch`

`fetch` は `Rt::$io` に `IoSource` を登録します。マイクロタスクの待ち行列が空になると、ループは各ソースに忙しいか尋ね、何かが終わるまで待たせます(`curl_multi_select`)。`Promise.all([fetch(a), fetch(b)])` が、シングルスレッドのまま 2 つの要求を本当に並列に走らせられるのはこのためです。[Web と DB の部品](09-web-and-db.md)を参照してください。

## 上限

- 未決の Promise は最大 50,000(`Rt::MAX_PENDING`)。
- 処理されなかった失敗は、Node.js と同じく、ループの最後にエラーとして出る。
- 呼び出しの深さは Fiber ごとに数えるので、`await` をまたぐ深い再帰も 128 で止まる。
