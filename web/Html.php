<?php
/**
 * HTML のエスケープと「安全な HTML」の値(TS からは import { html, defer, region } from 'nodephp:html')。
 *
 * - html`...${x}...` … ソースに直接書いた HTML に値を埋め込む。値は自動でエスケープし、結果は安全な HTML の値になる。
 * - defer(async () => html`...`, 仮の表示) … 後から流して出力する部分(Stream が、終わった順に差し替える)。
 * - region('名前', html`...`) … 部分差し替えの単位(ブラウザ側の client.js が、この中身だけを取り替える)。
 *
 * 安全な HTML の値は PHP 側だけが作れる。TS からは中身を書き換えられず、文字列から作る手段(エスケープしない関数)も無い。
 */
declare(strict_types=1);

namespace NodePHP\Web;

use LogicPHP\LogicChain\Async;
use LogicPHP\LogicChain\JsArray;
use LogicPHP\LogicChain\JsObject;
use LogicPHP\LogicChain\LimitError;
use LogicPHP\LogicChain\NativeFunction;
use LogicPHP\LogicChain\Rt;
use LogicPHP\LogicChain\TemplateStringsNode;
use LogicPHP\LogicChain\Undef;

/** 安全な HTML の中身。文字列と、後から埋める部分(Deferred)・差し替えの単位(Region)の並び。 */
final class SafeHtml
{
    /** @param list<string|Deferred|Region> $parts */
    public function __construct(public readonly array $parts)
    {
    }
}

/** defer() の部分。$fn は呼ぶと安全な HTML(またはその Promise)を返す関数。 */
final class Deferred
{
    /** @param list<string|Deferred|Region> $fallback */
    public function __construct(public readonly mixed $fn, public readonly array $fallback)
    {
    }
}

/** region() の部分。 */
final class Region
{
    /** @param list<string|Deferred|Region> $parts */
    public function __construct(public readonly string $name, public readonly array $parts)
    {
    }
}

final class Html
{
    /** 部分の名前に使える文字(属性の値にそのまま入れるので、英小文字・数字・-・_ だけ) */
    public const NAME = '/^[a-z][a-z0-9_-]{0,31}$/';

    public static function escape(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** 安全な HTML の値を作る。PHP 側からだけ呼ぶこと。 */
    public static function safe(string|array $html): JsObject
    {
        $parts = is_string($html) ? [$html] : $html;
        $len = 0;
        foreach ($parts as $p) {
            $len += is_string($p) ? strlen($p) : 0;
        }
        if ($len > Rt::MAX_STRING) {
            throw new LimitError('string too long');
        }
        $o = new JsObject();
        $o->in = new SafeHtml($parts);
        $o->frozen = true;
        return $o;
    }

    public static function isSafe(mixed $v): bool
    {
        return $v instanceof JsObject && $v->in instanceof SafeHtml;
    }

    /**
     * 埋め込む値を部分の並びにして $out に足す。安全な HTML はそのまま、配列は中身を順に、それ以外はエスケープ。
     * @param list<string|Deferred|Region> $out
     */
    public static function append(array &$out, mixed $v): void
    {
        if ($v instanceof JsObject && $v->in instanceof SafeHtml) {
            foreach ($v->in->parts as $p) {
                self::push($out, $p);
            }
            return;
        }
        if ($v === null || $v === Undef::U || $v === false) {
            return;
        }
        if ($v instanceof JsArray) {
            foreach ($v->a as $x) {
                self::append($out, $x);
            }
            return;
        }
        if (Async::isPromise($v)) {
            // Promise をそのまま埋め込んだら、後から流す部分にする(仮の表示は空)
            self::push($out, new Deferred($v, []));
            return;
        }
        if (is_object($v)) {
            // オブジェクトや関数をそのまま埋め込むのは書き間違い。黙って [object Object] を出さない。
            throw Rt::err('TypeError', 'html: cannot embed an object; convert it to a string first');
        }
        self::push($out, self::escape(Rt::toStr($v)));
    }

    /** @param list<string|Deferred|Region> $out */
    private static function push(array &$out, string|Deferred|Region $p): void
    {
        if (is_string($p)) {
            if ($p === '') {
                return;
            }
            $n = count($out);
            if ($n > 0 && is_string($out[$n - 1])) {
                $out[$n - 1] .= $p;
                return;
            }
        }
        $out[] = $p;
    }

    /** 後から流す部分を含まない HTML を文字列にする。含んでいたら例外(Stream で出力すること)。 */
    public static function render(mixed $v): string
    {
        $parts = [];
        self::append($parts, $v);
        $s = '';
        foreach ($parts as $p) {
            if (!is_string($p)) {
                throw Rt::err('TypeError', 'html: defer() and region() can only be output by the page renderer');
            }
            $s .= $p;
        }
        return $s;
    }

    /** html`...` のタグ関数。 */
    public static function tag(): NativeFunction
    {
        return new NativeFunction('html', static function (array $a): JsObject {
            $q = TemplateStringsNode::isSite($a[0] ?? null);
            if ($q === null) {
                throw Rt::err('TypeError', 'html must be used as a tagged template: html`<p>${value}</p>`');
            }
            $out = [];
            self::push($out, $q[0]);
            $n = count($q);
            for ($i = 1; $i < $n; $i++) {
                self::append($out, $a[$i] ?? Undef::U);
                self::push($out, $q[$i]);
            }
            return self::safe($out);
        });
    }

    /** import { ... } from 'nodephp:html' のエクスポート。 */
    public static function exports(): array
    {
        $fn = static fn(string $name, \Closure $f) => new NativeFunction($name, $f);
        return [
            'html' => self::tag(),
            'escapeHtml' => $fn('escapeHtml', static fn(array $a) => self::escape(Rt::toStr(Rt::arg($a, 0)))),
            'isSafeHtml' => $fn('isSafeHtml', static fn(array $a) => self::isSafe(Rt::arg($a, 0))),
            'defer' => $fn('defer', static function (array $a): JsObject {
                $f = Rt::arg($a, 0);
                if (!Async::callable($f) && !Async::isPromise($f)) {
                    throw Rt::err('TypeError', 'defer: the first argument must be a function (or a promise)');
                }
                $fallback = [];
                self::append($fallback, Rt::arg($a, 1));
                foreach ($fallback as $p) {
                    if (!is_string($p)) {
                        throw Rt::err('TypeError', 'defer: the fallback cannot contain defer() or region()');
                    }
                }
                return self::safe([new Deferred($f, $fallback)]);
            }),
            'region' => $fn('region', static function (array $a): JsObject {
                $name = Rt::arg($a, 0);
                if (!is_string($name) || !preg_match(self::NAME, $name)) {
                    throw Rt::err('TypeError', 'region: the name must match /^[a-z][a-z0-9_-]{0,31}$/');
                }
                $parts = [];
                self::append($parts, Rt::arg($a, 1));
                return self::safe([new Region($name, $parts)]);
            }),
        ];
    }
}
