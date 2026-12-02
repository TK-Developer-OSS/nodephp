<?php
declare(strict_types=1);

namespace LogicPHP\LogicChain;

/**
 * ロジックチェーン配列(nodephp の出力)を、ノードクラスのインスタンス木に乗せ換える。
 *
 * 配列の 'op' は下の match に書いた名前だけを受け付ける(ホワイトリスト)。
 * 配列の内容からクラス名や関数名を組み立てて呼ぶことはしない。
 */
final class Builder
{
    private string $file = '';
    /** これまでに作った関数ノードの数(ループ本体にクロージャがあるかの判定に使う) */
    private int $fnCount = 0;
    /** いま組み立て中の関数が arguments を使っているか */
    private bool $usesArgs = false;
    /** @var list<array{0:string,1:string}> */
    private array $exports = [];

    public static function build(array $program): ProgramNode
    {
        if (($program['op'] ?? null) !== 'Program') {
            throw new \InvalidArgumentException('not a logic chain program');
        }
        $b = new self();
        $b->file = (string)($program['file'] ?? '');
        $body = $b->block($program['body'], false);
        $p = new ProgramNode($body, $b->file, $b->exports);
        return $p;
    }

    /** @param list<array> $stmts */
    private function block(array $stmts, bool $scope): BlockNode
    {
        $body = [];
        $fns = [];
        $needsScope = false;
        foreach ($stmts as $s) {
            $op = $s['op'];
            if ($op === 'FunctionDecl') {
                $fns[$s['name']] = $this->fn($s['fn']);
                $needsScope = true;
                if (!empty($s['export'])) {
                    $this->exports[] = [$s['name'], $s['name']];
                }
                continue;
            }
            if ($op === 'Empty') {
                continue;
            }
            if ($op === 'Let' || $op === 'ClassDecl' || $op === 'Import' || $op === 'ExportDefault' || $op === 'Enum' || $op === 'Namespace') {
                $needsScope = true;
            }
            $body[] = $this->stmt($s);
        }
        return new BlockNode($body, $fns, $scope && $needsScope);
    }

    private function at(Node $n, array $a): Node
    {
        $n->line = (int)$a['line'];
        return $n;
    }

    private function stmt(array $a): Stmt
    {
        $n = match ($a['op']) {
            'Expr' => new ExprStmt($this->expr($a['expr'])),
            'Let' => $this->let($a),
            'Block' => $this->block($a['body'], true),
            'If' => new IfNode($this->expr($a['test']), $this->stmt($a['then']), $a['else'] === null ? null : $this->stmt($a['else'])),
            'For' => $this->forLoop($a),
            'ForOf', 'ForIn' => $this->forOf($a),
            'While' => new WhileNode($this->expr($a['test']), $this->stmt($a['body']), false),
            'DoWhile' => new WhileNode($this->expr($a['test']), $this->stmt($a['body']), true),
            'Break' => $this->jump(new BreakNode(), $a, true),
            'Continue' => $this->jump(new ContinueNode(), $a, false),
            'Labeled' => $this->labeled($a),
            'Enum' => $this->enum($a),
            'Namespace' => $this->namespace($a),
            'Return' => new ReturnNode($a['arg'] === null ? null : $this->expr($a['arg'])),
            'Throw' => new ThrowNode($this->expr($a['arg'])),
            'Try' => new TryNode(
                $this->block($a['block']['body'], true),
                $a['param'] === null ? null : $this->target($a['param']),
                $a['handler'] === null ? null : $this->block($a['handler']['body'], true),
                $a['finalizer'] === null ? null : $this->block($a['finalizer']['body'], true),
            ),
            'Switch' => new SwitchNode($this->expr($a['disc']), array_map(
                fn(array $c) => [$c['test'] === null ? null : $this->expr($c['test']), array_values(array_map($this->stmt(...), array_filter($c['body'], static fn(array $s) => $s['op'] !== 'Empty')))],
                $a['cases'],
            )),
            'FunctionDecl' => new FunctionDeclNode($a['name'], $this->fn($a['fn'])),
            'ClassDecl' => $this->classDecl($a),
            'Import' => new ImportNode($a['source'], $a['default'], $a['namespace'], $a['names']),
            'ExportDefault' => new ExportDefaultNode($this->expr($a['expr']), $a['name']),
            'ExportNames' => $this->exportNames($a),
            'Empty' => new EmptyNode(),
            default => throw new \InvalidArgumentException("unknown statement op '{$a['op']}'"),
        };
        $n->line = (int)$a['line'];
        return $n;
    }

    private function jump(BreakNode|ContinueNode $n, array $a, bool $isBreak): Stmt
    {
        if (($a['label'] ?? null) !== null) {
            $n->sig = new LabelSig($a['label'], $isBreak);
        }
        return $n;
    }

    private function labeled(array $a): Stmt
    {
        $body = $this->stmt($a['body']);
        if ($body instanceof ForNode || $body instanceof ForOfNode || $body instanceof WhileNode) {
            $body->labels[] = $a['label'];
        }
        // ループでも `break ラベル` で外へ抜けられるよう、常に包む
        return new LabeledNode($a['label'], $body);
    }

    private function enum(array $a): EnumNode
    {
        if (!empty($a['export'])) {
            $this->exports[] = [$a['name'], $a['name']];
        }
        return new EnumNode($a['name'], array_map(fn(array $m) => [(string)$m['key'], $m['init'] === null ? null : $this->expr($m['init'])], $a['members']));
    }

    private function namespace(array $a): NamespaceNode
    {
        if (!empty($a['export'])) {
            $this->exports[] = [$a['name'], $a['name']];
        }
        $outer = $this->exports;
        $this->exports = [];
        $body = $this->block($a['body'], false);
        $inner = $this->exports;
        $this->exports = $outer;
        return new NamespaceNode($a['name'], $body, $inner);
    }

    private function forOf(array $a): ForOfNode
    {
        $n = new ForOfNode(
            $this->target($a['target']),
            $a['decl'] ? ($a['const'] ? 1 : 0) : 2,
            $this->expr($a['iter']),
            $this->stmt($a['body']),
            $a['op'] === 'ForIn',
        );
        $n->await = !empty($a['await']);
        return $n;
    }

    private function exportNames(array $a): Stmt
    {
        foreach ($a['names'] as $pair) {
            $this->exports[] = [$pair[0], $pair[1]];
        }
        return new EmptyNode();
    }

    private function let(array $a): LetNode
    {
        $decls = [];
        foreach ($a['decls'] as $d) {
            $t = $this->target($d['target']);
            $init = $d['init'] === null ? null : $this->expr($d['init']);
            if ($t instanceof IdentNode) {
                $this->inferName($init, $t->name);
            }
            $decls[] = [$t, $init];
            if (!empty($a['export'])) {
                $this->collectNames($d['target']);
            }
        }
        return new LetNode($decls, (bool)$a['const']);
    }

    /** `const f = () => {}` のような無名の関数・クラスに、代入先の名前を付ける。 */
    private function inferName(?Expr $n, string $name): void
    {
        if (($n instanceof FunctionNode || $n instanceof ClassNode) && $n->name === null) {
            $n->name = $name;
        }
    }

    private function objectLiteral(array $a): ObjectNode
    {
        $props = [];
        $intKeys = false;
        foreach ($a['props'] as $p) {
            $key = $p['key'] === null ? null : (string)$p['key'];
            $value = $this->expr($p['value']);
            if ($key !== null && $p['kind'] !== 'spread') {
                $this->inferName($value, $key);
            }
            if ($key === null || ctype_digit($key)) {
                $intKeys = true;
            }
            $props[] = [match ($p['kind']) { 'spread' => 1, 'get' => 2, 'set' => 3, default => 0 }, $key, $p['computed'] === null ? null : $this->expr($p['computed']), $value];
        }
        $n = new ObjectNode($props);
        $n->intKeys = $intKeys;
        return $n;
    }

    private function collectNames(array $pattern): void
    {
        switch ($pattern['op']) {
            case 'Ident':
                $this->exports[] = [$pattern['name'], $pattern['name']];
                break;
            case 'ObjectPattern':
                foreach ($pattern['props'] as $p) {
                    $this->collectNames($p['target']);
                }
                if ($pattern['rest'] !== null) {
                    $this->collectNames($pattern['rest']);
                }
                break;
            case 'ArrayPattern':
                foreach ($pattern['items'] as $it) {
                    if ($it !== null) {
                        $this->collectNames($it['target']);
                    }
                }
                if ($pattern['rest'] !== null) {
                    $this->collectNames($pattern['rest']);
                }
                break;
        }
    }

    private function classDecl(array $a): ClassDeclNode
    {
        if (!empty($a['export'])) {
            $this->exports[] = [$a['name'], $a['name']];
        }
        return new ClassDeclNode($a['name'], $this->cls($a['cls']));
    }

    private function forLoop(array $a): ForNode
    {
        $before = $this->fnCount;
        $init = $a['init'] === null ? null : $this->stmt($a['init']);
        $test = $a['test'] === null ? null : $this->expr($a['test']);
        $update = $a['update'] === null ? null : $this->expr($a['update']);
        $body = $this->stmt($a['body']);
        $perIter = $init instanceof LetNode && !$init->const && $this->fnCount > $before;
        return new ForNode($init, $test, $update, $body, $perIter);
    }

    /** 代入先(変数・プロパティ・分割代入パターン)。 */
    private function target(array $a): Node
    {
        $n = match ($a['op']) {
            'Ident' => new IdentNode($a['name']),
            'Member' => new MemberNode($this->expr($a['object']), $a['name']),
            'Index' => new IndexNode($this->expr($a['object']), $this->expr($a['index'])),
            'ObjectPattern' => new ObjectPattern(
                array_map(fn(array $p) => [
                    $p['key'] === null ? null : (string)$p['key'],
                    $p['computed'] === null ? null : $this->expr($p['computed']),
                    $this->target($p['target']),
                    $p['default'] === null ? null : $this->expr($p['default']),
                ], $a['props']),
                $a['rest'] === null ? null : $this->target($a['rest']),
            ),
            'ArrayPattern' => new ArrayPattern(
                array_map(fn(?array $it) => $it === null ? null : [
                    $this->target($it['target']),
                    $it['default'] === null ? null : $this->expr($it['default']),
                ], $a['items']),
                $a['rest'] === null ? null : $this->target($a['rest']),
            ),
            default => throw new \InvalidArgumentException("invalid assignment target '{$a['op']}'"),
        };
        $n->line = (int)$a['line'];
        return $n;
    }

    private function fn(array $a): FunctionNode
    {
        $this->fnCount++;
        $outerArgs = $this->usesArgs;
        $this->usesArgs = false;
        $params = [];
        $simple = [];
        $props = [];
        foreach ($a['params'] as $p) {
            $t = $this->target($p['target']);
            $params[] = [$t, $p['default'] === null ? null : $this->expr($p['default']), (bool)$p['rest']];
            if ($simple !== null && $t instanceof IdentNode && $p['default'] === null && !$p['rest']) {
                $simple[] = $t->name;
            } else {
                $simple = null;
            }
            if (!empty($p['prop']) && $t instanceof IdentNode) {
                $props[] = $t->name;
            }
        }
        $f = new FunctionNode(
            $a['name'],
            $params,
            $a['body'] === null ? null : $this->block($a['body'], false),
            $a['expr'] === null ? null : $this->expr($a['expr']),
            (bool)$a['arrow'],
        );
        $f->simple = $simple;
        $f->props = $props;
        $f->kind = (empty($a['async']) ? 0 : 1) | (empty($a['generator']) ? 0 : 2);
        $f->usesArgs = $this->usesArgs && !$f->arrow;
        // アロー関数の中の arguments は、外側の関数のものを指す
        $this->usesArgs = $outerArgs || ($f->arrow && $this->usesArgs);
        $f->file = $this->file;
        $f->line = (int)$a['line'];
        return $f;
    }

    private function cls(array $a): ClassNode
    {
        $members = [];
        foreach ($a['members'] as $m) {
            $value = match (true) {
                $m['value'] === null => null,
                $m['kind'] === 'field' => $this->expr($m['value']),
                default => $this->fn($m['value']),
            };
            $members[] = [$m['kind'], (bool)$m['static'], $m['key'] === null ? null : (string)$m['key'], $m['computed'] === null ? null : $this->expr($m['computed']), $value];
        }
        $c = new ClassNode(
            $a['name'],
            $a['parent'] === null ? null : $this->expr($a['parent']),
            $a['ctor'] === null ? null : $this->fn($a['ctor']),
            $members,
        );
        $c->line = (int)$a['line'];
        return $c;
    }

    /** @param list<array> $list @return list<Expr> */
    private function exprs(array $list): array
    {
        $out = [];
        foreach ($list as $x) {
            $out[] = $this->expr($x);
        }
        return $out;
    }

    private function bit(string $op, array $a): BitNode
    {
        $n = new BitNode($this->expr($a['left']), $this->expr($a['right']));
        $n->op = $op;
        return $n;
    }

    private function call(array $a): CallNode
    {
        $n = new CallNode($this->expr($a['callee']), $this->exprs($a['args']), !empty($a['optional']));
        foreach ($n->args as $x) {
            if ($x instanceof SpreadNode) {
                $n->spread = true;
            }
        }
        return $n;
    }

    private function ident(string $name): IdentNode
    {
        if ($name === 'arguments') {
            $this->usesArgs = true;
        }
        return new IdentNode($name);
    }

    private function funcExpr(array $a): FunctionNode
    {
        $f = $this->fn($a);
        $f->selfRef = $f->name !== null && !$f->arrow && empty($a['method']);
        return $f;
    }

    private function expr(array $a): Expr
    {
        $n = match ($a['op']) {
            'Number' => new NumberValue($a['value']),
            'String' => new StringValue($a['value']),
            'Boolean' => new BooleanValue((bool)$a['value']),
            'Null' => new NullValue(null),
            'Undefined' => new UndefinedValue(Undef::U),
            'Template' => new TemplateNode($a['quasis'], $this->exprs($a['exprs'])),
            'Regex' => new RegexNode($a['pattern'], $a['flags']),
            'Ident' => $this->ident($a['name']),
            'This' => new ThisNode(),
            'Await' => new AwaitNode($this->expr($a['arg'])),
            'Yield' => new YieldNode($a['arg'] === null ? null : $this->expr($a['arg']), !empty($a['delegate'])),
            'ImportCall' => new ImportCallNode($this->expr($a['arg']), $this->file),
            'Array' => new ArrayNode(array_map(fn(?array $x) => $x === null ? null : $this->expr($x), $a['items'])),
            'Object' => $this->objectLiteral($a),
            'Spread' => new SpreadNode($this->expr($a['arg'])),
            'Function' => $this->funcExpr($a),
            'Class' => $this->cls($a),
            'Not' => new NotNode($this->expr($a['arg'])),
            'Neg' => new NegNode($this->expr($a['arg'])),
            'Plus' => new PlusNode($this->expr($a['arg'])),
            'BitNot' => new BitNotNode($this->expr($a['arg'])),
            'TypeOf' => new TypeOfNode($this->expr($a['arg'])),
            'Void' => new VoidNode($this->expr($a['arg'])),
            'Delete' => new DeleteNode($this->expr($a['arg'])),
            'Update' => new UpdateNode($this->target($a['target']), (int)$a['delta'], (bool)$a['prefix']),
            'Add' => new AddNode($this->expr($a['left']), $this->expr($a['right'])),
            'Sub' => new SubNode($this->expr($a['left']), $this->expr($a['right'])),
            'Mul' => new MulNode($this->expr($a['left']), $this->expr($a['right'])),
            'Div' => new DivNode($this->expr($a['left']), $this->expr($a['right'])),
            'Mod' => new ModNode($this->expr($a['left']), $this->expr($a['right'])),
            'Pow' => new PowNode($this->expr($a['left']), $this->expr($a['right'])),
            'StrictEq' => new EqualsNode($this->expr($a['left']), $this->expr($a['right'])),
            'StrictNe' => new NotEqualsNode($this->expr($a['left']), $this->expr($a['right'])),
            'Eq' => new LooseEqualsNode($this->expr($a['left']), $this->expr($a['right'])),
            'Ne' => new LooseNotEqualsNode($this->expr($a['left']), $this->expr($a['right'])),
            'Lt' => new LtNode($this->expr($a['left']), $this->expr($a['right'])),
            'Gt' => new GtNode($this->expr($a['left']), $this->expr($a['right'])),
            'Le' => new LeNode($this->expr($a['left']), $this->expr($a['right'])),
            'Ge' => new GeNode($this->expr($a['left']), $this->expr($a['right'])),
            'And' => new AndNode($this->expr($a['left']), $this->expr($a['right'])),
            'Or' => new OrNode($this->expr($a['left']), $this->expr($a['right'])),
            'Coalesce' => new CoalesceNode($this->expr($a['left']), $this->expr($a['right'])),
            'BitAnd', 'BitOr', 'BitXor', 'Shl', 'Shr', 'UShr' => $this->bit($a['op'], $a),
            'InstanceOf' => new InstanceOfNode($this->expr($a['left']), $this->expr($a['right'])),
            'In' => new InNode($this->expr($a['left']), $this->expr($a['right'])),
            'Assign' => new AssignNode($this->target($a['target']), $a['operator'], $this->expr($a['value'])),
            'Cond' => new CondNode($this->expr($a['test']), $this->expr($a['then']), $this->expr($a['else'])),
            'Member' => new MemberNode($this->expr($a['object']), $a['name'], !empty($a['optional'])),
            'Index' => new IndexNode($this->expr($a['object']), $this->expr($a['index']), !empty($a['optional'])),
            'OptChain' => new OptChainNode($this->expr($a['expr'])),
            'Call' => $this->call($a),
            'TaggedTemplate' => new TaggedTemplateNode(new CallNode($this->expr($a['tag']), [new TemplateStringsNode($a['quasis']), ...$this->exprs($a['exprs'])])),
            'New' => new NewNode($this->expr($a['callee']), $this->exprs($a['args'])),
            'SuperCall' => new SuperCallNode($this->exprs($a['args'])),
            'SuperMember' => new SuperMemberNode($a['name']),
            'Seq' => new SeqNode($this->exprs($a['exprs'])),
            default => throw new \InvalidArgumentException("unknown expression op '{$a['op']}'"),
        };
        $n->line = (int)$a['line'];
        return $n;
    }
}
