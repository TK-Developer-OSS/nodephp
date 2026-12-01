<?php
// NodePHP の DB ドライバの CLI(Prisma の db push と同じ働き)。
//   php nodephp/bin/db.php push --schema path/to/schema.nodephp [--url file:./x.sqlite] [--create] [--dry-run]
//   --create   sqlite のファイルが無ければ空のファイルを作る(ドライバ本体はファイルを作らない)
//   --dry-run  実行する SQL を表示するだけ
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../nodephp.php';

use NodePHP\Db\Client;
use NodePHP\Db\DbError;
use NodePHP\Db\Push;
use NodePHP\Db\Schema;
use NodePHP\Db\SchemaError;

$cmd = $argv[1] ?? '';
$opt = ['schema' => null, 'url' => null, 'create' => false, 'dry-run' => false];
for ($i = 2; $i < $argc; $i++) {
    $a = $argv[$i];
    if ($a === '--create' || $a === '--dry-run') {
        $opt[substr($a, 2)] = true;
    } elseif (($a === '--schema' || $a === '--url') && isset($argv[$i + 1])) {
        $opt[substr($a, 2)] = $argv[++$i];
    } else {
        fwrite(STDERR, "unknown option: {$a}\n");
        exit(2);
    }
}
if ($cmd !== 'push' || $opt['schema'] === null) {
    fwrite(STDERR, "usage: php bin/db.php push --schema path/to/schema.nodephp [--url URL] [--create] [--dry-run]\n");
    exit(2);
}
try {
    $file = realpath($opt['schema']);
    if ($file === false) {
        throw new SchemaError("schema file not found: {$opt['schema']}");
    }
    $base = dirname($file);
    $schema = Schema::parseFile($file);
    $url = $opt['url'] ?? $schema->url ?? ($schema->urlEnv !== null ? (getenv($schema->urlEnv) ?: null) : null);
    if ($url === null) {
        throw new DbError('no database url (use --url or set url in the datasource)');
    }
    if ($opt['create'] && str_starts_with($url, 'file:')) {
        $path = explode('?', substr($url, 5), 2)[0];
        $path = $path !== '' && $path[0] === '/' ? $path : $base . '/' . $path;
        if (!is_file($path)) {
            if (!is_dir(dirname($path))) {
                throw new DbError('directory not found: ' . dirname($path));
            }
            touch($path);
            echo "created {$path}\n";
        }
    }
    $client = new Client(Client::connect($url, $base), $schema);
    $push = new Push($client);
    $sqls = $opt['dry-run'] ? $push->plan() : $push->apply();
    foreach ($sqls as $sql) {
        echo $sql, ";\n";
    }
    echo $sqls ? ($opt['dry-run'] ? '-- ' . count($sqls) . " statements (dry run)\n" : '-- applied ' . count($sqls) . " statements\n") : "-- the database is already in sync with the schema\n";
} catch (SchemaError | DbError | PDOException $e) {
    fwrite(STDERR, 'error: ' . $e->getMessage() . "\n");
    exit(1);
}
