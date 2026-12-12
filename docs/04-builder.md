# 4. Builder: arrays → node tree

[← Parser](03-parser.md) · [Index](README.md) · Next: [Evaluation](05-evaluation.md)

Source: [`logicchain/Builder.php`](../logicchain/Builder.php), node classes in [`logicchain/Nodes.php`](../logicchain/Nodes.php)

The Builder converts the nested arrays into **objects** that know how to evaluate themselves. This is the only place where data becomes behaviour, so it is also the security boundary: see [Safety](08-safety.md).

## The shape change

```
array                                        object
─────                                        ──────
['op'=>'Add',                                AddNode {
  'left'  => ['op'=>'Mul', ...],     ──▶       left  : MulNode { left: IdentNode('price'), right: NumberValue(2) }
  'right' => ['op'=>'Number','value'=>5]       right : NumberValue(5)
 ]                                           }
```

Each array node becomes one instance of a class from `Nodes.php`, and child arrays become child objects held in properties. The result is a tree of references: the `AddNode` holds the *operands themselves*. This is what "LogicChain" means in this code base: logic expressed as chained nodes that reference their operands.

## The running example

`Builder::build($ast)` on the three-line program yields a `ProgramNode`. Dumped with `var_dump` and condensed:

```
ProgramNode  (file "t.ts")
└─ body: BlockNode
   ├─ LetNode  const=true  line 1
   │    decls[0] = [ IdentNode(name "price") , NumberValue(v 100) ]
   ├─ LetNode  const=true  line 2
   │    decls[0] = [ IdentNode(name "total") ,
   │                 AddNode
   │                  ├─ left : MulNode
   │                  │          ├─ left : IdentNode(name "price")
   │                  │          └─ right: NumberValue(v 2)
   │                  └─ right: NumberValue(v 5) ]
   └─ ExprStmt
        expr: CallNode
               ├─ callee: MemberNode(obj IdentNode("console"), name "log")
               └─ args  : [ TemplateNode(quasis ["total=",""], exprs [IdentNode("total")]) ]
```

Notice what is *not* there: the `: number` annotation (already gone) and the string `'Add'`: it has become the class `AddNode`.

## The whitelist: a `match` over fixed names

The Builder maps `'op'` to a class with a plain `match` expression written out in the source:

```php
$n = match ($a['op']) {
    'Expr'  => new ExprStmt($this->expr($a['expr'])),
    'Let'   => $this->let($a),
    'If'    => new IfNode($this->expr($a['test']), $this->stmt($a['then']), ...),
    'While' => new WhileNode(...),
    ...
    default => throw new \InvalidArgumentException("unknown statement op '{$a['op']}'"),
};
```

Expressions have a second `match` of the same kind. Two properties follow:

1. **Only listed names can be built.** An array that says `'op' => 'system'` is not a call to `system()`; it is an error. Real output:

   ```php
   Builder::build(['op'=>'Program','file'=>'x','line'=>1,'body'=>[
       ['op'=>'Expr','line'=>1,'expr'=>['op'=>'system','line'=>1]]]]);
   // InvalidArgumentException: unknown expression op 'system'
   ```

2. **No class or function name is ever assembled from data.** There is no `new $name`, no `$name()`, no `call_user_func($data)`. The class written in each `match` arm is fixed at the time the code was written.

This is why the logic-chain array can safely come from anywhere (a cache, a file, a test) without being trusted: whatever it says, the worst the Builder can do is build nodes from the fixed table or throw.

## Small decisions the Builder makes up front

Building is also where cheap analysis is done once, so evaluation can be fast:

| Decision | Where it matters |
|---|---|
| **Function declarations are hoisted.** `BlockNode` keeps them in `fns` and creates them before the first statement runs. | `main()` can be called above `function main() {}`. |
| **Does this block need its own scope?** `BlockNode::scope` is true only if the block declares `let`/`const`, a class, an import ... | Blocks that declare nothing do not allocate an `Env`. |
| **Does a function use `arguments`?** `FunctionNode::usesArgs` | The `arguments` array is built only when needed. |
| **Simple parameter lists.** `FunctionNode::simple` | A fast path for the common case of plain names. |
| **Exports.** Collected into `ProgramNode::exports` as `[local, exported]` pairs. | `import { x } from './a'` can be answered after `a.ts` runs. |
| **Labelled loops.** `break outer` is attached to the loop that owns the label. | Labelled `break` / `continue`. |

## What the node classes look like

Every node derives from `Node` and has a `line`. Expressions implement `eval(Env): mixed`, statements implement `exec(Env): mixed`:

```php
final class AddNode extends BinaryNode          // BinaryNode holds public Expr $left, $right
{
    public function eval(Env $e): mixed
    {
        $a = $this->left->eval($e);
        $b = $this->right->eval($e);
        return is_int($a) && is_int($b) ? $a + $b : Rt::add($a, $b);   // fast path, then full JS semantics
    }
}
```

There are about 75 of them (`Nodes.php`): literals, operators, member access, calls, `new`, `await`, `yield`, patterns for destructuring, `if`/`for`/`while`/`switch`/`try`, classes, imports and so on. `Rt` (run time) holds the shared semantics those nodes call into.

## Next

The tree is built. Now it has to be walked: [Evaluation](05-evaluation.md).
