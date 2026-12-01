<?php
// 適合テストを端末で実行する: php tests/conformance/cli.php [-v]
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/Conformance.php';

$r = NodePHP\Tests\Conformance::runAll();
foreach ($r['cats'] as $cat => $c) {
    printf("%3d / %3d  %s\n", $c['pass'], $c['total'], $cat);
}
if (in_array('-v', $argv, true)) {
    foreach ($r['items'] as $it) {
        if (!$it['pass']) {
            echo "\n不合格 [{$it['cat']}] {$it['name']}\n  node: ", str_replace("\n", ' ⏎ ', trim((string)($it['expected'] ?? '(Node.js でも失敗)'))), "\n  php : ", str_replace("\n", ' ⏎ ', trim($it['actual'])), "\n";
        }
    }
}
printf("\n合格 %d / %d (%.1f%%)  %d ms\n", $r['pass'], $r['total'], $r['total'] ? $r['pass'] * 100 / $r['total'] : 0, $r['ms']);
