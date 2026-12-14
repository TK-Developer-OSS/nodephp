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
    /** @var array<string,JsSymbol> キー → シンボル(Proxy の罠や Reflect.ownKeys に、キーをシンボルとして渡すため) */
    public static array $byKey = [];
    public string $key;

    public function __construct(public string $desc, ?string $key = null)
    {
        $this->key = $key ?? "\0@@" . (++self::$seq);
        self::$byKey[$this->key] = $this;
    }
}

/** オブジェクトの getter / setter。プロパティの値として入れておく。 */
final class Accessor
{
    public function __construct(public mixed $get = null, public mixed $set = null)
    {
    }
}

/**
 * オブジェクトと配列の共通の親。データの入れ子を 128 段で止める(PHP は入れ子の破棄を C の再帰で行うので、深すぎると落ちる)。
 * d: 1 なら中に箱を持たない(葉)。2 なら持つ。 t: 根からの深さ(根は 0)。
 * 葉を入れるときは t を 1 つ足すだけ。中身のある箱を入れるとき(包む・つなぐ)は、その下を実際にたどって t を直す。
 */
abstract class Box
{
    public const MAX_DEPTH = 128;
    /** 1 なら中に箱を持たない(葉)。2 は持つ、または分からない(組み込み関数が作った箱など) */
    public int $d = 2;
    /** 根からの深さ(根は 0)。増えるだけ */
    public int $t = 0;
    /** たどった印(たどっている途中は負) */
    public int $w = 0;
    /** たどる前の t(取り消し用) */
    public int $o = 0;

    private static int $ep = 0;
    private static ?Box $target = null;
    private static bool $back = false;
    private static bool $over = false;

    /** 値 $v を箱 $o に入れる前に呼ぶ(よく通る場所では同じ処理を直に書いている)。 */
    public static function put(Box $o, mixed $v): void
    {
        if ($v instanceof Box) {
            if ($v->d === 1 && $v !== $o) {
                if ($v->t <= $o->t) {
                    if ($o->t >= self::MAX_DEPTH - 1) {
                        throw Depth::over();
                    }
                    $v->t = $o->t + 1;
                }
                $o->d = 2;
            } else {
                self::join($o, $v);
            }
        }
    }

    /**
     * 中身のある箱 $v を $o に入れる(包む・つなぐ)。$v の下をたどって深さを直し、128 段を超えるなら止める。
     * $v から $o にたどり着くなら循環(親への参照など)で、入れ子は深くならないので数えない。
     */
    public static function join(Box $o, Box $v): void
    {
        $o->d = 2;
        $dep = $o->t + 1;
        if ($v->t >= $dep || $v === $o) {
            return;
        }
        // よくある形: 中身が葉だけの箱(循環はありえない)。たどらずにその場で直す
        $kids = $v instanceof JsObject ? $v->p : $v->a;
        $flat = !($v instanceof JsObject && $v->in !== null);
        if ($flat) {
            foreach ($kids as $c) {
                if ($c instanceof Box && $c->d !== 1) {
                    $flat = false;
                    break;
                }
            }
        }
        if ($flat) {
            if ($dep >= self::MAX_DEPTH - 1) {
                throw Depth::over();
            }
            $v->t = $dep++;
            foreach ($kids as $c) {
                if ($c instanceof Box && $c->t < $dep) {
                    $c->t = $dep;
                }
            }
            return;
        }
        $ep = ++self::$ep;
        $o->w = -$ep;
        self::$target = $o;
        self::$back = self::$over = false;
        self::walk($v, $dep, $ep);
        $o->w = 0;
        self::$target = null;
        if (self::$back || self::$over) {
            self::undo($v, $ep);
            if (!self::$back) {
                throw Depth::over();
            }
        }
    }

    private static function walk(Box $x, int $dep, int $ep): void
    {
        if ($x->w === -$ep) {
            if ($x === self::$target) {
                self::$back = true;
            }
            return;
        }
        if ($x->t >= $dep) {
            return;
        }
        if ($dep >= self::MAX_DEPTH) {
            self::$over = true;
            if ($dep > 4 * self::MAX_DEPTH) {
                return;
            }
        }
        if ($x->w !== $ep) {
            $x->o = $x->t;
        }
        $x->t = $dep;
        if ($x->d === 1) {
            $x->w = $ep;
            return;
        }
        $x->w = -$ep;
        $dep++;
        if ($x instanceof JsObject) {
            foreach ($x->p as $c) {
                if ($c instanceof Box) {
                    self::walk($c, $dep, $ep);
                }
            }
            if (is_array($x->in)) {
                foreach ($x->in as $c) {
                    if ($c instanceof Box) {
                        self::walk($c, $dep, $ep);
                    } elseif (is_array($c)) {
                        foreach ($c as $cc) {
                            if ($cc instanceof Box) {
                                self::walk($cc, $dep, $ep);
                            }
                        }
                    }
                }
            }
        } else {
            foreach ($x->a as $c) {
                if ($c instanceof Box) {
                    self::walk($c, $dep, $ep);
                }
            }
        }
        $x->w = $ep;
    }

    /** 循環か上限超えのとき、たどって変えた t を元に戻す */
    private static function undo(Box $x, int $ep): void
    {
        if ($x->w !== $ep) {
            return;
        }
        $x->w = 0;
        $x->t = $x->o;
        foreach (($x instanceof JsObject ? $x->p : $x->a) as $c) {
            if ($c instanceof Box) {
                self::undo($c, $ep);
            }
        }
        if ($x instanceof JsObject && is_array($x->in)) {
            foreach ($x->in as $c) {
                if ($c instanceof Box) {
                    self::undo($c, $ep);
                } elseif (is_array($c)) {
                    foreach ($c as $cc) {
                        if ($cc instanceof Box) {
                            self::undo($cc, $ep);
                        }
                    }
                }
            }
        }
    }
}

final class JsArray extends Box
{
    /** @var array<string,mixed> 添字以外のプロパティ(正規表現の一致結果の index など) */
    public array $x = [];

    /** @param list<mixed> $a */
    public function __construct(public array $a = [])
    {
    }
}

final class JsObject extends Box
{
    /** @var array<string|int,mixed> プロパティ */
    public array $p = [];
    /** ネイティブクラス(Map / Set / Date など)の内部状態 */
    public mixed $in = null;
    public bool $frozen = false;
    /** @var array<string|int,true> 列挙されないプロパティ(Object.defineProperty の enumerable: false) */
    public array $hid = [];
    /**
     * プロトタイプ。null は既定(クラスのインスタンスならそのクラス、そうでなければ Object.prototype)、
     * false は null プロトタイプ(Object.create(null))、JsObject はそのオブジェクト(Object.create(p) など)。
     */
    public JsObject|false|null $proto = null;

    public function __construct(public ?JsClass $c = null)
    {
    }
}

/** TS で書かれた関数。定義ノードと、定義された場所のスコープを持つ。 */
final class JsFunction
{
    public ?JsClass $home = null;
    /** `Foo.prototype`(new Foo() でできるオブジェクトのプロトタイプ)。初めて使うときに作る。 */
    public ?JsObject $protoObj = null;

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
    /** `A.prototype`。初めて使うときに作る。ここに足したプロパティはインスタンスから見える。 */
    public ?JsObject $protoObj = null;
    /** 型付き配列の要素の種類(TypedArray::KINDS の値)。0 は型付き配列でない。-1 は Proxy。 */
    public int $typed = 0;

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

/** データの入れ子が深すぎるときの例外。 */
final class Depth
{
    public static function over(): JsThrow
    {
        return Rt::err('RangeError', 'Maximum data nesting depth exceeded');
    }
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
