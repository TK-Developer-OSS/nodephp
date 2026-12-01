<?php
declare(strict_types=1);

namespace LogicPHP\LogicChain;

/**
 * 実行時の値。
 *
 * number  = PHP の int|float     string = PHP の string(UTF-8)
 * boolean = PHP の bool          null   = PHP の null
 * undefined = Undef::U           配列 = JsArray   オブジェクト = JsObject
 * 関数 = JsFunction / NativeFunction   クラス = JsClass
 */
enum Undef
{
    case U;
}

/** 文の実行結果として返す制御信号。 */
enum Sig
{
    case Break;
    case Continue;
}

/** ラベルつきの break / continue。 */
final class LabelSig
{
    public function __construct(public string $label, public bool $isBreak)
    {
    }
}

/** return 文の結果。 */
final class Ret
{
    public function __construct(public mixed $v)
    {
    }
}

/** Symbol。プロパティのキーとしては、列挙されない特別な文字列キーになる。 */
final class JsSymbol
{
    private static int $seq = 0;
    public string $key;

    public function __construct(public string $desc, ?string $key = null)
    {
        $this->key = $key ?? "\0@@" . (++self::$seq);
    }
}

/** オブジェクトの getter / setter。プロパティの値として入れておく。 */
final class Accessor
{
    public function __construct(public mixed $get = null, public mixed $set = null)
    {
    }
}

final class JsArray
{
    /** @var array<string,mixed> 添字以外のプロパティ(正規表現の一致結果の index など) */
    public array $x = [];

    /** @param list<mixed> $a */
    public function __construct(public array $a = [])
    {
    }
}

final class JsObject
{
    /** @var array<string|int,mixed> プロパティ */
    public array $p = [];
    /** ネイティブクラス(Map / Set / Date など)の内部状態 */
    public mixed $in = null;
    public bool $frozen = false;
    /** @var array<string|int,true> 列挙されないプロパティ(Object.defineProperty の enumerable: false) */
    public array $hid = [];

    public function __construct(public ?JsClass $c = null)
    {
    }
}

/** TS で書かれた関数。定義ノードと、定義された場所のスコープを持つ。 */
final class JsFunction
{
    public ?JsClass $home = null;

    public function __construct(public FunctionNode $node, public Env $env)
    {
    }
}

/**
 * PHP で実装した関数。登録表に載せたものだけが TS から呼べる。
 * $fn は function(array $args, mixed $this): mixed
 */
/** BigInt の値。v は 10 進の整数の文字列("-123")。値として比べる(=== は v の一致)。 */
final class JsBigInt
{
    public function __construct(public string $v)
    {
    }

    public function __toString(): string
    {
        return $this->v;
    }
}

/**
 * 実際の入出力(通信など)を待つ仕組み。イベントループは、マイクロタスクが尽きたらこれを待つ。
 * NodePHP の fetch(curl_multi)などが実装する。
 */
interface IoSource
{
    /** 終わっていない入出力があるか */
    public function busy(): bool;

    /** 入出力を進める。$block が true なら、何か 1 つ進むまで待つ。何か進んだら true。 */
    public function wait(bool $block): bool;

    /** 実行の終わり・やり直しのときに、残っている入出力を捨てる。 */
    public function reset(): void;
}

final class NativeFunction
{
    /** @param array<string,mixed> $p 静的プロパティ(Number.MAX_SAFE_INTEGER など) */
    public function __construct(public string $name, public \Closure $fn, public array $p = [])
    {
    }
}

final class JsClass
{
    public ?JsClass $parent = null;
    public ?JsFunction $ctor = null;
    /** @var array<string,JsFunction|NativeFunction> */
    public array $methods = [];
    /** @var array<string,JsFunction|NativeFunction> */
    public array $getters = [];
    /** @var array<string,JsFunction> */
    public array $setters = [];
    /** @var array<string,mixed> 静的メンバー */
    public array $p = [];
    /** @var list<array{0:?string,1:?Expr,2:?Expr}> インスタンスフィールド [名前, 計算キー, 初期値] */
    public array $fields = [];
    public ?Env $env = null;
    /** ネイティブクラスの初期化処理 function(JsObject $o, array $args): void */
    public ?\Closure $native = null;

    public function __construct(public string $name)
    {
    }
}

/** TS の throw。try/catch で捕まえられる。 */
final class JsThrow extends \Exception
{
    public function __construct(public mixed $value, public string $srcFile = '', public int $srcLine = 0)
    {
        parent::__construct('uncaught');
    }
}

/** 実行の上限(ステップ数・再帰の深さ・配列の長さ)を超えた。TS からは捕まえられない。 */
final class LimitError extends \RuntimeException
{
}

/** 省略可能チェーン `a?.b` が null/undefined で打ち切られたことを伝える。 */
final class OptShort extends \Exception
{
}

/** 変数スコープ。 */
final class Env
{
    /** @var array<string,mixed> */
    public array $v = [];
    /** @var array<string,true> const で宣言した名前 */
    public array $k = [];

    public function __construct(public ?Env $up = null)
    {
    }

    public function get(string $n): mixed
    {
        for ($e = $this; $e !== null; $e = $e->up) {
            if (isset($e->v[$n]) || array_key_exists($n, $e->v)) {
                return $e->v[$n];
            }
        }
        throw Rt::err('ReferenceError', "{$n} is not defined");
    }

    public function has(string $n): bool
    {
        for ($e = $this; $e !== null; $e = $e->up) {
            if (isset($e->v[$n]) || array_key_exists($n, $e->v)) {
                return true;
            }
        }
        return false;
    }

    public function set(string $n, mixed $val): void
    {
        for ($e = $this; $e !== null; $e = $e->up) {
            if (isset($e->v[$n]) || array_key_exists($n, $e->v)) {
                if (isset($e->k[$n])) {
                    throw Rt::err('TypeError', 'Assignment to constant variable.');
                }
                $e->v[$n] = $val;
                return;
            }
        }
        throw Rt::err('ReferenceError', "{$n} is not defined");
    }
}
