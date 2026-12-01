<?php
// 適合テストの画面。sitepress/index.php から、検証用の設定(SITEPRESS_DEBUG=1)のときだけ呼ばれる。
declare(strict_types=1);

require_once __DIR__ . '/Conformance.php';

(static function (): void {
    $r = NodePHP\Tests\Conformance::runAll();
    $h = static fn(?string $s): string => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $pct = static fn(int $a, int $b): string => $b === 0 ? '0.0' : number_format($a * 100 / $b, 1);
    $total = $r['total'];
    $pass = $r['pass'];
    $fail = $total - $pass;
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
    ?>
<!doctype html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>NodePHP</title>
<style>
:root { --bg:#f6f7f9; --card:#fff; --ink:#1c2330; --sub:#5d6778; --line:#dfe3ea; --ok:#178a4c; --okbg:#e3f5ea; --ng:#c2362f; --ngbg:#fde8e6; --bar:#e6e9ef; --code:#f1f3f7; }
@media (prefers-color-scheme: dark) { :root { --bg:#12151b; --card:#1b2029; --ink:#e7ebf2; --sub:#9aa5b8; --line:#2c3442; --ok:#4cc38a; --okbg:#143524; --ng:#ff7b72; --ngbg:#3d1a1a; --bar:#2a313d; --code:#141820; } }
* { box-sizing: border-box; }
body { margin:0; background:var(--bg); color:var(--ink); font:15px/1.6 system-ui, "Hiragino Sans", "Noto Sans JP", sans-serif; }
main { max-width:1100px; margin:0 auto; padding:24px 16px 64px; }
h1 { font-size:28px; margin:0; letter-spacing:.02em; }
h2 { font-size:17px; margin:32px 0 12px; }
.lead { color:var(--sub); margin:4px 0 20px; }
.card { background:var(--card); border:1px solid var(--line); border-radius:12px; padding:20px; }
.score { display:flex; flex-wrap:wrap; align-items:center; gap:20px 36px; }
.big { font-size:64px; font-weight:700; line-height:1; font-variant-numeric:tabular-nums; }
.big small { font-size:24px; font-weight:600; color:var(--sub); }
.nums { display:flex; gap:28px; }
.nums div { font-size:13px; color:var(--sub); }
.nums b { display:block; font-size:24px; color:var(--ink); font-variant-numeric:tabular-nums; }
.nums .ok b { color:var(--ok); } .nums .ng b { color:var(--ng); }
.meter { height:14px; background:var(--bar); border-radius:7px; overflow:hidden; margin-top:18px; }
.meter i { display:block; height:100%; background:var(--ok); border-radius:7px; }
.cats { display:grid; grid-template-columns:repeat(auto-fill, minmax(300px, 1fr)); gap:10px 28px; }
.cat { display:grid; grid-template-columns:1fr auto; gap:2px 10px; align-items:baseline; color:inherit; text-decoration:none; }
.cat span { font-size:14px; } .cat em { font-style:normal; font-size:13px; color:var(--sub); font-variant-numeric:tabular-nums; }
.cat .meter { grid-column:1 / -1; height:8px; margin:0; }
.cat .full i { background:var(--ok); } .cat .part i { background:#d99a1c; } .cat .zero i { background:var(--ng); }
.tools { display:flex; flex-wrap:wrap; gap:8px; align-items:center; margin-bottom:12px; }
.tools label { border:1px solid var(--line); background:var(--card); border-radius:999px; padding:4px 14px; cursor:pointer; font-size:14px; }
.tools input { position:absolute; opacity:0; }
.tools input:checked + span { font-weight:700; }
.tools label:has(input:checked) { border-color:var(--ink); }
.tools label:has(input:focus-visible) { outline:2px solid var(--ok); }
table { width:100%; border-collapse:collapse; background:var(--card); border:1px solid var(--line); border-radius:12px; overflow:hidden; }
th, td { text-align:left; padding:8px 12px; border-top:1px solid var(--line); vertical-align:top; }
th { border-top:0; font-size:13px; color:var(--sub); font-weight:600; background:var(--code); }
td.n { color:var(--sub); font-variant-numeric:tabular-nums; width:3.5em; }
td.c { white-space:nowrap; color:var(--sub); font-size:14px; }
.badge { display:inline-block; min-width:4.2em; text-align:center; border-radius:6px; padding:1px 8px; font-size:13px; font-weight:700; }
.badge.ok { color:var(--ok); background:var(--okbg); } .badge.ng { color:var(--ng); background:var(--ngbg); }
details summary { cursor:pointer; list-style:none; }
details summary::-webkit-details-marker { display:none; }
details summary::after { content:"  ＋"; color:var(--sub); font-size:12px; }
details[open] summary::after { content:"  －"; }
pre { margin:8px 0 0; padding:10px 12px; background:var(--code); border-radius:8px; overflow-x:auto; font:13px/1.5 ui-monospace, "SFMono-Regular", Menlo, Consolas, monospace; white-space:pre-wrap; word-break:break-word; }
.io { display:grid; grid-template-columns:1fr 1fr; gap:10px; }
.io div { font-size:12px; color:var(--sub); min-width:0; }
@media (max-width:700px) { .io { grid-template-columns:1fr; } td.c { white-space:normal; } .big { font-size:48px; } }
.excl dl { margin:0; } .excl dt { font-weight:700; margin-top:12px; } .excl dt:first-child { margin-top:0; } .excl dd { margin:4px 0 0; color:var(--sub); }
code { font:13px ui-monospace, Menlo, Consolas, monospace; background:var(--code); padding:1px 5px; border-radius:4px; }
body:has(#f-ng:checked) tr.ok { display:none; }
body:has(#f-ok:checked) tr.ng { display:none; }
</style>
</head>
<body>
<main>
<h1>NodePHP</h1>
<p class="lead">TypeScript を PHP の中で実行したときの適合テスト。正解は Node.js <?= $h(trim((string)(json_decode((string)@file_get_contents(__DIR__ . '/expected.json'), true)['node'] ?? ''))) ?> の出力です。</p>

<div class="card">
  <div class="score">
    <div class="big"><?= $pct($pass, $total) ?><small>%</small></div>
    <div class="nums">
      <div>全項目<b><?= $total ?></b></div>
      <div class="ok">合格<b><?= $pass ?></b></div>
      <div class="ng">不合格<b><?= $fail ?></b></div>
    </div>
  </div>
  <div class="meter"><i style="width:<?= $pct($pass, $total) ?>%"></i></div>
  <p class="lead" style="margin:12px 0 0">実行時間 <?= $r['ms'] ?> ミリ秒 ／ 正解の作成 <?= $h($r['generated'] ?? '未作成') ?> ／ PHP <?= $h(PHP_VERSION) ?></p>
</div>

<h2>分類ごとの合格率</h2>
<div class="card cats">
<?php foreach ($r['cats'] as $cat => $c): $cls = $c['pass'] === $c['total'] ? 'full' : ($c['pass'] === 0 ? 'zero' : 'part'); ?>
  <a class="cat" href="#cat-<?= $h(md5($cat)) ?>">
    <span><?= $h($cat) ?></span><em><?= $c['pass'] ?> / <?= $c['total'] ?>(<?= $pct($c['pass'], $c['total']) ?>%)</em>
    <div class="meter <?= $cls ?>"><i style="width:<?= max(2, (float)$pct($c['pass'], $c['total'])) ?>%"></i></div>
  </a>
<?php endforeach; ?>
</div>

<h2>テスト項目</h2>
<div class="tools">
  <label><input type="radio" name="f" id="f-all" checked><span>すべて(<?= $total ?>)</span></label>
  <label><input type="radio" name="f" id="f-ng"><span>不合格だけ(<?= $fail ?>)</span></label>
  <label><input type="radio" name="f" id="f-ok"><span>合格だけ(<?= $pass ?>)</span></label>
</div>
<table>
<thead><tr><th>#</th><th>分類</th><th>項目(押すとコードと出力を表示)</th><th>結果</th></tr></thead>
<tbody>
<?php $seen = []; foreach ($r['items'] as $i => $it): $id = isset($seen[$it['cat']]) ? '' : ' id="cat-' . $h(md5($it['cat'])) . '"'; $seen[$it['cat']] = true; ?>
<tr class="<?= $it['pass'] ? 'ok' : 'ng' ?>"<?= $id ?>>
  <td class="n"><?= $i + 1 ?></td>
  <td class="c"><?= $h($it['cat']) ?></td>
  <td>
    <details>
      <summary><?= $h($it['name']) ?></summary>
      <pre><?= $h($it['code']) ?></pre>
      <div class="io">
        <div>Node.js(正解)<pre><?= $h($it['expected'] ?? '(正解が未作成)') ?></pre></div>
        <div>NodePHP<pre><?= $h($it['actual']) ?></pre></div>
      </div>
    </details>
  </td>
  <td><span class="badge <?= $it['pass'] ? 'ok' : 'ng' ?>"><?= $it['pass'] ? '合格' : '不合格' ?></span></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>

<h2>テストから除外しているもの</h2>
<div class="card excl">
  <dl>
    <dt><code>eval</code> と <code>new Function</code></dt>
    <dd>文字列をコードとして実行する機能は、安全のために意図して用意していません。Node.js では動くのが正解になり、比べると必ず不合格になるため、合格率の計算から除外しています。使えないことは安全性テスト(<code>tests/safety.php</code>)で確認しています。</dd>
    <dt>デコレーター</dt>
    <dd>正解を作る Node.js 側が、この実行方法ではデコレーターを動かせないため除外しています。NodePHP でも未対応です。</dd>
  </dl>
</div>
</main>
</body>
</html>
    <?php
})();
