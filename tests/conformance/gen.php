<?php
// 正解の作成: items.txt の各項目を開発機の Node.js で実行し、出力を expected.json に保存する。
//   php tests/conformance/gen.php
// 項目を足したり直したりしたら実行し直す。本番サーバーでは使わない(Node.js が要る)。
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/Conformance.php';
date_default_timezone_set('Asia/Tokyo');

use NodePHP\Tests\Conformance;

$dir = Conformance::baseDir();
$expected = [];
$bad = 0;
foreach (Conformance::items() as $i => $it) {
    $tmp = "{$dir}/__conformance_{$i}.ts";
    file_put_contents($tmp, Conformance::PRELUDE . $it['code'] . "\n");
    // exec() は行末の空白を落とすので、出力をそのまま受け取れる方法で実行する
    $proc = proc_open('TZ=Asia/Tokyo timeout 20 node --experimental-transform-types --no-warnings ' . escapeshellarg($tmp), [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $raw = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($proc);
    unlink($tmp);
    if ($status !== 0) {
        // Node.js でも動かない項目は、正解が無いので不合格として数える
        $bad++;
        echo "Node.js で失敗: [{$it['cat']}] {$it['name']}\n";
        continue;
    }
    $expected[md5($it['code'])] = (string)$raw;
}
file_put_contents(__DIR__ . '/expected.json', json_encode(
    ['generated' => date('Y-m-d H:i'), 'node' => trim((string)shell_exec('node --version')), 'expected' => $expected],
    JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT,
));
echo count($expected), " 件の正解を保存しました(Node.js で失敗: {$bad} 件)\n";
