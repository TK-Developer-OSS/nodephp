<?php
declare(strict_types=1);

namespace LogicPHP\LogicChain;

/**
 * ロジックチェーンのノード(式木と文)。
 *
 * nodephp が TS から作った連想配列を、Builder がこれらのクラスのインスタンスに
 * 乗せ換える。演算ノードは左右のオペランドへの参照を持ち、木をたどって評価する。
 */
abstract class Node
{
    public int $line = 0;

    /**
     * 代入先 $t に値を入れる。$mode: 0 = let 宣言, 1 = const 宣言, 2 = 既存の変数・プロパティへの代入
     */
    public static function assignTo(Node $t, Env $e, mixed $v, int $mode): void
    {
        if ($t instanceof IdentNode) {
            if ($mode === 2) {
                $e->set($t->name, $v);
            } else {
                $e->v[$t->name] = $v;
                if ($mode === 1) {
                    $e->k[$t->name] = true;
                }
            }
        } elseif ($t instanceof ObjectPattern || $t instanceof ArrayPattern) {
            $t->bind($e, $v, $mode);
        } elseif ($t instanceof MemberNode) {
            Rt::set($t->obj->eval($e), $t->name, $v);
        } elseif ($t instanceof IndexNode) {
            Rt::set($t->obj->eval($e), $t->index->eval($e), $v);
        } else {
            throw Rt::err('SyntaxError', 'Invalid assignment target');
        }
    }

    /** @param list<Expr> $nodes @return list<mixed> */
    public static function evalArgs(array $nodes, Env $e): array
    {
        $out = [];
        foreach ($nodes as $n) {
            if ($n instanceof SpreadNode) {
                foreach (Rt::iterate($n->arg->eval($e)) as $x) {
                    $out[] = $x;
                }
            } else {
                $out[] = $n->eval($e);
            }
        }
        return $out;
    }
}

abstract class Expr extends Node
{
    abstract public function eval(Env $e): mixed;
}

abstract class Stmt extends Node
{
    /** @var list<string> この文(ループ)に付いたラベル */
    public array $labels = [];

    /**
     * ループ本体の結果を解釈する。戻り値: 0 = 次の回へ, 1 = ループを抜ける, 2 = 結果を外へ伝える
     */
    protected function loopSignal(mixed $r): int
    {
        if ($r === null || $r === Sig::Continue) {
            return 0;
        }
        if ($r === Sig::Break) {
            return 1;
        }
        if ($r instanceof LabelSig && in_array($r->label, $this->labels, true)) {
            return $r->isBreak ? 1 : 0;
        }
        return 2;
    }

    /** @return null|Sig|Ret null = 通常終了 */
    abstract public function exec(Env $e): mixed;
}

// ====================================================================== 値

class Literal extends Expr
{
    public function __construct(public mixed $v)
    {
    }

    public function eval(Env $e): mixed
    {
        return $this->v;
    }
}

final class NumberValue extends Literal
{
}

final class StringValue extends Literal
{
}

final class BooleanValue extends Literal
{
}

final class NullValue extends Literal
{
}

final class UndefinedValue extends Literal
{
}

final class TemplateNode extends Expr
{
    /** @param list<string> $quasis @param list<Expr> $exprs */
    public function __construct(public array $quasis, public array $exprs)
    {
    }

    public function eval(Env $e): mixed
    {
        $s = $this->quasis[0];
        foreach ($this->exprs as $i => $x) {
            $s .= Rt::toStr($x->eval($e)) . $this->quasis[$i + 1];
        }
        if (strlen($s) > Rt::MAX_STRING) {
            throw new LimitError('string too long');
        }
        return $s;
    }
}

/**
 * タグつきテンプレートの文字列部分。JS と同じく、同じ場所では毎回同じ配列を渡す。
 * この配列はソースに書かれた文字列からだけ作られるので、ホスト側(html タグなど)は
 * isSite() で「ソースに直接書かれた文字列か」を確かめられる。
 */
final class TemplateStringsNode extends Expr
{
    /** @var \WeakMap<JsArray,list<string>>|null 作った配列 → 元の文字列 */
    private static ?\WeakMap $sites = null;
    private ?JsArray $arr = null;

    /** @param list<string> $quasis */
    public function __construct(public array $quasis)
    {
    }

    public function eval(Env $e): mixed
    {
        if ($this->arr === null) {
            $this->arr = new JsArray($this->quasis);
            $this->arr->x['raw'] = new JsArray($this->quasis);
            self::$sites ??= new \WeakMap();
            self::$sites[$this->arr] = $this->quasis;
        }
        return $this->arr;
    }

    /** ソースのタグつきテンプレートから作られ、書き換えられていない配列なら、その文字列を返す。 */
    public static function isSite(mixed $v): ?array
    {
        if (!$v instanceof JsArray || self::$sites === null || !isset(self::$sites[$v])) {
            return null;
        }
        $q = self::$sites[$v];
        return $v->a === $q ? $q : null;
    }
}

final class TaggedTemplateNode extends Expr
{
    public function __construct(public CallNode $call)
    {
    }

    public function eval(Env $e): mixed
    {
        $this->call->line = $this->line;
        return $this->call->eval($e);
    }
}

final class RegexNode extends Expr
{
    public function __construct(public string $pattern, public string $flags)
    {
    }

    public function eval(Env $e): mixed
    {
        return Builtins::regex($this->pattern, $this->flags);
    }
}

/** 変数の参照。 */
final class IdentNode extends Expr
{
    public function __construct(public string $name)
    {
    }

    public function eval(Env $e): mixed
    {
        $n = $this->name;
        for ($s = $e; $s !== null; $s = $s->up) {
            if (isset($s->v[$n]) || array_key_exists($n, $s->v)) {
                return $s->v[$n];
            }
        }
        throw Rt::err('ReferenceError', "{$n} is not defined");
    }
}

/** `this` の参照。 */
final class ThisNode extends Expr
{
    public function eval(Env $e): mixed
    {
        for ($s = $e; $s !== null; $s = $s->up) {
            if (isset($s->v['this']) || array_key_exists('this', $s->v)) {
                return $s->v['this'];
            }
        }
        return Undef::U;
    }
}

final class SpreadNode extends Expr
{
    public function __construct(public Expr $arg)
    {
    }

    public function eval(Env $e): mixed
    {
        throw Rt::err('SyntaxError', 'Unexpected spread');
    }
}

final class ArrayNode extends Expr
{
    /** @param list<?Expr> $items */
    public function __construct(public array $items)
    {
    }

    public function eval(Env $e): mixed
    {
        $out = [];
        $d = 1;
        $deep = null;
        foreach ($this->items as $n) {
            if ($n === null) {
                $out[] = Undef::U;
            } elseif ($n instanceof SpreadNode) {
                foreach (Rt::iterate($n->arg->eval($e)) as $x) {
                    $out[] = $x;
                    if ($x instanceof Box) {
                        $d = 2;
                        $deep[] = $x;
                    }
                }
            } else {
                $out[] = $x = $n->eval($e);
                if ($x instanceof Box) {
                    $d = 2;
                    if ($x->d !== 1) {
                        $deep[] = $x;
                    } elseif ($x->t < 1) {
                        $x->t = 1;
                    }
                }
            }
        }
        $arr = new JsArray($out);
        $arr->d = $d;
        if ($deep !== null) {
            foreach ($deep as $x) {
                Box::join($arr, $x);
            }
        }
        return $arr;
    }
}

final class ObjectNode extends Expr
{
    /** 整数キー・計算キー・スプレッドがあり、キーの並べ替えが要るかもしれない */
    public bool $intKeys = false;

    /** @param list<array{0:bool,1:?string,2:?Expr,3:Expr}> $props [スプレッドか, キー, 計算キー, 値] */
    public function __construct(public array $props)
    {
    }

    public function eval(Env $e): mixed
    {
        $o = new JsObject();
        $o->d = 1;
        foreach ($this->props as [$kind, $key, $computed, $value]) {
            if ($kind === 1) {
                $src = $value->eval($e);
                if ($src instanceof JsObject) {
                    foreach ($src->p as $k => $x) {
                        Box::put($o, $o->p[$k] = $x instanceof Accessor ? Rt::get($src, $k) : $x);
                    }
                } elseif ($src instanceof JsArray) {
                    foreach ($src->a as $k => $x) {
                        Box::put($o, $o->p[$k] = $x);
                    }
                } elseif (is_string($src)) {
                    foreach (Rt::iterate($src) as $k => $x) {
                        Box::put($o, $o->p[$k] = $x);
                    }
                }
                continue;
            }
            if ($computed !== null) {
                $key = Rt::toKey($computed->eval($e));
            }
            if ($kind === 0) {
                $o->p[$key] = $x = $value->eval($e);
                if ($x instanceof Box) {
                    if ($x->d === 1 && $x !== $o) {
                        if ($x->t <= $o->t) {
                            if ($o->t >= Box::MAX_DEPTH - 1) {
                                throw Depth::over();
                            }
                            $x->t = $o->t + 1;
                        }
                        $o->d = 2;
                    } else {
                        Box::join($o, $x);
                    }
                }
                continue;
            }
            $acc = ($o->p[$key] ?? null) instanceof Accessor ? $o->p[$key] : ($o->p[$key] = new Accessor());
            if ($kind === 2) {
                $acc->get = $value->eval($e);
            } else {
                $acc->set = $value->eval($e);
            }
        }
        if ($this->intKeys) {
            Rt::sortIntKeys($o);
        }
        return $o;
    }
}

final class FunctionNode extends Expr
{
    /** @var ?list<string> すべての引数が単純な名前のときの名前の並び(高速経路) */
    public ?array $simple = null;
    /** @var list<string> コンストラクタ引数プロパティ(`constructor(private x)`)の名前 */
    public array $props = [];
    public bool $selfRef = false;
    public string $file = '';
    /** 0 = 普通の関数, 1 = async, 2 = ジェネレーター, 3 = async ジェネレーター */
    public int $kind = 0;
    /** 本体で arguments を使っているか */
    public bool $usesArgs = false;

    /**
     * @param list<array{0:Node,1:?Expr,2:bool}> $params [代入先, 既定値, 残余引数か]
     */
    public function __construct(
        public ?string $name,
        public array $params,
        public ?BlockNode $body,
        public ?Expr $expr,
        public bool $arrow,
    ) {
    }

    public function eval(Env $e): mixed
    {
        if ($this->selfRef) {
            // 名前つき関数式は自分自身を名前で参照できる
            $e = new Env($e);
            return $e->v[$this->name] = new JsFunction($this, $e);
        }
        return new JsFunction($this, $e);
    }

    public function bindParams(Env $env, array $args): void
    {
        $i = 0;
        $c = count($args);
        foreach ($this->params as [$target, $default, $rest]) {
            if ($rest) {
                Node::assignTo($target, $env, new JsArray(array_slice($args, $i)), 0);
                break;
            }
            $v = $i < $c ? $args[$i] : Undef::U;
            if ($v === Undef::U && $default !== null) {
                $v = $default->eval($env);
            }
            Node::assignTo($target, $env, $v, 0);
            $i++;
        }
    }
}

final class ClassNode extends Expr
{
    /**
     * @param list<array{0:string,1:bool,2:?string,3:?Expr,4:null|Expr|FunctionNode}> $members [種類, static か, キー, 計算キー, 値]
     */
    public function __construct(
        public ?string $name,
        public ?Expr $parent,
        public ?FunctionNode $ctor,
        public array $members,
    ) {
    }

    public function eval(Env $e): mixed
    {
        $c = new JsClass($this->name ?? '');
        if ($this->parent !== null) {
            $p = $this->parent->eval($e);
            if (!$p instanceof JsClass) {
                throw Rt::err('TypeError', 'Class extends value ' . Rt::inspect($p, 0, []) . ' is not a constructor or null');
            }
            $c->parent = $p;
        }
        $ce = new Env($e);
        if ($this->name !== null) {
            $ce->v[$this->name] = $c;
        }
        $c->env = $ce;
        if ($this->ctor !== null) {
            $c->ctor = new JsFunction($this->ctor, $ce);
            $c->ctor->home = $c;
        }
        $statics = [];
        foreach ($this->members as [$kind, $static, $key, $computed, $value]) {
            if ($kind === 'field' || $kind === 'staticBlock') {
                if ($static) {
                    $statics[] = [$key, $computed, $value];
                } else {
                    $c->fields[] = [$key, $computed, $value];
                }
                continue;
            }
            if ($computed !== null) {
                $key = Rt::toKey($computed->eval($ce));
            }
            $f = new JsFunction($value, $ce);
            $f->home = $c;
            if ($kind === 'get') {
                $c->getters[$key] = $f;
            } elseif ($kind === 'set') {
                $c->setters[$key] = $f;
            } elseif ($static) {
                $c->p[$key] = $f;
            } else {
                $c->methods[$key] = $f;
            }
        }
        if ($statics) {
            $se = new Env($ce);
            $se->v['this'] = $c;
            foreach ($statics as [$key, $computed, $value]) {
                if ($value instanceof FunctionNode && $key === null && $computed === null) {
                    Rt::callBody(new JsFunction($value, $ce), $c, []); // static { ... }
                    continue;
                }
                if ($computed !== null) {
                    $key = Rt::toKey($computed->eval($se));
                }
                $c->p[$key] = $value === null ? Undef::U : $value->eval($se);
            }
        }
        return $c;
    }
}

// ====================================================================== 単項演算

abstract class UnaryNode extends Expr
{
    public function __construct(public Expr $arg)
    {
    }
}

final class NotNode extends UnaryNode
{
    public function eval(Env $e): mixed
    {
        return !Rt::truthy($this->arg->eval($e));
    }
}

final class NegNode extends UnaryNode
{
    public function eval(Env $e): mixed
    {
        $v = $this->arg->eval($e);
        if ($v instanceof JsBigInt) {
            return new JsBigInt($v->v === '0' ? '0' : ($v->v[0] === '-' ? substr($v->v, 1) : '-' . $v->v));
        }
        $n = Rt::toNum($v);
        return $n === 0 ? -0.0 : -$n;
    }
}

final class PlusNode extends UnaryNode
{
    public function eval(Env $e): mixed
    {
        $v = $this->arg->eval($e);
        if ($v instanceof JsBigInt) {
            throw Rt::err('TypeError', 'Cannot convert a BigInt value to a number');
        }
        return Rt::toNum($v);
    }
}

final class BitNotNode extends UnaryNode
{
    public function eval(Env $e): mixed
    {
        $v = $this->arg->eval($e);
        if ($v instanceof JsBigInt) {
            return Rt::bigop('Sub', new JsBigInt(BigNum::neg($v->v)), new JsBigInt('1'));
        }
        return ~Rt::toInt32($v);
    }
}

final class TypeOfNode extends UnaryNode
{
    public function eval(Env $e): mixed
    {
        if ($this->arg instanceof IdentNode && !$e->has($this->arg->name)) {
            return 'undefined';
        }
        return Rt::typeOf($this->arg->eval($e));
    }
}

final class VoidNode extends UnaryNode
{
    public function eval(Env $e): mixed
    {
        $this->arg->eval($e);
        return Undef::U;
    }
}

final class DeleteNode extends UnaryNode
{
    public function eval(Env $e): mixed
    {
        $t = $this->arg;
        if ($t instanceof MemberNode) {
            $o = $t->obj->eval($e);
            $k = $t->name;
        } elseif ($t instanceof IndexNode) {
            $o = $t->obj->eval($e);
            $k = Rt::toKey($t->index->eval($e));
        } else {
            return true;
        }
        if ($o instanceof JsObject) {
            if ($o->c !== null && $o->c->typed < 0) {
                return JsProxy::delete($o, $k);
            }
            unset($o->p[$k]);
        } elseif ($o instanceof JsArray && is_int($k) && $k >= 0 && $k < count($o->a)) {
            $o->a[$k] = Undef::U;
        } elseif ($o instanceof JsClass) {
            unset($o->p[$k]);
        } elseif ($o === null || $o === Undef::U) {
            throw Rt::err('TypeError', 'Cannot convert undefined or null to object');
        }
        return true;
    }
}

/** `++x` `x--` など。 */
final class UpdateNode extends Expr
{
    public function __construct(public Node $target, public int $delta, public bool $prefix)
    {
    }

    public function eval(Env $e): mixed
    {
        $t = $this->target;
        if ($t instanceof IdentNode) {
            $n = $t->name;
            for ($s = $e; $s !== null; $s = $s->up) {
                if (isset($s->v[$n]) || array_key_exists($n, $s->v)) {
                    break;
                }
            }
            if ($s === null) {
                throw Rt::err('ReferenceError', "{$n} is not defined");
            }
            if (isset($s->k[$n])) {
                throw Rt::err('TypeError', 'Assignment to constant variable.');
            }
            $old = $s->v[$n];
            if ($old instanceof JsBigInt) {
                $new = $s->v[$n] = Rt::bigop('Add', $old, new JsBigInt((string)$this->delta));
                return $this->prefix ? $new : $old;
            }
            if (!is_int($old)) {
                $old = Rt::toNum($old);
            }
            $new = $s->v[$n] = $old + $this->delta;
        } else {
            $o = $t->obj->eval($e);
            $k = $t instanceof MemberNode ? $t->name : $t->index->eval($e);
            $old = Rt::get($o, $k);
            $new = $old instanceof JsBigInt ? Rt::bigop('Add', $old, new JsBigInt((string)$this->delta)) : ($old = Rt::toNum($old)) + $this->delta;
            Rt::set($o, $k, $new);
        }
        return $this->prefix ? $new : $old;
    }
}

// ====================================================================== 二項演算(左右のオペランドを参照する)

abstract class BinaryNode extends Expr
{
    public function __construct(public Expr $left, public Expr $right)
    {
    }
}

final class AddNode extends BinaryNode
{
    public function eval(Env $e): mixed
    {
        $a = $this->left->eval($e);
        $b = $this->right->eval($e);
        return is_int($a) && is_int($b) ? $a + $b : Rt::add($a, $b);
    }
}

final class SubNode extends BinaryNode
{
    public function eval(Env $e): mixed
    {
        $a = $this->left->eval($e);
        $b = $this->right->eval($e);
        if (is_int($a) && is_int($b)) {
            return $a - $b;
        }
        if ($a instanceof JsBigInt || $b instanceof JsBigInt) {
            return Rt::bigop('Sub', $a, $b);
        }
        return Rt::toNum($a) - Rt::toNum($b);
    }
}

final class MulNode extends BinaryNode
{
    public function eval(Env $e): mixed
    {
        $a = $this->left->eval($e);
        $b = $this->right->eval($e);
        if (is_int($a) && is_int($b)) {
            $r = $a * $b;
            if (is_int($r) && $r < 9007199254740992 && $r > -9007199254740992) {
                return $r;
            }
        }
        if ($a instanceof JsBigInt || $b instanceof JsBigInt) {
            return Rt::bigop('Mul', $a, $b);
        }
        return Rt::mul(Rt::toNum($a), Rt::toNum($b));
    }
}

final class DivNode extends BinaryNode
{
    public function eval(Env $e): mixed
    {
        $a = $this->left->eval($e);
        $b = $this->right->eval($e);
        if ($a instanceof JsBigInt || $b instanceof JsBigInt) {
            return Rt::bigop('Div', $a, $b);
        }
        return Rt::div(Rt::toNum($a), Rt::toNum($b));
    }
}

final class ModNode extends BinaryNode
{
    public function eval(Env $e): mixed
    {
        $a = $this->left->eval($e);
        $b = $this->right->eval($e);
        if (is_int($a) && is_int($b) && $b !== 0) {
            return $a % $b;
        }
        if ($a instanceof JsBigInt || $b instanceof JsBigInt) {
            return Rt::bigop('Mod', $a, $b);
        }
        return Rt::mod(Rt::toNum($a), Rt::toNum($b));
    }
}

final class PowNode extends BinaryNode
{
    public function eval(Env $e): mixed
    {
        $a = $this->left->eval($e);
        $b = $this->right->eval($e);
        if ($a instanceof JsBigInt || $b instanceof JsBigInt) {
            return Rt::bigop('Pow', $a, $b);
        }
        return Rt::pow(Rt::toNum($a), Rt::toNum($b));
    }
}

/** `===` */
final class EqualsNode extends BinaryNode
{
    public function eval(Env $e): mixed
    {
        $a = $this->left->eval($e);
        $b = $this->right->eval($e);
        if (is_int($a) || is_float($a)) {
            return (is_int($b) || is_float($b)) && $a == $b;
        }
        if ($a instanceof JsBigInt) {
            return $b instanceof JsBigInt && $a->v === $b->v;
        }
        return $a === $b;
    }
}

/** `!==` */
final class NotEqualsNode extends BinaryNode
{
    public function eval(Env $e): mixed
    {
        return !Rt::strictEq($this->left->eval($e), $this->right->eval($e));
    }
}

/** `==` */
final class LooseEqualsNode extends BinaryNode
{
    public function eval(Env $e): mixed
    {
        return Rt::looseEq($this->left->eval($e), $this->right->eval($e));
    }
}

/** `!=` */
final class LooseNotEqualsNode extends BinaryNode
{
    public function eval(Env $e): mixed
    {
        return !Rt::looseEq($this->left->eval($e), $this->right->eval($e));
    }
}

final class LtNode extends BinaryNode
{
    public function eval(Env $e): mixed
    {
        $a = $this->left->eval($e);
        $b = $this->right->eval($e);
        return is_int($a) && is_int($b) ? $a < $b : Rt::lt($a, $b);
    }
}

final class GtNode extends BinaryNode
{
    public function eval(Env $e): mixed
    {
        $a = $this->left->eval($e);
        $b = $this->right->eval($e);
        return is_int($a) && is_int($b) ? $a > $b : Rt::lt($b, $a);
    }
}

final class LeNode extends BinaryNode
{
    public function eval(Env $e): mixed
    {
        $a = $this->left->eval($e);
        $b = $this->right->eval($e);
        return is_int($a) && is_int($b) ? $a <= $b : Rt::le($a, $b);
    }
}

final class GeNode extends BinaryNode
{
    public function eval(Env $e): mixed
    {
        $a = $this->left->eval($e);
        $b = $this->right->eval($e);
        return is_int($a) && is_int($b) ? $a >= $b : Rt::le($b, $a);
    }
}

/** `&&`(左が偽なら右を評価しない) */
final class AndNode extends BinaryNode
{
    public function eval(Env $e): mixed
    {
        $a = $this->left->eval($e);
        return Rt::truthy($a) ? $this->right->eval($e) : $a;
    }
}

/** `||` */
final class OrNode extends BinaryNode
{
    public function eval(Env $e): mixed
    {
        $a = $this->left->eval($e);
        return Rt::truthy($a) ? $a : $this->right->eval($e);
    }
}

/** `??` */
final class CoalesceNode extends BinaryNode
{
    public function eval(Env $e): mixed
    {
        $a = $this->left->eval($e);
        return $a === null || $a === Undef::U ? $this->right->eval($e) : $a;
    }
}

/** ビット演算とシフト。 */
final class BitNode extends BinaryNode
{
    public string $op = '';

    public function eval(Env $e): mixed
    {
        return Rt::binop($this->op, $this->left->eval($e), $this->right->eval($e));
    }
}

final class InstanceOfNode extends BinaryNode
{
    public function eval(Env $e): mixed
    {
        return Rt::instanceOf($this->left->eval($e), $this->right->eval($e));
    }
}

final class InNode extends BinaryNode
{
    public function eval(Env $e): mixed
    {
        $k = $this->left->eval($e);
        return Rt::has($this->right->eval($e), $k);
    }
}

// ====================================================================== 代入・条件・参照・呼び出し

final class AssignNode extends Expr
{
    /** @param ?string $op null は単純代入。'Add' などは複合代入、'And' 'Or' 'Coalesce' は論理代入 */
    public function __construct(public Node $target, public ?string $op, public Expr $value)
    {
    }

    public function eval(Env $e): mixed
    {
        $t = $this->target;
        $op = $this->op;
        if ($t instanceof IdentNode) {
            $n = $t->name;
            if ($op === null) {
                $v = $this->value->eval($e);
                for ($s = $e; $s !== null; $s = $s->up) {
                    if (isset($s->v[$n]) || array_key_exists($n, $s->v)) {
                        if (isset($s->k[$n])) {
                            throw Rt::err('TypeError', 'Assignment to constant variable.');
                        }
                        return $s->v[$n] = $v;
                    }
                }
                throw Rt::err('ReferenceError', "{$n} is not defined");
            }
            for ($s = $e; $s !== null; $s = $s->up) {
                if (isset($s->v[$n]) || array_key_exists($n, $s->v)) {
                    break;
                }
            }
            if ($s === null) {
                throw Rt::err('ReferenceError', "{$n} is not defined");
            }
            if ($op === 'Add') {
                $r = $this->value->eval($e);
                if (isset($s->k[$n])) {
                    throw Rt::err('TypeError', 'Assignment to constant variable.');
                }
                $cur = $s->v[$n];
                if (is_int($cur) && is_int($r)) {
                    return $s->v[$n] = $cur + $r;
                }
                if (is_string($cur) && (is_string($r) || is_int($r))) {
                    // 文字列への追記は、長い文字列を毎回コピーしないようその場で行う
                    unset($cur);
                    $s->v[$n] .= $r;
                    if (strlen($s->v[$n]) > Rt::MAX_STRING) {
                        throw new LimitError('string too long');
                    }
                    return $s->v[$n];
                }
                return $s->v[$n] = Rt::add($cur, $r);
            }
            $cur = $s->v[$n];
            if ($op === 'And' || $op === 'Or' || $op === 'Coalesce') {
                if (!self::needsRight($op, $cur)) {
                    return $cur;
                }
                $v = $this->value->eval($e);
            } else {
                $v = Rt::binop($op, $cur, $this->value->eval($e));
            }
            if (isset($s->k[$n])) {
                throw Rt::err('TypeError', 'Assignment to constant variable.');
            }
            return $s->v[$n] = $v;
        }
        if ($t instanceof MemberNode || $t instanceof IndexNode) {
            $o = $t->obj->eval($e);
            $k = $t instanceof MemberNode ? $t->name : $t->index->eval($e);
            if ($op === null) {
                $v = $this->value->eval($e);
                Rt::set($o, $k, $v);
                return $v;
            }
            if ($op === 'Add' && $o instanceof JsObject && (is_string($k) || is_int($k)) && isset($o->p[$k]) && is_string($o->p[$k])) {
                $r = $this->value->eval($e);
                if ((is_string($r) || is_int($r)) && isset($o->p[$k]) && is_string($o->p[$k])) {
                    $o->p[$k] .= $r;
                    if (strlen($o->p[$k]) > Rt::MAX_STRING) {
                        throw new LimitError('string too long');
                    }
                    return $o->p[$k];
                }
                $v = Rt::add(Rt::get($o, $k), $r);
                Rt::set($o, $k, $v);
                return $v;
            }
            $cur = Rt::get($o, $k);
            if ($op === 'And' || $op === 'Or' || $op === 'Coalesce') {
                if (!self::needsRight($op, $cur)) {
                    return $cur;
                }
                $v = $this->value->eval($e);
            } else {
                $v = Rt::binop($op, $cur, $this->value->eval($e));
            }
            Rt::set($o, $k, $v);
            return $v;
        }
        $v = $this->value->eval($e);
        Node::assignTo($t, $e, $v, 2);
        return $v;
    }

    private static function needsRight(string $op, mixed $cur): bool
    {
        return match ($op) {
            'And' => Rt::truthy($cur),
            'Or' => !Rt::truthy($cur),
            default => $cur === null || $cur === Undef::U,
        };
    }
}

/** 三項演算子 `test ? a : b` */
final class CondNode extends Expr
{
    public function __construct(public Expr $test, public Expr $then, public Expr $else)
    {
    }

    public function eval(Env $e): mixed
    {
        return Rt::truthy($this->test->eval($e)) ? $this->then->eval($e) : $this->else->eval($e);
    }
}

/** `obj.name` */
final class MemberNode extends Expr
{
    public function __construct(public Expr $obj, public string $name, public bool $optional = false)
    {
    }

    public function eval(Env $e): mixed
    {
        $o = $this->obj->eval($e);
        if ($o instanceof JsObject) {
            $k = $this->name;
            if (isset($o->p[$k])) {
                $v = $o->p[$k];
                if (!$v instanceof Accessor) {
                    return $v;
                }
            }
        } elseif ($this->optional && ($o === null || $o === Undef::U)) {
            throw new OptShort();
        }
        return Rt::get($o, $this->name);
    }
}

/** `obj[index]` */
final class IndexNode extends Expr
{
    public function __construct(public Expr $obj, public Expr $index, public bool $optional = false)
    {
    }

    public function eval(Env $e): mixed
    {
        $o = $this->obj->eval($e);
        if ($this->optional && ($o === null || $o === Undef::U)) {
            throw new OptShort();
        }
        $k = $this->index->eval($e);
        if ($o instanceof JsArray && is_int($k)) {
            return $k >= 0 && $k < count($o->a) ? $o->a[$k] : Undef::U;
        }
        return Rt::get($o, $k);
    }
}

/** 省略可能チェーン全体。途中が null/undefined なら undefined。 */
final class OptChainNode extends Expr
{
    public function __construct(public Expr $expr)
    {
    }

    public function eval(Env $e): mixed
    {
        try {
            return $this->expr->eval($e);
        } catch (OptShort) {
            return Undef::U;
        }
    }
}

final class CallNode extends Expr
{
    public bool $spread = false;

    /** @param list<Expr> $args */
    public function __construct(public Expr $callee, public array $args, public bool $optional = false)
    {
    }

    public function eval(Env $e): mixed
    {
        $c = $this->callee;
        if ($c instanceof MemberNode) {
            $o = $c->obj->eval($e);
            if ($o === null || $o === Undef::U) {
                if ($c->optional) {
                    throw new OptShort();
                }
                throw Rt::err('TypeError', 'Cannot read properties of ' . Rt::toStr($o) . " (reading '{$c->name}')");
            }
            if ($this->optional) {
                $f = Rt::get($o, $c->name);
                if ($f === null || $f === Undef::U) {
                    throw new OptShort();
                }
            }
            $args = $this->evalArgs2($e);
            Rt::$line = $this->line;
            return Rt::invoke($o, $c->name, $args);
        }
        if ($c instanceof IndexNode) {
            $o = $c->obj->eval($e);
            if ($c->optional && ($o === null || $o === Undef::U)) {
                throw new OptShort();
            }
            $k = Rt::toKey($c->index->eval($e));
            if ($this->optional) {
                $f = Rt::get($o, $k);
                if ($f === null || $f === Undef::U) {
                    throw new OptShort();
                }
            }
            $args = $this->evalArgs2($e);
            Rt::$line = $this->line;
            return Rt::invoke($o, $k, $args);
        }
        if ($c instanceof SuperMemberNode) {
            $f = $c->eval($e);
            $args = $this->evalArgs2($e);
            Rt::$line = $this->line;
            return Rt::call($f, $e->get('this'), $args);
        }
        $f = $c->eval($e);
        if ($this->optional && ($f === null || $f === Undef::U)) {
            throw new OptShort();
        }
        $args = $this->evalArgs2($e);
        Rt::$line = $this->line;
        if ($f instanceof JsFunction) {
            return Rt::callJs($f, Undef::U, $args);
        }
        if ($f === Undef::U || $f === null) {
            throw Rt::err('TypeError', ($c instanceof IdentNode ? $c->name : 'expression') . ' is not a function');
        }
        return Rt::call($f, Undef::U, $args);
    }

    private function evalArgs2(Env $e): array
    {
        if ($this->spread) {
            return Node::evalArgs($this->args, $e);
        }
        $out = [];
        foreach ($this->args as $a) {
            $out[] = $a->eval($e);
        }
        return $out;
    }
}

final class NewNode extends Expr
{
    /** @param list<Expr> $args */
    public function __construct(public Expr $callee, public array $args)
    {
    }

    public function eval(Env $e): mixed
    {
        $c = $this->callee->eval($e);
        $args = Node::evalArgs($this->args, $e);
        Rt::$line = $this->line;
        return Rt::construct($c, $args);
    }
}

/** `super(...)`: 親クラスのコンストラクタを呼び、その後で自クラスのフィールドを初期化する。 */
final class SuperCallNode extends Expr
{
    /** @param list<Expr> $args */
    public function __construct(public array $args)
    {
    }

    public function eval(Env $e): mixed
    {
        $home = $e->get('%home');
        $this_ = $e->get('this');
        if (!$home instanceof JsClass || $home->parent === null || !$this_ instanceof JsObject) {
            throw Rt::err('SyntaxError', "'super' keyword unexpected here");
        }
        Rt::init($home->parent, $this_, Node::evalArgs($this->args, $e));
        if ($home->ctor !== null) {
            foreach ($home->ctor->node->props as $name) {
                Box::put($this_, $this_->p[$name] = $e->get($name));
            }
        }
        Rt::initFields($home, $this_);
        return Undef::U;
    }
}

/** `super.name`: 親クラスのメソッドを探す。 */
final class SuperMemberNode extends Expr
{
    public function __construct(public string $name)
    {
    }

    public function eval(Env $e): mixed
    {
        $home = $e->get('%home');
        if ($home instanceof JsClass) {
            for ($c = $home->parent; $c !== null; $c = $c->parent) {
                if (isset($c->methods[$this->name])) {
                    return $c->methods[$this->name];
                }
                if (isset($c->getters[$this->name])) {
                    return Rt::call($c->getters[$this->name], $e->get('this'), []);
                }
            }
        }
        return Undef::U;
    }
}

/** `await 式` */
final class AwaitNode extends Expr
{
    public function __construct(public Expr $arg)
    {
    }

    public function eval(Env $e): mixed
    {
        return Async::await($this->arg->eval($e));
    }
}

/** `yield 式` と `yield* 式` */
final class YieldNode extends Expr
{
    public function __construct(public ?Expr $arg, public bool $delegate)
    {
    }

    public function eval(Env $e): mixed
    {
        $v = $this->arg === null ? Undef::U : $this->arg->eval($e);
        if (\Fiber::getCurrent() === null) {
            throw Rt::err('SyntaxError', 'yield is only valid in generator functions');
        }
        if (!$this->delegate) {
            return \Fiber::suspend(['yield', $v]);
        }
        foreach (Rt::iterate($v) as $x) {
            \Fiber::suspend(['yield', $x]);
        }
        return Undef::U;
    }
}

/**
 * `import('./x.ts')`: モジュールを読み込み、Promise で返す。
 * 相対パスは、この式を書いたファイル($file。組み立てるときに決まる)を基準にする。
 * 実行中のファイル(Rt::$file)は await の後には別のファイルに変わっていることがあるので使わない。
 */
final class ImportCallNode extends Expr
{
    public function __construct(public Expr $arg, public string $file = '')
    {
    }

    public function eval(Env $e): mixed
    {
        $p = Async::newPromise();
        try {
            $o = new JsObject();
            $o->p = Rt::import(Rt::toStr($this->arg->eval($e)), $this->file !== '' ? $this->file : Rt::$file);
            Async::settle($p, 1, $o);
        } catch (JsThrow $t) {
            Async::settle($p, 2, $t->value);
        }
        return $p;
    }
}

/** カンマ演算子。 */
final class SeqNode extends Expr
{
    /** @param list<Expr> $exprs */
    public function __construct(public array $exprs)
    {
    }

    public function eval(Env $e): mixed
    {
        $v = Undef::U;
        foreach ($this->exprs as $x) {
            $v = $x->eval($e);
        }
        return $v;
    }
}

// ====================================================================== 分割代入のパターン

final class ObjectPattern extends Node
{
    /** @param list<array{0:?string,1:?Expr,2:Node,3:?Expr}> $props [キー, 計算キー, 代入先, 既定値] */
    public function __construct(public array $props, public ?Node $rest)
    {
    }

    public function bind(Env $e, mixed $v, int $mode): void
    {
        if ($v === null || $v === Undef::U) {
            throw Rt::err('TypeError', 'Cannot destructure ' . Rt::toStr($v));
        }
        $used = [];
        foreach ($this->props as [$key, $computed, $target, $default]) {
            if ($computed !== null) {
                $key = Rt::toKey($computed->eval($e));
            }
            $used[$key] = true;
            $x = Rt::get($v, $key);
            if ($x === Undef::U && $default !== null) {
                $x = $default->eval($e);
            }
            Node::assignTo($target, $e, $x, $mode);
        }
        if ($this->rest !== null) {
            $o = new JsObject();
            if ($v instanceof JsObject) {
                foreach ($v->p as $k => $x) {
                    if (!isset($used[$k])) {
                        $o->p[$k] = $x;
                    }
                }
            }
            Node::assignTo($this->rest, $e, $o, $mode);
        }
    }
}

final class ArrayPattern extends Node
{
    /** @param list<?array{0:Node,1:?Expr}> $items [代入先, 既定値] */
    public function __construct(public array $items, public ?Node $rest)
    {
    }

    public function bind(Env $e, mixed $v, int $mode): void
    {
        $list = Rt::iterate($v);
        $n = count($list);
        $i = 0;
        foreach ($this->items as $item) {
            if ($item !== null) {
                $x = $i < $n ? $list[$i] : Undef::U;
                if ($x === Undef::U && $item[1] !== null) {
                    $x = $item[1]->eval($e);
                }
                Node::assignTo($item[0], $e, $x, $mode);
            }
            $i++;
        }
        if ($this->rest !== null) {
            Node::assignTo($this->rest, $e, new JsArray(array_slice($list, $i)), $mode);
        }
    }
}

// ====================================================================== 文

final class BlockNode extends Stmt
{
    /**
     * @param list<Stmt> $body
     * @param array<string,FunctionNode> $fns ブロックの先頭で定義する関数宣言
     */
    public function __construct(public array $body, public array $fns = [], public bool $scope = true)
    {
    }

    public function exec(Env $e): mixed
    {
        return $this->run($this->scope ? new Env($e) : $e);
    }

    /** スコープを作らずに $s の中で実行する(関数本体・モジュール本体)。 */
    public function run(Env $s): mixed
    {
        foreach ($this->fns as $name => $f) {
            $s->v[$name] = new JsFunction($f, $s);
        }
        foreach ($this->body as $st) {
            Rt::$line = $st->line;
            $r = $st->exec($s);
            if ($r !== null) {
                return $r;
            }
        }
        return null;
    }
}

final class ExprStmt extends Stmt
{
    public function __construct(public Expr $expr)
    {
    }

    public function exec(Env $e): mixed
    {
        $this->expr->eval($e);
        return null;
    }
}

final class EmptyNode extends Stmt
{
    public function exec(Env $e): mixed
    {
        return null;
    }
}

/** let / const 宣言。 */
final class LetNode extends Stmt
{
    /** @param list<array{0:Node,1:?Expr}> $decls */
    public function __construct(public array $decls, public bool $const)
    {
    }

    public function exec(Env $e): mixed
    {
        foreach ($this->decls as [$target, $init]) {
            $v = $init === null ? Undef::U : $init->eval($e);
            if ($target instanceof IdentNode) {
                $e->v[$target->name] = $v;
                if ($this->const) {
                    $e->k[$target->name] = true;
                }
            } else {
                Node::assignTo($target, $e, $v, $this->const ? 1 : 0);
            }
        }
        return null;
    }
}

/** ブロック先頭への巻き上げができない場所(switch の中など)の関数宣言。 */
final class FunctionDeclNode extends Stmt
{
    public function __construct(public string $name, public FunctionNode $fn)
    {
    }

    public function exec(Env $e): mixed
    {
        if (!isset($e->v[$this->name])) {
            $e->v[$this->name] = new JsFunction($this->fn, $e);
        }
        return null;
    }
}

final class ClassDeclNode extends Stmt
{
    public function __construct(public string $name, public ClassNode $cls)
    {
    }

    public function exec(Env $e): mixed
    {
        $e->v[$this->name] = $this->cls->eval($e);
        return null;
    }
}

final class IfNode extends Stmt
{
    public function __construct(public Expr $test, public Stmt $then, public ?Stmt $else)
    {
    }

    public function exec(Env $e): mixed
    {
        if (Rt::truthy($this->test->eval($e))) {
            return $this->then->exec($e);
        }
        return $this->else?->exec($e);
    }
}

final class ForNode extends Stmt
{
    /** @param bool $perIter 本体にクロージャがあり、ループ変数を回ごとに別の束縛にする必要があるか */
    public function __construct(public ?Stmt $init, public ?Expr $test, public ?Expr $update, public Stmt $body, public bool $perIter)
    {
    }

    public function exec(Env $e): mixed
    {
        $s = new Env($e);
        $this->init?->exec($s);
        for (;;) {
            if ($this->test !== null && !Rt::truthy($this->test->eval($s))) {
                return null;
            }
            if (++Rt::$steps > Rt::$maxSteps) {
                Rt::step();
            }
            $r = $this->body->exec($s);
            if ($r !== null && $r !== Sig::Continue && ($c = $this->loopSignal($r)) !== 0) {
                return $c === 1 ? null : $r;
            }
            if ($this->perIter) {
                $n = new Env($e);
                $n->v = $s->v;
                $n->k = $s->k;
                $s = $n;
            }
            $this->update?->eval($s);
        }
    }
}

final class ForOfNode extends Stmt
{
    public bool $await = false;

    /** @param int $mode Node::assignTo の $mode。$keys が true なら for-in */
    public function __construct(public Node $target, public int $mode, public Expr $iter, public Stmt $body, public bool $keys)
    {
    }

    public function exec(Env $e): mixed
    {
        $src = $this->iter->eval($e);
        $it = null;
        if ($this->keys) {
            $items = Rt::keys($src);
        } elseif ($this->await) {
            $m = $src instanceof JsObject ? Rt::get($src, Async::ASYNC_ITERATOR) : Undef::U;
            if (Async::callable($m)) {
                $it = Rt::call($m, $src, []);
                $items = [];
            } else {
                $items = Rt::iterate($src);
            }
        } else {
            $items = Rt::iterSource($src);
            if (!is_array($items)) {
                $it = $items;
                $items = [];
            }
        }
        if ($it !== null) {
            // next() を 1 回ずつ呼ぶ(無限に続くジェネレーターでも break で抜けられる)
            for (;;) {
                if (++Rt::$steps > Rt::$maxSteps) {
                    Rt::step();
                }
                $r = Rt::invoke($it, 'next', []);
                if ($this->await) {
                    $r = Async::await($r);
                }
                if (Rt::truthy(Rt::get($r, 'done'))) {
                    return null;
                }
                $s = $this->mode === 2 ? $e : new Env($e);
                Node::assignTo($this->target, $s, Rt::get($r, 'value'), $this->mode);
                $res = $this->body->exec($s);
                if ($res !== null && $res !== Sig::Continue && ($c = $this->loopSignal($res)) !== 0) {
                    if (Async::callable($ret = Rt::get($it, 'return'))) {
                        Rt::call($ret, $it, []);
                    }
                    return $c === 1 ? null : $res;
                }
            }
        }
        foreach ($items as $v) {
            if (++Rt::$steps > Rt::$maxSteps) {
                Rt::step();
            }
            if ($this->await) {
                $v = Async::await($v);
            }
            $s = $this->mode === 2 ? $e : new Env($e);
            Node::assignTo($this->target, $s, $v, $this->mode);
            $r = $this->body->exec($s);
            if ($r !== null && $r !== Sig::Continue && ($c = $this->loopSignal($r)) !== 0) {
                return $c === 1 ? null : $r;
            }
        }
        return null;
    }
}

final class WhileNode extends Stmt
{
    public function __construct(public Expr $test, public Stmt $body, public bool $doWhile)
    {
    }

    public function exec(Env $e): mixed
    {
        $first = $this->doWhile;
        for (;;) {
            if (!$first && !Rt::truthy($this->test->eval($e))) {
                return null;
            }
            $first = false;
            if (++Rt::$steps > Rt::$maxSteps) {
                Rt::step();
            }
            $r = $this->body->exec($e);
            if ($r !== null && $r !== Sig::Continue && ($c = $this->loopSignal($r)) !== 0) {
                return $c === 1 ? null : $r;
            }
        }
    }
}

final class BreakNode extends Stmt
{
    public ?LabelSig $sig = null;

    public function exec(Env $e): mixed
    {
        return $this->sig ?? Sig::Break;
    }
}

final class ContinueNode extends Stmt
{
    public ?LabelSig $sig = null;

    public function exec(Env $e): mixed
    {
        return $this->sig ?? Sig::Continue;
    }
}

/** ラベルつきの文(ループ以外)。`break ラベル` でこの文を抜ける。 */
final class LabeledNode extends Stmt
{
    public function __construct(public string $label, public Stmt $body)
    {
    }

    public function exec(Env $e): mixed
    {
        $r = $this->body->exec($e);
        return $r instanceof LabelSig && $r->isBreak && $r->label === $this->label ? null : $r;
    }
}

/** enum 宣言。数値メンバーは逆引き(値 → 名前)も持つ。 */
final class EnumNode extends Stmt
{
    /** @param list<array{0:string,1:?Expr}> $members */
    public function __construct(public string $name, public array $members)
    {
    }

    public function exec(Env $e): mixed
    {
        $o = new JsObject();
        $s = new Env($e); // 後ろのメンバーの初期化式から、前のメンバーを名前で参照できる
        $next = 0;
        foreach ($this->members as [$key, $init]) {
            if ($init !== null) {
                $v = $init->eval($s);
            } elseif ($next === null) {
                throw Rt::err('SyntaxError', "Enum member '{$key}' must have an initializer");
            } else {
                $v = $next;
            }
            $o->p[$key] = $v;
            $s->v[$key] = $v;
            if (is_int($v) || is_float($v)) {
                $o->p[Rt::toKey($v)] = $key;
                $next = $v + 1;
            } else {
                $next = null;
            }
        }
        // JS と同じく、名前 → 値、値 → 名前 の順に並ぶよう整える必要は無い(整数キーは先頭に並ぶ)
        Rt::sortIntKeys($o);
        $e->v[$this->name] = $o;
        $e->k[$this->name] = true;
        return null;
    }
}

/** namespace 宣言。export した名前だけを持つオブジェクトになる。 */
final class NamespaceNode extends Stmt
{
    /** @param list<array{0:string,1:string}> $exports */
    public function __construct(public string $name, public BlockNode $body, public array $exports)
    {
    }

    public function exec(Env $e): mixed
    {
        $s = new Env($e);
        $this->body->run($s);
        $o = new JsObject();
        foreach ($this->exports as [$local, $exported]) {
            $o->p[$exported] = $s->get($local);
        }
        $e->v[$this->name] = $o;
        return null;
    }
}

final class ReturnNode extends Stmt
{
    public function __construct(public ?Expr $arg)
    {
    }

    public function exec(Env $e): mixed
    {
        return new Ret($this->arg === null ? Undef::U : $this->arg->eval($e));
    }
}

final class ThrowNode extends Stmt
{
    public function __construct(public Expr $arg)
    {
    }

    public function exec(Env $e): mixed
    {
        $v = $this->arg->eval($e);
        throw new JsThrow($v, Rt::$file, $this->line);
    }
}

final class TryNode extends Stmt
{
    public function __construct(public BlockNode $block, public ?Node $param, public ?BlockNode $handler, public ?BlockNode $finalizer)
    {
    }

    public function exec(Env $e): mixed
    {
        $r = null;
        try {
            try {
                $r = $this->block->exec($e);
            } catch (JsThrow $t) {
                if ($this->handler === null) {
                    throw $t;
                }
                $s = new Env($e);
                if ($this->param !== null) {
                    Node::assignTo($this->param, $s, $t->value, 0);
                }
                $r = $this->handler->exec($s);
            }
        } finally {
            if ($this->finalizer !== null) {
                $f = $this->finalizer->exec($e);
                if ($f !== null) {
                    return $f;
                }
            }
        }
        return $r;
    }
}

final class SwitchNode extends Stmt
{
    /** @param list<array{0:?Expr,1:list<Stmt>}> $cases */
    public function __construct(public Expr $disc, public array $cases)
    {
    }

    public function exec(Env $e): mixed
    {
        $d = $this->disc->eval($e);
        $s = new Env($e);
        $start = null;
        $default = null;
        foreach ($this->cases as $i => [$test, $_]) {
            if ($test === null) {
                $default = $i;
            } elseif (Rt::strictEq($d, $test->eval($s))) {
                $start = $i;
                break;
            }
        }
        $start ??= $default;
        if ($start === null) {
            return null;
        }
        for ($i = $start, $n = count($this->cases); $i < $n; $i++) {
            foreach ($this->cases[$i][1] as $st) {
                Rt::$line = $st->line;
                $r = $st->exec($s);
                if ($r !== null) {
                    return $r === Sig::Break ? null : $r;
                }
            }
        }
        return null;
    }
}

final class ImportNode extends Stmt
{
    /** @param list<array{0:string,1:string}> $names [エクスポート名, ローカル名] */
    public function __construct(public string $source, public ?string $default, public ?string $namespace, public array $names)
    {
    }

    public function exec(Env $e): mixed
    {
        $ex = Rt::import($this->source, Rt::$file);
        $all = $this->names;
        if ($this->default !== null) {
            $all[] = ['default', $this->default];
        }
        foreach ($all as [$imported, $local]) {
            if (!array_key_exists($imported, $ex)) {
                throw Rt::err('SyntaxError', "The requested module '{$this->source}' does not provide an export named '{$imported}'");
            }
            $e->v[$local] = $ex[$imported];
            $e->k[$local] = true;
        }
        if ($this->namespace !== null) {
            $o = new JsObject();
            $o->p = $ex;
            $e->v[$this->namespace] = $o;
            $e->k[$this->namespace] = true;
        }
        return null;
    }
}

final class ExportDefaultNode extends Stmt
{
    public function __construct(public Expr $expr, public ?string $name)
    {
    }

    public function exec(Env $e): mixed
    {
        $v = $this->expr->eval($e);
        $e->v['%default'] = $v;
        if ($this->name !== null) {
            $e->v[$this->name] = $v;
        }
        return null;
    }
}

/** モジュール 1 つ分。 */
final class ProgramNode extends Node
{
    /** @param list<array{0:string,1:string}> $exports [ローカル名, エクスポート名] */
    public function __construct(public BlockNode $body, public string $file, public array $exports)
    {
    }

    /** 実行して、エクスポートの表を返す。 */
    public function run(Env $env): array
    {
        Rt::$file = $this->file;
        $this->body->run($env);
        $out = [];
        foreach ($this->exports as [$local, $exported]) {
            $out[$exported] = $env->get($local);
        }
        if (array_key_exists('%default', $env->v)) {
            $out['default'] = $env->v['%default'];
        }
        return $out;
    }
}
