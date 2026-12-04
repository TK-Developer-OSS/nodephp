<?php
declare(strict_types=1);

namespace LogicPHP\LogicChain;

/**
 * 追加の組み込み: 日付の細かい操作、Intl、URL、structuredClone、WeakMap、globalThis など。
 * Builtins と同じく、ここに書いたものだけが TS から呼べる。
 */
final class Extras
{
    private static function fn(string $name, \Closure $f, array $p = []): NativeFunction
    {
        return new NativeFunction($name, $f, $p);
    }

    public static function install(Env $g): void
    {
        self::installDate($g);
        self::installUrl($g);

        // ---- オブジェクトの追加機能
        $object = $g->v['Object'];
        $object->p['freeze'] = self::fn('freeze', static function (array $a) {
            $o = Rt::arg($a, 0);
            if ($o instanceof JsObject) {
                $o->frozen = true;
            }
            return $o;
        });
        $object->p['isFrozen'] = self::fn('isFrozen', static fn(array $a) => !(($o = Rt::arg($a, 0)) instanceof JsObject) || $o->frozen);
        $object->p['defineProperty'] = self::fn('defineProperty', static function (array $a) {
            $o = Rt::arg($a, 0);
            $d = Rt::arg($a, 2);
            if (!$o instanceof JsObject || !$d instanceof JsObject) {
                throw Rt::err('TypeError', 'Object.defineProperty called on non-object');
            }
            $k = Rt::toKey(Rt::arg($a, 1));
            $get = $d->p['get'] ?? null;
            $set = $d->p['set'] ?? null;
            $o->p[$k] = Async::callable($get) || Async::callable($set)
                ? new Accessor(Async::callable($get) ? $get : null, Async::callable($set) ? $set : null)
                : ($d->p['value'] ?? Undef::U);
            Box::put($o, $o->p[$k]);
            if (Rt::truthy($d->p['enumerable'] ?? false)) {
                unset($o->hid[$k]);
            } else {
                $o->hid[$k] = true;
            }
            return $o;
        });
        $group = static function (array $a, bool $asMap): JsObject {
            $f = Rt::arg($a, 1);
            $out = $asMap ? Rt::construct(Rt::$classes['Map'], []) : new JsObject();
            foreach (Rt::iterate(Rt::arg($a, 0)) as $i => $x) {
                $key = Rt::call($f, Undef::U, [$x, $i]);
                if ($asMap) {
                    $h = Builtins::hash($key);
                    $out->in['k'][$h] = $key;
                    $out->in['v'][$h] ??= new JsArray();
                    $out->in['v'][$h]->a[] = $x;
                } else {
                    $k = Rt::toKey($key);
                    if (!isset($out->p[$k])) {
                        Rt::set($out, $k, new JsArray());
                    }
                    $out->p[$k]->a[] = $x;
                }
            }
            return $out;
        };
        $object->p['groupBy'] = self::fn('groupBy', static fn(array $a) => $group($a, false));
        $g->v['Map']->p['groupBy'] = self::fn('groupBy', static fn(array $a) => $group($a, true));

        $g->v['structuredClone'] = self::fn('structuredClone', static function (array $a) {
            $seen = [];
            return self::cloneValue(Rt::arg($a, 0), $seen, 0);
        });

        // ---- WeakMap / WeakSet(反復できない Map / Set として実装する)
        foreach (['WeakMap' => ['Map', ['get', 'set', 'has', 'delete']], 'WeakSet' => ['Set', ['add', 'has', 'delete']]] as $name => [$base, $methods]) {
            $c = new JsClass($name);
            $c->native = Rt::$classes[$base]->native;
            foreach ($methods as $m) {
                $c->methods[$m] = Rt::$classes[$base]->methods[$m];
            }
            $g->v[$name] = $c;
        }

        // ---- 正規表現のフラグ参照
        foreach (['ignoreCase' => 'i', 'multiline' => 'm', 'sticky' => 'y', 'unicode' => 'u', 'dotAll' => 's', 'hasIndices' => 'd'] as $prop => $flag) {
            Rt::$classes['RegExp']->getters[$prop] = self::fn($prop, static fn(array $a, JsObject $t) => str_contains($t->in['flags'], $flag));
        }

        // ---- Intl(数値の書式だけ)
        $nf = new JsClass('NumberFormat');
        $nf->native = static function (JsObject $o, array $a): void {
            $loc = Rt::arg($a, 0);
            $o->in = is_string($loc) ? $loc : 'en-US';
        };
        $nf->methods['format'] = self::fn('format', static fn(array $a, JsObject $t) => self::formatNumber(Rt::toNum(Rt::arg($a, 0)), $t->in));
        $intl = new JsObject();
        $intl->p = ['NumberFormat' => $nf];
        $g->v['Intl'] = $intl;

        // ---- base64 と乱数
        $g->v['btoa'] = self::fn('btoa', static function (array $a) {
            $s = Rt::toStr(Rt::arg($a, 0));
            $latin = mb_convert_encoding($s, 'ISO-8859-1', 'UTF-8');
            if (mb_convert_encoding($latin, 'UTF-8', 'ISO-8859-1') !== $s) {
                throw Rt::err('Error', 'btoa: the string contains characters outside of the Latin1 range');
            }
            return base64_encode($latin);
        });
        $g->v['atob'] = self::fn('atob', static function (array $a) {
            $raw = base64_decode(Rt::toStr(Rt::arg($a, 0)), true);
            if ($raw === false) {
                throw Rt::err('Error', 'atob: the string is not correctly encoded');
            }
            return mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-1');
        });
        $crypto = new JsObject();
        $crypto->p['randomUUID'] = self::fn('randomUUID', static function (array $a) {
            $b = random_bytes(16);
            $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
            $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
            return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
        });
        $g->v['crypto'] = $crypto;

        // ---- globalThis: グローバル変数の表をそのまま見せる(見えるのは登録済みの組み込みだけ)
        $gt = new JsObject();
        $gt->p = &$g->v;
        $g->v['globalThis'] = $gt;
    }

    public static function formatNumber(int|float $n, string $locale): string
    {
        if (is_float($n) && !is_finite($n)) {
            return Rt::numStr($n);
        }
        if (class_exists(\NumberFormatter::class)) {
            $f = new \NumberFormatter($locale, \NumberFormatter::DECIMAL);
            $f->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 3);
            $r = $f->format($n);
            if ($r !== false) {
                return $r;
            }
        }
        $s = number_format((float)$n, 3, '.', ',');
        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }

    private static function cloneValue(mixed $v, array &$seen, int $depth): mixed
    {
        if (!$v instanceof JsObject && !$v instanceof JsArray) {
            if ($v instanceof JsFunction || $v instanceof NativeFunction || $v instanceof JsClass || $v instanceof JsSymbol) {
                throw Rt::err('Error', 'structuredClone: the value could not be cloned');
            }
            return $v;
        }
        $id = spl_object_id($v);
        if (isset($seen[$id])) {
            return $seen[$id];
        }
        if ($depth > 200) {
            throw new LimitError('structuredClone: nested too deeply');
        }
        if ($v instanceof JsArray) {
            $seen[$id] = $c = new JsArray();
            foreach ($v->a as $x) {
                $c->a[] = self::cloneValue($x, $seen, $depth + 1);
            }
            return $c;
        }
        $native = $v->c !== null && in_array($v->c, [Rt::$classes['Map'], Rt::$classes['Set'], Rt::$classes['Date']], true);
        $seen[$id] = $c = new JsObject($native ? $v->c : null);
        if ($v->c === Rt::$classes['Map']) {
            $c->in = ['k' => [], 'v' => []];
            foreach ($v->in['k'] as $h => $key) {
                $nk = self::cloneValue($key, $seen, $depth + 1);
                $nh = Builtins::hash($nk);
                $c->in['k'][$nh] = $nk;
                $c->in['v'][$nh] = self::cloneValue($v->in['v'][$h], $seen, $depth + 1);
            }
        } elseif ($v->c === Rt::$classes['Set']) {
            $c->in = [];
            foreach ($v->in as $x) {
                $nx = self::cloneValue($x, $seen, $depth + 1);
                $c->in[Builtins::hash($nx)] = $nx;
            }
        } elseif ($native) {
            $c->in = $v->in;
        }
        foreach (Rt::keys($v) as $k) {
            $c->p[Rt::toKey(ctype_digit($k) ? (int)$k : $k)] = self::cloneValue(Rt::get($v, $k), $seen, $depth + 1);
        }
        return $c;
    }

    // ------------------------------------------------------------ Date

    /** @return array{0:int,1:int,2:int,3:int,4:int,5:int,6:int} [年, 月(0 始まり), 日, 時, 分, 秒, ミリ秒](ローカル時刻) */
    private static function parts(float $ms): array
    {
        $sec = (int)floor($ms / 1000);
        $d = getdate($sec);
        return [$d['year'], $d['mon'] - 1, $d['mday'], $d['hours'], $d['minutes'], $d['seconds'], (int)($ms - $sec * 1000)];
    }

    private static function fromParts(array $p): float
    {
        return (float)mktime($p[3], $p[4], $p[5], $p[1] + 1, $p[2], $p[0]) * 1000 + $p[6];
    }

    private static function installDate(Env $g): void
    {
        $d = Rt::$classes['Date'];
        $prev = $d->native;
        $d->native = static function (JsObject $o, array $a) use ($prev): void {
            if (count($a) === 1 && is_string($a[0])) {
                $o->in = self::parseDate($a[0]);
                return;
            }
            $prev($o, $a);
        };
        $d->p['UTC'] = self::fn('UTC', static function (array $a) {
            $p = [];
            for ($i = 0; $i < 7; $i++) {
                $p[] = $i < count($a) ? (int)Rt::toNum($a[$i]) : ($i === 2 ? 1 : 0);
            }
            return gmmktime($p[3], $p[4], $p[5], $p[1] + 1, $p[2], $p[0]) * 1000 + $p[6];
        });
        $d->p['parse'] = self::fn('parse', static fn(array $a) => Rt::normNum(self::parseDate(Rt::toStr(Rt::arg($a, 0)))));
        foreach (['getUTCFullYear' => ['Y', 0], 'getUTCMonth' => ['n', -1], 'getUTCDate' => ['j', 0], 'getUTCDay' => ['w', 0], 'getUTCHours' => ['G', 0], 'getUTCMinutes' => ['i', 0], 'getUTCSeconds' => ['s', 0]] as $name => [$fmt, $add]) {
            $d->methods[$name] = self::fn($name, static fn(array $a, JsObject $t) => is_nan($t->in) ? NAN : (int)gmdate($fmt, (int)floor($t->in / 1000)) + $add);
        }
        foreach (['setFullYear' => 0, 'setMonth' => 1, 'setDate' => 2, 'setHours' => 3, 'setMinutes' => 4, 'setSeconds' => 5, 'setMilliseconds' => 6] as $name => $index) {
            $d->methods[$name] = self::fn($name, static function (array $a, JsObject $t) use ($index) {
                if (is_nan($t->in)) {
                    return NAN;
                }
                $p = self::parts($t->in);
                foreach ($a as $i => $v) {
                    if ($index + $i <= 6) {
                        $p[$index + $i] = (int)Rt::toNum($v);
                    }
                }
                return Rt::normNum($t->in = self::fromParts($p));
            });
        }
        $d->methods['setTime'] = self::fn('setTime', static fn(array $a, JsObject $t) => Rt::normNum($t->in = (float)Rt::toNum(Rt::arg($a, 0))));
        $locale = static fn(string $skeleton) => static function (array $a, JsObject $t) use ($skeleton) {
            if (is_nan($t->in)) {
                return 'Invalid Date';
            }
            $loc = Rt::arg($a, 0);
            $loc = is_string($loc) ? $loc : 'en-US';
            $opt = Rt::arg($a, 1);
            $tz = $opt instanceof JsObject && is_string($opt->p['timeZone'] ?? null) ? $opt->p['timeZone'] : date_default_timezone_get();
            $sec = (int)floor($t->in / 1000);
            if (class_exists(\IntlDatePatternGenerator::class)) {
                try {
                    $pattern = (new \IntlDatePatternGenerator($loc))->getBestPattern($skeleton);
                    $r = (new \IntlDateFormatter($loc, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $tz, null, $pattern ?: null))->format($sec);
                    if (is_string($r)) {
                        return $r;
                    }
                } catch (\Throwable) {
                    // 下の簡易書式へ
                }
            }
            return date($skeleton === 'yMd' ? 'Y/n/j' : ($skeleton === 'jms' ? 'G:i:s' : 'Y/n/j G:i:s'), $sec);
        };
        $d->methods['toLocaleDateString'] = self::fn('toLocaleDateString', $locale('yMd'));
        $d->methods['toLocaleTimeString'] = self::fn('toLocaleTimeString', $locale('jms'));
        $d->methods['toLocaleString'] = self::fn('toLocaleString', $locale('yMdjms'));
    }

    /** 日付文字列をミリ秒にする。読めなければ NaN。 */
    private static function parseDate(string $s): float
    {
        $s = trim($s);
        try {
            if (preg_match('/^\d{4}(?:-\d\d(?:-\d\d)?)?$/', $s)) {
                $dt = new \DateTimeImmutable($s . (strlen($s) === 4 ? '-01-01' : (strlen($s) === 7 ? '-01' : '')), new \DateTimeZone('UTC'));
            } elseif (preg_match('/\d/', $s) && strlen($s) <= 100) {
                $dt = new \DateTimeImmutable($s);
            } else {
                return NAN;
            }
        } catch (\Throwable) {
            return NAN;
        }
        return (float)$dt->format('U') * 1000 + (float)$dt->format('v');
    }

    // ------------------------------------------------------------ URL

    private static function encodeForm(string $s): string
    {
        return str_replace('%2A', '*', urlencode($s));
    }

    private static function parseQuery(string $q): array
    {
        $pairs = [];
        foreach (explode('&', ltrim($q, '?')) as $part) {
            if ($part === '') {
                continue;
            }
            [$k, $v] = array_pad(explode('=', $part, 2), 2, '');
            $pairs[] = [urldecode($k), urldecode($v)];
        }
        return $pairs;
    }

    private static function queryString(array $pairs): string
    {
        return implode('&', array_map(static fn(array $p) => self::encodeForm($p[0]) . '=' . self::encodeForm($p[1]), $pairs));
    }

    private static function installUrl(Env $g): void
    {
        $sp = new JsClass('URLSearchParams');
        $sp->native = static function (JsObject $o, array $a): void {
            $init = Rt::arg($a, 0);
            $o->in = [];
            if (is_string($init)) {
                $o->in = self::parseQuery($init);
            } elseif ($init instanceof JsObject && $init->c === null) {
                foreach (Rt::keys($init) as $k) {
                    $o->in[] = [$k, Rt::toStr(Rt::get($init, $k))];
                }
            } elseif ($init !== Undef::U && $init !== null) {
                foreach (Rt::iterate($init) as $pair) {
                    $o->in[] = [Rt::toStr(Rt::get($pair, 0)), Rt::toStr(Rt::get($pair, 1))];
                }
            }
        };
        $pairsOf = static fn(JsObject $t) => array_map(static fn(array $p) => new JsArray($p), $t->in);
        $sp->getters['size'] = self::fn('size', static fn(array $a, JsObject $t) => count($t->in));
        $sp->methods = [
            'get' => self::fn('get', static function (array $a, JsObject $t) {
                $k = Rt::toStr(Rt::arg($a, 0));
                foreach ($t->in as $p) {
                    if ($p[0] === $k) {
                        return $p[1];
                    }
                }
                return null;
            }),
            'getAll' => self::fn('getAll', static fn(array $a, JsObject $t) => new JsArray(array_values(array_map(static fn(array $p) => $p[1], array_filter($t->in, static fn(array $p) => $p[0] === Rt::toStr(Rt::arg($a, 0))))))),
            'has' => self::fn('has', static fn(array $a, JsObject $t) => in_array(Rt::toStr(Rt::arg($a, 0)), array_column($t->in, 0), true)),
            'append' => self::fn('append', static function (array $a, JsObject $t) {
                if (count($t->in) >= 10000) {
                    throw new LimitError('too many parameters');
                }
                $t->in[] = [Rt::toStr(Rt::arg($a, 0)), Rt::toStr(Rt::arg($a, 1))];
                return Undef::U;
            }),
            'set' => self::fn('set', static function (array $a, JsObject $t) {
                $k = Rt::toStr(Rt::arg($a, 0));
                $v = Rt::toStr(Rt::arg($a, 1));
                $out = [];
                $done = false;
                foreach ($t->in as $p) {
                    if ($p[0] !== $k) {
                        $out[] = $p;
                    } elseif (!$done) {
                        $out[] = [$k, $v];
                        $done = true;
                    }
                }
                if (!$done) {
                    $out[] = [$k, $v];
                }
                $t->in = $out;
                return Undef::U;
            }),
            'delete' => self::fn('delete', static function (array $a, JsObject $t) {
                $k = Rt::toStr(Rt::arg($a, 0));
                $t->in = array_values(array_filter($t->in, static fn(array $p) => $p[0] !== $k));
                return Undef::U;
            }),
            'toString' => self::fn('toString', static fn(array $a, JsObject $t) => self::queryString($t->in)),
            'forEach' => self::fn('forEach', static function (array $a, JsObject $t) {
                foreach ($t->in as $p) {
                    Rt::call(Rt::arg($a, 0), Undef::U, [$p[1], $p[0], $t]);
                }
                return Undef::U;
            }),
            'entries' => self::fn('entries', static fn(array $a, JsObject $t) => Async::listIterator($pairsOf($t))),
            'keys' => self::fn('keys', static fn(array $a, JsObject $t) => Async::listIterator(array_column($t->in, 0))),
            'values' => self::fn('values', static fn(array $a, JsObject $t) => Async::listIterator(array_column($t->in, 1))),
            Async::ITERATOR => self::fn('[Symbol.iterator]', static fn(array $a, JsObject $t) => Async::listIterator($pairsOf($t))),
        ];
        $g->v['URLSearchParams'] = Rt::$classes['URLSearchParams'] = $sp;

        $url = new JsClass('URL');
        $url->native = static function (JsObject $o, array $a) use ($sp): void {
            $s = trim(Rt::toStr(Rt::arg($a, 0)));
            $u = strlen($s) <= 8192 ? parse_url($s) : false;
            if ($u === false || !isset($u['scheme'], $u['host']) || !preg_match('/^[a-z][a-z0-9+.-]*$/i', $u['scheme'])) {
                throw Rt::err('TypeError', 'Invalid URL');
            }
            $params = new JsObject($sp);
            $params->in = self::parseQuery($u['query'] ?? '');
            $o->in = [
                'protocol' => strtolower($u['scheme']) . ':',
                'hostname' => strtolower($u['host']),
                'port' => isset($u['port']) ? (string)$u['port'] : '',
                'username' => $u['user'] ?? '',
                'password' => $u['pass'] ?? '',
                'pathname' => ($u['path'] ?? '') === '' ? '/' : $u['path'],
                'hash' => isset($u['fragment']) && $u['fragment'] !== '' ? '#' . $u['fragment'] : '',
                'searchParams' => $params,
            ];
        };
        $host = static fn(JsObject $t) => $t->in['hostname'] . ($t->in['port'] !== '' ? ':' . $t->in['port'] : '');
        $search = static fn(JsObject $t) => ($q = self::queryString($t->in['searchParams']->in)) === '' ? '' : '?' . $q;
        $href = static fn(JsObject $t) => $t->in['protocol'] . '//'
            . ($t->in['username'] !== '' ? $t->in['username'] . ($t->in['password'] !== '' ? ':' . $t->in['password'] : '') . '@' : '')
            . $host($t) . $t->in['pathname'] . $search($t) . $t->in['hash'];
        foreach (['protocol', 'hostname', 'port', 'username', 'password', 'pathname', 'hash', 'searchParams'] as $prop) {
            $url->getters[$prop] = self::fn($prop, static fn(array $a, JsObject $t) => $t->in[$prop]);
        }
        $url->getters['host'] = self::fn('host', static fn(array $a, JsObject $t) => $host($t));
        $url->getters['origin'] = self::fn('origin', static fn(array $a, JsObject $t) => $t->in['protocol'] . '//' . $host($t));
        $url->getters['search'] = self::fn('search', static fn(array $a, JsObject $t) => $search($t));
        $url->getters['href'] = self::fn('href', static fn(array $a, JsObject $t) => $href($t));
        $url->methods['toString'] = self::fn('toString', static fn(array $a, JsObject $t) => $href($t));
        $url->methods['toJSON'] = $url->methods['toString'];
        $g->v['URL'] = $url;
    }
}
