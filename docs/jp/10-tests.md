# 10. テスト

[← Web と DB の部品](09-web-and-db.md) · [目次](README.md)

「NodePHP は Node.js と同じ答えを返す」という主張は、その裏のテストの出来しだいです。テストは 5 組あり、それぞれ違う問いに答えます。

| コマンド | 問い | 方法 |
|---|---|---|
| `php tests/conformance/cli.php` | TypeScript の機能は Node.js と同じ動きか | `tests/conformance/items.txt` の 1 行ずつ約 320 項目。正解は本物の Node.js の出力を `expected.json` に記録し、NodePHP の出力と比べる |
| `php tests/run.php` | プログラム全体でも一致するか | `tests/cases/*.ts` を Node.js と NodePHP の両方で実行し、出力を比べる |
| `php tests/safety.php` | スクリプトはホストから逃げたり、使い果たしたりできるか | 上限、ファイルの範囲、PHP の関数への到達、悪意のあるデータを試す |
| `php tests/db.php` | DB ドライバは動くか | 空の SQLite に対して `tests/db/*.ts` を実行 |
| `php tests/web.php` | `fetch`・`html`・`defer`・`region`・`Stream` は動くか | ローカルの `php -S` サーバーを立て、出力・ヘッダー・ストリームの順序を確認 |

## 適合テストの 1 項目の読み方

1 項目は `items.txt` の 1 行で、`分類 @@ 名前 @@ TypeScript のコード` の形です。出力は `p(...)` で行います。正解は Node.js が作り(`php tests/conformance/gen.php`。Node.js 22 以上が必要)、`expected.json` に保存するので、ふだんの実行に Node.js は要りません。2 つの出力が等しければ合格です。

`tests/run.php` は違います。`tests/cases/` の各ファイルを、毎回 **両方** の Node.js と NodePHP で実行するので、Node.js が入っている必要があります。

[非同期のページ](06-async.md)が順序の一致を言えるのは、このためです。`await`・タイマー・Promise の組み合わせの順序は、議論ではなく、記録した Node.js の出力で確かめています。

## 現在の状態

適合は 320 項目中 315 です。落ちるのは、対応していない機能(README 参照)です。絵文字の UTF-16 での `length`、`Proxy`/`Reflect`、型付き配列、`TextEncoder`、プロトタイプ操作です。

## 項目を足すには

1. 言語機能なら、`tests/conformance/items.txt` に 1 行足し、`php tests/conformance/gen.php` で Node.js の答えを記録する。プログラム全体なら、確かめたいことをすべて `console.log` で出す `tests/cases/NN_name.ts` を足す。
2. 上のテストを実行する。レキサー・パーサー・ビルダー・実行時を変えたときに、どのテストも悪くなってはいけない。

## 各段階を自分で見る

このドキュメントのダンプは、数行の PHP で作りました。任意のスクリプトの各段階のデータを見るには:

```php
<?php
require 'nodephp.php';
$src = file_get_contents('t.ts');

$tokens = (new NodePHP\Lexer($src, 't.ts'))->tokenize();      // 段階 1
print_r($tokens);

$ast = NodePHP\Parser::parse($src, 't.ts');                   // 段階 2
echo json_encode($ast, JSON_PRETTY_PRINT), "\n";

$tree = LogicPHP\LogicChain\Builder::build($ast);             // 段階 3
var_dump($tree);

$engine = new NodePHP\Engine(__DIR__);                         // 段階 4
$engine->run('t.ts');
```
