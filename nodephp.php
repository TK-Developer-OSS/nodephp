<?php
declare(strict_types=1);

namespace NodePHP;

use LogicPHP\LogicChain\Builder;
use LogicPHP\LogicChain\Rt;

require_once __DIR__ . '/src/Lexer.php';
require_once __DIR__ . '/src/Parser.php';
require_once __DIR__ . '/logicchain/Values.php';
require_once __DIR__ . '/logicchain/BigNum.php';
require_once __DIR__ . '/logicchain/Rt.php';
require_once __DIR__ . '/logicchain/Nodes.php';
require_once __DIR__ . '/logicchain/Builder.php';
require_once __DIR__ . '/logicchain/Builtins.php';
require_once __DIR__ . '/logicchain/Async.php';
require_once __DIR__ . '/logicchain/Extras.php';
require_once __DIR__ . '/logicchain/Typed.php';
require_once __DIR__ . '/logicchain/Proxy.php';
require_once __DIR__ . '/src/Bridge.php';
require_once __DIR__ . '/db/Schema.php';
require_once __DIR__ . '/db/Client.php';
require_once __DIR__ . '/db/Push.php';
require_once __DIR__ . '/db/Native.php';
require_once __DIR__ . '/web/Html.php';
require_once __DIR__ . '/web/Fetch.php';
require_once __DIR__ . '/web/Stream.php';

/**
 * nodephp: TypeScript を PHP の中で配列(ロジックチェーン)に変換し、LogicChain で実行する。
 *
 * - 変換結果はメモリ上だけで扱う(一時ファイルを作らない)。APCu が使えればメモリにキャッシュする。
 * - PHP コードの生成・eval・exec は行わない。
 */
final class Engine
{
    private string $root;
    private Web\Fetch $fetch;

    /** @param string $root import を許すディレクトリ。この外のファイルは読めない。 */
    public function __construct(string $root)
    {
        $real = realpath($root);
        if ($real === false || !is_dir($real)) {
            throw new \InvalidArgumentException("root directory not found: {$root}");
        }
        $this->root = $real;
        ini_set('serialize_precision', '-1');
        Rt::reset();
        Rt::$root = $real;
        Rt::$parser = self::parseFile(...);
        // 組み込みのモジュール: DB ドライバ(nodephp:db)と、その別名(@prisma/client)
        Rt::$builtinFiles = [
            'nodephp:db' => __DIR__ . '/lib/db.ts',
            '@prisma/client' => __DIR__ . '/lib/prisma.ts',
        ];
        Rt::$internalModules = [
            'nodephp:db/native' => [static fn() => Db\Native::exports(), __DIR__ . '/lib/'],
        ];
        Db\Native::reset();
        // HTML の部品(nodephp:html)と fetch。fetch は allowFetch() で許可した相手だけ呼べる(既定は何も呼べない)
        Rt::$modules['nodephp:html'] = Web\Html::exports();
        $this->fetch = new Web\Fetch();
        Rt::$io = [$this->fetch];
        Rt::$global->v['fetch'] = $this->fetch->global();
    }

    /**
     * fetch で呼んでよい相手を許可する。
     * @param list<string> $origins 'https://api.example.com' のような origin の並び。'*' はどこでも(内部のアドレスを除く)。
     * @param array{timeout?:int,maxBytes?:int,maxConcurrent?:int,maxRequests?:int} $options 時間はミリ秒(既定 10000)
     */
    public function allowFetch(array $origins, array $options = []): void
    {
        $this->fetch->configure($origins, $options);
    }

    /** TS から `import { x } from '<name>'` で使える PHP 実装のモジュールを登録する。 */
    public function registerModule(string $name, array $exports): void
    {
        Rt::$modules[$name] = $exports;
    }

    /** console.log などの出力先を差し替える。function(string $level, string $text): void */
    public function setConsole(\Closure $sink): void
    {
        Rt::$out = $sink;
    }

    /**
     * root の中の TS ファイルを実行し、エクスポートの表を返す。
     * @return array<string,mixed>
     */
    public function run(string $file): array
    {
        $real = realpath($file);
        if ($real === false || !is_file($real) || !str_starts_with($real, $this->root . '/') || !str_ends_with($real, '.ts')) {
            throw new \InvalidArgumentException("script not found: {$file}");
        }
        $exports = Rt::loadFile($real);
        Rt::runLoop();
        return $exports;
    }

    /**
     * TS の関数を呼ぶ。async 関数なら、終わるまで待って結果を返す。
     */
    public function call(mixed $fn, array $args = []): mixed
    {
        $v = Rt::settleValue(Rt::call($fn, \LogicPHP\LogicChain\Undef::U, $args));
        Rt::runLoop();
        return $v;
    }

    /** ソース文字列を直接実行する(テスト用)。 */
    public function runSource(string $src, string $name = '<src>'): array
    {
        $exports = Builder::build(Parser::parse($src, $name))->run(new \LogicPHP\LogicChain\Env(Rt::$global));
        Rt::runLoop();
        return $exports;
    }

    /** ファイルを解析してロジックチェーン配列を返す。 */
    public static function parseFile(string $path): array
    {
        $stat = @stat($path);
        if ($stat === false) {
            throw new \RuntimeException("cannot read {$path}");
        }
        $cache = function_exists('apcu_enabled') && apcu_enabled();
        // 構文解析器を書き換えたら、古い解析結果を使わないようにキーを変える
        static $version = null;
        $version ??= (string)@filemtime(__DIR__ . '/src/Parser.php') . '.' . (string)@filemtime(__DIR__ . '/src/Lexer.php');
        $key = 'nodephp:' . $version . ':' . $path;
        if ($cache) {
            $hit = apcu_fetch($key, $ok);
            if ($ok && $hit['mtime'] === $stat['mtime'] && $hit['size'] === $stat['size']) {
                return $hit['ast'];
            }
        }
        $src = file_get_contents($path);
        if ($src === false) {
            throw new \RuntimeException("cannot read {$path}");
        }
        $ast = Parser::parse($src, $path);
        if ($cache) {
            apcu_store($key, ['mtime' => $stat['mtime'], 'size' => $stat['size'], 'ast' => $ast]);
        }
        return $ast;
    }
}
