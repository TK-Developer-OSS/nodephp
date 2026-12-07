<?php
// Web の部品のテスト: fetch(tests/web/fetch.ts)と、html・defer・region・流して出力(tests/web/page.ts)。
// テスト用のサーバーを php -S で立て(4 並列)、本物の通信で確かめる。
//   php tests/web.php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../nodephp.php';

use LogicPHP\LogicChain\JsArray;
use LogicPHP\LogicChain\JsThrow;
use LogicPHP\LogicChain\Rt;
use NodePHP\Web\Stream;

$port = 18000 + random_int(0, 999);
$base = "http://127.0.0.1:{$port}";
// テスト用のサーバーを 2 つ立てる(php -S の 1 つの作業プロセスが 2 本の接続を順番に処理することがあるため、
// 並列の順序を確かめる要求は別のサーバーへ送る)
$ports = [$port, $port + 1, $port + 2, $port + 3];
$bases = array_map(static fn($p) => "http://127.0.0.1:{$p}", $ports);
$base2 = $bases[1];
$servers = [];
foreach ($ports as $p) {
    $servers[] = proc_open(
        ['php', '-S', "127.0.0.1:{$p}", __DIR__ . '/web/server.php'],
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        ['PHP_CLI_SERVER_WORKERS' => '8', 'PATH' => getenv('PATH') ?: '/usr/bin:/bin'],
    );
}
register_shutdown_function(static function () use ($servers): void {
    foreach ($servers as $s) {
        proc_terminate($s);
    }
});
foreach ($ports as $p) {
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $p); $i++) {
        usleep(100000);
    }
}

$pass = 0;
$fail = 0;
$check = static function (string $name, bool $ok, mixed $detail = '') use (&$pass, &$fail): void {
    if ($ok) {
        $pass++;
        echo "ok  {$name}\n";
    } else {
        $fail++;
        echo "NG  {$name} :: " . (is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE)) . "\n";
    }
};

/** 新しい Engine で TS を読み、エクスポートを返す。 */
$load = static function (string $file, ?array $allow = null, array $opt = []): array {
    $e = new NodePHP\Engine(__DIR__ . '/web');
    if ($allow !== null) {
        $e->allowFetch($allow, $opt);
    }
    return [$e, $e->run(__DIR__ . '/web/' . $file)];
};

// ------------------------------------------------------------ fetch
$runTs = static function (string $fn, ?array $allow, array $opt = []) use ($load, $base, $bases, $check): float {
    [$e, $ex] = $load('fetch.ts', $allow, $opt);
    $t = microtime(true);
    try {
        $r = $e->call($ex[$fn], [$base, new JsArray($bases)]);
    } catch (JsThrow $t2) {
        $check("{$fn}: 例外なし", false, Rt::describeThrow($t2));
        return 0;
    }
    $ms = (microtime(true) - $t) * 1000;
    foreach ($r instanceof JsArray ? $r->a : [] as $line) {
        $check($fn . ': ' . substr($line, 4), str_starts_with($line, 'ok  '), substr($line, 4));
    }
    return $ms;
};

$runTs('denied', null);
$runTs('basic', [$base]);
$runTs('redirects', [$base]);
$runTs('limits', [$base, 'http://127.0.0.1:1'], ['maxBytes' => 1000]);
$runTs('anyHost', ['*']);
$ms = $runTs('parallel', $bases);
$check('parallel: 400ms × 4 本が 1 本分の時間で終わる(' . (int)$ms . 'ms)', $ms > 350 && $ms < 1000, (int)$ms);

// ------------------------------------------------------------ html・defer・region・Stream

/** ページを Stream で出力し、[書き出した塊の並び(時刻つき), エラー] を返す。 */
$render = static function (string $fn, array $args = [], ?string $region = null, ?string $nonce = null) use ($load, $base, $base2): array {
    [$e, $ex] = $load('page.ts', [$base, $base2]);
    $e->call($ex['setBase'], [$base, $base2]);
    $page = $e->call($ex[$fn], $args);
    $chunks = [];
    $errors = [];
    $t = microtime(true);
    $s = new Stream(
        static function (string $s) use (&$chunks, $t): void {
            $chunks[] = [(int)((microtime(true) - $t) * 1000), $s];
        },
        $nonce,
        static function (string $m) use (&$errors): void {
            $errors[] = $m;
        },
        '<span class="err">failed</span>',
    );
    $s->send($page, $region, false);
    return [$chunks, $errors];
};
$joined = static fn(array $chunks) => implode('', array_map(static fn($c) => $c[1], $chunks));

[$c] = $render('plain');
$check('defer なし: 1 回で出し、script を足さない', count($c) === 1 && $c[0][1] === '<p>&lt;b&gt;</p><i>1</i>2', $c);

[$c] = $render('streamed');
$out = $joined($c);
$check('骨組みに仮の表示(エスケープ済み)を置く', str_contains($c[0][1], '<np-slot id="np-d1" style="display:contents"><p>loading A</p></np-slot>') && str_contains($c[0][1], 'loading &lt;B&gt;'), $c[0][1]);
$check('骨組みは待たずに出る', $c[0][0] < 80, $c[0][0]);
$check('骨組み・B・A の 3 回に分けて出す', count($c) === 3, count($c));
$check('先に終わった B を先に出す', count($c) === 3 && str_contains($c[1][1], 'np-t-d2') && str_contains($c[1][1], 'B:slept b') && str_contains($c[2][1], 'A:slept a'), $c);
$check('A と B は並列(全体で 600ms 台)', end($c)[0] >= 550 && end($c)[0] < 900, end($c)[0]);
$check('差し替えは <template> と、直前の template を差し込む script', str_contains($out, '<template id="np-t-d1"><p>A:slept a</p></template><script>(function(){var t=document.currentScript.previousElementSibling;'), $out);
$check('差し替えの script に defer の番号を書かない(どの defer でも同じ文字列)', !preg_match('/__np\("d\d+"\)/', $out), $out);
$check('region が無ければ部分差し替えの処理は出さない', !str_contains($out, '__npClient'));

[$c] = $render('syncHeavy');
$check('defer の同期の部分が重くても骨組みは先に出る', count($c) === 2 && $c[0][0] < 100 && $c[1][0] >= 290, array_map(static fn($x) => $x[0], $c));

[$c, $err] = $render('nested');
$out = $joined($c);
$check('defer の中の defer も続けて出す', str_contains($out, '<section>outer <np-slot id="np-d4"') && str_contains($out, '<template id="np-t-d4"><em>inner</em></template>'), $out);
$check('失敗した defer はエラーの表示にする(理由は画面に出さない)', str_contains($out, '<template id="np-t-d2"><span class="err">failed</span></template>') && !str_contains($out, 'secret'), $out);
$check('失敗の理由はログへ', count($err) === 1 && str_contains($err[0], 'secret detail'), $err);
$check('Promise をそのまま埋め込むと後から流す', str_contains($out, '<template id="np-t-d3">slept p</template>'), $out);

[$c] = $render('listPage', [3], null, 'abcDEF123456');
$out = $joined($c);
$check('region は <np-region> で囲む', str_contains($out, '<np-region name="list" style="display:contents"><ul><li>page 3</li></ul>'), $out);
$check('最初の region の直後に部分差し替えの処理を 1 回だけ流す(.js の URL は無い)', substr_count($out, 'window.__npClient = true') === 1 && str_contains($out, '</np-region><script nonce="abcDEF123456">') && !preg_match('/src=["\'][^"\']*\.js/', $out), $out);
$check('nonce を差し替えの script にも付ける', str_contains($out, '</template><script nonce="abcDEF123456">(function(){'), $out);
// CSP のハッシュ: 差し込む script は 3 種類で、どれも cspHashes() の値と一致する(nonce なしでも CSP を通る)
$hashes = Stream::cspHashes();
$check('cspHashes は sha256 の値を 3 つ返す', count($hashes) === 3 && count(array_unique($hashes)) === 3 && !array_filter($hashes, static fn($h) => !preg_match("#^'sha256-[A-Za-z0-9+/]{43}='$#", $h)), $hashes);
$unknown = [];
$kinds = [];
foreach (['streamed', 'nested', 'listPage'] as $fn) {
    [$c] = $render($fn, $fn === 'listPage' ? [3] : []);
    preg_match_all('#<script[^>]*>(.*?)</script>#s', $joined($c), $m);
    foreach ($m[1] as $js) {
        $h = "'sha256-" . base64_encode(hash('sha256', $js, true)) . "'";
        $kinds[$h] = true;
        if (!in_array($h, $hashes, true)) {
            $unknown[] = substr($js, 0, 60);
        }
    }
}
$check('差し込む script はすべて cspHashes のどれかと一致する', $unknown === [] && count($kinds) === 3, [$unknown, count($kinds)]);
$check('ページ全体では region の外の defer も出す', str_contains($out, 'footer slept f'));

[$c] = $render('listPage', [4], 'list');
$out = $joined($c);
$check('部分の要求: region の中身だけを返す', str_starts_with($out, '<ul><li>page 4</li></ul><np-slot id="np-d1"') && !str_contains($out, 'header') && !str_contains($out, '<np-region'), $out);
$check('部分の要求: region の外の defer は走らせない', !str_contains($out, 'footer'), $out);
$check('部分の要求: defer の中身は区切りの印の後ろに続ける', (bool)preg_match('/<!--np:[0-9a-f]{24}:d1--><p>count slept c<\/p>$/', $out), $out);
$check('部分の要求: 差し替えの処理は出さない', !str_contains($out, '<script'), $out);

[$c] = $render('listPage', [1], 'nothing');
$check('部分の要求: 無い region ならページ全体', str_contains($joined($c), '<h1>header</h1>'));

foreach (['name' => 'must match', 'defer' => 'must be a function', 'string' => 'tagged template'] as $k => $msg) {
    [$e, $ex] = $load('page.ts', [$base]);
    try {
        $e->call($ex['bad'], [$k]);
        $check("不正な使い方を拒む({$k})", false, 'no error');
    } catch (JsThrow $t) {
        $check("不正な使い方を拒む({$k})", str_contains(Rt::describeThrow($t), $msg), Rt::describeThrow($t));
    }
}

// 安全な HTML の値は TS から作れない・書き換えられない
[$e] = $load('page.ts', [$base]);
$ex = $e->runSource(<<<'TS'
import { html } from 'nodephp:html'
const h = html`<p>${'x'}</p>` as any
let tampered = 'no'
try { h.in = 'evil'; h.parts = ['<script>']; tampered = JSON.stringify(Object.keys(h)) } catch (e) { tampered = 'threw' }
export const result = tampered
export const value = h
TS, 'tamper.ts');
$check('安全な HTML の値は書き換えられない', NodePHP\Web\Html::render($ex['value']) === '<p>x</p>', NodePHP\Web\Html::render($ex['value']));

// defer の最初の部分(await の前)で PHP の例外が出ても、その defer だけを失敗にする
[$e] = $load('page.ts', [$base]);
$e->registerModule('probe', ['boom' => new LogicPHP\LogicChain\NativeFunction('boom', static function (): never {
    throw new RuntimeException('php side');
})]);
$ex = $e->runSource(<<<'TS'
import { html, defer } from 'nodephp:html'
import { boom } from 'probe'
export const page = html`${defer(() => boom(), html`a`)}|${defer(async () => html`<b>ok</b>`, html`b`)}`
TS, 'boom.ts');
$chunks = [];
$errs = [];
(new Stream(static function (string $x) use (&$chunks): void { $chunks[] = $x; }, null, static function (string $m) use (&$errs): void { $errs[] = $m; }, '<i>failed</i>'))->send($ex['page'], null, false);
$out = implode('', $chunks);
$check('defer の中の PHP の例外は、その部分だけの失敗にする', str_contains($out, '<template id="np-t-d1"><i>failed</i></template>') && str_contains($out, '<template id="np-t-d2"><b>ok</b></template>') && count($errs) === 1 && str_contains($errs[0], 'php side'), [$out, $errs]);
$check('先読みの要求には印のヘッダーを付ける', str_contains(Stream::client(), "'X-NodePHP-Prefetch'"), '');

// 最後に回す(打ち切った通信がテスト用サーバーに残るため)
[$e, $ex] = $load('fetch.ts', $bases, ['maxRequests' => 2]);
try {
    $e->call($ex['parallel'], [$base, new JsArray($bases)]);
    $check('1 回の実行で呼べる回数の上限', false, 'no error');
} catch (JsThrow $t) {
    $check('1 回の実行で呼べる回数の上限', str_contains(Rt::describeThrow($t), 'too many requests'), Rt::describeThrow($t));
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
