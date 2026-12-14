<?php
declare(strict_types=1);

namespace LogicPHP\LogicChain;

/**
 * 型付き配列(Uint8Array など)と TextEncoder / TextDecoder。
 *
 * 型付き配列は、クラスの typed が 0 でない JsObject で、要素を ->in に PHP のリストで持つ。
 * 書き込むときに要素の型へ変換する(Uint8Array に 300 を入れると 44 になる)。
 * 実用の範囲に絞っている: ArrayBuffer を共有しないので、subarray は Node.js と違って写しを返す。
 */
final class TypedArray
{
    /** 名前 => [種類, 1 要素のバイト数] */
    public const KINDS = [
        'Int8Array' => [1, 1], 'Uint8Array' => [2, 1], 'Uint8ClampedArray' => [3, 1],
        'Int16Array' => [4, 2], 'Uint16Array' => [5, 2], 'Int32Array' => [6, 4], 'Uint32Array' => [7, 4],
        'Float32Array' => [8, 4], 'Float64Array' => [9, 8],
    ];

    /** 元の配列のメソッドに任せ、結果をそのまま返すもの */
    private const READ = [
        'join' => 1, 'indexOf' => 1, 'lastIndexOf' => 1, 'includes' => 1, 'find' => 1, 'findIndex' => 1,
        'findLast' => 1, 'findLastIndex' => 1, 'forEach' => 1, 'reduce' => 1, 'reduceRight' => 1, 'some' => 1,
        'every' => 1, 'at' => 1, 'keys' => 1, 'values' => 1, 'entries' => 1, 'toString' => 1,
    ];
    /** 結果の配列を、同じ種類の新しい型付き配列にして返すもの */
    private const COPY = ['map' => 1, 'filter' => 1, 'slice' => 1, 'toSorted' => 1, 'toReversed' => 1, 'with' => 1];
    /** その場で書き換えるもの */
    private const INPLACE = ['reverse' => 1, 'sort' => 1, 'fill' => 1, 'copyWithin' => 1];

    private static function fn(string $name, \Closure $f): NativeFunction
    {
        return new NativeFunction($name, $f);
    }

    /** 値を種類 $kind の要素に変換する。 */
    public static function coerce(int $kind, mixed $v): int|float
    {
        $n = Rt::toNum($v);
        if ($kind === 9) {
            return $n;
        }
        if ($kind === 8) {
            return Rt::normNum(unpack('g', pack('g', (float)$n))[1]);
        }
        if ($kind === 3) {
            if (is_float($n) && is_nan($n)) {
                return 0;
            }
            return (int)round(max(0, min(255, $n)), 0, PHP_ROUND_HALF_EVEN);
        }
        $x = Rt::toInt32($n);
        return match ($kind) {
            1 => (($x & 0xFF) ^ 0x80) - 0x80,
            2 => $x & 0xFF,
            4 => (($x & 0xFFFF) ^ 0x8000) - 0x8000,
            5 => $x & 0xFFFF,
            6 => $x,
            7 => $x & 0xFFFFFFFF,
        };
    }

    /** 種類 $name の型付き配列を、要素の並び(変換ずみ)から作る。 */
    public static function make(string $name, array $items): JsObject
    {
        $o = new JsObject(Rt::$classes[$name]);
        $o->in = $items;
        return $o;
    }

    private static function from(JsClass $c, mixed $src): array
    {
        $kind = $c->typed;
        if ($src === Undef::U || $src === null) {
            return [];
        }
        if (is_int($src) || is_float($src)) {
            if (!is_int($src) && $src != floor($src) || $src < 0) {
                throw Rt::err('RangeError', 'Invalid typed array length: ' . Rt::toStr($src));
            }
            if ($src > Rt::MAX_ARRAY) {
                throw new LimitError('array too long');
            }
            return array_fill(0, (int)$src, $kind >= 8 ? 0 : 0);
        }
        if ($src instanceof JsObject && $src->c !== null && $src->c->typed !== 0) {
            $items = $src->in;
        } elseif ($src instanceof JsObject && $src->c === null && isset($src->p['length'])) {
            $n = (int)Rt::toNum($src->p['length']);
            if ($n > Rt::MAX_ARRAY) {
                throw new LimitError('array too long');
            }
            $items = [];
            for ($i = 0; $i < $n; $i++) {
                $items[] = Rt::get($src, $i);
            }
        } elseif ($src instanceof JsArray || $src instanceof JsObject) {
            $items = Rt::iterate($src);
        } else {
            throw Rt::err('TypeError', 'invalid argument for typed array');
        }
        foreach ($items as $i => $x) {
            $items[$i] = self::coerce($kind, $x);
        }
        return $items;
    }

    public static function get(JsObject $o, int|string $k): mixed
    {
        if ($k === 'length') {
            return count($o->in);
        }
        return $o->in[$k] ?? Undef::U;
    }

    public static function set(JsObject $o, int $k, mixed $v): void
    {
        if ($k >= 0 && $k < count($o->in)) {
            $o->in[$k] = self::coerce($o->c->typed, $v);
        }
    }

    public static function inspect(JsObject $o, int $depth, array $seen): string
    {
        $parts = [];
        foreach ($o->in as $x) {
            $parts[] = Rt::inspect($x, $depth + 1, $seen);
        }
        return $o->c->name . '(' . count($parts) . ') ' . ($parts ? '[ ' . implode(', ', $parts) . ' ]' : '[]');
    }

    /** 元の配列のメソッドを、型付き配列に対して動かす。 */
    private static function method(JsObject $t, string $name, array $a): mixed
    {
        $tmp = new JsArray($t->in);
        if ($name === 'sort' || $name === 'toSorted') {
            if (Rt::arg($a, 0) === Undef::U) {
                $sorted = $t->in;
                sort($sorted);
                if ($name === 'toSorted') {
                    return self::make($t->c->name, $sorted);
                }
                $t->in = $sorted;
                return $t;
            }
        }
        $r = ArrayMethods::call($tmp, $name, $a);
        if (isset(self::READ[$name])) {
            return $r;
        }
        $kind = $t->c->typed;
        $conv = static fn(array $xs): array => array_map(static fn($x) => self::coerce($kind, $x), $xs);
        if (isset(self::INPLACE[$name])) {
            $t->in = $conv($tmp->a);
            return $t;
        }
        return self::make($t->c->name, $conv($r instanceof JsArray ? $r->a : []));
    }

    public static function install(Env $g): void
    {
        $methods = [];
        foreach (self::READ + self::COPY + self::INPLACE as $name => $_) {
            $methods[$name] = self::fn($name, static fn(array $a, JsObject $t) => self::method($t, $name, $a));
        }
        $methods['subarray'] = self::fn('subarray', static fn(array $a, JsObject $t) => self::method($t, 'slice', $a));
        $methods['set'] = self::fn('set', static function (array $a, JsObject $t) {
            $src = self::from($t->c, Rt::arg($a, 0));
            $off = (int)Rt::toNum(Rt::arg($a, 1) === Undef::U ? 0 : Rt::arg($a, 1));
            if ($off < 0 || $off + count($src) > count($t->in)) {
                throw Rt::err('RangeError', 'offset is out of bounds');
            }
            foreach ($src as $i => $x) {
                $t->in[$off + $i] = $x;
            }
            return Undef::U;
        });
        foreach (self::KINDS as $name => [$kind, $bytes]) {
            $c = new JsClass($name);
            $c->typed = $kind;
            $c->native = static function (JsObject $o, array $a) use ($c): void {
                $o->in = self::from($c, Rt::arg($a, 0));
            };
            $c->methods = $methods;
            $c->getters = [
                'byteLength' => self::fn('byteLength', static fn(array $a, JsObject $t) => count($t->in) * $bytes),
                'BYTES_PER_ELEMENT' => self::fn('BYTES_PER_ELEMENT', static fn() => $bytes),
            ];
            $c->p = [
                'BYTES_PER_ELEMENT' => $bytes,
                'from' => self::fn('from', static function (array $a) use ($c) {
                    $f = Rt::arg($a, 1);
                    $items = Rt::iterate(Rt::arg($a, 0));
                    if ($f !== Undef::U) {
                        foreach ($items as $i => $x) {
                            $items[$i] = Rt::call($f, Undef::U, [$x, $i]);
                        }
                    }
                    return self::make($c->name, self::from($c, new JsArray($items)));
                }),
                'of' => self::fn('of', static fn(array $a) => self::make($c->name, self::from($c, new JsArray($a)))),
            ];
            Rt::$classes[$name] = $g->v[$name] = $c;
        }

        // ---- TextEncoder / TextDecoder(UTF-8 だけ)
        $enc = new JsClass('TextEncoder');
        $enc->native = static function (JsObject $o, array $a): void {
        };
        $enc->getters = ['encoding' => self::fn('encoding', static fn() => 'utf-8')];
        $enc->methods = [
            'encode' => self::fn('encode', static function (array $a) {
                $s = Rt::arg($a, 0);
                $s = $s === Undef::U ? '' : Rt::toStr($s);
                return self::make('Uint8Array', $s === '' ? [] : array_values(unpack('C*', $s)));
            }),
        ];
        Rt::$classes['TextEncoder'] = $g->v['TextEncoder'] = $enc;

        $dec = new JsClass('TextDecoder');
        $dec->native = static function (JsObject $o, array $a): void {
            $label = Rt::arg($a, 0);
            $label = $label === Undef::U ? 'utf-8' : strtolower(trim(Rt::toStr($label)));
            if ($label !== 'utf-8' && $label !== 'utf8' && $label !== 'unicode-1-1-utf-8') {
                throw Rt::err('RangeError', "The \"{$label}\" encoding is not supported");
            }
            $o->in = 'utf-8';
        };
        $dec->getters = ['encoding' => self::fn('encoding', static fn() => 'utf-8')];
        $dec->methods = [
            'decode' => self::fn('decode', static function (array $a) {
                $src = Rt::arg($a, 0);
                if ($src === Undef::U) {
                    return '';
                }
                if (!$src instanceof JsObject || $src->c === null || $src->c->typed === 0) {
                    throw Rt::err('TypeError', 'The "input" argument must be an instance of ArrayBuffer or ArrayBufferView');
                }
                if (!$src->in) {
                    return '';
                }
                if ($src->c->typed <= 3) {
                    $bytes = pack('C*', ...$src->in);
                } else {
                    // 要素を、メモリ上の並び(リトルエンディアン)のバイト列にする
                    $fmt = match ($src->c->typed) { 4, 5 => 'v*', 6, 7 => 'V*', 8 => 'g*', 9 => 'e*' };
                    $bytes = pack($fmt, ...$src->in);
                }
                if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
                    $bytes = substr($bytes, 3);
                }
                if (mb_check_encoding($bytes, 'UTF-8')) {
                    return $bytes;
                }
                $prev = mb_substitute_character();
                mb_substitute_character(0xFFFD);
                $r = mb_convert_encoding($bytes, 'UTF-8', 'UTF-8');
                mb_substitute_character($prev);
                return $r;
            }),
        ];
        Rt::$classes['TextDecoder'] = $g->v['TextDecoder'] = $dec;
    }
}
