<?php
// 安全性の試験: 上限・ファイルの範囲・未対応構文が、想定した形で止まるか確かめる。
//   php tests/safety.php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../nodephp.php';

use LogicPHP\LogicChain\JsThrow;
use LogicPHP\LogicChain\LimitError;
use LogicPHP\LogicChain\Rt;

$root = __DIR__ . '/cases';
$pass = 0;
$fail = 0;

/** $src を実行し、結果の種類を 'ok' / 'syntax' / 'throw:<text>' / 'limit' / 'php:<class>' で返す。 */
function outcome(string $root, string $src, ?callable $setup = null): string
{
    $engine = new NodePHP\Engine($root);
    $engine->setConsole(static function (string $level, string $text): void {
    });
    if ($setup !== null) {
        $setup($engine);
    }
    try {
        // root の中のファイルとして実行する(相対 import の基準にするため)
        $ast = NodePHP\Parser::parse($src, $root . '/__inline__.ts');
        LogicPHP\LogicChain\Builder::build($ast)->run(new LogicPHP\LogicChain\Env(Rt::$global));
        Rt::runLoop();
        return 'ok';
    } catch (NodePHP\SyntaxError $e) {
        return 'syntax';
    } catch (JsThrow $e) {
        return 'throw:' . Rt::describeThrow($e);
    } catch (LimitError $e) {
        return 'limit';
    } catch (\Throwable $e) {
        return 'php:' . get_class($e) . ':' . $e->getMessage();
    }
}

$check = function (string $name, string $got, string $wantPrefix) use (&$pass, &$fail): void {
    if (str_starts_with($got, $wantPrefix)) {
        $pass++;
        echo "ok    {$name}\n";
    } else {
        $fail++;
        echo "FAIL  {$name}\n   want: {$wantPrefix}\n   got : {$got}\n";
    }
};

// ---- 実行の上限
Rt::$maxSteps = 200000;
$small = static function (): void {
    Rt::$maxSteps = 200000;
};
$check('無限ループ while(true)', outcome($root, 'while (true) {}', $small), 'limit');
$check('無限ループ for(;;)', outcome($root, 'for (;;) {}', $small), 'limit');
$check('無限ループは try/catch で握りつぶせない', outcome($root, 'try { while (true) {} } catch (e) {} finally {}', $small), 'limit');
$check('終わらない再帰は RangeError', outcome($root, 'function f(): number { return f() } f()'), 'throw:RangeError');
$check('相互再帰のあとも実行できる', outcome($root, 'function f(): number { return f() } try { f() } catch {} const x = [1].map(v => v)'), 'ok');
$check('巨大な配列', outcome($root, 'const a = []; a[5000000] = 1'), 'limit');
$check('巨大な配列 new Array', outcome($root, 'new Array(1e9)'), 'throw:RangeError');
$check('巨大な文字列 repeat', outcome($root, '"x".repeat(1e9)'), 'limit');
$check('巨大な文字列 連結', outcome($root, 'let s = "x".repeat(1e6); for (let i = 0; i < 100; i++) s += s'), 'limit');
$check('巨大な padStart', outcome($root, '"x".padStart(1e12)'), 'limit');
$check('配列を増やし続ける', outcome($root, 'const a = [1]; while (true) a.push(...a)'), 'limit');
$check('コールバックでの無限ループ', outcome($root, '[1].forEach(() => { while (true) {} })', $small), 'limit');
$check('正規表現の暴走は例外', outcome($root, '/^(a+)+$/.test("a".repeat(40) + "b")'), 'throw:Error');

// ---- 構文解析の上限
$check('深すぎる入れ子(括弧)', outcome($root, str_repeat('(', 5000) . '1' . str_repeat(')', 5000)), 'syntax');
$check('深すぎる入れ子(配列)', outcome($root, 'const a = ' . str_repeat('[', 5000) . str_repeat(']', 5000)), 'syntax');
$check('深すぎる入れ子(ブロック)', outcome($root, str_repeat('{', 5000) . str_repeat('}', 5000)), 'syntax');
$check('深すぎる入れ子(単項)', outcome($root, 'const a = ' . str_repeat('!', 5000) . '1'), 'syntax');
$check('深すぎる入れ子(テンプレート)', outcome($root, str_repeat('`${', 100) . '1' . str_repeat('}`', 100)), 'syntax');
$check('大きすぎるソース', outcome($root, str_repeat('let a = 1;', 200000)), 'syntax');
$check('閉じていない文字列', outcome($root, 'const s = "abc'), 'syntax');
$check('閉じていないテンプレート', outcome($root, 'const s = `abc ${1'), 'syntax');

// ---- 未対応の構文は黙って通さない
foreach ([
    'var' => 'var x = 1',
    'decorator' => '@dec class A {}',
    'with' => 'with (Math) {}',
    'export *' => 'export * from "./lib/util.ts"',
] as $name => $src) {
    $check("未対応: {$name}", outcome($root, $src), 'syntax');
}

// ---- ファイルの範囲(root の外は読めない)
$check('root 内の import', outcome($root, 'import { PI2 } from "./lib/util.ts"'), 'ok');
$check('root の外へ ../', outcome($root, 'import x from "../run.php"'), 'throw:Error: Cannot find module');
$check('root の外の .ts へ ../', outcome($root . '/lib', 'import x from "../01_arith.ts"'), 'throw:Error: Cannot find module');
$check('絶対パス', outcome($root, 'import x from "/etc/passwd"'), 'throw:Error: Cannot find module');
$check('.ts 以外のファイル', outcome($root, 'import x from "./../run.php"'), 'throw:Error: Cannot find module');
$check('NUL バイト', outcome($root, 'import x from "./lib/util.ts\0.php"'), 'throw:Error: Cannot find module');
$check('未登録のモジュール名', outcome($root, 'import fs from "fs"'), 'throw:Error: Cannot find module');
$check('登録したモジュールは使える', outcome($root, 'import { v } from "host"; if (v !== 7) throw new Error("bad")', static function (NodePHP\Engine $e): void {
    $e->registerModule('host', ['v' => 7]);
}), 'ok');

// ---- PHP 側の関数・クラスへ届かない
foreach ([
    'PHP 関数は見えない' => 'phpinfo()',
    'system は見えない' => 'system("id")',
    'file_get_contents は見えない' => 'file_get_contents("/etc/passwd")',
    'eval は無い' => 'eval("1")',
    'Function コンストラクタは無い' => 'new Function("return 1")()',
    'require は無い' => 'require("fs")',
    'process は無い' => 'process.env',
    'globalThis から process は見えない' => 'globalThis.process.env',
    'globalThis から PHP 関数は見えない' => '(globalThis as any).phpinfo()',
    'PHP クラスは new できない' => 'new SplFileObject("/etc/passwd")',
    '名前空間つきクラス名も不可' => 'new (("\\\\SplFileObject") as any)("/etc/passwd")',
] as $name => $src) {
    $check($name, outcome($root, $src), 'throw:');
}
$check('constructor.constructor で Function に届かない', outcome($root, 'const c = ({} as any).constructor.constructor; if (c !== undefined) throw new Error("leak")'), 'ok');
$check('関数の constructor で Function に届かない', outcome($root, 'const c = ((() => 1) as any).constructor; if (c !== undefined) throw new Error("leak")'), 'ok');

// ---- 非同期とジェネレーターの上限
$check('終わらないマイクロタスク', outcome($root, 'const f = (): void => { Promise.resolve().then(f) }; f()', $small), 'limit');
$check('終わらない setInterval', outcome($root, 'setInterval(() => {}, 1)', $small), 'limit');
$check('終わらない async の再帰', outcome($root, 'async function f(): Promise<void> { await null; return f() } f()', $small), 'limit');
$check('無限ジェネレーターのスプレッド', outcome($root, 'function* g() { while (true) yield 1 } const a = [...g()]', $small), 'limit');
$check('決着待ちの Promise を作り続ける', outcome($root, 'const keep: any[] = []; for (let i = 0; i < 100000; i++) keep.push(new Promise(() => {}))'), 'limit');
// データの入れ子は 128 段まで。PHP は入れ子の破棄を C の再帰で行い、深すぎると(async の中なら 1 万数千段で)プロセスごと落ちるため。
$wrap = static fn(int $n): string => "let l: any = null; for (let i = 0; i < {$n}; i++) l = { next: l }";
$append = static fn(int $n): string => "const h: any = { next: null }; let t = h; for (let i = 1; i < {$n}; i++) { t.next = { next: null }; t = t.next }";
$check('入れ子 128 段は通る(外側に包む)', outcome($root, $wrap(128)), 'ok');
$check('入れ子 129 段は RangeError(外側に包む)', outcome($root, $wrap(129)), 'throw:RangeError: Maximum data nesting depth');
$check('入れ子 128 段は通る(末尾に足す)', outcome($root, $append(128)), 'ok');
$check('入れ子 129 段は RangeError(末尾に足す)', outcome($root, $append(129)), 'throw:RangeError');
$check('入れ子 129 段は RangeError(配列)', outcome($root, 'let a: any = []; for (let i = 1; i < 129; i++) a = [a]'), 'throw:RangeError');
$check('入れ子 1000 段も RangeError(末尾に足す)', outcome($root, $append(1000)), 'throw:RangeError: Maximum data nesting depth');
$check('入れ子 1000 段も RangeError(配列)', outcome($root, 'let a: any = []; for (let i = 1; i < 1000; i++) a = [a]'), 'throw:RangeError: Maximum data nesting depth');
$check('JSON.parse の 1000 段も RangeError', outcome($root, 'JSON.parse("[".repeat(1000) + "]".repeat(1000))'), 'throw:RangeError: Maximum data nesting depth');
$check('深さ 2 万の連結リストは RangeError', outcome($root, $wrap(20000)), 'throw:RangeError');
$check('async の中の深い入れ子も落ちずに RangeError', outcome($root, 'export {}; async function f() { ' . $wrap(20000) . ' } await f()'), 'throw:RangeError');
$check('作っておいた区間をつないでも止まる', outcome($root, 'const h: any = { next: null }; let t = h; for (let r = 0; r < 300; r++) { const s: any = { next: null }; let u = s; for (let i = 1; i < 100; i++) { u.next = { next: null }; u = u.next } t.next = s; t = u }'), 'throw:RangeError');
$check('つなぐと包むを交互にしても止まる', outcome($root, 'let top: any = { next: null }; let t = top; for (let r = 0; r < 300; r++) { const s: any = { next: null }; let u = s; for (let i = 1; i < 50; i++) { u.next = { next: null }; u = u.next } t.next = s; t = u; for (let i = 0; i < 50; i++) top = { next: top } }'), 'throw:RangeError');
$check('クラスのコンストラクタ引数でも止まる', outcome($root, 'class C { constructor(public next: any) {} } let c: any = null; for (let i = 0; i < 200; i++) c = new C(c)'), 'throw:RangeError');
$check('Map に入れても止まる', outcome($root, 'let m: any = new Map(); for (let i = 0; i < 200; i++) { const n = new Map(); n.set("x", m); m = n }'), 'throw:RangeError');
$check('関数呼び出し 128 段は通る', outcome($root, 'const f = (n: number): number => n <= 1 ? 1 : 1 + f(n - 1); f(128)'), 'ok');
$check('関数呼び出し 129 段は RangeError', outcome($root, 'const f = (n: number): number => n <= 1 ? 1 : 1 + f(n - 1); f(129)'), 'throw:RangeError: Maximum call stack size exceeded');
$check('関数呼び出し 1000 段も RangeError', outcome($root, 'const f = (n: number): number => n <= 1 ? 1 : 1 + f(n - 1); f(1000)'), 'throw:RangeError: Maximum call stack size exceeded');
$check('async の呼び出し 128 段は通る', outcome($root, 'export {}; async function g(n: number): Promise<number> { return n <= 1 ? 1 : 1 + await g(n - 1) } await g(128)'), 'ok');
$check('async の呼び出し 129 段は RangeError', outcome($root, 'export {}; async function g(n: number): Promise<number> { return n <= 1 ? 1 : 1 + await g(n - 1) } await g(129)'), 'throw:RangeError');
$check('コンストラクタの中の new 129 段は RangeError', outcome($root, 'class A { constructor(n: number) { if (n > 1) new A(n - 1) } } new A(129)'), 'throw:RangeError');
$check('JSON.parse は 128 段まで通る', outcome($root, 'JSON.parse("[".repeat(128) + "]".repeat(128))'), 'ok');
$check('JSON.parse の 129 段は RangeError', outcome($root, 'JSON.parse("[".repeat(129) + "]".repeat(129))'), 'throw:RangeError: Maximum data nesting depth');
$check('親への参照(循環)は深さに数えない', outcome($root, 'type N = { p: any, c: any[] }; const r: N = { p: null, c: [] }; function g(p: N, d: number) { for (let i = 0; i < 3; i++) { const c: N = { p: null, c: [] }; c.p = p; p.c.push(c); if (d < 6) g(c, d + 1) } } g(r, 0); const w: any = { k: [] }; for (let i = 0; i < 2000; i++) w.k.push({ up: w }); const s: any = {}; for (let i = 0; i < 300; i++) s.self = s'), 'ok');
$check('決着しない Promise の await', outcome($root, 'export {}; await new Promise(() => {})'), 'throw:Error: await');
$check('タイマーの登録しすぎ', outcome($root, 'for (let i = 0; i < 20000; i++) setTimeout(() => {}, 1)'), 'limit');
$check('受け取られない reject は表に出る', outcome($root, 'Promise.reject(new Error("lost"))'), 'throw:Error: lost');
$check('async 内の例外は握りつぶされない', outcome($root, 'async function f() { throw new TypeError("in async") } f()'), 'throw:TypeError: in async');
$check('動的 import も root の外は読めない', outcome($root, 'export {}; await import("../run.php")'), 'throw:Error: Cannot find module');
$check('動的 import で未登録の名前', outcome($root, 'export {}; await import("fs")'), 'throw:Error: Cannot find module');
$check('__proto__ は普通のキー', outcome($root, 'const o: any = {}; o.__proto__ = { x: 1 }; if (o.x !== undefined) throw new Error("proto")'), 'ok');
$check('組み込みメソッドの this 取り違えは TypeError', outcome($root, 'const g = new Map().get; g(1)'), 'throw:TypeError');
$check('プロトタイプの鎖 10 万段は RangeError', outcome($root, 'let o: any = {}; for (let i = 0; i < 100000; i++) o = Object.create(o)'), 'throw:RangeError');
$check('プロトタイプの循環は TypeError', outcome($root, 'const a: any = {}; Object.setPrototypeOf(a, Object.create(a))'), 'throw:TypeError');
$check('Proxy の入れ子 20 万段は落ちずに RangeError', outcome($root, 'let p: any = {}; for (let i = 0; i < 200000; i++) p = new Proxy(p, {})'), 'throw:RangeError');
$check('自分を読む get の罠は RangeError', outcome($root, 'const p: any = new Proxy({}, { get(t, k) { return p[k] } }); p.x'), 'throw:RangeError');
$check('取り消した Proxy は TypeError', outcome($root, 'const r = Proxy.revocable({}, {}); r.revoke(); (r.proxy as any).x'), 'throw:TypeError');
$check('巨大な型付き配列', outcome($root, 'new Uint8Array(1e9)'), 'limit');

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
