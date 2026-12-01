<?php
declare(strict_types=1);

namespace NodePHP\Tests;

use LogicPHP\LogicChain\Builder;
use LogicPHP\LogicChain\Env;
use LogicPHP\LogicChain\JsThrow;
use LogicPHP\LogicChain\LimitError;
use LogicPHP\LogicChain\Rt;
use NodePHP\Engine;
use NodePHP\Parser;
use NodePHP\SyntaxError;

require_once __DIR__ . '/../../nodephp.php';

/**
 * 適合テスト: items.txt の各項目を nodephp で実行し、Node.js の出力(expected.json)と比べる。
 * 正解は gen.php が開発機の Node.js で作る。画面と CLI の両方がこのクラスを使う。
 */
final class Conformance
{
    /** 各項目の前に付ける出力用の関数。文字列はそのまま、他は JSON 形式で表示する。 */
    public const PRELUDE = 'const p = (...a: any[]) => console.log(a.map(x => typeof x === "string" ? x : typeof x === "number" || x === undefined ? String(x) : typeof x === "function" ? "[fn]" : JSON.stringify(x)).join(" "));' . "\n";

    /** @return list<array{cat:string,name:string,code:string}> */
    public static function items(): array
    {
        $out = [];
        foreach (file(__DIR__ . '/items.txt', FILE_IGNORE_NEW_LINES) as $line) {
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $parts = explode(' @@ ', $line, 3);
            if (count($parts) === 3) {
                $out[] = ['cat' => $parts[0], 'name' => $parts[1], 'code' => str_replace('<NL>', "\n", $parts[2])];
            }
        }
        return $out;
    }

    /** 項目が相対 import できるよう、tests/cases の中のファイルとして扱う。 */
    public static function baseDir(): string
    {
        return dirname(__DIR__) . '/cases';
    }

    /** 1 項目を nodephp で実行する。@return array{0:bool,1:string} [正常終了か, 出力] */
    public static function runOne(string $code): array
    {
        $buf = '';
        try {
            $engine = new Engine(self::baseDir());
            $engine->setConsole(static function (string $level, string $text) use (&$buf): void {
                $buf .= $text . "\n";
            });
            Rt::$maxSteps = 3000000;
            $ast = Parser::parse(self::PRELUDE . $code, self::baseDir() . '/__conformance__.ts');
            Builder::build($ast)->run(new Env(Rt::$global));
            Rt::runLoop();
            return [true, $buf];
        } catch (SyntaxError $e) {
            return [false, $buf . 'SyntaxError: ' . preg_replace('/^.*__conformance__\.ts:\d+: /', '', $e->getMessage())];
        } catch (JsThrow $e) {
            return [false, $buf . 'Uncaught ' . preg_replace('/ \(.*\)$/', '', Rt::describeThrow($e))];
        } catch (LimitError $e) {
            return [false, $buf . 'LimitError: ' . $e->getMessage()];
        } catch (\Throwable $e) {
            return [false, $buf . 'PHP ' . get_class($e) . ': ' . $e->getMessage()];
        }
    }

    /**
     * 全項目を実行する。
     * @return array{items:list<array>,pass:int,total:int,cats:array<string,array{pass:int,total:int}>,generated:?string,ms:int}
     */
    public static function runAll(): array
    {
        date_default_timezone_set('Asia/Tokyo');
        $expected = [];
        $generated = null;
        $file = __DIR__ . '/expected.json';
        if (is_file($file)) {
            $data = json_decode((string)file_get_contents($file), true);
            $expected = $data['expected'] ?? [];
            $generated = $data['generated'] ?? null;
        }
        $t = microtime(true);
        $rows = [];
        $cats = [];
        $pass = 0;
        foreach (self::items() as $it) {
            $key = md5($it['code']);
            $exp = $expected[$key] ?? null;
            [$ok, $actual] = self::runOne($it['code']);
            $passed = $exp !== null && $ok && $actual === $exp;
            $cats[$it['cat']] ??= ['pass' => 0, 'total' => 0];
            $cats[$it['cat']]['total']++;
            if ($passed) {
                $cats[$it['cat']]['pass']++;
                $pass++;
            }
            $rows[] = $it + ['pass' => $passed, 'expected' => $exp, 'actual' => $actual];
        }
        return ['items' => $rows, 'pass' => $pass, 'total' => count($rows), 'cats' => $cats, 'generated' => $generated, 'ms' => (int)((microtime(true) - $t) * 1000)];
    }
}
