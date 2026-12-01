<?php
// コマンドラインから TS ファイルを 1 本実行する: php bin/run.php path/to/file.ts
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../nodephp.php';

use LogicPHP\LogicChain\JsThrow;
use LogicPHP\LogicChain\Rt;

$file = $argv[1] ?? '';
if ($file === '' || !is_file($file)) {
    fwrite(STDERR, "usage: php run.php file.ts\n");
    exit(2);
}
try {
    $engine = new NodePHP\Engine(dirname(realpath($file)));
    $engine->run($file);
} catch (NodePHP\SyntaxError $e) {
    fwrite(STDERR, 'SyntaxError: ' . $e->getMessage() . "\n");
    exit(1);
} catch (JsThrow $e) {
    fwrite(STDERR, 'Uncaught ' . Rt::describeThrow($e) . "\n");
    exit(1);
}
