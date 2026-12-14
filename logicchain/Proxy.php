<?php
declare(strict_types=1);

namespace LogicPHP\LogicChain;

/**
 * Proxy と Reflect。
 *
 * Proxy は、クラスの typed が -1 の JsObject で、->in に [target, handler, 取り消し済みか, 入れ子の深さ] を持つ。
 * 自分のプロパティ(->p)は持たず、プロパティの読み書きは Rt から ここ に回ってくる。
 * 罠: get / set / has / deleteProperty / ownKeys / apply / construct / getPrototypeOf / defineProperty。
 * 罠がなければ target にそのまま行う。
 */
final class JsProxy
{
    private static function fn(string $name, \Closure $f, array $p = []): NativeFunction
    {
        return new NativeFunction($name, $f, $p);
    }

    public static function target(JsObject $p): mixed
    {
        return $p->in[0];
    }

    /** 罠の関数(なければ null)。取り消し済みなら TypeError。 */
    private static function trap(JsObject $p, string $name): mixed
    {
        if ($p->in[2]) {
            throw Rt::err('TypeError', "Cannot perform '{$name}' on a proxy that has been revoked");
        }
        $t = Rt::get($p->in[1], $name);
        if ($t === Undef::U || $t === null) {
            return null;
        }
        if (!Async::callable($t)) {
            throw Rt::err('TypeError', "'{$name}' on proxy: trap is not a function");
        }
        return $t;
    }

    /** 内部のキーを JS の値にする(整数は文字列、シンボルのキーはシンボル)。 */
    public static function keyValue(string|int $k): mixed
    {
        if (is_int($k)) {
            return (string)$k;
        }
        return $k !== '' && $k[0] === "\0" && isset(JsSymbol::$byKey[$k]) ? JsSymbol::$byKey[$k] : $k;
    }

    private static function keyName(string|int $k): string
    {
        $v = self::keyValue($k);
        return $v instanceof JsSymbol ? "Symbol({$v->desc})" : (string)$v;
    }

    private static function key(mixed $k): string|int
    {
        $k = Rt::toKey($k);
        return is_string($k) && $k !== '' && ctype_digit($k) && strlen($k) <= 15 && ($k === '0' || $k[0] !== '0') ? (int)$k : $k;
    }

    public static function get(JsObject $p, string|int $k): mixed
    {
        $t = self::trap($p, 'get');
        if ($t === null) {
            return Rt::get($p->in[0], $k);
        }
        return Rt::call($t, $p->in[1], [$p->in[0], self::keyValue($k), $p]);
    }

    public static function set(JsObject $p, string|int $k, mixed $v): void
    {
        $t = self::trap($p, 'set');
        if ($t === null) {
            Rt::set($p->in[0], $k, $v);
            return;
        }
        if (!Rt::truthy(Rt::call($t, $p->in[1], [$p->in[0], self::keyValue($k), $v, $p]))) {
            throw Rt::err('TypeError', "'set' on proxy: trap returned falsish for property '" . self::keyName($k) . "'");
        }
    }

    public static function has(JsObject $p, string|int $k): bool
    {
        $t = self::trap($p, 'has');
        if ($t === null) {
            return Rt::has($p->in[0], $k);
        }
        return Rt::truthy(Rt::call($t, $p->in[1], [$p->in[0], self::keyValue($k)]));
    }

    public static function delete(JsObject $p, string|int $k): bool
    {
        $t = self::trap($p, 'deleteProperty');
        if ($t === null) {
            return Reflect::delete($p->in[0], $k);
        }
        $r = Rt::truthy(Rt::call($t, $p->in[1], [$p->in[0], self::keyValue($k)]));
        if (!$r) {
            throw Rt::err('TypeError', "'deleteProperty' on proxy: trap returned falsish for property '" . self::keyName($k) . "'");
        }
        return true;
    }

    /** 自分のキー(ownKeys の罠の結果)。シンボルも含む。 */
    public static function ownKeys(JsObject $p): array
    {
        $t = self::trap($p, 'ownKeys');
        if ($t === null) {
            return Reflect::ownKeys($p->in[0]);
        }
        $r = Rt::call($t, $p->in[1], [$p->in[0]]);
        if (!$r instanceof JsArray) {
            throw Rt::err('TypeError', 'CreateListFromArrayLike called on non-object');
        }
        foreach ($r->a as $k) {
            if (!is_string($k) && !$k instanceof JsSymbol) {
                throw Rt::err('TypeError', Rt::typeOf($k) . ' is not a valid property name');
            }
        }
        return $r->a;
    }

    /** Object.keys・for-in が見るキー(文字列だけ)。 */
    public static function keys(JsObject $p): array
    {
        if (self::trap($p, 'ownKeys') === null) {
            return Rt::keys($p->in[0]);
        }
        // JS と同じく、target に自分のプロパティとして列挙できるキーだけを残す
        $t = $p->in[0];
        $out = [];
        foreach (self::ownKeys($p) as $k) {
            if (!is_string($k)) {
                continue;
            }
            $ik = self::key($k);
            if ($t instanceof JsObject && !($t->c !== null && $t->c->typed < 0)) {
                if (!array_key_exists($ik, $t->p) || isset($t->hid[$ik])) {
                    continue;
                }
            } elseif ($t instanceof JsArray && !(is_int($ik) && $ik < count($t->a))) {
                continue;
            }
            $out[] = $k;
        }
        return $out;
    }

    public static function apply(JsObject $p, mixed $this_, array $args): mixed
    {
        $t = self::trap($p, 'apply');
        if ($t === null) {
            return Rt::call($p->in[0], $this_, $args);
        }
        return Rt::call($t, $p->in[1], [$p->in[0], $this_, new JsArray($args)]);
    }

    public static function construct(JsObject $p, array $args): mixed
    {
        $t = self::trap($p, 'construct');
        if ($t === null) {
            return Rt::construct($p->in[0], $args);
        }
        $r = Rt::call($t, $p->in[1], [$p->in[0], new JsArray($args), $p]);
        if (!$r instanceof JsObject && !$r instanceof JsArray) {
            throw Rt::err('TypeError', "proxy [[Construct]] must return an object");
        }
        return $r;
    }

    public static function protoOf(JsObject $p): mixed
    {
        $t = self::trap($p, 'getPrototypeOf');
        return $t === null ? Rt::protoOf($p->in[0]) : Rt::call($t, $p->in[1], [$p->in[0]]);
    }

    public static function defineProperty(JsObject $p, mixed $k, mixed $desc): bool
    {
        $t = self::trap($p, 'defineProperty');
        if ($t === null) {
            return Reflect::defineProperty($p->in[0], $k, $desc);
        }
        return Rt::truthy(Rt::call($t, $p->in[1], [$p->in[0], self::keyValue(self::key($k)), $desc]));
    }

    /** for-of・スプレッドで使う並び。配列が中身なら、罠を通して length と各要素を読む。 */
    public static function iterSource(JsObject $p): array|JsObject
    {
        if (Rt::$steps > Rt::$maxSteps) {
            Rt::step();
        }
        if ($p->in[0] instanceof JsArray) {
            $n = (int)Rt::toNum(self::get($p, 'length'));
            if ($n > Rt::MAX_ARRAY) {
                throw new LimitError('array too long');
            }
            $out = [];
            for ($i = 0; $i < $n; $i++) {
                $out[] = self::get($p, $i);
            }
            return $out;
        }
        return Rt::iterSource($p->in[0]);
    }

    /** JSON.stringify 用に、罠を通して読んだ値で 1 段だけのふつうの配列・オブジェクトを作る。 */
    public static function snapshot(JsObject $p): JsArray|JsObject
    {
        if ($p->in[0] instanceof JsArray) {
            return new JsArray(self::iterSource($p));
        }
        $o = new JsObject();
        foreach (self::keys($p) as $k) {
            $o->p[self::key($k)] = self::get($p, self::key($k));
        }
        return $o;
    }

    public static function install(Env $g): void
    {
        $c = new JsClass('Proxy');
        $c->typed = -1;
        $make = static function (JsObject $o, array $a): void {
            $target = Rt::arg($a, 0);
            $handler = Rt::arg($a, 1);
            if (!is_object($target) || $target === Undef::U || $target instanceof JsSymbol || $target instanceof JsBigInt
                || !$handler instanceof JsObject) {
                throw Rt::err('TypeError', 'Cannot create proxy with a non-object as target or handler');
            }
            // Proxy の入れ子を数える。深すぎる鎖は、たどるときと PHP が解放するときにスタックを溢れさせる
            $d = 0;
            foreach ([$target, $handler] as $x) {
                if ($x instanceof JsObject && $x->c !== null && $x->c->typed < 0) {
                    $d = max($d, $x->in[3] + 1);
                }
            }
            if ($d >= Box::MAX_DEPTH) {
                throw Rt::err('RangeError', 'proxies are nested too deeply');
            }
            $o->in = [$target, $handler, false, $d];
        };
        $c->native = $make;
        $c->p['revocable'] = self::fn('revocable', static function (array $a) use ($c, $make) {
            $px = new JsObject($c);
            $make($px, $a);
            $r = new JsObject();
            $r->p['proxy'] = $px;
            $r->p['revoke'] = self::fn('revoke', static function () use ($px) {
                $px->in[2] = true;
                return Undef::U;
            });
            return $r;
        });
        Rt::$classes['Proxy'] = $g->v['Proxy'] = $c;
        Reflect::install($g);
    }
}

final class Reflect
{
    private static function fn(string $name, \Closure $f): NativeFunction
    {
        return new NativeFunction($name, $f);
    }

    private static function obj(mixed $v, string $name): mixed
    {
        if (!$v instanceof JsObject && !$v instanceof JsArray && !$v instanceof JsFunction && !$v instanceof NativeFunction && !$v instanceof JsClass) {
            throw Rt::err('TypeError', "Reflect.{$name} called on non-object");
        }
        return $v;
    }

    private static function isProxy(mixed $v): bool
    {
        return $v instanceof JsObject && $v->c !== null && $v->c->typed < 0;
    }

    /** 自分のキーを全部(列挙しないもの・シンボルも)。整数、文字列、シンボルの順。 */
    public static function ownKeys(mixed $o): array
    {
        if (self::isProxy($o)) {
            return JsProxy::ownKeys($o);
        }
        $ints = [];
        $strs = [];
        $syms = [];
        if ($o instanceof JsArray) {
            foreach ($o->a as $i => $_) {
                $ints[] = (string)$i;
            }
            $strs[] = 'length';
            $props = $o->x;
        } elseif ($o instanceof JsObject) {
            if ($o->c !== null && $o->c->typed > 0) {
                foreach ($o->in as $i => $_) {
                    $ints[] = (string)$i;
                }
            }
            $props = $o->p;
        } else {
            $props = $o instanceof JsClass || $o instanceof NativeFunction ? $o->p : [];
        }
        foreach ($props as $k => $_) {
            if (is_int($k)) {
                $ints[] = (string)$k;
            } elseif ($k !== '' && $k[0] === "\0") {
                if (isset(JsSymbol::$byKey[$k])) {
                    $syms[] = JsSymbol::$byKey[$k];
                }
            } elseif (!str_starts_with($k, '%')) {
                $strs[] = $k;
            }
        }
        return array_merge($ints, $strs, $syms);
    }

    public static function delete(mixed $o, string|int $k): bool
    {
        if (self::isProxy($o)) {
            return JsProxy::delete($o, $k);
        }
        if ($o instanceof JsObject) {
            if ($o->frozen) {
                return false;
            }
            unset($o->p[$k], $o->hid[$k]);
        } elseif ($o instanceof JsArray && is_int($k) && $k >= 0 && $k < count($o->a)) {
            $o->a[$k] = Undef::U;
        } elseif ($o instanceof JsClass) {
            unset($o->p[$k]);
        }
        return true;
    }

    public static function defineProperty(mixed $o, mixed $k, mixed $desc): bool
    {
        if (self::isProxy($o)) {
            return JsProxy::defineProperty($o, $k, $desc);
        }
        if (!$o instanceof JsObject || $o->frozen) {
            return false;
        }
        Rt::call(Rt::get(Rt::$global->v['Object'], 'defineProperty'), Undef::U, [$o, $k, $desc]);
        return true;
    }

    public static function install(Env $g): void
    {
        $key = static fn(array $a): string|int => Rt::toKey(Rt::arg($a, 1));
        $r = new JsObject();
        $r->p = [
            'get' => self::fn('get', static fn(array $a) => Rt::get(self::obj(Rt::arg($a, 0), 'get'), $key($a))),
            'set' => self::fn('set', static function (array $a) use ($key) {
                $o = self::obj(Rt::arg($a, 0), 'set');
                if ($o instanceof JsObject && $o->frozen) {
                    return false;
                }
                Rt::set($o, $key($a), Rt::arg($a, 2));
                return true;
            }),
            'has' => self::fn('has', static fn(array $a) => Rt::has(self::obj(Rt::arg($a, 0), 'has'), $key($a))),
            'deleteProperty' => self::fn('deleteProperty', static fn(array $a) => self::delete(self::obj(Rt::arg($a, 0), 'deleteProperty'), $key($a))),
            'ownKeys' => self::fn('ownKeys', static fn(array $a) => new JsArray(self::ownKeys(self::obj(Rt::arg($a, 0), 'ownKeys')))),
            'apply' => self::fn('apply', static function (array $a) {
                $list = Rt::arg($a, 2);
                return Rt::call(Rt::arg($a, 0), Rt::arg($a, 1), $list instanceof JsArray ? $list->a : Rt::iterate($list));
            }),
            'construct' => self::fn('construct', static function (array $a) {
                $list = Rt::arg($a, 1);
                return Rt::construct(Rt::arg($a, 0), $list instanceof JsArray ? $list->a : Rt::iterate($list));
            }),
            'getPrototypeOf' => self::fn('getPrototypeOf', static fn(array $a) => Rt::protoOf(self::obj(Rt::arg($a, 0), 'getPrototypeOf'))),
            'setPrototypeOf' => self::fn('setPrototypeOf', static function (array $a) {
                $o = self::obj(Rt::arg($a, 0), 'setPrototypeOf');
                if (!$o instanceof JsObject || $o->frozen) {
                    return false;
                }
                Rt::setProto($o, Rt::arg($a, 1));
                return true;
            }),
            'defineProperty' => self::fn('defineProperty', static fn(array $a) => self::defineProperty(self::obj(Rt::arg($a, 0), 'defineProperty'), Rt::arg($a, 1), Rt::arg($a, 2))),
            'getOwnPropertyDescriptor' => self::fn('getOwnPropertyDescriptor', static function (array $a) use ($key) {
                $o = self::obj(Rt::arg($a, 0), 'getOwnPropertyDescriptor');
                $k = $key($a);
                if (self::isProxy($o)) {
                    $o = JsProxy::target($o);
                }
                if ($o instanceof JsArray) {
                    if ($k === 'length') {
                        $v = count($o->a);
                    } elseif (is_int($k) && $k >= 0 && $k < count($o->a)) {
                        $v = $o->a[$k];
                    } else {
                        return Undef::U;
                    }
                    return self::desc($v, true, $k !== 'length', $k !== 'length');
                }
                if (!$o instanceof JsObject || !array_key_exists($k, $o->p)) {
                    return Undef::U;
                }
                $v = $o->p[$k];
                if ($v instanceof Accessor) {
                    $d = new JsObject();
                    $d->p = ['get' => $v->get ?? Undef::U, 'set' => $v->set ?? Undef::U, 'enumerable' => !isset($o->hid[$k]), 'configurable' => !$o->frozen];
                    return $d;
                }
                return self::desc($v, !$o->frozen, !isset($o->hid[$k]), !$o->frozen);
            }),
            'isExtensible' => self::fn('isExtensible', static fn(array $a) => !(($o = self::obj(Rt::arg($a, 0), 'isExtensible')) instanceof JsObject && $o->frozen)),
        ];
        $g->v['Reflect'] = $r;
    }

    private static function desc(mixed $v, bool $writable, bool $enumerable, bool $configurable): JsObject
    {
        $d = new JsObject();
        $d->p = ['value' => $v, 'writable' => $writable, 'enumerable' => $enumerable, 'configurable' => $configurable];
        return $d;
    }
}
