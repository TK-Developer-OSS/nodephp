<?php
// DB ドライバのテスト: tests/db/*.ts を 1 本ずつ、新しい一時ディレクトリと、db push した空の sqlite で実行する。
//   php tests/db.php [絞り込み文字列]
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$filter = $argv[1] ?? '';
$src = __DIR__ . '/db';
$files = glob($src . '/*.ts');
sort($files);
$pass = 0;
$fail = 0;
foreach ($files as $f) {
    $name = basename($f);
    if ($name === 'check.ts' || ($filter !== '' && !str_contains($name, $filter))) {
        continue;
    }
    $dir = sys_get_temp_dir() . '/nodephp-db-' . bin2hex(random_bytes(6));
    mkdir($dir);
    foreach (glob($src . '/*') as $x) {
        copy($x, $dir . '/' . basename($x));
    }
    $schema = file_get_contents($dir . '/schema.nodephp');
    file_put_contents($dir . '/schema.nodephp', str_replace('file:./dev.sqlite', 'file:./test.sqlite', $schema));
    $push = shell_exec('php ' . escapeshellarg(__DIR__ . '/../bin/db.php') . ' push --create --schema ' . escapeshellarg($dir . '/schema.nodephp') . ' 2>&1') ?? '';
    $t = microtime(true);
    $out = shell_exec('cd ' . escapeshellarg($dir) . ' && php ' . escapeshellarg(__DIR__ . '/../bin/run.php') . ' ' . escapeshellarg($name) . ' 2>&1') ?? '';
    $ms = (int)((microtime(true) - $t) * 1000);
    $ok = preg_match('/^-- (\d+) \/ (\d+)$/m', $out, $m) && $m[1] === $m[2] && !str_contains($out, "\nNG ");
    if ($ok) {
        $pass++;
        echo "ok    {$name} ({$m[1]} checks, {$ms}ms)\n";
    } else {
        $fail++;
        echo "FAIL  {$name}\n";
        foreach (explode("\n", $out) as $line) {
            if (!str_starts_with($line, 'ok  ')) {
                echo '      ', $line, "\n";
            }
        }
        if (!str_contains($push, 'applied')) {
            echo "      (db push) {$push}\n";
        }
    }
    array_map('unlink', glob($dir . '/*'));
    rmdir($dir);
}
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
