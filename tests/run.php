<?php
// 差分テスト: 同じ .ts を Node.js と nodephp の両方で実行し、標準出力が一致するか確かめる。
//   php tests/run.php [絞り込み文字列]
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$filter = $argv[1] ?? '';
$files = glob(__DIR__ . '/cases/*.ts');
sort($files);
$pass = 0;
$fail = 0;
foreach ($files as $f) {
    $name = basename($f);
    if ($filter !== '' && !str_contains($name, $filter)) {
        continue;
    }
    $arg = escapeshellarg($f);
    $node = shell_exec("node --experimental-transform-types --no-warnings {$arg} 2>&1") ?? '';
    $t = microtime(true);
    $php = shell_exec('php ' . escapeshellarg(__DIR__ . '/../bin/run.php') . " {$arg} 2>&1") ?? '';
    $ms = (int)((microtime(true) - $t) * 1000);
    if ($node === $php) {
        $pass++;
        echo "ok    {$name} ({$ms}ms)\n";
        continue;
    }
    $fail++;
    echo "FAIL  {$name}\n";
    $a = explode("\n", $node);
    $b = explode("\n", $php);
    $shown = 0;
    for ($i = 0, $n = max(count($a), count($b)); $i < $n && $shown < 8; $i++) {
        if (($a[$i] ?? null) !== ($b[$i] ?? null)) {
            echo '   line ', $i + 1, "\n     node: ", $a[$i] ?? '<none>', "\n     php : ", $b[$i] ?? '<none>', "\n";
            $shown++;
        }
    }
}
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
