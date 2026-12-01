<?php
/**
 * PHP の値と TS の値の変換。NodePHP が TS に渡す部品(nodephp:db など)の入口と出口で使う。
 */
declare(strict_types=1);

namespace NodePHP;

use LogicPHP\LogicChain\JsArray;
use LogicPHP\LogicChain\JsObject;
use LogicPHP\LogicChain\NativeFunction;
use LogicPHP\LogicChain\Rt;
use LogicPHP\LogicChain\Undef;

final class Bridge
{
    /** PHP の値を TS の値にする。添字が 0 からの連番の配列は Array、それ以外は object。 */
    public static function from(mixed $v): mixed
    {
        if ($v instanceof \stdClass) {
            $o = new JsObject();
            foreach ((array)$v as $k => $x) {
                $o->p[$k] = self::from($x);
            }
            return $o;
        }
        if (is_array($v)) {
            if (array_is_list($v)) {
                return new JsArray(array_map([self::class, 'from'], $v));
            }
            $o = new JsObject();
            foreach ($v as $k => $x) {
                $o->p[$k] = self::from($x);
            }
            Rt::sortIntKeys($o);
            return $o;
        }
        return $v;
    }

    /**
     * TS の値を PHP の値にする。普通の object・配列・文字列・数値・真偽値・null だけを受け付ける。
     * $keep に一致する値(NativeFunction で作った印のオブジェクトなど)はそのまま返す。
     */
    public static function to(mixed $v, int $depth = 0, ?\Closure $keep = null): mixed
    {
        if ($depth > 32) {
            throw Rt::err('RangeError', 'value is nested too deeply');
        }
        if ($keep !== null && $keep($v)) {
            return $v;
        }
        if ($v === Undef::U) {
            return null;
        }
        if ($v === null || is_string($v) || is_bool($v) || is_int($v)) {
            return $v;
        }
        if (is_float($v)) {
            if (!is_finite($v)) {
                throw Rt::err('TypeError', 'NaN or Infinity cannot be passed');
            }
            return $v;
        }
        if ($v instanceof JsArray) {
            $out = [];
            foreach ($v->a as $x) {
                $out[] = self::to($x, $depth + 1, $keep);
            }
            return $out;
        }
        if ($v instanceof JsObject && $v->c === null && $v->in === null) {
            $out = [];
            foreach ($v->p as $k => $x) {
                if (isset($v->hid[$k]) || (is_string($k) && str_starts_with($k, "\0")) || $x === Undef::U) {
                    continue;
                }
                $out[(string)$k] = self::to($x, $depth + 1, $keep);
            }
            return $out;
        }
        throw Rt::err('TypeError', 'only plain objects, arrays, strings, numbers, booleans and null can be passed');
    }

    public static function fn(string $name, \Closure $f): NativeFunction
    {
        return new NativeFunction($name, $f);
    }

    /** @param array<string,mixed> $props 凍結した object を作る */
    public static function object(array $props): JsObject
    {
        $o = new JsObject();
        $o->p = $props;
        $o->frozen = true;
        return $o;
    }

    /** 引数 i 番目を object(連想配列)として受け取る。省略は空。 */
    public static function objArg(array $a, int $i, string $what, ?\Closure $keep = null): array
    {
        $raw = Rt::arg($a, $i);
        if ($raw === Undef::U) {
            return [];
        }
        $v = self::to($raw, 0, $keep);
        if (!is_array($v) || ($v !== [] && array_is_list($v))) {
            throw Rt::err('TypeError', "{$what}: an object is expected");
        }
        return $v;
    }
}
