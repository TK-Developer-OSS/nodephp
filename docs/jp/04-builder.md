# 4. ビルダー: 配列 → ノード木

[← パーサー](03-parser.md) · [目次](README.md) · 次: [評価](05-evaluation.md)

ソース: [`logicchain/Builder.php`](../../logicchain/Builder.php)、ノードのクラスは [`logicchain/Nodes.php`](../../logicchain/Nodes.php)

ビルダーは入れ子の配列を、自分で評価できる **オブジェクト** に変えます。データが振る舞いになるのはここだけなので、ここが安全の境界でもあります。[安全の仕組み](08-safety.md)を参照してください。

## 形の変化

```
配列                                         オブジェクト
────                                         ────────────
['op'=>'Add',                                AddNode {
  'left'  => ['op'=>'Mul', ...],     ──▶       left  : MulNode { left: IdentNode('price'), right: NumberValue(2) }
  'right' => ['op'=>'Number','value'=>5]       right : NumberValue(5)
 ]                                           }
```

配列のノード 1 つが `Nodes.php` のクラスのインスタンス 1 つになり、子の配列は、プロパティに入った子のオブジェクトになります。できあがるのは参照の木で、`AddNode` は *被演算子そのもの* を持っています。このコードベースで「ロジックチェーン」と呼んでいるのはこのことで、ロジックを、被演算子を参照するノードの連なりとして表しています。

## 例

3 行のプログラムに `Builder::build($ast)` をかけると `ProgramNode` ができます。`var_dump` の出力を詰めて書くと次のとおりです。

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

「ない」ものにも注目してください。`: number` の注釈(すでに消えています)と、文字列 `'Add'` です。後者はクラス `AddNode` になりました。

## 許可リスト: 固定の名前への `match`

ビルダーは `'op'` をクラスに対応づけるのに、ソースにそのまま書いた `match` 式を使います。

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

式にも同じ形の `match` がもう 1 つあります。そこから 2 つのことが言えます。

1. **書いてある名前だけが作れます。** `'op' => 'system'` という配列は `system()` の呼び出しではなく、エラーです。実際の出力:

   ```php
   Builder::build(['op'=>'Program','file'=>'x','line'=>1,'body'=>[
       ['op'=>'Expr','line'=>1,'expr'=>['op'=>'system','line'=>1]]]]);
   // InvalidArgumentException: unknown expression op 'system'
   ```

2. **データからクラス名や関数名を組み立てることは一切ありません。** `new $name` も `$name()` も `call_user_func($data)` もありません。各 `match` の枝に書かれたクラスは、コードを書いた時点で決まっています。

そのため、ロジックチェーン配列はどこから来たもの(キャッシュ、ファイル、テスト)でも、信用せずに扱えます。配列に何が書いてあっても、ビルダーにできる最悪のことは、固定の表からノードを作るか、例外を投げるかです。

## ビルダーが先に決めておくこと

ビルド時に、軽い分析を 1 回だけ済ませておくので、評価が速くなります。

| 決めること | 効く場所 |
|---|---|
| **関数宣言の巻き上げ。** `BlockNode` が `fns` に持ち、最初の文が動く前に作る | `function main() {}` より上で `main()` を呼べる |
| **ブロックに専用のスコープが要るか。** `BlockNode::scope` は、そのブロックが `let`/`const`・クラス・import などを宣言するときだけ true | 何も宣言しないブロックは `Env` を作らない |
| **関数が `arguments` を使うか。** `FunctionNode::usesArgs` | 必要なときだけ `arguments` 配列を作る |
| **単純な引数リスト。** `FunctionNode::simple` | ふつうの名前だけの場合の近道 |
| **エクスポート。** `ProgramNode::exports` に `[ローカル名, 公開名]` の組で集める | `a.ts` が動いた後で `import { x } from './a'` に答えられる |
| **ラベルつきループ。** `break outer` は、そのラベルを持つループに結びつく | ラベルつきの `break` / `continue` |

## ノードのクラスの形

どのノードも `Node` から派生し、`line` を持ちます。式は `eval(Env): mixed`、文は `exec(Env): mixed` を実装します。

```php
final class AddNode extends BinaryNode          // BinaryNode は public Expr $left, $right を持つ
{
    public function eval(Env $e): mixed
    {
        $a = $this->left->eval($e);
        $b = $this->right->eval($e);
        return is_int($a) && is_int($b) ? $a + $b : Rt::add($a, $b);   // 近道、それ以外は JS の完全な意味論
    }
}
```

`Nodes.php` には 75 個ほどあります。リテラル、演算子、メンバーアクセス、呼び出し、`new`、`await`、`yield`、分割代入のパターン、`if`/`for`/`while`/`switch`/`try`、クラス、import などです。それらが呼ぶ共通の意味論は `Rt`(実行時)が持っています。

## 次へ

木ができました。次はこれを歩きます。[評価](05-evaluation.md)

