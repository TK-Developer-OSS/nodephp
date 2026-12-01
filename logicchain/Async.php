<?php
declare(strict_types=1);

namespace LogicPHP\LogicChain;

/**
 * 非同期とジェネレーター。
 *
 * async 関数とジェネレーターの本体は PHP の Fiber の中で実行する。
 *  - `await` は Fiber を中断し、Promise が決着したらマイクロタスクから再開する。
 *  - `yield` は Fiber を中断し、next() の呼び出し元へ値を返す。
 * 実際の待ち時間は発生させない。setTimeout は時刻の順に並べて、順番どおりに実行する。
 */
final class Async
{
    public const ITERATOR = "\0@@iterator";
    public const ASYNC_ITERATOR = "\0@@asyncIterator";

    /** @var ?\WeakMap<\Fiber,int> Fiber ごとの呼び出しの深さ(中断中の分) */
    private static ?\WeakMap $delta = null;

    private static function fn(string $name, \Closure $f): NativeFunction
    {
        return new NativeFunction($name, $f);
    }

    public static function callable(mixed $v): bool
    {
        return $v instanceof JsFunction || $v instanceof NativeFunction;
    }

    // ------------------------------------------------------------ Fiber の切り替え

    /** Fiber を開始(0)・再開(1)・例外で再開(2)する。中断したときの値を返す。 */
    private static function sw(\Fiber $fb, int $mode, mixed $val): mixed
    {
        self::$delta ??= new \WeakMap();
        $d = Rt::$depth;
        $f = Rt::$file;
        $l = Rt::$line;
        Rt::$depth = $d + (self::$delta[$fb] ?? 0);
        try {
            return match ($mode) {
                0 => $fb->start(),
                1 => $fb->resume($val),
                default => $fb->throw($val),
            };
        } finally {
            if (!$fb->isTerminated()) {
                self::$delta[$fb] = Rt::$depth - $d;
            }
            Rt::$depth = $d;
            Rt::$file = $f;
            Rt::$line = $l;
        }
    }

    /** async 関数・ジェネレーター関数の呼び出し。 */
    public static function invoke(JsFunction $f, mixed $this_, array $args): mixed
    {
        $fb = new \Fiber(static fn() => Rt::callBody($f, $this_, $args));
        $kind = $f->node->kind;
        if ($kind === 1) {
            $p = self::newPromise();
            self::drive($fb, $p, 0, null);
            return $p;
        }
        $g = new JsObject(Rt::$classes[$kind === 2 ? 'Generator' : 'AsyncGenerator']);
        $g->in = ['fb' => $fb, 'started' => false, 'done' => false];
        return $g;
    }

    /** async 関数の Fiber を、次の await か終了まで進める。 */
    private static function drive(\Fiber $fb, JsObject $p, int $mode, mixed $val): void
    {
        try {
            $out = self::sw($fb, $mode, $val);
        } catch (JsThrow $t) {
            self::settle($p, 2, $t->value);
            return;
        }
        if ($fb->isTerminated()) {
            self::resolve($p, $fb->getReturn());
            return;
        }
        if ($out[0] !== 'await') {
            throw Rt::err('SyntaxError', 'yield is only valid in generator functions');
        }
        self::subscribe(
            $out[1],
            static fn(mixed $v) => self::drive($fb, $p, 1, $v),
            static fn(mixed $e) => self::drive($fb, $p, 2, new JsThrow($e)),
        );
    }

    private static function result(mixed $value, bool $done): JsObject
    {
        $o = new JsObject();
        $o->p = ['value' => $value, 'done' => $done];
        return $o;
    }

    /** ジェネレーターの next(1) / throw(2)。 */
    private static function genStep(JsObject $g, int $mode, mixed $val): JsObject
    {
        if ($g->in['done']) {
            if ($mode === 2) {
                throw $val;
            }
            return self::result(Undef::U, true);
        }
        if (!$g->in['started']) {
            if ($mode === 2) {
                $g->in['done'] = true;
                throw $val;
            }
            $g->in['started'] = true;
            $mode = 0;
        }
        $fb = $g->in['fb'];
        if ($fb->isRunning()) {
            throw Rt::err('TypeError', 'Generator is already running');
        }
        try {
            $out = self::sw($fb, $mode, $val);
        } catch (\Throwable $e) {
            $g->in['done'] = true;
            throw $e;
        }
        if ($fb->isTerminated()) {
            $g->in['done'] = true;
            return self::result($fb->getReturn(), true);
        }
        if ($out[0] !== 'yield') {
            $g->in['done'] = true;
            throw Rt::err('SyntaxError', 'await is only valid in async functions');
        }
        return self::result($out[1], false);
    }

    /** async ジェネレーターを、次の yield か終了まで進める。途中の await は待つ。 */
    private static function asyncGenStep(JsObject $g, JsObject $p, int $mode, mixed $val): void
    {
        if ($g->in['done']) {
            $mode === 2 ? self::settle($p, 2, $val->value) : self::settle($p, 1, self::result(Undef::U, true));
            return;
        }
        if (!$g->in['started']) {
            $g->in['started'] = true;
            $mode = 0;
        }
        $fb = $g->in['fb'];
        try {
            $out = self::sw($fb, $mode, $val);
        } catch (JsThrow $t) {
            $g->in['done'] = true;
            self::settle($p, 2, $t->value);
            return;
        }
        if ($fb->isTerminated()) {
            $g->in['done'] = true;
            self::resolve($p, self::result($fb->getReturn(), true));
            return;
        }
        if ($out[0] === 'await') {
            self::subscribe(
                $out[1],
                static fn(mixed $v) => self::asyncGenStep($g, $p, 1, $v),
                static fn(mixed $e) => self::asyncGenStep($g, $p, 2, new JsThrow($e)),
            );
            return;
        }
        self::settle($p, 1, self::result($out[1], false));
    }

    // ------------------------------------------------------------ Promise

    public static function isPromise(mixed $v): bool
    {
        return $v instanceof JsObject && $v->c !== null && $v->c === (Rt::$classes['Promise'] ?? null);
    }

    /** 内部状態: [状態(0 未決 / 1 成功 / 2 失敗), 値, 待っている処理, 失敗を誰かが受け取るか, 他の Promise に追従中か] */
    public static function newPromise(): JsObject
    {
        $p = new JsObject(Rt::$classes['Promise']);
        $p->in = [0, Undef::U, [], false, false];
        self::track($p);
        return $p;
    }

    public static function track(JsObject $p): void
    {
        if (count(Rt::$pending) >= Rt::MAX_PENDING) {
            throw new LimitError('too many pending promises');
        }
        Rt::$pending[spl_object_id($p)] = $p;
    }

    public static function resolved(mixed $v): JsObject
    {
        if (self::isPromise($v)) {
            return $v;
        }
        $p = self::newPromise();
        self::resolve($p, $v);
        return $p;
    }

    public static function settle(JsObject $p, int $state, mixed $v): void
    {
        if ($p->in[0] !== 0) {
            return;
        }
        $p->in[0] = $state;
        $p->in[1] = $v;
        unset(Rt::$pending[spl_object_id($p)]);
        $reactions = $p->in[2];
        $p->in[2] = [];
        foreach ($reactions as $r) {
            $h = $r[$state - 1];
            Rt::$micro[] = static fn() => $h($v);
        }
        if ($state === 2 && !$p->in[3]) {
            Rt::$unhandled[spl_object_id($p)] = $p;
        }
    }

    public static function resolve(JsObject $p, mixed $v): void
    {
        if ($p->in[0] !== 0 || $p->in[4]) {
            return;
        }
        if ($v === $p) {
            self::settle($p, 2, Rt::err('TypeError', 'Chaining cycle detected for promise')->value);
            return;
        }
        if ($v instanceof JsObject) {
            try {
                $then = self::isPromise($v) ? null : Rt::get($v, 'then');
            } catch (JsThrow $t) {
                self::settle($p, 2, $t->value);
                return;
            }
            if ($then === null || self::callable($then)) {
                $p->in[4] = true;
                Rt::$micro[] = static function () use ($p, $v, $then): void {
                    $done = false;
                    $res = static function (mixed $x) use (&$done, $p): void {
                        if (!$done) {
                            $done = true;
                            $p->in[4] = false;
                            self::resolve($p, $x);
                        }
                    };
                    $rej = static function (mixed $e) use (&$done, $p): void {
                        if (!$done) {
                            $done = true;
                            self::settle($p, 2, $e);
                        }
                    };
                    if ($then === null) {
                        self::subscribe($v, $res, $rej);
                        return;
                    }
                    try {
                        Rt::call($then, $v, [
                            self::fn('resolve', static function (array $a) use ($res) {
                                $res(Rt::arg($a, 0));
                                return Undef::U;
                            }),
                            self::fn('reject', static function (array $a) use ($rej) {
                                $rej(Rt::arg($a, 0));
                                return Undef::U;
                            }),
                        ]);
                    } catch (JsThrow $t) {
                        $rej($t->value);
                    }
                };
                return;
            }
        }
        self::settle($p, 1, $v);
    }

    /** Promise の決着時に呼ぶ PHP の処理を登録する。 */
    public static function subscribe(JsObject $p, \Closure $onFulfilled, \Closure $onRejected): void
    {
        $p->in[3] = true;
        unset(Rt::$unhandled[spl_object_id($p)]);
        if ($p->in[0] === 0) {
            $p->in[2][] = [$onFulfilled, $onRejected];
            return;
        }
        $h = $p->in[0] === 1 ? $onFulfilled : $onRejected;
        $v = $p->in[1];
        Rt::$micro[] = static fn() => $h($v);
    }

    /**
     * then。$onF / $onR は TS の関数、PHP の Closure(mixed): mixed、またはそれ以外(素通し)。
     */
    public static function then(JsObject $p, mixed $onF, mixed $onR): JsObject
    {
        $q = self::newPromise();
        $make = static fn(mixed $h, int $state) => static function (mixed $v) use ($h, $state, $q): void {
            try {
                if ($h instanceof \Closure) {
                    $r = $h($v);
                } elseif (self::callable($h)) {
                    $r = Rt::call($h, Undef::U, [$v]);
                } else {
                    $state === 1 ? self::resolve($q, $v) : self::settle($q, 2, $v);
                    return;
                }
            } catch (JsThrow $t) {
                self::settle($q, 2, $t->value);
                return;
            }
            self::resolve($q, $r);
        };
        self::subscribe($p, $make($onF, 1), $make($onR, 2));
        return $q;
    }

    /** await。Fiber の中なら中断し、外(モジュールの最上位)ならイベントループを回して待つ。 */
    public static function await(mixed $v): mixed
    {
        $p = self::resolved($v);
        if (\Fiber::getCurrent() !== null) {
            return \Fiber::suspend(['await', $p]);
        }
        $p->in[3] = true;
        unset(Rt::$unhandled[spl_object_id($p)]);
        Rt::runLoop($p);
        if ($p->in[0] === 1) {
            return $p->in[1];
        }
        if ($p->in[0] === 2) {
            throw new JsThrow($p->in[1], Rt::$file, Rt::$line);
        }
        throw Rt::err('Error', 'await: the promise was never settled');
    }

    // ------------------------------------------------------------ イテレーター

    /** 値の並びを順に返すイテレーター(配列の entries() や Map の keys() の戻り値)。 */
    public static function listIterator(array $items): JsObject
    {
        $it = new JsObject(Rt::$classes['ListIterator']);
        $it->in = [$items, 0];
        return $it;
    }

    // ------------------------------------------------------------ 登録

    public static function install(Env $g): void
    {
        $self = static fn(array $a, mixed $t) => $t;

        $li = new JsClass('Array Iterator');
        $li->methods['next'] = self::fn('next', static function (array $a, JsObject $t) {
            [$items, $i] = $t->in;
            if ($i >= count($items)) {
                return self::result(Undef::U, true);
            }
            $t->in[1] = $i + 1;
            return self::result($items[$i], false);
        });
        $li->methods[self::ITERATOR] = self::fn('[Symbol.iterator]', $self);
        Rt::$classes['ListIterator'] = $li;

        $gen = new JsClass('Generator');
        $gen->methods = [
            'next' => self::fn('next', static fn(array $a, JsObject $t) => self::genStep($t, 1, Rt::arg($a, 0))),
            'throw' => self::fn('throw', static fn(array $a, JsObject $t) => self::genStep($t, 2, new JsThrow(Rt::arg($a, 0)))),
            'return' => self::fn('return', static function (array $a, JsObject $t) {
                $t->in['done'] = true;
                return self::result(Rt::arg($a, 0), true);
            }),
            self::ITERATOR => self::fn('[Symbol.iterator]', $self),
        ];
        Rt::$classes['Generator'] = $gen;

        $agen = new JsClass('AsyncGenerator');
        $step = static fn(int $mode) => static function (array $a, JsObject $t) use ($mode) {
            $p = self::newPromise();
            self::asyncGenStep($t, $p, $mode, $mode === 2 ? new JsThrow(Rt::arg($a, 0)) : Rt::arg($a, 0));
            return $p;
        };
        $agen->methods = [
            'next' => self::fn('next', $step(1)),
            'throw' => self::fn('throw', $step(2)),
            'return' => self::fn('return', static function (array $a, JsObject $t) {
                $t->in['done'] = true;
                return self::resolved(self::result(Rt::arg($a, 0), true));
            }),
            self::ASYNC_ITERATOR => self::fn('[Symbol.asyncIterator]', $self),
        ];
        Rt::$classes['AsyncGenerator'] = $agen;

        // ---- Symbol
        $g->v['Symbol'] = new NativeFunction('Symbol', static fn(array $a) => new JsSymbol(($d = Rt::arg($a, 0)) === Undef::U ? '' : Rt::toStr($d)), [
            'iterator' => new JsSymbol('Symbol.iterator', self::ITERATOR),
            'asyncIterator' => new JsSymbol('Symbol.asyncIterator', self::ASYNC_ITERATOR),
        ]);

        // ---- Promise
        $pc = new JsClass('Promise');
        Rt::$classes['Promise'] = $g->v['Promise'] = $pc;
        $resolver = static fn(JsObject $p) => self::fn('resolve', static function (array $a) use ($p) {
            self::resolve($p, Rt::arg($a, 0));
            return Undef::U;
        });
        $rejecter = static fn(JsObject $p) => self::fn('reject', static function (array $a) use ($p) {
            self::settle($p, 2, Rt::arg($a, 0));
            return Undef::U;
        });
        $pc->native = static function (JsObject $o, array $a) use ($resolver, $rejecter): void {
            $o->in = [0, Undef::U, [], false, false];
            self::track($o);
            $ex = Rt::arg($a, 0);
            if (!self::callable($ex)) {
                throw Rt::err('TypeError', 'Promise resolver is not a function');
            }
            try {
                Rt::call($ex, Undef::U, [$resolver($o), $rejecter($o)]);
            } catch (JsThrow $t) {
                self::settle($o, 2, $t->value);
            }
        };
        $pc->methods = [
            'then' => self::fn('then', static fn(array $a, JsObject $t) => self::then($t, Rt::arg($a, 0), Rt::arg($a, 1))),
            'catch' => self::fn('catch', static fn(array $a, JsObject $t) => self::then($t, null, Rt::arg($a, 0))),
            'finally' => self::fn('finally', static function (array $a, JsObject $t) {
                $f = Rt::arg($a, 0);
                if (!self::callable($f)) {
                    return self::then($t, null, null);
                }
                return self::then(
                    $t,
                    static fn(mixed $v) => self::then(self::resolved(Rt::call($f, Undef::U, [])), static fn() => $v, null),
                    static fn(mixed $e) => self::then(self::resolved(Rt::call($f, Undef::U, [])), static fn() => throw new JsThrow($e), null),
                );
            }),
        ];
        $pc->p['resolve'] = self::fn('resolve', static fn(array $a) => self::resolved(Rt::arg($a, 0)));
        $pc->p['reject'] = self::fn('reject', static function (array $a) {
            $p = self::newPromise();
            self::settle($p, 2, Rt::arg($a, 0));
            return $p;
        });
        /** all / allSettled / any の共通部分。$mode: 0 = all, 1 = allSettled, 2 = any */
        $combine = static fn(int $mode) => static function (array $a) use ($mode) {
            $items = Rt::iterate(Rt::arg($a, 0));
            $out = self::newPromise();
            $n = count($items);
            $results = array_fill(0, $n, Undef::U);
            $left = $n;
            $finish = static function () use ($out, &$results, $mode): void {
                if ($mode === 2) {
                    $e = Rt::err('Error', 'All promises were rejected')->value;
                    $e->p['errors'] = new JsArray($results);
                    $e->p['name'] = 'AggregateError';
                    self::settle($out, 2, $e);
                } else {
                    self::settle($out, 1, new JsArray($results));
                }
            };
            if ($n === 0) {
                $finish();
                return $out;
            }
            foreach ($items as $i => $item) {
                $record = static function (mixed $v) use ($i, &$results, &$left, $finish): void {
                    $results[$i] = $v;
                    if (--$left === 0) {
                        $finish();
                    }
                };
                $wrap = static function (string $status, string $key, mixed $v): JsObject {
                    $o = new JsObject();
                    $o->p = ['status' => $status, $key => $v];
                    return $o;
                };
                self::subscribe(
                    self::resolved($item),
                    match ($mode) {
                        0 => $record,
                        1 => static fn(mixed $v) => $record($wrap('fulfilled', 'value', $v)),
                        default => static fn(mixed $v) => self::settle($out, 1, $v),
                    },
                    match ($mode) {
                        0 => static fn(mixed $e) => self::settle($out, 2, $e),
                        1 => static fn(mixed $e) => $record($wrap('rejected', 'reason', $e)),
                        default => $record,
                    },
                );
            }
            return $out;
        };
        $pc->p['all'] = self::fn('all', $combine(0));
        $pc->p['allSettled'] = self::fn('allSettled', $combine(1));
        $pc->p['any'] = self::fn('any', $combine(2));
        $pc->p['race'] = self::fn('race', static function (array $a) {
            $out = self::newPromise();
            foreach (Rt::iterate(Rt::arg($a, 0)) as $item) {
                self::subscribe(self::resolved($item), static fn(mixed $v) => self::settle($out, 1, $v), static fn(mixed $e) => self::settle($out, 2, $e));
            }
            return $out;
        });

        // ---- タイマーとマイクロタスク
        $timer = static fn(bool $repeat) => static function (array $a) use ($repeat) {
            $f = Rt::arg($a, 0);
            if (!self::callable($f)) {
                throw Rt::err('TypeError', 'The "callback" argument must be of type function');
            }
            $ms = Rt::toNum(Rt::arg($a, 1));
            $ms = is_nan((float)$ms) ? 1.0 : max(1.0, (float)$ms);
            if (count(Rt::$timers) >= 10000) {
                throw new LimitError('too many timers');
            }
            $id = ++Rt::$timerSeq;
            Rt::$timers[$id] = [Rt::$clock + $ms, $id, $f, array_slice($a, 2), $repeat ? $ms : null];
            return $id;
        };
        $clear = self::fn('clearTimeout', static function (array $a) {
            $id = Rt::arg($a, 0);
            if (is_int($id)) {
                unset(Rt::$timers[$id]);
            }
            return Undef::U;
        });
        $g->v['setTimeout'] = self::fn('setTimeout', $timer(false));
        $g->v['setInterval'] = self::fn('setInterval', $timer(true));
        $g->v['clearTimeout'] = $clear;
        $g->v['clearInterval'] = $clear;
        $g->v['queueMicrotask'] = self::fn('queueMicrotask', static function (array $a) {
            $f = Rt::arg($a, 0);
            Rt::$micro[] = static fn() => Rt::call($f, Undef::U, []);
            return Undef::U;
        });
    }
}
