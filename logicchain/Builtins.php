<?php
declare(strict_types=1);

namespace LogicPHP\LogicChain;

/**
 * TS から使える組み込み(グローバル関数・オブジェクト・クラス)の登録表。
 * ここに書いたものだけが呼べる。PHP の関数を名前で呼び出す仕組みは無い。
 */
final class Builtins
{
    private static function fn(string $name, \Closure $f, array $p = []): NativeFunction
    {
        return new NativeFunction($name, $f, $p);
    }

    /** @param array<string,mixed> $props */
    private static function obj(array $props): JsObject
    {
        $o = new JsObject();
        $o->p = $props;
        return $o;
    }

    public static function install(Env $g): void
    {
        self::installErrors($g);
        self::installCollections($g);
        self::installDate($g);
        self::installRegExp($g);
        TypedArray::install($g);
        JsProxy::install($g);

        $g->v['NaN'] = NAN;
        $g->v['Infinity'] = INF;

        $console = [];
        foreach (['log', 'info', 'warn', 'error', 'debug'] as $level) {
            $console[$level] = self::fn($level, static function (array $a) use ($level) {
                Rt::console($level, $a);
                return Undef::U;
            });
        }
        $g->v['console'] = self::obj($console);

        $g->v['Math'] = self::obj(self::math());
        $g->v['JSON'] = self::obj([
            'stringify' => self::fn('stringify', static function (array $a) {
                $ind = Rt::arg($a, 2);
                if (is_int($ind) || is_float($ind)) {
                    $ind = str_repeat(' ', max(0, min(10, (int)$ind)));
                } elseif (is_string($ind)) {
                    $ind = substr($ind, 0, 10);
                } else {
                    $ind = '';
                }
                $rep = Rt::arg($a, 1);
                $allow = null;
                $fn = null;
                if ($rep instanceof JsArray) {
                    $allow = [];
                    foreach ($rep->a as $k) {
                        if (is_string($k) || is_int($k) || is_float($k)) {
                            $allow[Rt::toStr($k)] = true;
                        }
                    }
                } elseif (Async::callable($rep)) {
                    $fn = $rep;
                }
                $root = new JsObject();
                $root->p[''] = Rt::arg($a, 0);
                return Json::stringify(Rt::arg($a, 0), $ind, '', 0, $allow, $fn, $root, '') ?? Undef::U;
            }),
            'parse' => self::fn('parse', static function (array $a) {
                $v = Json::parse(Rt::toStr(Rt::arg($a, 0)));
                $reviver = Rt::arg($a, 1);
                if (!Async::callable($reviver)) {
                    return $v;
                }
                $root = new JsObject();
                $root->p[''] = $v;
                return Json::revive($root, '', $reviver);
            }),
        ]);

        $parseInt = self::fn('parseInt', static function (array $a) {
            $s = trim(Rt::toStr(Rt::arg($a, 0)));
            $radix = Rt::arg($a, 1);
            $radix = $radix === Undef::U ? 0 : (int)Rt::toNum($radix);
            $neg = false;
            if ($s !== '' && ($s[0] === '-' || $s[0] === '+')) {
                $neg = $s[0] === '-';
                $s = substr($s, 1);
            }
            if (($radix === 0 || $radix === 16) && (str_starts_with($s, '0x') || str_starts_with($s, '0X'))) {
                $s = substr($s, 2);
                $radix = 16;
            }
            if ($radix === 0) {
                $radix = 10;
            }
            if ($radix < 2 || $radix > 36) {
                return NAN;
            }
            $digits = substr('0123456789abcdefghijklmnopqrstuvwxyz', 0, $radix);
            $n = strspn(strtolower($s), $digits);
            if ($n === 0) {
                return NAN;
            }
            $s = strtolower(substr($s, 0, $n));
            if ($radix === 10) {
                $v = strlen($s) <= 15 ? (int)$s : (float)$s;
            } else {
                $v = 0;
                for ($i = 0; $i < $n; $i++) {
                    $v = $v * $radix + strpos($digits, $s[$i]);
                }
            }
            return $neg ? -$v : $v;
        });
        $parseFloat = self::fn('parseFloat', static function (array $a) {
            $s = ltrim(Rt::toStr(Rt::arg($a, 0)));
            if (preg_match('/^[+-]?(?:\d+\.?\d*(?:[eE][+-]?\d+)?|\.\d+(?:[eE][+-]?\d+)?)/', $s, $m)) {
                return Rt::normNum((float)$m[0]);
            }
            if (preg_match('/^([+-]?)Infinity/', $s, $m)) {
                return $m[1] === '-' ? -INF : INF;
            }
            return NAN;
        });
        $isInt = static fn(mixed $v) => is_int($v) || (is_float($v) && is_finite($v) && $v == floor($v));
        $g->v['parseInt'] = $parseInt;
        $g->v['parseFloat'] = $parseFloat;
        $g->v['isNaN'] = self::fn('isNaN', static fn(array $a) => is_nan((float)Rt::toNum(Rt::arg($a, 0))));
        $g->v['isFinite'] = self::fn('isFinite', static fn(array $a) => is_finite((float)Rt::toNum(Rt::arg($a, 0))));
        $g->v['BigInt'] = self::fn('BigInt', static function (array $a) {
            $v = Rt::arg($a, 0);
            if ($v instanceof JsBigInt) {
                return $v;
            }
            if (is_bool($v)) {
                return new JsBigInt($v ? '1' : '0');
            }
            if (is_int($v)) {
                return new JsBigInt((string)$v);
            }
            if (is_float($v)) {
                if (!is_finite($v) || floor($v) !== $v) {
                    throw Rt::err('RangeError', 'The number ' . Rt::numStr($v) . ' cannot be converted to a BigInt because it is not an integer');
                }
                return new JsBigInt(sprintf('%.0f', $v));
            }
            if (is_string($v)) {
                $r = BigNum::parseInt($v);
                if ($r === null) {
                    throw Rt::err('SyntaxError', "Cannot convert {$v} to a BigInt");
                }
                return new JsBigInt($r);
            }
            throw Rt::err('TypeError', 'Cannot convert ' . Rt::toStr($v) . ' to a BigInt');
        }, [
            'asIntN' => self::fn('asIntN', static function (array $a) {
                $bits = (int)Rt::toNum(Rt::arg($a, 0));
                $v = Rt::arg($a, 1);
                if (!$v instanceof JsBigInt) {
                    throw Rt::err('TypeError', 'Cannot convert to a BigInt');
                }
                $m = BigNum::ipow('2', (string)$bits);
                $r = BigNum::idiv($v->v, $m)[1];
                if ($r[0] === '-') {
                    $r = BigNum::iadd($r, $m);
                }
                if ($bits > 0 && BigNum::icmp($r, BigNum::ipow('2', (string)($bits - 1))) >= 0) {
                    $r = BigNum::isub($r, $m);
                }
                return new JsBigInt($bits === 0 ? '0' : $r);
            }),
            'asUintN' => self::fn('asUintN', static function (array $a) {
                $bits = (int)Rt::toNum(Rt::arg($a, 0));
                $v = Rt::arg($a, 1);
                if (!$v instanceof JsBigInt) {
                    throw Rt::err('TypeError', 'Cannot convert to a BigInt');
                }
                $m = BigNum::ipow('2', (string)$bits);
                $r = BigNum::idiv($v->v, $m)[1];
                return new JsBigInt($r[0] === '-' ? BigNum::iadd($r, $m) : $r);
            }),
        ]);
        $g->v['Number'] = self::fn('Number', static fn(array $a) => $a ? ($a[0] instanceof JsBigInt ? Rt::normNum((float)$a[0]->v) : Rt::toNum($a[0])) : 0, [
            'isInteger' => self::fn('isInteger', static fn(array $a) => $isInt(Rt::arg($a, 0))),
            'isSafeInteger' => self::fn('isSafeInteger', static fn(array $a) => $isInt($v = Rt::arg($a, 0)) && abs($v) <= 9007199254740991),
            'isFinite' => self::fn('isFinite', static fn(array $a) => (is_int($v = Rt::arg($a, 0)) || is_float($v)) && is_finite((float)$v)),
            'isNaN' => self::fn('isNaN', static fn(array $a) => is_float($v = Rt::arg($a, 0)) && is_nan($v)),
            'parseInt' => $parseInt,
            'parseFloat' => $parseFloat,
            'MAX_SAFE_INTEGER' => 9007199254740991,
            'MIN_SAFE_INTEGER' => -9007199254740991,
            'MAX_VALUE' => PHP_FLOAT_MAX,
            'MIN_VALUE' => 5e-324,
            'EPSILON' => PHP_FLOAT_EPSILON,
            'POSITIVE_INFINITY' => INF,
            'NEGATIVE_INFINITY' => -INF,
            'NaN' => NAN,
        ]);
        $g->v['String'] = self::fn('String', static fn(array $a) => $a ? Rt::toStr($a[0]) : '', [
            'fromCharCode' => self::fn('fromCharCode', static function (array $a) {
                $units = [];
                foreach ($a as $c) {
                    $units[] = Rt::toInt32($c) & 0xFFFF;
                }
                return U16::fromUnits($units);
            }),
        ]);
        $g->v['Boolean'] = self::fn('Boolean', static fn(array $a) => Rt::truthy(Rt::arg($a, 0)));

        $g->v['Array'] = self::fn('Array', static fn(array $a) => self::newArray($a), [
            '%new' => static fn(array $a) => self::newArray($a),
            'isArray' => self::fn('isArray', static fn(array $a) => ($v = Rt::arg($a, 0)) instanceof JsArray || ($v instanceof JsObject && $v->c !== null && $v->c->typed < 0 && JsProxy::target($v) instanceof JsArray)),
            'of' => self::fn('of', static fn(array $a) => new JsArray($a)),
            'from' => self::fn('from', static function (array $a) {
                $src = Rt::arg($a, 0);
                if ($src instanceof JsObject && $src->c === null && isset($src->p['length'])) {
                    $n = (int)Rt::toNum($src->p['length']);
                    if ($n > Rt::MAX_ARRAY) {
                        throw new LimitError('array too long');
                    }
                    $items = [];
                    for ($i = 0; $i < $n; $i++) {
                        $items[] = Rt::get($src, $i);
                    }
                } else {
                    $items = Rt::iterate($src);
                }
                $f = Rt::arg($a, 1);
                if ($f !== Undef::U) {
                    foreach ($items as $i => $x) {
                        $items[$i] = Rt::call($f, Undef::U, [$x, $i]);
                    }
                }
                return new JsArray($items);
            }),
        ]);

        $toObj = static function (mixed $v): mixed {
            if ($v === null || $v === Undef::U) {
                throw Rt::err('TypeError', 'Cannot convert undefined or null to object');
            }
            return $v;
        };
        $g->v['Object'] = self::fn('Object', static fn(array $a) => ($v = Rt::arg($a, 0)) === Undef::U || $v === null ? new JsObject() : $v, [
            '%new' => static fn(array $a) => new JsObject(),
            'keys' => self::fn('keys', static fn(array $a) => new JsArray(Rt::keys($toObj(Rt::arg($a, 0))))),
            'values' => self::fn('values', static function (array $a) use ($toObj) {
                $o = $toObj(Rt::arg($a, 0));
                return new JsArray($o instanceof JsObject ? array_map(static fn(string $k) => Rt::get($o, $k), Rt::keys($o)) : ($o instanceof JsArray ? $o->a : (is_string($o) ? Rt::iterate($o) : [])));
            }),
            'entries' => self::fn('entries', static function (array $a) use ($toObj) {
                $o = $toObj(Rt::arg($a, 0));
                $out = [];
                foreach (Rt::keys($o) as $k) {
                    $out[] = new JsArray([$k, Rt::get($o, $k)]);
                }
                return new JsArray($out);
            }),
            'assign' => self::fn('assign', static function (array $a) use ($toObj) {
                $t = $toObj(Rt::arg($a, 0));
                foreach (array_slice($a, 1) as $src) {
                    foreach (Rt::keys($src) as $k) {
                        Rt::set($t, $k, Rt::get($src, $k));
                    }
                }
                return $t;
            }),
            'fromEntries' => self::fn('fromEntries', static function (array $a) {
                $o = new JsObject();
                foreach (Rt::iterate(Rt::arg($a, 0)) as $pair) {
                    $o->p[Rt::toKey(Rt::get($pair, 0))] = Rt::get($pair, 1);
                }
                return $o;
            }),
            'freeze' => self::fn('freeze', static fn(array $a) => Rt::arg($a, 0)),
            'create' => self::fn('create', static function (array $a) {
                $o = new JsObject();
                Rt::setProto($o, Rt::arg($a, 0));
                $props = Rt::arg($a, 1);
                if ($props instanceof JsObject) {
                    $define = Rt::get(Rt::$global->v['Object'], 'defineProperty');
                    foreach (Rt::keys($props) as $k) {
                        Rt::call($define, Undef::U, [$o, $k, Rt::get($props, $k)]);
                    }
                }
                return $o;
            }),
            'getPrototypeOf' => self::fn('getPrototypeOf', static fn(array $a) => Rt::protoOf(Rt::arg($a, 0))),
            'setPrototypeOf' => self::fn('setPrototypeOf', static function (array $a) {
                $o = Rt::arg($a, 0);
                if ($o instanceof JsObject) {
                    Rt::setProto($o, Rt::arg($a, 1));
                }
                return $o;
            }),
            'hasOwn' => self::fn('hasOwn', static function (array $a) {
                $o = Rt::arg($a, 0);
                $k = Rt::toKey(Rt::arg($a, 1));
                return $o instanceof JsObject ? array_key_exists($k, $o->p) : ($o instanceof JsArray && is_int($k) && $k >= 0 && $k < count($o->a));
            }),
        ]);

        $g->v['encodeURIComponent'] = self::fn('encodeURIComponent', static fn(array $a) => str_replace(['%21', '%27', '%28', '%29', '%2A'], ['!', "'", '(', ')', '*'], rawurlencode(Rt::toStr(Rt::arg($a, 0)))));
        $g->v['decodeURIComponent'] = self::fn('decodeURIComponent', static fn(array $a) => rawurldecode(Rt::toStr(Rt::arg($a, 0))));
    }

    private static function newArray(array $a): JsArray
    {
        if (count($a) === 1 && (is_int($a[0]) || is_float($a[0]))) {
            $n = $a[0];
            if (!is_int($n) || $n < 0 || $n > Rt::MAX_ARRAY) {
                throw Rt::err('RangeError', 'Invalid array length');
            }
            return new JsArray(array_fill(0, $n, Undef::U));
        }
        return new JsArray($a);
    }

    private static function math(): array
    {
        $num = static fn(array $a, int $i = 0): float => (float)Rt::toNum(Rt::arg($a, $i));
        $f1 = static fn(string $name, \Closure $f) => self::fn($name, static fn(array $a) => Rt::normNum($f((float)Rt::toNum(Rt::arg($a, 0)))));
        $m = [
            'PI' => M_PI, 'E' => M_E, 'LN2' => M_LN2, 'LN10' => M_LN10, 'LOG2E' => M_LOG2E, 'LOG10E' => M_LOG10E,
            'SQRT2' => M_SQRT2, 'SQRT1_2' => M_SQRT1_2,
            'floor' => $f1('floor', floor(...)),
            'ceil' => $f1('ceil', ceil(...)),
            'round' => $f1('round', static fn(float $x) => floor($x + 0.5)),
            'trunc' => $f1('trunc', static fn(float $x) => $x < 0 ? ceil($x) : floor($x)),
            'sqrt' => $f1('sqrt', static fn(float $x) => $x < 0 ? NAN : sqrt($x)),
            'cbrt' => $f1('cbrt', static fn(float $x) => $x < 0 ? -((-$x) ** (1 / 3)) : $x ** (1 / 3)),
            'exp' => $f1('exp', exp(...)),
            'log' => $f1('log', static fn(float $x) => $x < 0 ? NAN : ($x == 0 ? -INF : log($x))),
            'log2' => $f1('log2', static fn(float $x) => $x < 0 ? NAN : ($x == 0 ? -INF : log($x, 2))),
            'log10' => $f1('log10', static fn(float $x) => $x < 0 ? NAN : ($x == 0 ? -INF : log10($x))),
            'sin' => $f1('sin', sin(...)), 'cos' => $f1('cos', cos(...)), 'tan' => $f1('tan', tan(...)),
            'asin' => $f1('asin', asin(...)), 'acos' => $f1('acos', acos(...)), 'atan' => $f1('atan', atan(...)),
            'abs' => self::fn('abs', static fn(array $a) => abs(Rt::toNum(Rt::arg($a, 0)))),
            'sign' => self::fn('sign', static fn(array $a) => is_nan($x = $num($a)) ? NAN : ($x <=> 0.0)),
            'imul' => self::fn('imul', static fn(array $a) => Rt::toInt32(Rt::toInt32(Rt::arg($a, 0)) * Rt::toInt32(Rt::arg($a, 1)))),
            'atan2' => self::fn('atan2', static fn(array $a) => atan2($num($a), $num($a, 1))),
            'pow' => self::fn('pow', static fn(array $a) => Rt::pow(Rt::toNum(Rt::arg($a, 0)), Rt::toNum(Rt::arg($a, 1)))),
            'random' => self::fn('random', static fn(array $a) => mt_rand() / (mt_getrandmax() + 1)),
            'hypot' => self::fn('hypot', static function (array $a) {
                $s = 0.0;
                foreach ($a as $x) {
                    $s += (float)Rt::toNum($x) ** 2;
                }
                return Rt::normNum(sqrt($s));
            }),
        ];
        foreach (['min' => INF, 'max' => -INF] as $name => $start) {
            $m[$name] = self::fn($name, static function (array $a) use ($name, $start) {
                $r = $start;
                foreach ($a as $x) {
                    $x = Rt::toNum($x);
                    if (is_float($x) && is_nan($x)) {
                        return NAN;
                    }
                    if ($name === 'min' ? $x < $r : $x > $r) {
                        $r = $x;
                    }
                }
                return $r;
            });
        }
        return $m;
    }

    // ------------------------------------------------------------ Error

    private static function installErrors(Env $g): void
    {
        $base = null;
        foreach (['Error', 'TypeError', 'RangeError', 'SyntaxError', 'ReferenceError', 'EvalError', 'URIError'] as $name) {
            $c = new JsClass($name);
            $c->parent = $base;
            $c->native = static function (JsObject $o, array $a): void {
                $msg = Rt::arg($a, 0);
                $o->in = ['message' => $msg === Undef::U ? '' : Rt::toStr($msg)];
                $opt = Rt::arg($a, 1);
                if ($opt instanceof JsObject && array_key_exists('cause', $opt->p)) {
                    $o->p['cause'] = $opt->p['cause'];
                }
            };
            $c->getters['name'] = self::fn('name', static fn(array $a, mixed $t) => $name);
            if ($base === null) {
                $base = $c;
                $c->getters['message'] = self::fn('message', static fn(array $a, mixed $t) => $t instanceof JsObject && is_array($t->in) ? ($t->in['message'] ?? '') : '');
                $c->getters['stack'] = self::fn('stack', static fn(array $a, mixed $t) => Rt::toStr($t) . "\n    at <nodephp>");
                $c->methods['toString'] = self::fn('toString', static function (array $a, mixed $t) {
                    $n = Rt::toStr(Rt::get($t, 'name'));
                    $m = Rt::toStr(Rt::get($t, 'message'));
                    return $m === '' ? $n : ($n === '' ? $m : "{$n}: {$m}");
                });
            }
            Rt::$classes[$name] = $c;
            $g->v[$name] = $c;
        }
    }

    // ------------------------------------------------------------ Map / Set

    /** Map と Set のキーの同一性(SameValueZero)を PHP の配列キーにする。 */
    public static function hash(mixed $k): string
    {
        return match (true) {
            is_string($k) => 's' . $k,
            is_int($k) => 'n' . $k,
            is_float($k) => 'n' . Rt::numStr($k),
            is_bool($k) => $k ? 't' : 'f',
            $k instanceof JsBigInt => 'b' . $k->v,
            $k === null => 'l',
            $k === Undef::U => 'u',
            default => 'o' . spl_object_id($k),
        };
    }

    private static function installCollections(Env $g): void
    {
        $map = new JsClass('Map');
        $map->native = static function (JsObject $o, array $a): void {
            $o->in = ['k' => [], 'v' => []];
            $src = Rt::arg($a, 0);
            if ($src !== Undef::U && $src !== null) {
                foreach (Rt::iterate($src) as $pair) {
                    $key = Rt::get($pair, 0);
                    $h = self::hash($key);
                    $o->in['k'][$h] = $key;
                    $o->in['v'][$h] = Rt::get($pair, 1);
                }
            }
        };
        $map->getters['size'] = self::fn('size', static fn(array $a, JsObject $t) => count($t->in['k']));
        $map->methods = [
            'get' => self::fn('get', static function (array $a, JsObject $t) {
                $h = self::hash(Rt::arg($a, 0));
                return array_key_exists($h, $t->in['v']) ? $t->in['v'][$h] : Undef::U;
            }),
            'set' => self::fn('set', static function (array $a, JsObject $t) {
                $key = Rt::arg($a, 0);
                $h = self::hash($key);
                if (!isset($t->in['k'][$h]) && count($t->in['k']) >= Rt::MAX_ARRAY) {
                    throw new LimitError('map too large');
                }
                Box::put($t, $key);
                Box::put($t, $v = Rt::arg($a, 1));
                $t->in['k'][$h] = $key;
                $t->in['v'][$h] = $v;
                return $t;
            }),
            'has' => self::fn('has', static fn(array $a, JsObject $t) => array_key_exists(self::hash(Rt::arg($a, 0)), $t->in['k'])),
            'delete' => self::fn('delete', static function (array $a, JsObject $t) {
                $h = self::hash(Rt::arg($a, 0));
                $had = array_key_exists($h, $t->in['k']);
                unset($t->in['k'][$h], $t->in['v'][$h]);
                return $had;
            }),
            'clear' => self::fn('clear', static function (array $a, JsObject $t) {
                $t->in = ['k' => [], 'v' => []];
                return Undef::U;
            }),
            'forEach' => self::fn('forEach', static function (array $a, JsObject $t) {
                $f = Rt::arg($a, 0);
                foreach ($t->in['k'] as $h => $key) {
                    Rt::call($f, Undef::U, [$t->in['v'][$h], $key, $t]);
                }
                return Undef::U;
            }),
            'keys' => self::fn('keys', static fn(array $a, JsObject $t) => Async::listIterator(array_values($t->in['k']))),
            'values' => self::fn('values', static fn(array $a, JsObject $t) => Async::listIterator(array_values($t->in['v']))),
            'entries' => self::fn('entries', static fn(array $a, JsObject $t) => Async::listIterator(Rt::iterate($t))),
        ];
        Rt::$classes['Map'] = $g->v['Map'] = $map;

        $set = new JsClass('Set');
        $set->native = static function (JsObject $o, array $a): void {
            $o->in = [];
            $src = Rt::arg($a, 0);
            if ($src !== Undef::U && $src !== null) {
                foreach (Rt::iterate($src) as $x) {
                    $o->in[self::hash($x)] = $x;
                }
            }
        };
        $set->getters['size'] = self::fn('size', static fn(array $a, JsObject $t) => count($t->in));
        $values = self::fn('values', static fn(array $a, JsObject $t) => Async::listIterator(array_values($t->in)));
        $set->methods = [
            'add' => self::fn('add', static function (array $a, JsObject $t) {
                $x = Rt::arg($a, 0);
                if (count($t->in) >= Rt::MAX_ARRAY) {
                    throw new LimitError('set too large');
                }
                Box::put($t, $x);
                $t->in[self::hash($x)] = $x;
                return $t;
            }),
            'has' => self::fn('has', static fn(array $a, JsObject $t) => array_key_exists(self::hash(Rt::arg($a, 0)), $t->in)),
            'delete' => self::fn('delete', static function (array $a, JsObject $t) {
                $h = self::hash(Rt::arg($a, 0));
                $had = array_key_exists($h, $t->in);
                unset($t->in[$h]);
                return $had;
            }),
            'clear' => self::fn('clear', static function (array $a, JsObject $t) {
                $t->in = [];
                return Undef::U;
            }),
            'forEach' => self::fn('forEach', static function (array $a, JsObject $t) {
                $f = Rt::arg($a, 0);
                foreach ($t->in as $x) {
                    Rt::call($f, Undef::U, [$x, $x, $t]);
                }
                return Undef::U;
            }),
            'values' => $values,
            'keys' => $values,
            'entries' => self::fn('entries', static fn(array $a, JsObject $t) => Async::listIterator(array_map(static fn($x) => new JsArray([$x, $x]), array_values($t->in)))),
        ];
        Rt::$classes['Set'] = $g->v['Set'] = $set;
    }

    // ------------------------------------------------------------ Date

    private static function installDate(Env $g): void
    {
        $d = new JsClass('Date');
        $d->native = static function (JsObject $o, array $a): void {
            $n = count($a);
            if ($n === 0) {
                $o->in = floor(microtime(true) * 1000);
            } elseif ($n === 1) {
                $v = $a[0];
                if ($v instanceof JsObject && is_float($v->in)) {
                    $o->in = $v->in;
                } elseif (is_string($v)) {
                    $dt = date_create($v);
                    $o->in = $dt === false ? NAN : (float)$dt->format('U') * 1000 + (float)$dt->format('v');
                } else {
                    $o->in = (float)Rt::toNum($v);
                }
            } else {
                $p = [];
                for ($i = 0; $i < 7; $i++) {
                    $p[] = $i < $n ? (int)Rt::toNum($a[$i]) : ($i === 2 ? 1 : 0);
                }
                $o->in = (float)mktime($p[3], $p[4], $p[5], $p[1] + 1, $p[2], $p[0]) * 1000 + $p[6];
            }
        };
        $part = static fn(string $name, string $fmt, int $add = 0) => self::fn($name, static function (array $a, JsObject $t) use ($fmt, $add) {
            if (is_nan($t->in)) {
                return NAN;
            }
            return (int)date($fmt, (int)floor($t->in / 1000)) + $add;
        });
        $iso = self::fn('toISOString', static function (array $a, JsObject $t) {
            if (is_nan($t->in)) {
                throw Rt::err('RangeError', 'Invalid time value');
            }
            $sec = (int)floor($t->in / 1000);
            return gmdate('Y-m-d\TH:i:s', $sec) . sprintf('.%03dZ', (int)($t->in - $sec * 1000));
        });
        $time = self::fn('getTime', static fn(array $a, JsObject $t) => Rt::normNum($t->in));
        $d->methods = [
            'getTime' => $time,
            'valueOf' => $time,
            'getFullYear' => $part('getFullYear', 'Y'),
            'getMonth' => $part('getMonth', 'n', -1),
            'getDate' => $part('getDate', 'j'),
            'getDay' => $part('getDay', 'w'),
            'getHours' => $part('getHours', 'G'),
            'getMinutes' => $part('getMinutes', 'i'),
            'getSeconds' => $part('getSeconds', 's'),
            'getMilliseconds' => self::fn('getMilliseconds', static fn(array $a, JsObject $t) => is_nan($t->in) ? NAN : (int)($t->in - floor($t->in / 1000) * 1000)),
            'getTimezoneOffset' => self::fn('getTimezoneOffset', static fn(array $a, JsObject $t) => is_nan($t->in) ? NAN : intdiv(-(int)date('Z', (int)floor($t->in / 1000)), 60)),
            'toISOString' => $iso,
            'toJSON' => $iso,
            'toString' => self::fn('toString', static fn(array $a, JsObject $t) => is_nan($t->in) ? 'Invalid Date' : date('D M d Y H:i:s \G\M\TO', (int)floor($t->in / 1000))),
        ];
        $d->p['now'] = self::fn('now', static fn(array $a) => (int)floor(microtime(true) * 1000));
        Rt::$classes['Date'] = $g->v['Date'] = $d;
    }

    // ------------------------------------------------------------ RegExp

    public static function regex(string $pattern, string $flags): JsObject
    {
        return Rt::construct(Rt::$classes['RegExp'], [$pattern, $flags]);
    }

    /** JS の正規表現を PCRE のパターン文字列にする。 */
    private static function toPcre(string $src, string $flags): string
    {
        if (!preg_match('/^[dgimsuy]*$/', $flags)) {
            throw Rt::err('SyntaxError', "Invalid regular expression flags '{$flags}'");
        }
        $out = '';
        for ($i = 0, $n = strlen($src); $i < $n; $i++) {
            $c = $src[$i];
            if ($c === '\\' && $i + 1 < $n) {
                $nx = $src[$i + 1];
                if ($nx === 'u' && preg_match('/\G\\\\u([0-9a-fA-F]{4})/', $src, $m, 0, $i)) {
                    $out .= '\\x{' . $m[1] . '}';
                    $i += 5;
                } elseif ($nx === 'd') {
                    $out .= '[0-9]'; // u 修飾子つきの PCRE でも ASCII 数字だけにする
                    $i++;
                } else {
                    $out .= $c . $nx;
                    $i++;
                }
            } elseif ($c === '/') {
                $out .= '\\/';
            } else {
                $out .= $c;
            }
        }
        $mods = 'uD';
        foreach (['i', 'm', 's'] as $f) {
            if (str_contains($flags, $f)) {
                $mods .= $f;
            }
        }
        $pcre = '/' . $out . '/' . $mods;
        if (@preg_match($pcre, '') === false) {
            throw Rt::err('SyntaxError', "Invalid regular expression: /{$src}/{$flags}");
        }
        return $pcre;
    }

    /** RegExp オブジェクトなら内部状態を返す。 */
    public static function regexState(mixed $v): ?array
    {
        return $v instanceof JsObject && $v->c === (Rt::$classes['RegExp'] ?? null) ? $v->in : null;
    }

    /** バイト位置を文字位置へ。 */
    private static function charPos(string $s, int $byte): int
    {
        return U16::fromByte($s, $byte);
    }

    /** 文字位置をバイト位置へ。 */
    private static function bytePos(string $s, int $char): int
    {
        return U16::toByte($s, $char);
    }

    /** preg の結果(オフセットつき)を JS の match 配列にする。 */
    private static function matchArray(array $m, string $s): JsArray
    {
        $items = [];
        $groups = null;
        foreach ($m as $k => $g) {
            $val = $g[0] === null || $g[1] === -1 ? Undef::U : $g[0];
            if (is_int($k)) {
                $items[] = $val;
            } else {
                $groups ??= new JsObject();
                $groups->p[$k] = $val;
            }
        }
        $arr = new JsArray($items);
        $arr->x = ['index' => self::charPos($s, $m[0][1]), 'input' => $s, 'groups' => $groups ?? Undef::U];
        return $arr;
    }

    private static function pregFail(): never
    {
        throw Rt::err('Error', 'regular expression failed: ' . preg_last_error_msg());
    }

    public static function regexExec(JsObject $re, string $s): mixed
    {
        $st = $re->in;
        $sticky = str_contains($st['flags'], 'g') || str_contains($st['flags'], 'y');
        $start = 0;
        if ($sticky) {
            $last = (int)Rt::toNum($re->p['lastIndex'] ?? 0);
            if ($last > U16::len($s)) {
                $re->p['lastIndex'] = 0;
                return null;
            }
            $start = self::bytePos($s, $last);
        }
        $r = preg_match($st['pcre'], $s, $m, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $start);
        if ($r === false) {
            self::pregFail();
        }
        if ($r === 0 || (str_contains($st['flags'], 'y') && $m[0][1] !== $start)) {
            if ($sticky) {
                $re->p['lastIndex'] = 0;
            }
            return null;
        }
        if ($sticky) {
            $end = $m[0][1] + strlen($m[0][0]);
            $re->p['lastIndex'] = self::charPos($s, $end) + ($m[0][0] === '' ? 1 : 0);
        }
        return self::matchArray($m, $s);
    }

    /** 置換文字列の `$1` `$&` `$$` `$<name>` を展開する。 */
    private static function expand(string $rep, array $m): string
    {
        if (!str_contains($rep, '$')) {
            return $rep;
        }
        return preg_replace_callback('/\$(?:(\$)|(&)|(\d{1,2})|<([^>]+)>)/', static function (array $x) use ($m) {
            if (($x[1] ?? '') !== '') {
                return '$';
            }
            if (($x[2] ?? '') !== '') {
                return $m[0][0];
            }
            if (($x[3] ?? '') !== '') {
                $i = (int)$x[3];
                return isset($m[$i]) && is_int($i) && $i > 0 ? (string)($m[$i][0] ?? '') : $x[0];
            }
            return isset($m[$x[4]]) ? (string)($m[$x[4]][0] ?? '') : '';
        }, $rep);
    }

    /** String.prototype.replace / replaceAll */
    public static function replace(string $s, mixed $pat, mixed $rep, bool $all): string
    {
        $isFn = $rep instanceof JsFunction || $rep instanceof NativeFunction;
        $repStr = $isFn ? '' : Rt::toStr($rep);
        $st = self::regexState($pat);
        if ($st === null) {
            $needle = Rt::toStr($pat);
            $out = '';
            $pos = 0;
            for (;;) {
                $i = strpos($s, $needle, $pos);
                if ($i === false) {
                    break;
                }
                $m = [[$needle, $i]];
                $out .= substr($s, $pos, $i - $pos) . ($isFn ? Rt::toStr(Rt::call($rep, Undef::U, [$needle, self::charPos($s, $i), $s])) : self::expand($repStr, $m));
                $pos = $i + strlen($needle);
                if (!$all) {
                    break;
                }
                if ($needle === '') {
                    if ($pos >= strlen($s)) {
                        break;
                    }
                    $ch = mb_substr(substr($s, $pos), 0, 1, 'UTF-8');
                    $out .= $ch;
                    $pos += strlen($ch);
                    if ($pos >= strlen($s)) {
                        $out .= $isFn ? Rt::toStr(Rt::call($rep, Undef::U, ['', self::charPos($s, $pos), $s])) : self::expand($repStr, [['', $pos]]);
                        break;
                    }
                }
            }
            return $out . substr($s, $pos);
        }
        $global = str_contains($st['flags'], 'g');
        if ($all && !$global) {
            throw Rt::err('TypeError', 'replaceAll must be called with a global RegExp');
        }
        $r = preg_replace_callback($st['pcre'], static function (array $m) use ($isFn, $rep, $repStr, $s) {
            if (!$isFn) {
                return self::expand($repStr, $m);
            }
            $args = [];
            foreach ($m as $k => $g) {
                if (is_int($k)) {
                    $args[] = $g[0] === null || $g[1] === -1 ? Undef::U : $g[0];
                }
            }
            $args[] = self::charPos($s, $m[0][1]);
            $args[] = $s;
            return Rt::toStr(Rt::call($rep, Undef::U, $args));
        }, $s, $global ? -1 : 1, $count, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        if ($r === null) {
            self::pregFail();
        }
        return $r;
    }

    /** String.prototype.match / matchAll */
    public static function match(string $s, mixed $pat, bool $all): mixed
    {
        $re = self::regexState($pat) !== null ? $pat : self::regex($pat instanceof JsObject ? Rt::toStr($pat) : preg_quote(Rt::toStr($pat)), $all ? 'g' : '');
        $st = $re->in;
        if (!str_contains($st['flags'], 'g')) {
            if ($all) {
                throw Rt::err('TypeError', 'matchAll must be called with a global RegExp');
            }
            return self::regexExec($re, $s);
        }
        $r = preg_match_all($st['pcre'], $s, $ms, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        if ($r === false) {
            self::pregFail();
        }
        if ($all) {
            return new JsArray(array_map(static fn(array $m) => self::matchArray($m, $s), $ms));
        }
        return $r === 0 ? null : new JsArray(array_map(static fn(array $m) => $m[0][0], $ms));
    }

    /** String.prototype.split */
    public static function split(string $s, mixed $sep, mixed $limit): JsArray
    {
        $max = $limit === Undef::U ? PHP_INT_MAX : max(0, (int)Rt::toNum($limit));
        if ($sep === Undef::U) {
            $parts = [$s];
        } elseif (($st = self::regexState($sep)) !== null) {
            $parts = preg_split($st['pcre'], $s, -1, PREG_SPLIT_DELIM_CAPTURE);
            if ($parts === false) {
                self::pregFail();
            }
            if ($s !== '' && @preg_match($st['pcre'], '') === 1) {
                // 空文字に一致するパターン: 先頭と末尾の空要素は JS では出ない
                if ($parts && $parts[0] === '') {
                    array_shift($parts);
                }
                if ($parts && end($parts) === '') {
                    array_pop($parts);
                }
            }
        } else {
            $d = Rt::toStr($sep);
            $parts = $d === '' ? Rt::iterate($s) : explode($d, $s);
        }
        return new JsArray(count($parts) > $max ? array_slice($parts, 0, $max) : $parts);
    }

    private static function installRegExp(Env $g): void
    {
        $c = new JsClass('RegExp');
        $c->native = static function (JsObject $o, array $a): void {
            $src = Rt::arg($a, 0);
            $flags = Rt::arg($a, 1);
            if (($st = self::regexState($src)) !== null) {
                $pattern = $st['src'];
                $flags = $flags === Undef::U ? $st['flags'] : Rt::toStr($flags);
            } else {
                $pattern = $src === Undef::U ? '(?:)' : Rt::toStr($src);
                $flags = $flags === Undef::U ? '' : Rt::toStr($flags);
            }
            if (strlen($pattern) > 10000) {
                throw new LimitError('regular expression too long');
            }
            $o->in = ['src' => $pattern, 'flags' => $flags, 'pcre' => self::toPcre($pattern, $flags)];
            $o->p['lastIndex'] = 0;
        };
        $c->getters = [
            'source' => self::fn('source', static fn(array $a, JsObject $t) => $t->in['src']),
            'flags' => self::fn('flags', static fn(array $a, JsObject $t) => $t->in['flags']),
            'global' => self::fn('global', static fn(array $a, JsObject $t) => str_contains($t->in['flags'], 'g')),
        ];
        $c->methods = [
            'test' => self::fn('test', static fn(array $a, JsObject $t) => self::regexExec($t, Rt::toStr(Rt::arg($a, 0))) !== null),
            'exec' => self::fn('exec', static fn(array $a, JsObject $t) => self::regexExec($t, Rt::toStr(Rt::arg($a, 0)))),
            'toString' => self::fn('toString', static fn(array $a, JsObject $t) => '/' . $t->in['src'] . '/' . $t->in['flags']),
        ];
        Rt::$classes['RegExp'] = $g->v['RegExp'] = $c;
    }
}

// ============================================================================ JSON

final class Json
{
    /** JSON.parse の第 2 引数(reviver)を、内側から外側へ順に適用する。 */
    public static function revive(mixed $holder, string|int $key, mixed $reviver): mixed
    {
        $v = Rt::get($holder, $key);
        if ($v instanceof JsArray) {
            foreach ($v->a as $i => $_) {
                $v->a[$i] = self::revive($v, $i, $reviver);
            }
        } elseif ($v instanceof JsObject) {
            foreach (Rt::keys($v) as $k) {
                $k = Rt::toKey(ctype_digit($k) ? (int)$k : $k);
                $nv = self::revive($v, $k, $reviver);
                if ($nv === Undef::U) {
                    unset($v->p[$k]);
                } else {
                    $v->p[$k] = $nv;
                }
            }
        }
        return Rt::call($reviver, $holder, [(string)$key, $v]);
    }

    /**
     * @param ?array<string,true> $allow replacer が配列のときの、出力するキー
     * @param mixed $fn replacer が関数のときの、その関数
     */
    public static function stringify(mixed $v, string $indent, string $cur, int $depth, ?array $allow = null, mixed $fn = null, mixed $holder = null, string $key = ''): ?string
    {
        if ($depth > 200) {
            throw Rt::err('TypeError', 'Converting circular structure to JSON');
        }
        if ($v instanceof JsObject) {
            $toJson = Rt::get($v, 'toJSON');
            if ($toJson instanceof JsFunction || $toJson instanceof NativeFunction) {
                $v = Rt::call($toJson, $v, [$key]);
            }
        }
        if ($fn !== null) {
            $v = Rt::call($fn, $holder, [$key, $v]);
        }
        if ($v instanceof JsObject && $v->c !== null && $v->c->typed < 0) {
            $v = JsProxy::snapshot($v); // 罠を通して読んだ値で書き出す
        }
        if (is_string($v)) {
            return self::quote($v);
        }
        if (is_int($v)) {
            return (string)$v;
        }
        if (is_float($v)) {
            return is_finite($v) ? Rt::numStr($v) : 'null';
        }
        if ($v instanceof JsBigInt) {
            throw Rt::err('TypeError', 'Do not know how to serialize a BigInt');
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if ($v === null) {
            return 'null';
        }
        $next = $cur . $indent;
        $nl = $indent === '' ? '' : "\n";
        if ($v instanceof JsArray) {
            if (!$v->a) {
                return '[]';
            }
            $parts = [];
            foreach ($v->a as $i => $x) {
                $parts[] = $next . (self::stringify($x, $indent, $next, $depth + 1, $allow, $fn, $v, (string)$i) ?? 'null');
            }
            return '[' . $nl . implode(',' . $nl, $parts) . $nl . $cur . ']';
        }
        if ($v instanceof JsObject) {
            $parts = [];
            if ($v->c !== null && $v->c->typed !== 0) {
                // 型付き配列は {"0":1,"1":2} の形になる
                foreach ($v->in as $i => $x) {
                    $parts[] = $next . '"' . $i . '"' . ($indent === '' ? ':' : ': ') . self::stringify($x, $indent, $next, $depth + 1, null, $fn, $v, (string)$i);
                }
            }
            foreach ($v->p as $k => $x) {
                if ((is_string($k) && $k !== '' && $k[0] === "\0") || ($v->hid && isset($v->hid[$k])) || ($allow !== null && !isset($allow[(string)$k]))) {
                    continue;
                }
                if ($x instanceof Accessor) {
                    $x = Rt::get($v, $k);
                }
                $s = self::stringify($x, $indent, $next, $depth + 1, $allow, $fn, $v, (string)$k);
                if ($s !== null) {
                    $parts[] = $next . self::quote((string)$k) . ($indent === '' ? ':' : ': ') . $s;
                }
            }
            return $parts ? '{' . $nl . implode(',' . $nl, $parts) . $nl . $cur . '}' : '{}';
        }
        return null; // undefined と関数は出力しない
    }

    private static function quote(string $s): string
    {
        $r = json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        return $r === false ? '""' : $r;
    }

    public static function parse(string $s): mixed
    {
        try {
            // データの入れ子の上限(128 段)にそろえる。json_decode の深さは 1 つ多く数える
            $v = json_decode($s, false, Box::MAX_DEPTH + 1, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            if ($e->getCode() === JSON_ERROR_DEPTH) {
                throw Depth::over();
            }
            throw Rt::err('SyntaxError', 'JSON.parse: ' . $e->getMessage());
        }
        return self::convert($v);
    }

    private static function convert(mixed $v): mixed
    {
        if (is_array($v)) {
            return new JsArray(array_map(self::convert(...), $v));
        }
        if ($v instanceof \stdClass) {
            $o = new JsObject();
            foreach (get_object_vars($v) as $k => $x) {
                $o->p[$k] = self::convert($x);
            }
            Rt::sortIntKeys($o);
            return $o;
        }
        return is_float($v) ? Rt::normNum($v) : $v;
    }
}

// ============================================================================ UTF-16 の位置と長さ

/**
 * JS の文字列の位置と長さは UTF-16 の単位で数える。PHP の文字列は UTF-8 のままにし、
 * 補助面の文字(絵文字など、UTF-8 で 4 バイト)を含む文字列のときだけ UTF-16 に直して数える。
 * 含まない文字列(ほとんどすべて)は、これまでどおり文字単位の mb_* で済む(1 文字 = 1 単位)。
 * 対の片方だけを切り出した場合(孤立したサロゲート)は UTF-8 で表せないので '?' になる。
 */
final class U16
{
    /** 補助面の文字を含むか(4 バイトの UTF-8 の先頭バイトがあるか)。 */
    public static function astral(string $s): bool
    {
        return strpbrk($s, "\xF0\xF1\xF2\xF3\xF4") !== false;
    }

    private static function enc(string $s): string
    {
        return mb_convert_encoding($s, 'UTF-16LE', 'UTF-8');
    }

    private static function dec(string $u): string
    {
        return mb_convert_encoding($u, 'UTF-8', 'UTF-16LE');
    }

    public static function len(string $s): int
    {
        return self::astral($s) ? strlen(self::enc($s)) >> 1 : mb_strlen($s, 'UTF-8');
    }

    public static function sub(string $s, int $from, ?int $n = null): string
    {
        if (!self::astral($s)) {
            return mb_substr($s, $from, $n, 'UTF-8');
        }
        if ($n !== null && $n <= 0) {
            return '';
        }
        return self::dec(substr(self::enc($s), $from * 2, $n === null ? null : $n * 2));
    }

    public static function pos(string $s, string $needle, int $from): int|false
    {
        if (!self::astral($s)) {
            return mb_strpos($s, $needle, $from, 'UTF-8');
        }
        $u = self::enc($s);
        $nu = self::enc($needle);
        for ($p = $from * 2; ($i = strpos($u, $nu, $p)) !== false; $p = $i + 1) {
            if (($i & 1) === 0) {
                return $i >> 1;
            }
        }
        return false;
    }

    public static function rpos(string $s, string $needle): int|false
    {
        if (!self::astral($s)) {
            return mb_strrpos($s, $needle, 0, 'UTF-8');
        }
        $u = self::enc($s);
        $nu = self::enc($needle);
        $last = false;
        for ($p = 0; ($i = strpos($u, $nu, $p)) !== false; $p = $i + 1) {
            if (($i & 1) === 0) {
                $last = $i >> 1;
            }
        }
        return $last;
    }

    /** 位置 $i の UTF-16 の単位(charCodeAt)。範囲外は null。 */
    public static function unit(string $s, int $i): ?int
    {
        if ($i < 0) {
            return null;
        }
        if (!self::astral($s)) {
            $ch = mb_substr($s, $i, 1, 'UTF-8');
            return $ch === '' ? null : mb_ord($ch, 'UTF-8');
        }
        $u = self::enc($s);
        return $i * 2 + 1 < strlen($u) ? unpack('v', $u, $i * 2)[1] : null;
    }

    /** 位置 $i から始まる文字のコードポイント(codePointAt)。範囲外は null。 */
    public static function codePoint(string $s, int $i): ?int
    {
        $c = self::unit($s, $i);
        if ($c !== null && $c >= 0xD800 && $c <= 0xDBFF) {
            $d = self::unit($s, $i + 1);
            if ($d !== null && $d >= 0xDC00 && $d <= 0xDFFF) {
                return 0x10000 + (($c - 0xD800) << 10) + ($d - 0xDC00);
            }
        }
        return $c;
    }

    /** UTF-16 の単位の並びから文字列を作る(String.fromCharCode)。サロゲートの対は 1 文字になる。 */
    public static function fromUnits(array $units): string
    {
        return $units ? self::dec(pack('v*', ...$units)) : '';
    }

    /** バイト位置 → UTF-16 の位置。 */
    public static function fromByte(string $s, int $byte): int
    {
        return self::len(substr($s, 0, $byte));
    }

    /** UTF-16 の位置 → バイト位置。 */
    public static function toByte(string $s, int $i): int
    {
        return strlen(self::sub($s, 0, $i));
    }
}

// ============================================================================ 文字列のメソッド

final class StringMethods
{
    public const NAMES = [
        'charAt' => 1, 'charCodeAt' => 1, 'codePointAt' => 1, 'indexOf' => 1, 'lastIndexOf' => 1, 'includes' => 1,
        'startsWith' => 1, 'endsWith' => 1, 'slice' => 1, 'substring' => 1, 'substr' => 1, 'toUpperCase' => 1,
        'toLowerCase' => 1, 'trim' => 1, 'trimStart' => 1, 'trimEnd' => 1, 'padStart' => 1, 'padEnd' => 1,
        'repeat' => 1, 'concat' => 1, 'at' => 1, 'split' => 1, 'replace' => 1, 'replaceAll' => 1, 'match' => 1,
        'matchAll' => 1, 'search' => 1, 'localeCompare' => 1, 'normalize' => 1, 'toString' => 1, 'valueOf' => 1,
    ];

    /** 相対位置(負は末尾から)を 0..$len に収める。 */
    private static function rel(mixed $v, int $len, int $default): int
    {
        if ($v === Undef::U) {
            return $default;
        }
        $n = Rt::toNum($v);
        if (is_float($n)) {
            $n = is_nan($n) ? 0 : (int)max(-PHP_INT_MAX, min(PHP_INT_MAX, $n));
        }
        return $n < 0 ? max(0, $len + $n) : min($n, $len);
    }

    private static function clamp(mixed $v, int $len, int $default): int
    {
        if ($v === Undef::U) {
            return $default;
        }
        $n = Rt::toNum($v);
        if (is_float($n)) {
            $n = is_nan($n) ? 0 : (int)max(-PHP_INT_MAX, min(PHP_INT_MAX, $n));
        }
        return max(0, min($n, $len));
    }

    public static function call(string $s, string $name, array $a): mixed
    {
        $a0 = Rt::arg($a, 0);
        $a1 = Rt::arg($a, 1);
        // 補助面の文字がなければ、文字単位の mb_* がそのまま UTF-16 の単位と一致する(速い道)
        $bmp = strpbrk($s, "\xF0\xF1\xF2\xF3\xF4") === false;
        switch ($name) {
            case 'toString': case 'valueOf': case 'normalize':
                return $s;
            case 'charAt':
                $i = (int)Rt::toNum($a0);
                return $i < 0 ? '' : ($bmp ? mb_substr($s, $i, 1, 'UTF-8') : U16::sub($s, $i, 1));
            case 'at':
                $len = $bmp ? mb_strlen($s, 'UTF-8') : U16::len($s);
                $i = (int)Rt::toNum($a0);
                $i = $i < 0 ? $len + $i : $i;
                return $i < 0 || $i >= $len ? Undef::U : U16::sub($s, $i, 1);
            case 'charCodeAt': case 'codePointAt':
                $i = $a0 === Undef::U ? 0 : (int)Rt::toNum($a0);
                $c = $name === 'charCodeAt' ? U16::unit($s, $i) : U16::codePoint($s, $i);
                return $c ?? ($name === 'charCodeAt' ? NAN : Undef::U);
            case 'indexOf':
                if ($bmp) {
                    $r = $a1 === Undef::U ? mb_strpos($s, Rt::toStr($a0), 0, 'UTF-8') : mb_strpos($s, Rt::toStr($a0), self::clamp($a1, mb_strlen($s, 'UTF-8'), 0), 'UTF-8');
                    return $r === false ? -1 : $r;
                }
                $r = U16::pos($s, Rt::toStr($a0), self::clamp($a1, U16::len($s), 0));
                return $r === false ? -1 : $r;
            case 'lastIndexOf':
                $r = U16::rpos($s, Rt::toStr($a0));
                return $r === false ? -1 : $r;
            case 'includes':
                return str_contains($a1 === Undef::U ? $s : U16::sub($s, self::clamp($a1, PHP_INT_MAX, 0)), Rt::toStr($a0));
            case 'startsWith':
                return str_starts_with($a1 === Undef::U ? $s : U16::sub($s, self::clamp($a1, PHP_INT_MAX, 0)), Rt::toStr($a0));
            case 'endsWith':
                return str_ends_with($a1 === Undef::U ? $s : U16::sub($s, 0, self::clamp($a1, PHP_INT_MAX, 0)), Rt::toStr($a0));
            case 'slice':
                $len = $bmp ? mb_strlen($s, 'UTF-8') : U16::len($s);
                $from = self::rel($a0, $len, 0);
                $to = self::rel($a1, $len, $len);
                return $to > $from ? ($bmp ? mb_substr($s, $from, $to - $from, 'UTF-8') : U16::sub($s, $from, $to - $from)) : '';
            case 'substring':
                $len = $bmp ? mb_strlen($s, 'UTF-8') : U16::len($s);
                $from = self::clamp($a0, $len, 0);
                $to = self::clamp($a1, $len, $len);
                if ($from > $to) {
                    [$from, $to] = [$to, $from];
                }
                return U16::sub($s, $from, $to - $from);
            case 'substr':
                $len = U16::len($s);
                $from = self::rel($a0, $len, 0);
                $n = $a1 === Undef::U ? $len - $from : max(0, (int)Rt::toNum($a1));
                return U16::sub($s, $from, $n);
            case 'toUpperCase':
                return mb_strtoupper($s, 'UTF-8');
            case 'toLowerCase':
                return mb_strtolower($s, 'UTF-8');
            case 'trim':
                return preg_replace('/^[\s\p{Z}\x{FEFF}]+|[\s\p{Z}\x{FEFF}]+$/u', '', $s) ?? trim($s);
            case 'trimStart':
                return preg_replace('/^[\s\p{Z}\x{FEFF}]+/u', '', $s) ?? ltrim($s);
            case 'trimEnd':
                return preg_replace('/[\s\p{Z}\x{FEFF}]+$/u', '', $s) ?? rtrim($s);
            case 'padStart': case 'padEnd':
                $target = (int)Rt::toNum($a0);
                $pad = $a1 === Undef::U ? ' ' : Rt::toStr($a1);
                $len = U16::len($s);
                if ($target <= $len || $pad === '') {
                    return $s;
                }
                if ($target > Rt::MAX_STRING) {
                    throw new LimitError('string too long');
                }
                $need = $target - $len;
                $fill = U16::sub(str_repeat($pad, intdiv($need, U16::len($pad)) + 1), 0, $need);
                return $name === 'padStart' ? $fill . $s : $s . $fill;
            case 'repeat':
                $n = Rt::toNum($a0);
                if ($n < 0 || (is_float($n) && !is_finite($n))) {
                    throw Rt::err('RangeError', 'Invalid count value: ' . Rt::toStr($a0));
                }
                $n = (int)$n;
                if (strlen($s) * $n > Rt::MAX_STRING) {
                    throw new LimitError('string too long');
                }
                return str_repeat($s, $n);
            case 'concat':
                foreach ($a as $x) {
                    $s .= Rt::toStr($x);
                }
                return $s;
            case 'split':
                return Builtins::split($s, $a0, $a1);
            case 'replace':
                return Builtins::replace($s, $a0, $a1, false);
            case 'replaceAll':
                return Builtins::replace($s, $a0, $a1, true);
            case 'match':
                return Builtins::match($s, $a0, false);
            case 'matchAll':
                return Builtins::match($s, $a0, true);
            case 'search':
                $re = Builtins::regexState($a0) !== null ? $a0 : Builtins::regex(Rt::toStr($a0), '');
                $r = preg_match($re->in['pcre'], $s, $m, PREG_OFFSET_CAPTURE);
                return $r ? U16::fromByte($s, $m[0][1]) : -1;
            case 'localeCompare':
                if (class_exists(\Collator::class)) {
                    $r = (new \Collator(is_string($a1) ? $a1 : 'en'))->compare($s, Rt::toStr($a0));
                    if ($r !== false) {
                        return $r <=> 0;
                    }
                }
                return strcmp($s, Rt::toStr($a0)) <=> 0;
        }
        throw Rt::err('TypeError', "{$name} is not a function");
    }
}

// ============================================================================ 数値のメソッド

final class NumberMethods
{
    public const NAMES = ['toFixed' => 1, 'toString' => 1, 'valueOf' => 1, 'toPrecision' => 1, 'toLocaleString' => 1, 'toExponential' => 1];

    public static function call(int|float $n, string $name, array $a): mixed
    {
        $a0 = Rt::arg($a, 0);
        switch ($name) {
            case 'valueOf':
                return $n;
            case 'toFixed':
                $d = $a0 === Undef::U ? 0 : (int)Rt::toNum($a0);
                if ($d < 0 || $d > 100) {
                    throw Rt::err('RangeError', 'toFixed() digits argument must be between 0 and 100');
                }
                if (is_float($n) && (!is_finite($n) || abs($n) >= 1e21)) {
                    return Rt::numStr($n);
                }
                $s = sprintf("%.{$d}F", $n);
                return (float)$s == 0.0 && $s[0] === '-' && $n == 0 ? substr($s, 1) : $s;
            case 'toPrecision':
                if ($a0 === Undef::U) {
                    return Rt::numStr($n);
                }
                $p = (int)Rt::toNum($a0);
                if ($p < 1 || $p > 100) {
                    throw Rt::err('RangeError', 'toPrecision() argument must be between 1 and 100');
                }
                if ($n == 0) {
                    return $p > 1 ? '0.' . str_repeat('0', $p - 1) : '0';
                }
                $e = (int)floor(log10(abs($n)));
                if ($e < -6 || $e >= $p) {
                    $m = sprintf('%.' . ($p - 1) . 'e', $n);
                    return preg_replace('/e([+-])0*(\d)/', 'e$1$2', $m);
                }
                return sprintf('%.' . max(0, $p - 1 - $e) . 'F', $n);
            case 'toLocaleString':
                return Extras::formatNumber($n, is_string($a0) ? $a0 : 'en-US');
            case 'toExponential':
                if (is_float($n) && !is_finite($n)) {
                    return Rt::numStr($n);
                }
                if ($a0 === Undef::U) {
                    $s = Rt::numStr((float)sprintf('%.15e', $n));
                    $m = sprintf('%.15e', $n);
                    [$mant, $exp] = explode('e', $m);
                    return rtrim(rtrim($mant, '0'), '.') . 'e' . $exp;
                }
                $d = (int)Rt::toNum($a0);
                if ($d < 0 || $d > 100) {
                    throw Rt::err('RangeError', 'toExponential() argument must be between 0 and 100');
                }
                return sprintf("%.{$d}e", $n);
            case 'toString':
                $radix = $a0 === Undef::U ? 10 : (int)Rt::toNum($a0);
                if ($radix === 10) {
                    return Rt::numStr($n);
                }
                if ($radix < 2 || $radix > 36) {
                    throw Rt::err('RangeError', 'toString() radix must be between 2 and 36');
                }
                if (is_float($n)) {
                    if (!is_finite($n)) {
                        return Rt::numStr($n);
                    }
                    $neg = $n < 0;
                    $n = abs($n);
                    $int = floor($n);
                    $frac = $n - $int;
                    $s = base_convert(number_format($int, 0, '', ''), 10, $radix);
                    if ($frac > 0) {
                        $s .= '.';
                        for ($i = 0; $i < 52 && $frac > 0; $i++) {
                            $frac *= $radix;
                            $digit = (int)floor($frac);
                            $s .= base_convert((string)$digit, 10, $radix);
                            $frac -= $digit;
                        }
                    }
                    return $neg ? '-' . $s : $s;
                }
                $s = base_convert((string)abs($n), 10, $radix);
                return $n < 0 ? '-' . $s : $s;
        }
        throw Rt::err('TypeError', "{$name} is not a function");
    }
}

// ============================================================================ 配列のメソッド

final class ArrayMethods
{
    public const NAMES = [
        'push' => 1, 'pop' => 1, 'shift' => 1, 'unshift' => 1, 'slice' => 1, 'splice' => 1, 'concat' => 1, 'join' => 1,
        'reverse' => 1, 'indexOf' => 1, 'lastIndexOf' => 1, 'includes' => 1, 'find' => 1, 'findIndex' => 1,
        'findLast' => 1, 'findLastIndex' => 1, 'filter' => 1, 'map' => 1, 'forEach' => 1, 'reduce' => 1,
        'reduceRight' => 1, 'some' => 1, 'every' => 1, 'sort' => 1, 'flat' => 1, 'flatMap' => 1, 'fill' => 1,
        'keys' => 1, 'values' => 1, 'entries' => 1, 'at' => 1, 'toString' => 1, 'toSorted' => 1, 'toReversed' => 1,
        'with' => 1, 'copyWithin' => 1, 'toSpliced' => 1,
    ];

    private static function rel(mixed $v, int $len, int $default): int
    {
        if ($v === Undef::U) {
            return $default;
        }
        $n = Rt::toNum($v);
        if (is_float($n)) {
            $n = is_nan($n) ? 0 : (int)max(-PHP_INT_MAX, min(PHP_INT_MAX, $n));
        }
        return $n < 0 ? max(0, $len + $n) : min($n, $len);
    }

    private static function flatten(array $items, int $depth, array &$out): void
    {
        foreach ($items as $x) {
            if ($x instanceof JsArray && $depth > 0) {
                self::flatten($x->a, $depth - 1, $out);
            } else {
                $out[] = $x;
            }
        }
    }

    private static function sorted(array $items, mixed $cmp): array
    {
        if ($cmp === Undef::U) {
            usort($items, static function (mixed $x, mixed $y): int {
                if ($x === Undef::U || $y === Undef::U) {
                    return ($x === Undef::U) <=> ($y === Undef::U);
                }
                return strcmp(Rt::toStr($x), Rt::toStr($y));
            });
        } else {
            usort($items, static function (mixed $x, mixed $y) use ($cmp): int {
                $r = Rt::toNum(Rt::call($cmp, Undef::U, [$x, $y]));
                return $r > 0 ? 1 : ($r < 0 ? -1 : 0);
            });
        }
        return $items;
    }

    public static function call(JsArray $arr, string $name, array $a): mixed
    {
        $a0 = Rt::arg($a, 0);
        $a1 = Rt::arg($a, 1);
        $U = Undef::U;
        switch ($name) {
            case 'push':
                if (count($arr->a) + count($a) > Rt::MAX_ARRAY) {
                    throw new LimitError('array too long');
                }
                foreach ($a as $x) {
                    if ($x instanceof Box) {
                        if ($x->d === 1 && $x !== $arr) {
                            if ($x->t <= $arr->t) {
                                if ($arr->t >= Box::MAX_DEPTH - 1) {
                                    throw Depth::over();
                                }
                                $x->t = $arr->t + 1;
                            }
                            $arr->d = 2;
                        } else {
                            Box::join($arr, $x);
                        }
                    }
                    $arr->a[] = $x;
                }
                return count($arr->a);
            case 'pop':
                return $arr->a ? array_pop($arr->a) : $U;
            case 'shift':
                return $arr->a ? array_shift($arr->a) : $U;
            case 'unshift':
                if (count($arr->a) + count($a) > Rt::MAX_ARRAY) {
                    throw new LimitError('array too long');
                }
                foreach ($a as $x) {
                    Box::put($arr, $x);
                }
                array_unshift($arr->a, ...$a);
                return count($arr->a);
            case 'slice':
                $len = count($arr->a);
                $from = self::rel($a0, $len, 0);
                $to = self::rel($a1, $len, $len);
                return new JsArray($to > $from ? array_slice($arr->a, $from, $to - $from) : []);
            case 'splice':
                $len = count($arr->a);
                $from = self::rel($a0, $len, 0);
                $n = count($a) < 2 ? ($a ? $len - $from : 0) : max(0, min($len - $from, (int)Rt::toNum($a1)));
                $ins = array_slice($a, 2);
                foreach ($ins as $x) {
                    Box::put($arr, $x);
                }
                return new JsArray(array_splice($arr->a, $from, $n, $ins));
            case 'concat':
                $out = $arr->a;
                foreach ($a as $x) {
                    if ($x instanceof JsArray) {
                        foreach ($x->a as $y) {
                            $out[] = $y;
                        }
                    } else {
                        $out[] = $x;
                    }
                }
                if (count($out) > Rt::MAX_ARRAY) {
                    throw new LimitError('array too long');
                }
                return new JsArray($out);
            case 'join': case 'toString':
                $sep = $a0 === $U || $name === 'toString' ? ',' : Rt::toStr($a0);
                $parts = [];
                foreach ($arr->a as $x) {
                    $parts[] = $x === null || $x === $U ? '' : Rt::toStr($x);
                }
                return implode($sep, $parts);
            case 'reverse':
                $arr->a = array_reverse($arr->a);
                return $arr;
            case 'toReversed':
                return new JsArray(array_reverse($arr->a));
            case 'indexOf':
                for ($i = self::rel($a1, count($arr->a), 0), $n = count($arr->a); $i < $n; $i++) {
                    if (Rt::strictEq($arr->a[$i], $a0)) {
                        return $i;
                    }
                }
                return -1;
            case 'lastIndexOf':
                for ($i = count($arr->a) - 1; $i >= 0; $i--) {
                    if (Rt::strictEq($arr->a[$i], $a0)) {
                        return $i;
                    }
                }
                return -1;
            case 'includes':
                $nan = is_float($a0) && is_nan($a0);
                foreach ($arr->a as $x) {
                    if (Rt::strictEq($x, $a0) || ($nan && is_float($x) && is_nan($x))) {
                        return true;
                    }
                }
                return false;
            case 'at':
                $len = count($arr->a);
                $i = (int)Rt::toNum($a0);
                $i = $i < 0 ? $len + $i : $i;
                return $i >= 0 && $i < $len ? $arr->a[$i] : $U;
            case 'find': case 'findIndex':
                foreach ($arr->a as $i => $x) {
                    if (Rt::truthy(Rt::call($a0, $U, [$x, $i, $arr]))) {
                        return $name === 'find' ? $x : $i;
                    }
                }
                return $name === 'find' ? $U : -1;
            case 'findLast': case 'findLastIndex':
                for ($i = count($arr->a) - 1; $i >= 0; $i--) {
                    if (Rt::truthy(Rt::call($a0, $U, [$arr->a[$i], $i, $arr]))) {
                        return $name === 'findLast' ? $arr->a[$i] : $i;
                    }
                }
                return $name === 'findLast' ? $U : -1;
            case 'filter':
                $out = [];
                foreach ($arr->a as $i => $x) {
                    if (Rt::truthy(Rt::call($a0, $U, [$x, $i, $arr]))) {
                        $out[] = $x;
                    }
                }
                return new JsArray($out);
            case 'map':
                $out = [];
                foreach ($arr->a as $i => $x) {
                    $out[] = Rt::call($a0, $U, [$x, $i, $arr]);
                }
                return new JsArray($out);
            case 'forEach':
                foreach ($arr->a as $i => $x) {
                    Rt::call($a0, $U, [$x, $i, $arr]);
                }
                return $U;
            case 'some':
                foreach ($arr->a as $i => $x) {
                    if (Rt::truthy(Rt::call($a0, $U, [$x, $i, $arr]))) {
                        return true;
                    }
                }
                return false;
            case 'every':
                foreach ($arr->a as $i => $x) {
                    if (!Rt::truthy(Rt::call($a0, $U, [$x, $i, $arr]))) {
                        return false;
                    }
                }
                return true;
            case 'reduce': case 'reduceRight':
                $items = $name === 'reduce' ? $arr->a : array_reverse($arr->a, true);
                $has = count($a) >= 2;
                $acc = $a1;
                foreach ($items as $i => $x) {
                    if (!$has) {
                        $acc = $x;
                        $has = true;
                        continue;
                    }
                    $acc = Rt::call($a0, $U, [$acc, $x, $i, $arr]);
                }
                if (!$has) {
                    throw Rt::err('TypeError', 'Reduce of empty array with no initial value');
                }
                return $acc;
            case 'sort':
                $arr->a = self::sorted($arr->a, $a0);
                return $arr;
            case 'toSorted':
                return new JsArray(self::sorted($arr->a, $a0));
            case 'flat':
                $out = [];
                self::flatten($arr->a, $a0 === $U ? 1 : (int)min(100, Rt::toNum($a0)), $out);
                return new JsArray($out);
            case 'flatMap':
                $out = [];
                foreach ($arr->a as $i => $x) {
                    $r = Rt::call($a0, $U, [$x, $i, $arr]);
                    if ($r instanceof JsArray) {
                        foreach ($r->a as $y) {
                            $out[] = $y;
                        }
                    } else {
                        $out[] = $r;
                    }
                }
                return new JsArray($out);
            case 'fill':
                Box::put($arr, $a0);
                $len = count($arr->a);
                for ($i = self::rel($a1, $len, 0), $to = self::rel(Rt::arg($a, 2), $len, $len); $i < $to; $i++) {
                    $arr->a[$i] = $a0;
                }
                return $arr;
            case 'with':
                $len = count($arr->a);
                $i = (int)Rt::toNum($a0);
                $i = $i < 0 ? $len + $i : $i;
                if ($i < 0 || $i >= $len) {
                    throw Rt::err('RangeError', 'Invalid index : ' . Rt::toStr($a0));
                }
                $copy = $arr->a;
                $copy[$i] = $a1;
                return new JsArray($copy);
            case 'copyWithin':
                $len = count($arr->a);
                $to = self::rel($a0, $len, 0);
                $from = self::rel($a1, $len, 0);
                $end = self::rel(Rt::arg($a, 2), $len, $len);
                $chunk = array_slice($arr->a, $from, max(0, min($end - $from, $len - $to)));
                array_splice($arr->a, $to, count($chunk), $chunk);
                return $arr;
            case 'toSpliced':
                $copy = new JsArray($arr->a);
                self::call($copy, 'splice', $a);
                return $copy;
            case 'keys':
                return Async::listIterator(array_keys($arr->a));
            case 'values':
                return Async::listIterator($arr->a);
            case 'entries':
                $out = [];
                foreach ($arr->a as $i => $x) {
                    $out[] = new JsArray([$i, $x]);
                }
                return Async::listIterator($out);
        }
        throw Rt::err('TypeError', "{$name} is not a function");
    }
}
