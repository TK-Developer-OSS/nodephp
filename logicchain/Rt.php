<?php
declare(strict_types=1);

namespace LogicPHP\LogicChain;

/**
 * ランタイム: JavaScript と同じ意味になるように値を変換・演算・呼び出しする。
 *
 * セキュリティ上の約束:
 *  - eval / include / exec / 可変関数・可変クラス名による呼び出しを一切使わない。
 *  - TS から呼べる PHP の処理は、Builtins と registerModule で登録したものだけ。
 *  - ループ・呼び出しの回数、再帰の深さ、配列と文字列の長さに上限を設ける。
 */
final class Rt
{
    public const MAX_ARRAY = 2000000;
    public const MAX_STRING = 33554432;

    public static int $steps = 0;
    public static int $maxSteps = 20000000;
    public static int $depth = 0;
    public static int $maxDepth = 128;
    public static int $line = 0;
    public static string $file = '';
    public static ?Env $global = null;
    /** console の出力先 function(string $level, string $text): void。null なら標準出力。 */
    public static ?\Closure $out = null;
    /** @var array<string,JsClass> ネイティブクラス(Error など) */
    public static array $classes = [];
    /** Object.prototype。ふつうのオブジェクト(proto が null)のプロトタイプとして見せる。 */
    public static ?JsObject $objectProto = null;
    /** プロトタイプの鎖の長さの上限(循環と、深い鎖を PHP が再帰で解放して落ちるのを防ぐ) */
    public const MAX_PROTO = 128;
    /**
     * プロトタイプの仕組み(Object.create・.prototype・Object.prototype への追加など)を一度でも使ったか。
     * 使っていなければ、プロパティが見つからないときの探索はこれまでどおりの短い道で済ませる。
     */
    public static bool $protoUsed = false;

    /** @var array<string,array<string,mixed>> 組み込みモジュール(名前 => エクスポート) */
    public static array $modules = [];
    /** @var array<string,string> 組み込みの TS モジュール(名前 → ファイル)。例: 'nodephp:db' → lib/db.ts */
    public static array $builtinFiles = [];
    /** @var array<string,array{0:\Closure|array,1:string}> 内部のモジュール(名前 → [エクスポートを作る関数, 読み込みを許すディレクトリ]) */
    public static array $internalModules = [];
    /** @var array<string,array<string,mixed>> 読み込み済みモジュール(実パス => エクスポート) */
    public static array $loaded = [];
    /** import できるファイルの範囲(このディレクトリの外は読めない) */
    public static string $root = '';
    /** ファイルを解析してロジックチェーン配列を返す function(string $path): array */
    public static ?\Closure $parser = null;

    /** @var list<\Closure> マイクロタスク(Promise の続きなど) */
    public static array $micro = [];
    /** @var array<int,array{0:float,1:int,2:mixed,3:array,4:?float}> タイマー [期限, 連番, 関数, 引数, 繰り返し間隔] */
    public static array $timers = [];
    public static int $timerSeq = 0;
    /** setTimeout 用の仮想の時刻(ミリ秒)。実際には待たない。 */
    public static float $clock = 0.0;
    /** @var list<IoSource> 実際の入出力(fetch など)。マイクロタスクが尽きたら待つ。 */
    public static array $io = [];
    /** @var array<int,JsObject> 失敗したまま誰も受け取っていない Promise */
    public static array $unhandled = [];
    /** @var array<int,JsObject> 決着していない Promise の台帳(上限の管理と、片付けを 1 個ずつ行うため) */
    public static array $pending = [];
    public const MAX_PENDING = 50000;
    private static bool $shutdownRegistered = false;

    /**
     * 待ち状態の Promise どうしのつながりを 1 個ずつ切る。
     * 長い鎖を PHP に任せて破棄させると、再帰が深くなりすぎてプロセスが落ちるため。
     */
    public static function cleanup(): void
    {
        foreach (self::$pending as $p) {
            $p->in[2] = [];
        }
        self::$pending = [];
        self::$micro = [];
        self::$timers = [];
        self::$unhandled = [];
        foreach (self::$io as $s) {
            $s->reset();
        }
    }

    public static function reset(): void
    {
        self::cleanup();
        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function(self::cleanup(...));
        }
        self::$steps = 0;
        self::$depth = 0;
        self::$line = 0;
        self::$file = '';
        self::$loaded = [];
        self::$modules = [];
        self::$classes = [];
        JsSymbol::$byKey = [];
        self::$protoUsed = false;
        self::$objectProto = new JsObject();
        self::$objectProto->proto = false;
        self::$out = null;
        self::$micro = [];
        self::$timers = [];
        self::$timerSeq = 0;
        self::$clock = 0.0;
        self::$unhandled = [];
        self::$global = new Env();
        Builtins::install(self::$global);
        Async::install(self::$global);
        Extras::install(self::$global);
    }

    // ------------------------------------------------------------ エラー

    public static function err(string $type, string $msg): JsThrow
    {
        $o = new JsObject(self::$classes[$type] ?? self::$classes['Error']);
        $o->in = ['message' => $msg];
        return new JsThrow($o, self::$file, self::$line);
    }

    public static function step(): void
    {
        if (++self::$steps > self::$maxSteps) {
            throw new LimitError('execution step limit exceeded at ' . self::$file . ':' . self::$line);
        }
    }

    /** 捕まえられなかった throw を「TypeError: メッセージ」の形にする。 */
    public static function describeThrow(JsThrow $t): string
    {
        $s = self::safeStr($t->value);
        return $t->srcFile !== '' ? "{$s} ({$t->srcFile}:{$t->srcLine})" : $s;
    }

    private static function safeStr(mixed $v): string
    {
        try {
            return self::toStr($v);
        } catch (JsThrow) {
            return '[object]';
        }
    }

    /**
     * イベントループ: マイクロタスクとタイマーを、無くなるまで(または $until が決着するまで)実行する。
     */
    public static function runLoop(?JsObject $until = null): void
    {
        for (;;) {
            while (self::$micro) {
                $queue = self::$micro;
                self::$micro = [];
                foreach ($queue as $job) {
                    if (++self::$steps > self::$maxSteps) {
                        self::step();
                    }
                    $job();
                }
            }
            if ($until !== null && $until->in[0] !== 0) {
                return;
            }
            // 実際の入出力: タイマーが無ければ何か進むまで待つ。あれば待たずに進め、進まなければタイマーへ
            $busy = false;
            $progressed = false;
            foreach (self::$io as $s) {
                if ($s->busy()) {
                    $busy = true;
                    $progressed = $s->wait(!self::$timers) || $progressed;
                }
            }
            if ($progressed || ($busy && !self::$timers)) {
                continue;
            }
            if (!self::$timers) {
                break;
            }
            $best = null;
            foreach (self::$timers as $id => $t) {
                if ($best === null || $t[0] < self::$timers[$best][0] || ($t[0] == self::$timers[$best][0] && $t[1] < self::$timers[$best][1])) {
                    $best = $id;
                }
            }
            [$due, , $fn, $args, $interval] = self::$timers[$best];
            self::$clock = max(self::$clock, $due);
            if ($interval === null) {
                unset(self::$timers[$best]);
            } else {
                self::$timers[$best][0] = self::$clock + $interval;
                self::$timers[$best][1] = ++self::$timerSeq;
            }
            self::step();
            self::call($fn, Undef::U, $args);
        }
        if ($until === null && self::$unhandled) {
            $p = reset(self::$unhandled);
            self::$unhandled = [];
            throw new JsThrow($p->in[1]);
        }
    }

    /** 値が Promise なら、決着するまでイベントループを回して結果を取り出す。 */
    public static function settleValue(mixed $v): mixed
    {
        return Async::isPromise($v) ? Async::await($v) : $v;
    }

    // ------------------------------------------------------------ 変換

    public static function truthy(mixed $v): bool
    {
        if ($v === null || $v === false || $v === Undef::U || $v === 0 || $v === '') {
            return false;
        }
        if (is_float($v)) {
            return !($v == 0.0 || is_nan($v));
        }
        if ($v instanceof JsBigInt) {
            return $v->v !== '0';
        }
        return true;
    }

    public static function typeOf(mixed $v): string
    {
        return match (true) {
            is_string($v) => 'string',
            is_int($v), is_float($v) => 'number',
            is_bool($v) => 'boolean',
            $v === Undef::U => 'undefined',
            $v instanceof JsSymbol => 'symbol',
            $v instanceof JsBigInt => 'bigint',
            $v instanceof JsFunction, $v instanceof NativeFunction, $v instanceof JsClass => 'function',
            $v instanceof JsObject && $v->c !== null && $v->c->typed < 0 => self::typeOf(JsProxy::target($v)) === 'function' ? 'function' : 'object',
            default => 'object',
        };
    }

    public static function toNum(mixed $v): int|float
    {
        if (is_int($v) || is_float($v)) {
            return $v;
        }
        if (is_string($v)) {
            $t = trim($v, " \t\n\r\v\f");
            if ($t === '') {
                return 0;
            }
            if (preg_match('/^[+-]?(?:\d+\.?\d*(?:[eE][+-]?\d+)?|\.\d+(?:[eE][+-]?\d+)?)$/', $t)) {
                return ctype_digit($t) && strlen($t) <= 15 ? (int)$t : self::normNum((float)$t);
            }
            if (preg_match('/^0[xX]([0-9a-fA-F]+)$/', $t, $m)) {
                return hexdec($m[1]);
            }
            if (preg_match('/^0[bB]([01]+)$/', $t, $m)) {
                return bindec($m[1]);
            }
            if (preg_match('/^0[oO]([0-7]+)$/', $t, $m)) {
                return octdec($m[1]);
            }
            return match ($t) {
                'Infinity', '+Infinity' => INF,
                '-Infinity' => -INF,
                default => NAN,
            };
        }
        if (is_bool($v)) {
            return $v ? 1 : 0;
        }
        if ($v === null) {
            return 0;
        }
        if ($v === Undef::U) {
            return NAN;
        }
        if ($v instanceof JsBigInt) {
            throw self::err('TypeError', 'Cannot convert a BigInt value to a number');
        }
        if ($v instanceof JsArray || $v instanceof JsObject) {
            $p = self::toPrimitive($v);
            return is_object($p) ? NAN : self::toNum($p);
        }
        return NAN;
    }

    /** 整数値の float を int に寄せる(表示と添字のため)。 */
    public static function normNum(int|float $n): int|float
    {
        if (is_float($n) && $n == floor($n) && abs($n) < 9.0e15 && !($n == 0.0 && fdiv(1.0, $n) < 0)) {
            return (int)$n;
        }
        return $n;
    }

    public static function numStr(int|float $f): string
    {
        if (is_int($f)) {
            return (string)$f;
        }
        if (is_nan($f)) {
            return 'NaN';
        }
        if (is_infinite($f)) {
            return $f > 0 ? 'Infinity' : '-Infinity';
        }
        if ($f == 0.0) {
            return '0';
        }
        $s = var_export($f, true); // ini の precision に左右されない最短表現
        $e = stripos($s, 'E');
        if ($e === false) {
            return str_ends_with($s, '.0') ? substr($s, 0, -2) : $s;
        }
        // PHP の "1.5E-7" "1.2345E+20" を JS の書式へ
        $neg = $s[0] === '-';
        $mant = substr($s, $neg ? 1 : 0, $e - ($neg ? 1 : 0));
        $exp = (int)substr($s, $e + 1);
        $digits = rtrim(str_replace('.', '', $mant), '0');
        if ($digits === '') {
            $digits = '0';
        }
        $sign = $neg ? '-' : '';
        if ($exp < 0 && $exp >= -6) {
            return $sign . '0.' . str_repeat('0', -$exp - 1) . $digits;
        }
        if ($exp >= 0 && $exp < 21) {
            $n = strlen($digits);
            return $n <= $exp + 1
                ? $sign . $digits . str_repeat('0', $exp + 1 - $n)
                : $sign . substr($digits, 0, $exp + 1) . '.' . substr($digits, $exp + 1);
        }
        return $sign . $digits[0] . (strlen($digits) > 1 ? '.' . substr($digits, 1) : '') . 'e' . ($exp < 0 ? '-' : '+') . abs($exp);
    }

    public static function toStr(mixed $v): string
    {
        if (is_string($v)) {
            return $v;
        }
        if (is_int($v)) {
            return (string)$v;
        }
        if (is_float($v)) {
            return self::numStr($v);
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if ($v === null) {
            return 'null';
        }
        if ($v === Undef::U) {
            return 'undefined';
        }
        if ($v instanceof JsBigInt) {
            return $v->v;
        }
        if ($v instanceof JsArray) {
            if (++self::$depth > self::$maxDepth) {
                self::$depth--;
                throw self::err('RangeError', 'Maximum call stack size exceeded');
            }
            $parts = [];
            foreach ($v->a as $x) {
                $parts[] = ($x === null || $x === Undef::U) ? '' : self::toStr($x);
            }
            self::$depth--;
            return implode(',', $parts);
        }
        if ($v instanceof JsObject) {
            $f = self::get($v, 'toString');
            if ($f instanceof JsFunction || $f instanceof NativeFunction) {
                return self::toStr(self::call($f, $v, []));
            }
            return '[object Object]';
        }
        if ($v instanceof JsSymbol) {
            return "Symbol({$v->desc})";
        }
        if ($v instanceof JsClass) {
            return "class {$v->name} { }";
        }
        if ($v instanceof JsFunction) {
            return 'function ' . ($v->node->name ?? '') . '() { [code] }';
        }
        if ($v instanceof NativeFunction) {
            return "function {$v->name}() { [native code] }";
        }
        return '[object]';
    }

    private static function toPrimitive(mixed $v): mixed
    {
        if ($v instanceof JsObject) {
            $f = self::get($v, 'valueOf');
            if ($f instanceof JsFunction || $f instanceof NativeFunction) {
                $r = self::call($f, $v, []);
                if ((!is_object($r) || $r === Undef::U) && $r !== $v) {
                    return $r;
                }
            }
        }
        return self::toStr($v);
    }

    /** プロパティのキーへ変換する。 */
    public static function toKey(mixed $k): string|int
    {
        if (is_int($k) || is_string($k)) {
            return $k;
        }
        if (is_float($k)) {
            return $k == floor($k) && abs($k) < 9.0e15 ? (int)$k : self::numStr($k);
        }
        if ($k instanceof JsSymbol) {
            return $k->key;
        }
        if ($k instanceof JsBigInt) {
            return strlen($k->v) <= 15 ? (int)$k->v : $k->v;
        }
        return self::toStr($k);
    }

    public static function toInt32(mixed $v): int
    {
        $n = self::toNum($v);
        if (is_float($n)) {
            if (is_nan($n) || is_infinite($n)) {
                return 0;
            }
            $n = (int)fmod(($n < 0 ? ceil($n) : floor($n)), 4294967296.0);
        }
        $n &= 0xFFFFFFFF;
        return $n >= 0x80000000 ? $n - 0x100000000 : $n;
    }

    /** 引数リストの $i 番目(無ければ undefined)。 */
    public static function arg(array $a, int $i): mixed
    {
        return $i < count($a) ? $a[$i] : Undef::U;
    }

    // ------------------------------------------------------------ 演算

    public static function add(mixed $a, mixed $b): mixed
    {
        if (is_int($a) && is_int($b)) {
            return $a + $b;
        }
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $a + $b;
        }
        if (is_object($a) && $a !== Undef::U && !$a instanceof JsBigInt) {
            $a = self::toPrimitive($a);
        }
        if (is_object($b) && $b !== Undef::U && !$b instanceof JsBigInt) {
            $b = self::toPrimitive($b);
        }
        if (is_string($a) || is_string($b)) {
            $s = self::toStr($a) . self::toStr($b);
            if (strlen($s) > self::MAX_STRING) {
                throw new LimitError('string too long');
            }
            return $s;
        }
        if ($a instanceof JsBigInt || $b instanceof JsBigInt) {
            return self::bigop('Add', $a, $b);
        }
        return self::toNum($a) + self::toNum($b);
    }

    /** BigInt どうしの演算。片方だけ BigInt なら TypeError(JS と同じ)。 */
    public static function bigop(string $op, mixed $a, mixed $b): JsBigInt
    {
        if (!$a instanceof JsBigInt || !$b instanceof JsBigInt) {
            if ($op === 'UShr') {
                throw self::err('TypeError', 'BigInts have no unsigned right shift, use >> instead');
            }
            throw self::err('TypeError', 'Cannot mix BigInt and other types, use explicit conversions');
        }
        $x = $a->v;
        $y = $b->v;
        try {
            $r = match ($op) {
                'Add' => BigNum::iadd($x, $y),
                'Sub' => BigNum::isub($x, $y),
                'Mul' => BigNum::imul($x, $y),
                'Div' => BigNum::idiv($x, $y)[0],
                'Mod' => BigNum::idiv($x, $y)[1],
                'Pow' => BigNum::ipow($x, $y),
                'BitAnd', 'BitOr', 'BitXor', 'Shl', 'Shr' => self::bigBit($op, $x, $y),
                'UShr' => throw self::err('TypeError', 'BigInts have no unsigned right shift, use >> instead'),
            };
        } catch (\InvalidArgumentException $e) {
            throw self::err('RangeError', $e->getMessage() === 'division by zero' ? 'Division by zero' : $e->getMessage());
        }
        if (strlen($r) > 1000000) {
            throw self::err('RangeError', 'Maximum BigInt size exceeded');
        }
        return new JsBigInt($r);
    }

    /** ビット演算は 64 ビットに収まる BigInt だけ。 */
    private static function bigBit(string $op, string $x, string $y): string
    {
        $fits = static fn(string $v) => BigNum::icmp($v, '9223372036854775807') <= 0 && BigNum::icmp($v, '-9223372036854775808') >= 0;
        if (!$fits($x) || !$fits($y)) {
            throw new \InvalidArgumentException('bitwise operations on BigInts larger than 64 bits are not supported');
        }
        $a = (int)$x;
        $b = (int)$y;
        return match ($op) {
            'BitAnd' => (string)($a & $b),
            'BitOr' => (string)($a | $b),
            'BitXor' => (string)($a ^ $b),
            'Shl' => $b >= 0 ? BigNum::imul($x, BigNum::ipow('2', (string)$b)) : self::bigShr($x, -$b),
            'Shr' => $b >= 0 ? self::bigShr($x, $b) : BigNum::imul($x, BigNum::ipow('2', (string)-$b)),
        };
    }

    /** 算術右シフト(負の数は -∞ 方向へ丸める) */
    private static function bigShr(string $x, int $n): string
    {
        $d = BigNum::ipow('2', (string)$n);
        [$q, $r] = BigNum::idiv($x, $d);
        return ($r !== '0' && $x[0] === '-') ? BigNum::isub($q, '1') : $q;
    }

    /** BigInt と数の大小(NaN は null) */
    private static function bigCmp(mixed $a, mixed $b): ?int
    {
        $conv = static function (mixed $v): string|float|null {
            if ($v instanceof JsBigInt) {
                return $v->v;
            }
            if (is_string($v)) {
                return BigNum::parseInt($v);
            }
            $n = self::toNum($v);
            return is_nan((float)$n) ? null : (float)$n;
        };
        $x = $conv($a);
        $y = $conv($b);
        if ($x === null || $y === null) {
            return null;
        }
        if (is_string($x) && is_string($y)) {
            return BigNum::icmp($x, $y);
        }
        if (is_float($x) && is_float($y)) {
            return $x <=> $y;
        }
        // 片方が数: 無限大はそのまま、それ以外は小数を含めて比べる
        $f = is_float($x) ? $x : $y;
        $big = is_string($x) ? $x : $y;
        if (is_infinite($f)) {
            $c = $f > 0 ? -1 : 1; // big <=> f
        } else {
            $fl = floor($f);
            $c = BigNum::icmp($big, sprintf('%.0f', $fl));
            if ($c === 0 && $f != $fl) {
                $c = -1;
            }
        }
        return is_string($x) ? $c : -$c;
    }

    public static function div(int|float $a, int|float $b): int|float
    {
        return $b == 0 ? fdiv((float)$a, (float)$b) : $a / $b;
    }

    public static function mod(int|float $a, int|float $b): int|float
    {
        if (is_int($a) && is_int($b)) {
            return $b === 0 ? NAN : $a % $b;
        }
        return self::normNum(fmod((float)$a, (float)$b));
    }

    public static function pow(int|float $a, int|float $b): int|float
    {
        $r = $a ** $b;
        return is_int($r) && abs($r) > 9007199254740992 ? (float)$r : $r;
    }

    public static function mul(int|float $a, int|float $b): int|float
    {
        $r = $a * $b;
        return is_int($r) && ($r > 9007199254740992 || $r < -9007199254740992) ? (float)$r : $r;
    }

    public static function strictEq(mixed $a, mixed $b): bool
    {
        if (is_int($a) || is_float($a)) {
            return (is_int($b) || is_float($b)) && $a == $b;
        }
        if ($a instanceof JsBigInt) {
            return $b instanceof JsBigInt && $a->v === $b->v;
        }
        return $a === $b;
    }

    public static function looseEq(mixed $a, mixed $b): bool
    {
        $an = $a === null || $a === Undef::U;
        $bn = $b === null || $b === Undef::U;
        if ($an || $bn) {
            return $an && $bn;
        }
        $ta = self::typeOf($a);
        $tb = self::typeOf($b);
        if ($ta === $tb) {
            return self::strictEq($a, $b);
        }
        if ($ta === 'object' || $ta === 'function') {
            if ($tb === 'object' || $tb === 'function') {
                return $a === $b;
            }
            $a = self::toPrimitive($a);
            return self::looseEq($a, $b);
        }
        if ($tb === 'object' || $tb === 'function') {
            return self::looseEq($a, self::toPrimitive($b));
        }
        if ($a instanceof JsBigInt || $b instanceof JsBigInt) {
            return self::bigCmp($a, $b) === 0;
        }
        return self::toNum($a) == self::toNum($b);
    }

    /** 比較 $a < $b。NaN が絡むと false。 */
    public static function lt(mixed $a, mixed $b): bool
    {
        if (is_string($a) && is_string($b)) {
            return strcmp($a, $b) < 0;
        }
        if (is_object($a) && $a !== Undef::U && !$a instanceof JsBigInt) {
            $a = self::toPrimitive($a);
        }
        if (is_object($b) && $b !== Undef::U && !$b instanceof JsBigInt) {
            $b = self::toPrimitive($b);
        }
        if (is_string($a) && is_string($b)) {
            return strcmp($a, $b) < 0;
        }
        if ($a instanceof JsBigInt || $b instanceof JsBigInt) {
            $c = self::bigCmp($a, $b);
            return $c !== null && $c < 0;
        }
        return self::toNum($a) < self::toNum($b);
    }

    public static function le(mixed $a, mixed $b): bool
    {
        if (is_string($a) && is_string($b)) {
            return strcmp($a, $b) <= 0;
        }
        if (is_object($a) && $a !== Undef::U && !$a instanceof JsBigInt) {
            $a = self::toPrimitive($a);
        }
        if (is_object($b) && $b !== Undef::U && !$b instanceof JsBigInt) {
            $b = self::toPrimitive($b);
        }
        if (is_string($a) && is_string($b)) {
            return strcmp($a, $b) <= 0;
        }
        if ($a instanceof JsBigInt || $b instanceof JsBigInt) {
            $c = self::bigCmp($a, $b);
            return $c !== null && $c <= 0;
        }
        return self::toNum($a) <= self::toNum($b);
    }

    /** 複合代入(+= など)用。 */
    public static function binop(string $op, mixed $a, mixed $b): mixed
    {
        if ($op !== 'Add' && ($a instanceof JsBigInt || $b instanceof JsBigInt)) {
            return self::bigop($op, $a, $b);
        }
        return match ($op) {
            'Add' => self::add($a, $b),
            'Sub' => self::toNum($a) - self::toNum($b),
            'Mul' => self::mul(self::toNum($a), self::toNum($b)),
            'Div' => self::div(self::toNum($a), self::toNum($b)),
            'Mod' => self::mod(self::toNum($a), self::toNum($b)),
            'Pow' => self::pow(self::toNum($a), self::toNum($b)),
            'BitAnd' => self::toInt32($a) & self::toInt32($b),
            'BitOr' => self::toInt32($a) | self::toInt32($b),
            'BitXor' => self::toInt32($a) ^ self::toInt32($b),
            'Shl' => self::toInt32(self::toInt32($a) << (self::toInt32($b) & 31)),
            'Shr' => self::toInt32($a) >> (self::toInt32($b) & 31),
            'UShr' => (self::toInt32($a) & 0xFFFFFFFF) >> (self::toInt32($b) & 31),
        };
    }

    public static function instanceOf(mixed $v, mixed $c): bool
    {
        if ($v instanceof JsObject && $v->c !== null && $v->c->typed < 0) {
            $v = JsProxy::target($v);
        }
        if ($c instanceof JsObject && $c->c !== null && $c->c->typed < 0) {
            $c = JsProxy::target($c);
        }
        if ($c instanceof JsClass) {
            for ($q = $v, $n = 0; $q instanceof JsObject && $n < self::MAX_PROTO; $q = $q->proto, $n++) {
                if ($q !== $v && $q === $c->protoObj) {
                    return true;
                }
                if ($q->c !== null && $q !== $c->protoObj) {
                    for ($k = $q->c; $k !== null; $k = $k->parent) {
                        if ($k === $c) {
                            return true;
                        }
                    }
                }
            }
            return false;
        }
        if ($c instanceof JsFunction) {
            if ($c->protoObj === null || !$v instanceof JsObject) {
                return false;
            }
            for ($q = $v->proto, $n = 0; $q instanceof JsObject && $n < self::MAX_PROTO; $q = $q->proto, $n++) {
                if ($q === $c->protoObj) {
                    return true;
                }
            }
            return false;
        }
        if ($c instanceof NativeFunction) {
            return match ($c->name) {
                'Array' => $v instanceof JsArray,
                'Object' => is_object($v) && $v !== Undef::U,
                'Function' => $v instanceof JsFunction || $v instanceof NativeFunction || $v instanceof JsClass,
                default => false,
            };
        }
        throw self::err('TypeError', "Right-hand side of 'instanceof' is not callable");
    }

    // ------------------------------------------------------------ プロパティ

    public static function get(mixed $o, mixed $k): mixed
    {
        if ($o instanceof JsObject) {
            if (!is_string($k) && !is_int($k)) {
                $k = self::toKey($k);
            }
            if (isset($o->p[$k]) || array_key_exists($k, $o->p)) {
                $v = $o->p[$k];
                if ($v instanceof Accessor) {
                    return $v->get === null ? Undef::U : self::call($v->get, $o, []);
                }
                return $v;
            }
            if ($o->c !== null) {
                if ($o->c->typed !== 0) {
                    if ($o->c->typed < 0) {
                        return JsProxy::get($o, $k);
                    }
                    if (is_int($k) || $k === 'length') {
                        return TypedArray::get($o, $k);
                    }
                }
                if (!self::$protoUsed) {
                    for ($c = $o->c; $c !== null; $c = $c->parent) {
                        if (isset($c->methods[$k])) {
                            return $c->methods[$k];
                        }
                        if (isset($c->getters[$k])) {
                            return self::call($c->getters[$k], $o, []);
                        }
                    }
                } elseif (($r = self::classGet($o, $o->c, $k)) !== self::$objectProto) {
                    return $r;
                }
            }
            if (self::$protoUsed) {
                $r = self::protoGet($o, $k);
                if ($r !== self::$objectProto) {
                    return $r;
                }
            }
            if ($k === 'constructor') {
                return $o->c ?? self::$global->v['Object'];
            }
            if ($k === 'toString' && $o->c === null) {
                return new NativeFunction('toString', static fn(array $a, mixed $t) => '[object Object]');
            }
            if ($k === 'valueOf') {
                return new NativeFunction('valueOf', static fn(array $a, mixed $t) => $t);
            }
            if ($k === 'hasOwnProperty') {
                return new NativeFunction('hasOwnProperty', static fn(array $a, mixed $t) => $t instanceof JsObject && array_key_exists(self::toKey(self::arg($a, 0)), $t->p));
            }
            return Undef::U;
        }
        if ($o instanceof JsArray) {
            if (is_float($k) || (is_string($k) && $k !== '' && ctype_digit($k))) {
                $k = self::toKey(is_string($k) ? (int)$k : $k);
            }
            if (is_int($k)) {
                return $k >= 0 && $k < count($o->a) ? $o->a[$k] : Undef::U;
            }
            if ($k === 'length') {
                return count($o->a);
            }
            if (is_string($k) && isset(ArrayMethods::NAMES[$k])) {
                return self::boundMethod($o, $k);
            }
            if ($k === 'constructor') {
                return self::$global->v['Array'];
            }
            return $o->x[$k] ?? Undef::U;
        }
        if (is_string($o)) {
            if (is_float($k) || (is_string($k) && $k !== '' && ctype_digit($k))) {
                $k = self::toKey(is_string($k) ? (int)$k : $k);
            }
            if (is_int($k)) {
                $ch = $k < 0 ? '' : (strpbrk($o, "\xF0\xF1\xF2\xF3\xF4") === false ? mb_substr($o, $k, 1, 'UTF-8') : U16::sub($o, $k, 1));
                return $ch === '' ? Undef::U : $ch;
            }
            if ($k === 'length') {
                return strpbrk($o, "\xF0\xF1\xF2\xF3\xF4") === false ? mb_strlen($o, 'UTF-8') : U16::len($o);
            }
            return is_string($k) && isset(StringMethods::NAMES[$k]) ? self::boundMethod($o, $k) : Undef::U;
        }
        if ($o === null || $o === Undef::U) {
            throw self::err('TypeError', 'Cannot read properties of ' . self::toStr($o) . " (reading '" . self::safeStr($k) . "')");
        }
        $k = self::toKey($k);
        if ($o instanceof JsClass) {
            for ($c = $o; $c !== null; $c = $c->parent) {
                if (isset($c->p[$k]) || array_key_exists($k, $c->p)) {
                    return $c->p[$k];
                }
            }
            if ($k === 'prototype') {
                return self::classProto($o);
            }
            return $k === 'name' ? $o->name : Undef::U;
        }
        if ($o instanceof NativeFunction) {
            if (isset($o->p[$k]) || array_key_exists($k, $o->p)) {
                return $o->p[$k];
            }
            if ($k === 'prototype' && $o->name === 'Object') {
                self::$protoUsed = true;
                return self::$objectProto;
            }
            return $k === 'name' ? $o->name : Undef::U;
        }
        if ($o instanceof JsFunction) {
            return match ($k) {
                'name' => $o->node->name ?? '',
                'length' => count($o->node->params),
                'call', 'apply', 'bind' => self::boundMethod($o, $k),
                'prototype' => $o->node->arrow ? Undef::U : self::fnProto($o),
                default => Undef::U,
            };
        }
        if (is_int($o) || is_float($o)) {
            return is_string($k) && isset(NumberMethods::NAMES[$k]) ? self::boundMethod($o, $k) : Undef::U;
        }
        if ($o instanceof JsBigInt) {
            return match ($k) {
                'toString' => new NativeFunction('toString', static function (array $a) use ($o) {
                    $r = self::arg($a, 0);
                    $r = $r === Undef::U ? 10 : (int)self::toNum($r);
                    if ($r < 2 || $r > 36) {
                        throw self::err('RangeError', 'toString() radix must be between 2 and 36');
                    }
                    return BigNum::toRadix($o->v, $r);
                }),
                'toLocaleString' => new NativeFunction('toLocaleString', static function () use ($o) {
                    $neg = $o->v[0] === '-';
                    $u = ltrim($o->v, '-');
                    return ($neg ? '-' : '') . strrev(implode(',', str_split(strrev($u), 3)));
                }),
                'valueOf' => new NativeFunction('valueOf', static fn() => $o),
                'constructor' => self::$global->v['BigInt'] ?? Undef::U,
                default => Undef::U,
            };
        }
        if ($o instanceof JsSymbol) {
            return match ($k) {
                'description' => $o->desc,
                'toString' => new NativeFunction('toString', static fn(array $a, mixed $t) => "Symbol({$o->desc})"),
                default => Undef::U,
            };
        }
        return Undef::U;
    }

    /**
     * 自分のプロパティにもクラスにもないキーを、プロトタイプの鎖から探す。
     * 見つからず既定の扱い(toString など)に進んでよいなら self::$objectProto、null プロトタイプなら Undef を返す。
     */
    private static function protoGet(JsObject $o, string|int $k): mixed
    {
        {
            if ($o->proto !== null) {
                if ($o->proto === false) {
                    if ($o !== self::$objectProto) {
                        return Undef::U;
                    }
                } else {
                    for ($q = $o->proto, $n = 0; $q instanceof JsObject && $q !== self::$objectProto && $n < self::MAX_PROTO; $q = $q->proto, $n++) {
                        if (isset($q->p[$k]) || array_key_exists($k, $q->p)) {
                            $v = $q->p[$k];
                            if ($v instanceof Accessor) {
                                return $v->get === null ? Undef::U : self::call($v->get, $o, []);
                            }
                            return $v;
                        }
                        if ($q->c !== null && ($r = self::classGet($o, $q->c, $k)) !== self::$objectProto) {
                            return $r;
                        }
                    }
                    if ($q === false) {
                        return Undef::U;
                    }
                }
            }
            if (self::$objectProto->p && $o !== self::$objectProto && array_key_exists($k, self::$objectProto->p)) {
                return self::$objectProto->p[$k];
            }
            return self::$objectProto;
        }
    }

    /**
     * クラスの鎖から $k を探す($o は this)。見つからなければ目印として self::$objectProto を返す。
     */
    private static function classGet(JsObject $o, JsClass $c, string|int $k): mixed
    {
        for (; $c !== null; $c = $c->parent) {
            if (isset($c->methods[$k])) {
                return $c->methods[$k];
            }
            if (isset($c->getters[$k])) {
                return self::call($c->getters[$k], $o, []);
            }
            if ($c->protoObj !== null && $c->protoObj->p && (isset($c->protoObj->p[$k]) || array_key_exists($k, $c->protoObj->p))) {
                $v = $c->protoObj->p[$k];
                return $v instanceof Accessor ? ($v->get === null ? Undef::U : self::call($v->get, $o, [])) : $v;
            }
        }
        return self::$objectProto;
    }

    /** クラスの `A.prototype`。 */
    public static function classProto(JsClass $c): JsObject
    {
        self::$protoUsed = true;
        if ($c->protoObj === null) {
            $c->protoObj = new JsObject($c);
            $c->protoObj->proto = $c->parent !== null ? self::classProto($c->parent) : self::$objectProto;
        }
        return $c->protoObj;
    }

    /** 関数の `Foo.prototype`(new Foo() のプロトタイプ)。 */
    public static function fnProto(JsFunction $f): JsObject
    {
        self::$protoUsed = true;
        if ($f->protoObj === null) {
            $f->protoObj = new JsObject();
            $f->protoObj->p['constructor'] = $f;
            $f->protoObj->hid['constructor'] = true;
        }
        return $f->protoObj;
    }

    /** Object.getPrototypeOf */
    public static function protoOf(mixed $v): mixed
    {
        self::$protoUsed = true;
        if ($v === null || $v === Undef::U) {
            throw self::err('TypeError', 'Cannot convert undefined or null to object');
        }
        if ($v instanceof JsObject) {
            if ($v->c !== null && $v->c->typed < 0) {
                return JsProxy::protoOf($v);
            }
            if ($v->proto instanceof JsObject) {
                return $v->proto;
            }
            if ($v->proto === false) {
                return null;
            }
            return $v->c !== null ? self::classProto($v->c) : self::$objectProto;
        }
        if ($v instanceof JsClass && $v->parent !== null) {
            return $v->parent;
        }
        return self::$objectProto;
    }

    /** Object.setPrototypeOf / Object.create のプロトタイプを付ける。 */
    public static function setProto(JsObject $o, mixed $p): void
    {
        self::$protoUsed = true;
        if ($p === null) {
            $o->proto = false;
            return;
        }
        if (!$p instanceof JsObject) {
            throw self::err('TypeError', 'Object prototype may only be an Object or null: ' . self::safeStr($p));
        }
        if ($p === self::$objectProto) {
            $o->proto = $o->c !== null ? $p : null;
            return;
        }
        for ($q = $p, $n = 0; $q instanceof JsObject; $q = $q->proto ?? ($q->c !== null && $q->c->protoObj !== $q ? self::classProto($q->c) : null), $n++) {
            if ($q === $o) {
                throw self::err('TypeError', 'Cyclic __proto__ value');
            }
            if ($n >= self::MAX_PROTO) {
                throw self::err('RangeError', 'prototype chain is too long');
            }
        }
        $o->proto = $p;
    }

    /** `const f = arr.push` のようにメソッドを値として取り出したときの関数。 */
    private static function boundMethod(mixed $recv, string $name): NativeFunction
    {
        return new NativeFunction($name, static function (array $args, mixed $this_) use ($recv, $name) {
            // `"x".toUpperCase.call("abc")` のように this を差し替えた呼び出し
            $same = (is_string($recv) && is_string($this_)) || ($recv instanceof JsArray && $this_ instanceof JsArray)
                || ((is_int($recv) || is_float($recv)) && (is_int($this_) || is_float($this_)));
            return self::invoke($same ? $this_ : $recv, $name, $args);
        });
    }

    public static function set(mixed $o, mixed $k, mixed $v): void
    {
        if ($o instanceof JsObject) {
            if (!is_string($k) && !is_int($k)) {
                $k = self::toKey($k);
            }
            if ($o->frozen) {
                return;
            }
            if ($o->c !== null && $o->c->typed !== 0) {
                if ($o->c->typed < 0) {
                    JsProxy::set($o, $k, $v);
                    return;
                }
                if (is_int($k)) {
                    TypedArray::set($o, $k, $v);
                    return;
                }
            }
            if (isset($o->p[$k]) && $o->p[$k] instanceof Accessor) {
                if ($o->p[$k]->set !== null) {
                    self::call($o->p[$k]->set, $o, [$v]);
                }
                return;
            }
            if ($o->c !== null && !(isset($o->p[$k]) || array_key_exists($k, $o->p))) {
                for ($c = $o->c; $c !== null; $c = $c->parent) {
                    if (isset($c->setters[$k])) {
                        self::call($c->setters[$k], $o, [$v]);
                        return;
                    }
                }
            }
            if ($v instanceof Box) {
                if ($v->d === 1 && $v !== $o) {
                    if ($v->t <= $o->t) {
                        if ($o->t >= Box::MAX_DEPTH - 1) {
                            throw Depth::over();
                        }
                        $v->t = $o->t + 1;
                    }
                    $o->d = 2;
                } else {
                    Box::join($o, $v);
                }
            }
            $isNew = is_int($k) && !isset($o->p[$k]) && !array_key_exists($k, $o->p);
            $o->p[$k] = $v;
            if ($isNew && count($o->p) > 1) {
                self::sortIntKeys($o);
            }
            return;
        }
        if ($o instanceof JsArray) {
            if (is_float($k) || (is_string($k) && $k !== '' && ctype_digit($k))) {
                $k = self::toKey(is_string($k) ? (int)$k : $k);
            }
            if (is_int($k) && $k >= 0) {
                $n = count($o->a);
                if ($v instanceof Box) {
                    if ($v->d === 1 && $v !== $o) {
                        if ($v->t <= $o->t) {
                            if ($o->t >= Box::MAX_DEPTH - 1) {
                                throw Depth::over();
                            }
                            $v->t = $o->t + 1;
                        }
                        $o->d = 2;
                    } else {
                        Box::join($o, $v);
                    }
                }
                if ($k < $n) {
                    $o->a[$k] = $v;
                } else {
                    if ($k >= self::MAX_ARRAY) {
                        throw new LimitError('array too long');
                    }
                    for ($i = $n; $i < $k; $i++) {
                        $o->a[] = Undef::U;
                    }
                    $o->a[] = $v;
                }
                return;
            }
            if ($k === 'length') {
                $len = self::toNum($v);
                if (!is_int($len) || $len < 0 || $len > self::MAX_ARRAY) {
                    throw self::err('RangeError', 'Invalid array length');
                }
                $n = count($o->a);
                if ($len < $n) {
                    array_splice($o->a, $len);
                } else {
                    for ($i = $n; $i < $len; $i++) {
                        $o->a[] = Undef::U;
                    }
                }
            }
            return;
        }
        if ($o instanceof JsClass) {
            $o->p[self::toKey($k)] = $v;
            return;
        }
        if ($o instanceof JsFunction && $k === 'prototype' && $v instanceof JsObject && !$o->node->arrow) {
            $o->protoObj = $v;
            return;
        }
        if ($o === null || $o === Undef::U) {
            throw self::err('TypeError', 'Cannot set properties of ' . self::toStr($o) . " (setting '" . self::safeStr($k) . "')");
        }
        // 文字列・数値・関数への代入は JS と同じく無視する
    }

    /** JS と同じく、整数のキーは文字列のキーより前に昇順で並べる。 */
    public static function sortIntKeys(JsObject $o): void
    {
        $ints = [];
        $strs = [];
        foreach ($o->p as $key => $x) {
            if (is_int($key) && $key >= 0) {
                $ints[$key] = $x;
            } else {
                $strs[$key] = $x;
            }
        }
        if ($ints && ($strs || count($ints) > 1)) {
            ksort($ints);
            $o->p = $ints + $strs;
        }
    }

    public static function has(mixed $o, mixed $k): bool
    {
        if ($o instanceof JsObject) {
            $k = self::toKey($k);
            if (isset($o->p[$k]) || array_key_exists($k, $o->p)) {
                return true;
            }
            if ($o->c !== null && $o->c->typed !== 0) {
                if ($o->c->typed < 0) {
                    return JsProxy::has($o, $k);
                }
                if (is_int($k)) {
                    return $k >= 0 && $k < count($o->in);
                }
            }
            for ($q = $o, $n = 0; $q instanceof JsObject && ($q === $o || $q !== self::$objectProto) && $n < self::MAX_PROTO; $q = $q->proto, $n++) {
                if ($q !== $o && (isset($q->p[$k]) || array_key_exists($k, $q->p))) {
                    return true;
                }
                for ($c = $q->c; $c !== null; $c = $c->parent) {
                    if (isset($c->methods[$k]) || isset($c->getters[$k]) || ($c->protoObj !== null && array_key_exists($k, $c->protoObj->p))) {
                        return true;
                    }
                }
            }
            if ($q === false && $o !== self::$objectProto) {
                return false;
            }
            return array_key_exists($k, self::$objectProto->p) || $k === 'toString' || $k === 'valueOf' || $k === 'hasOwnProperty' || $k === 'constructor';
        }
        if ($o instanceof JsArray) {
            $k = self::toKey($k);
            if (is_string($k) && ctype_digit($k)) {
                $k = (int)$k;
            }
            return is_int($k) ? $k >= 0 && $k < count($o->a) : $k === 'length';
        }
        throw self::err('TypeError', "Cannot use 'in' operator to search for a key in a non-object");
    }

    /** for-in と Object.keys が見るキーの一覧。 */
    public static function keys(mixed $o): array
    {
        if ($o instanceof JsObject) {
            $out = [];
            if ($o->c !== null && $o->c->typed !== 0) {
                if ($o->c->typed < 0) {
                    return JsProxy::keys($o);
                }
                $out = array_map('strval', array_keys($o->in));
            }
            foreach ($o->p as $k => $_) {
                if ((is_string($k) && $k !== '' && $k[0] === "\0") || ($o->hid && isset($o->hid[$k]))) {
                    continue;
                }
                $out[] = (string)$k;
            }
            return $out;
        }
        if ($o instanceof JsArray) {
            $out = [];
            for ($i = 0, $n = count($o->a); $i < $n; $i++) {
                $out[] = (string)$i;
            }
            return $out;
        }
        if (is_string($o)) {
            $out = [];
            for ($i = 0, $n = U16::len($o); $i < $n; $i++) {
                $out[] = (string)$i;
            }
            return $out;
        }
        return [];
    }

    /**
     * 反復の元。配列で返せるものは配列で、そうでなければ next() を持つイテレーターを返す。
     * @return array|JsObject
     */
    public static function iterSource(mixed $v): array|JsObject
    {
        if ($v instanceof JsArray) {
            return $v->a;
        }
        if (is_string($v)) {
            return $v === '' ? [] : mb_str_split($v, 1, 'UTF-8');
        }
        if ($v instanceof JsObject) {
            if ($v->c !== null && $v->c->typed !== 0) {
                return $v->c->typed < 0 ? JsProxy::iterSource($v) : $v->in;
            }
            for ($c = $v->c; $c !== null; $c = $c->parent) {
                if ($c === self::$classes['Map']) {
                    $out = [];
                    foreach ($v->in['k'] as $h => $key) {
                        $out[] = new JsArray([$key, $v->in['v'][$h]]);
                    }
                    return $out;
                }
                if ($c === self::$classes['Set']) {
                    return array_values($v->in);
                }
                if ($c === self::$classes['ListIterator']) {
                    $rest = array_slice($v->in[0], $v->in[1]);
                    $v->in[1] = count($v->in[0]);
                    return $rest;
                }
            }
            $m = self::get($v, Async::ITERATOR);
            if (Async::callable($m)) {
                $it = self::call($m, $v, []);
                if ($it instanceof JsObject) {
                    return $it->c === self::$classes['ListIterator'] ? self::iterSource($it) : $it;
                }
                throw self::err('TypeError', 'Result of the Symbol.iterator method is not an object');
            }
        }
        throw self::err('TypeError', self::typeOf($v) === 'object' && $v !== null ? 'object is not iterable' : self::toStr($v) . ' is not iterable');
    }

    /** for-of・スプレッド・配列の分割代入で使う、値の並び(最後まで取り出す)。 */
    public static function iterate(mixed $v): array
    {
        $s = self::iterSource($v);
        if (is_array($s)) {
            return $s;
        }
        $out = [];
        for (;;) {
            if (++self::$steps > self::$maxSteps) {
                self::step();
            }
            $r = self::invoke($s, 'next', []);
            if (self::truthy(self::get($r, 'done'))) {
                return $out;
            }
            $out[] = self::get($r, 'value');
            if (count($out) > self::MAX_ARRAY) {
                throw new LimitError('array too long');
            }
        }
    }

    // ------------------------------------------------------------ 呼び出し

    public static function call(mixed $f, mixed $this_, array $args): mixed
    {
        if ($f instanceof JsFunction) {
            return self::callJs($f, $this_, $args);
        }
        if ($f instanceof NativeFunction) {
            if (++self::$steps > self::$maxSteps) {
                self::step();
            }
            try {
                return ($f->fn)($args, $this_);
            } catch (\TypeError $e) {
                // 組み込みメソッドを別の種類の値に対して呼んだ場合など
                throw self::err('TypeError', "Illegal invocation of {$f->name}: " . $e->getMessage());
            }
        }
        if ($f instanceof JsClass) {
            throw self::err('TypeError', "Class constructor {$f->name} cannot be invoked without 'new'");
        }
        if ($f instanceof JsObject && $f->c !== null && $f->c->typed < 0) {
            return JsProxy::apply($f, $this_, $args);
        }
        throw self::err('TypeError', self::safeStr($f) . ' is not a function');
    }

    public static function callJs(JsFunction $f, mixed $this_, array $args): mixed
    {
        return $f->node->kind === 0 ? self::callBody($f, $this_, $args) : Async::invoke($f, $this_, $args);
    }

    /** 関数の本体を実行する(async・ジェネレーターの本体は Fiber の中からここを呼ぶ)。 */
    public static function callBody(JsFunction $f, mixed $this_, array $args): mixed
    {
        $n = $f->node;
        if (++self::$depth > self::$maxDepth) {
            self::$depth--;
            throw self::err('RangeError', 'Maximum call stack size exceeded');
        }
        if (++self::$steps > self::$maxSteps) {
            self::$depth--;
            self::step();
        }
        $env = new Env($f->env);
        if (!$n->arrow) {
            $env->v['this'] = $this_;
            if ($f->home !== null) {
                $env->v['%home'] = $f->home;
            }
            if ($n->usesArgs) {
                $env->v['arguments'] = new JsArray($args);
            }
        }
        $pf = self::$file;
        $pl = self::$line;
        self::$file = $n->file;
        try {
            if ($n->simple !== null) {
                $i = 0;
                $c = count($args);
                foreach ($n->simple as $name) {
                    $env->v[$name] = $i < $c ? $args[$i] : Undef::U;
                    $i++;
                }
            } else {
                $n->bindParams($env, $args);
            }
            $home = $f->home;
            if ($home !== null && $home->ctor === $f && $home->parent === null && $this_ instanceof JsObject) {
                // 基底クラスのコンストラクタ: 引数プロパティ、フィールド初期化、本体の順
                foreach ($n->props as $name) {
                    Box::put($this_, $this_->p[$name] = $env->v[$name]);
                }
                self::initFields($home, $this_);
            }
            if ($n->expr !== null) {
                return $n->expr->eval($env);
            }
            $r = $n->body->run($env);
            return $r instanceof Ret ? $r->v : Undef::U;
        } finally {
            self::$depth--;
            self::$file = $pf;
            self::$line = $pl;
        }
    }

    /** メソッド呼び出し `o.k(args)`。 */
    public static function invoke(mixed $o, mixed $k, array $args): mixed
    {
        if ($o instanceof JsObject) {
            $f = self::get($o, $k);
            if ($f === Undef::U) {
                throw self::err('TypeError', self::safeStr($k) . ' is not a function');
            }
            return self::call($f, $o, $args);
        }
        if (is_string($k)) {
            if ($o instanceof JsArray && isset(ArrayMethods::NAMES[$k])) {
                return ArrayMethods::call($o, $k, $args);
            }
            if (is_string($o) && isset(StringMethods::NAMES[$k])) {
                return StringMethods::call($o, $k, $args);
            }
            if ((is_int($o) || is_float($o)) && isset(NumberMethods::NAMES[$k])) {
                return NumberMethods::call($o, $k, $args);
            }
            if ($o instanceof JsFunction || $o instanceof NativeFunction) {
                switch ($k) {
                    case 'call':
                        return self::call($o, self::arg($args, 0), array_slice($args, 1));
                    case 'apply':
                        $list = self::arg($args, 1);
                        return self::call($o, self::arg($args, 0), $list instanceof JsArray ? $list->a : []);
                    case 'bind':
                        $bt = self::arg($args, 0);
                        $pre = array_slice($args, 1);
                        return new NativeFunction('bound', static fn(array $a, mixed $t) => self::call($o, $bt, array_merge($pre, $a)));
                }
            }
        }
        $f = self::get($o, $k);
        if ($f === Undef::U) {
            throw self::err('TypeError', self::safeStr($k) . ' is not a function');
        }
        return self::call($f, $o, $args);
    }

    public static function construct(mixed $c, array $args): mixed
    {
        if ($c instanceof JsObject && $c->c !== null && $c->c->typed < 0) {
            return JsProxy::construct($c, $args);
        }
        if ($c instanceof JsClass) {
            if (++self::$steps > self::$maxSteps) {
                self::step();
            }
            $o = new JsObject($c);
            self::init($c, $o, $args);
            return $o;
        }
        if ($c instanceof NativeFunction && isset($c->p['%new'])) {
            return ($c->p['%new'])($args);
        }
        if ($c instanceof JsFunction && !$c->node->arrow && $c->node->kind === 0) {
            // 古い書き方のコンストラクタ関数: function Foo() { this.x = 1 }
            $o = new JsObject();
            $o->proto = self::fnProto($c);
            $r = self::callBody($c, $o, $args);
            return $r instanceof JsObject || $r instanceof JsArray ? $r : $o;
        }
        throw self::err('TypeError', self::safeStr($c instanceof JsFunction ? ($c->node->name ?? 'function') : $c) . ' is not a constructor');
    }

    /** クラス $c のコンストラクタ処理を、既にあるオブジェクト $o に対して行う。 */
    public static function init(JsClass $c, JsObject $o, array $args): void
    {
        if ($c->native !== null) {
            ($c->native)($o, $args);
            return;
        }
        if ($c->ctor !== null) {
            self::callBody($c->ctor, $o, $args);
            return;
        }
        if ($c->parent !== null) {
            self::init($c->parent, $o, $args);
        }
        self::initFields($c, $o);
    }

    public static function initFields(JsClass $c, JsObject $o): void
    {
        if (!$c->fields) {
            return;
        }
        $env = new Env($c->env);
        $env->v['this'] = $o;
        $env->v['%home'] = $c;
        foreach ($c->fields as [$key, $keyExpr, $init]) {
            if ($keyExpr !== null) {
                $key = self::toKey($keyExpr->eval($env));
            }
            Box::put($o, $o->p[$key] = $init === null ? Undef::U : $init->eval($env));
        }
    }

    // ------------------------------------------------------------ モジュール

    /** @return array<string,mixed> エクスポートの表 */
    public static function import(string $spec, string $fromFile): array
    {
        if (!str_starts_with($spec, './') && !str_starts_with($spec, '../')) {
            if (isset(self::$modules[$spec])) {
                return self::$modules[$spec];
            }
            if (isset(self::$builtinFiles[$spec])) {
                return self::loadFile(self::$builtinFiles[$spec]);
            }
            if (isset(self::$internalModules[$spec])) {
                [$exports, $dir] = self::$internalModules[$spec];
                // 内部のモジュールは、NodePHP に組み込みの TS からだけ読み込める
                if (!str_starts_with($fromFile, $dir)) {
                    throw self::err('Error', "Cannot find module '{$spec}'");
                }
                if ($exports instanceof \Closure) {
                    $exports = $exports();
                    self::$internalModules[$spec][0] = $exports;
                }
                return $exports;
            }
            throw self::err('Error', "Cannot find module '{$spec}'");
        }
        if (self::$root === '' || self::$parser === null || str_contains($spec, "\0")) {
            throw self::err('Error', "Cannot find module '{$spec}'");
        }
        $base = dirname($fromFile) . '/' . $spec;
        $candidates = [$base, $base . '.ts', $base . '/index.ts'];
        if (str_ends_with($base, '.js')) {
            $candidates[] = substr($base, 0, -3) . '.ts';
        }
        foreach ($candidates as $cand) {
            $real = realpath($cand);
            if ($real !== false && is_file($real) && str_starts_with($real, self::$root . '/') && str_ends_with($real, '.ts')) {
                return self::loadFile($real);
            }
        }
        throw self::err('Error', "Cannot find module '{$spec}'");
    }

    /** @return array<string,mixed> */
    public static function loadFile(string $real): array
    {
        if (isset(self::$loaded[$real])) {
            return self::$loaded[$real];
        }
        self::$loaded[$real] = []; // 循環 import のときは空の表を返す
        $prog = Builder::build((self::$parser)($real));
        $pf = self::$file;
        $pl = self::$line;
        try {
            $exports = $prog->run(new Env(self::$global));
        } finally {
            self::$file = $pf;
            self::$line = $pl;
        }
        return self::$loaded[$real] = $exports;
    }

    // ------------------------------------------------------------ console

    public static function console(string $level, array $args): void
    {
        $parts = [];
        foreach ($args as $a) {
            $parts[] = is_string($a) ? $a : self::inspect($a, 0, []);
        }
        $text = implode(' ', $parts);
        if (self::$out !== null) {
            (self::$out)($level, $text);
        } else {
            echo $text, "\n";
        }
    }

    /** Node.js の console.log に近い表示(単純な値のみ一致を目指す)。 */
    public static function inspect(mixed $v, int $depth, array $seen): string
    {
        if ($v instanceof JsObject && $v->c !== null && $v->c->typed < 0) {
            return self::inspect(JsProxy::target($v), $depth, $seen); // Node.js と同じく、中身(target)を表示する
        }
        if ($v instanceof JsBigInt) {
            return $v->v . 'n';
        }
        if (is_string($v)) {
            return "'" . str_replace(['\\', "'", "\n"], ['\\\\', "\\'", '\\n'], $v) . "'";
        }
        if ($v instanceof JsArray || $v instanceof JsObject) {
            $id = spl_object_id($v);
            if (isset($seen[$id])) {
                return '[Circular *1]';
            }
            $seen[$id] = true;
            if ($v instanceof JsArray) {
                if (!$v->a) {
                    return '[]';
                }
                if ($depth > 2) {
                    return '[Array]';
                }
                $parts = [];
                foreach ($v->a as $x) {
                    $parts[] = self::inspect($x, $depth + 1, $seen);
                }
                return '[ ' . implode(', ', $parts) . ' ]';
            }
            $prefix = '';
            if ($v->c !== null) {
                for ($c = $v->c; $c !== null; $c = $c->parent) {
                    if ($c === (self::$classes['Error'] ?? null)) {
                        return self::safeStr($v);
                    }
                }
                if ($v->c === (self::$classes['Map'] ?? null)) {
                    $parts = [];
                    foreach ($v->in['k'] as $h => $key) {
                        $parts[] = self::inspect($key, $depth + 1, $seen) . ' => ' . self::inspect($v->in['v'][$h], $depth + 1, $seen);
                    }
                    return 'Map(' . count($parts) . ') {' . ($parts ? ' ' . implode(', ', $parts) . ' ' : '') . '}';
                }
                if ($v->c === (self::$classes['Set'] ?? null)) {
                    $parts = [];
                    foreach ($v->in as $x) {
                        $parts[] = self::inspect($x, $depth + 1, $seen);
                    }
                    return 'Set(' . count($parts) . ') {' . ($parts ? ' ' . implode(', ', $parts) . ' ' : '') . '}';
                }
                if ($v->c === (self::$classes['Date'] ?? null)) {
                    return self::safeStr(self::invoke($v, 'toISOString', []));
                }
                $prefix = $v->c->name . ' ';
            }
            if ($v->c !== null && $v->c->typed !== 0) {
                return TypedArray::inspect($v, $depth, $seen);
            }
            if ($v->proto === false && $v->c === null && $v !== self::$objectProto) {
                $prefix = '[Object: null prototype] ';
            }
            if (!$v->p) {
                return $prefix . '{}';
            }
            if ($depth > 2) {
                return '[Object]';
            }
            $parts = [];
            foreach ($v->p as $k => $x) {
                $k = (string)$k;
                if ($k !== '' && $k[0] === "\0") {
                    continue;
                }
                if ($x instanceof Accessor) {
                    $x = '[Getter]';
                }
                $name = preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*$/', $k) ? $k : "'" . $k . "'";
                $parts[] = $name . ': ' . self::inspect($x, $depth + 1, $seen);
            }
            return $prefix . '{ ' . implode(', ', $parts) . ' }';
        }
        if (is_float($v) && $v == 0.0 && fdiv(1.0, $v) < 0) {
            return '-0';
        }
        if ($v instanceof JsClass) {
            return "[class {$v->name}" . ($v->parent ? " extends {$v->parent->name}" : '') . ']';
        }
        if ($v instanceof JsFunction) {
            $n = $v->node->name ?? '';
            return $n === '' ? '[Function (anonymous)]' : "[Function: {$n}]";
        }
        if ($v instanceof NativeFunction) {
            return "[Function: {$v->name}]";
        }
        return self::toStr($v);
    }
}
