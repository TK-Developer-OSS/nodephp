<?php
declare(strict_types=1);

namespace NodePHP;

/**
 * TypeScript サブセットの構文解析器(再帰下降 + 優先順位法)。
 *
 * 出力は多次元の連想配列(ロジックチェーン配列)。各ノードは
 * ['op' => 'Add', 'left' => [...], 'right' => [...], 'line' => 12] の形。
 * 型注釈は読み飛ばすだけで、型チェックはしない。
 */
final class Parser
{
    public const MAX_DEPTH = 300;

    private const BIN = [
        '??' => [1, 'Coalesce'], '||' => [2, 'Or'], '&&' => [3, 'And'],
        '|' => [4, 'BitOr'], '^' => [5, 'BitXor'], '&' => [6, 'BitAnd'],
        '==' => [7, 'Eq'], '!=' => [7, 'Ne'], '===' => [7, 'StrictEq'], '!==' => [7, 'StrictNe'],
        '<' => [8, 'Lt'], '>' => [8, 'Gt'], '<=' => [8, 'Le'], '>=' => [8, 'Ge'],
        '<<' => [9, 'Shl'], '>>' => [9, 'Shr'], '>>>' => [9, 'UShr'],
        '+' => [10, 'Add'], '-' => [10, 'Sub'],
        '*' => [11, 'Mul'], '/' => [11, 'Div'], '%' => [11, 'Mod'],
        '**' => [12, 'Pow'],
    ];
    private const ASSIGN = [
        '=' => null, '+=' => 'Add', '-=' => 'Sub', '*=' => 'Mul', '/=' => 'Div', '%=' => 'Mod', '**=' => 'Pow',
        '<<=' => 'Shl', '>>=' => 'Shr', '>>>=' => 'UShr', '&=' => 'BitAnd', '|=' => 'BitOr', '^=' => 'BitXor',
        '&&=' => 'And', '||=' => 'Or', '??=' => 'Coalesce',
    ];
    private const RESERVED = [
        'break' => 1, 'case' => 1, 'catch' => 1, 'class' => 1, 'const' => 1, 'continue' => 1, 'debugger' => 1,
        'default' => 1, 'delete' => 1, 'do' => 1, 'else' => 1, 'enum' => 1, 'export' => 1, 'extends' => 1,
        'false' => 1, 'finally' => 1, 'for' => 1, 'function' => 1, 'if' => 1, 'import' => 1, 'in' => 1,
        'instanceof' => 1, 'new' => 1, 'null' => 1, 'return' => 1, 'super' => 1, 'switch' => 1, 'this' => 1,
        'throw' => 1, 'true' => 1, 'try' => 1, 'typeof' => 1, 'var' => 1, 'void' => 1, 'while' => 1, 'with' => 1,
    ];
    private const MODIFIERS = ['public' => 1, 'private' => 1, 'protected' => 1, 'readonly' => 1, 'static' => 1, 'abstract' => 1, 'override' => 1, 'declare' => 1, 'async' => 1];
    private const TYPE_PREFIX = ['keyof' => 1, 'typeof' => 1, 'readonly' => 1, 'unique' => 1, 'infer' => 1, 'asserts' => 1, 'new' => 1, 'abstract' => 1];
    private const TYPE_ARG_PUNCT = [',' => 1, '.' => 1, '|' => 1, '&' => 1, '?' => 1, ':' => 1, '=>' => 1, '=' => 1, '-' => 1, '...' => 1];

    /** @var list<array> */
    private array $t;
    private int $i = 0;
    private int $depth = 0;
    private bool $noIn = false;
    /** 試し読み中に書き換えたトークンの記録 [位置, 元のトークン] */
    private array $mutLog = [];

    private function __construct(array $tokens, private string $file)
    {
        $this->t = $tokens;
    }

    /** ソース文字列を解析してロジックチェーン配列(Program ノード)を返す。 */
    public static function parse(string $src, string $file = '<src>'): array
    {
        $p = new self((new Lexer($src, $file))->tokenize(), $file);
        $body = [];
        while ($p->t[$p->i][0] !== 'eof') {
            $body[] = $p->statement();
        }
        return ['op' => 'Program', 'body' => $body, 'file' => $file, 'line' => 1];
    }

    // ---------------------------------------------------------------- 基本操作

    private function err(string $msg, ?array $tok = null): never
    {
        throw new SyntaxError($msg, $this->file, ($tok ?? $this->t[$this->i])[2]);
    }

    private function describe(array $t): string
    {
        return match ($t[0]) {
            'eof' => 'end of input',
            'str' => 'string',
            'num' => 'number',
            'tpl' => 'template literal',
            're' => 'regular expression',
            default => "'{$t[1]}'",
        };
    }

    private function isP(string $v): bool
    {
        $t = $this->t[$this->i];
        return $t[0] === 'p' && $t[1] === $v;
    }

    private function isId(string $v): bool
    {
        $t = $this->t[$this->i];
        return $t[0] === 'id' && $t[1] === $v;
    }

    private function eatP(string $v): bool
    {
        $t = $this->t[$this->i];
        if ($t[0] === 'p' && $t[1] === $v) {
            $this->i++;
            return true;
        }
        return false;
    }

    private function eatId(string $v): bool
    {
        $t = $this->t[$this->i];
        if ($t[0] === 'id' && $t[1] === $v) {
            $this->i++;
            return true;
        }
        return false;
    }

    private function expectP(string $v): void
    {
        if (!$this->eatP($v)) {
            $this->err("'{$v}' expected but found " . $this->describe($this->t[$this->i]));
        }
    }

    private function expectId(string $v): void
    {
        if (!$this->eatId($v)) {
            $this->err("'{$v}' expected but found " . $this->describe($this->t[$this->i]));
        }
    }

    /** 変数名として使える識別子を読む。 */
    private function ident(): string
    {
        $t = $this->t[$this->i];
        if ($t[0] !== 'id') {
            $this->err('identifier expected but found ' . $this->describe($t));
        }
        if (isset(self::RESERVED[$t[1]])) {
            $this->err("'{$t[1]}' is a reserved word");
        }
        if ($t[1][0] === '#') {
            $this->err('private name is not allowed here');
        }
        $this->i++;
        return $t[1];
    }

    /** プロパティ名(予約語も可)を読む。 */
    private function propName(): string
    {
        $t = $this->t[$this->i];
        if ($t[0] !== 'id') {
            $this->err('property name expected but found ' . $this->describe($t));
        }
        $this->i++;
        return $t[1];
    }

    private function n(string $op, int $line, array $f = []): array
    {
        $f['op'] = $op;
        $f['line'] = $line;
        return $f;
    }

    private function enter(): void
    {
        if (++$this->depth > self::MAX_DEPTH) {
            $this->err('code is nested too deeply');
        }
    }

    private function consumeSemi(): void
    {
        $t = $this->t[$this->i];
        if ($t[0] === 'p' && $t[1] === ';') {
            $this->i++;
            return;
        }
        if ($t[0] === 'eof' || $t[3] || ($t[0] === 'p' && $t[1] === '}')) {
            return;
        }
        $this->err("';' expected but found " . $this->describe($t));
    }

    /** 試し読み: 失敗したら読み位置を戻して null を返す。 */
    private function attempt(callable $fn): mixed
    {
        $i = $this->i;
        $d = $this->depth;
        $m = count($this->mutLog);
        $noIn = $this->noIn;
        try {
            return $fn();
        } catch (SyntaxError) {
            $this->i = $i;
            $this->depth = $d;
            $this->noIn = $noIn;
            while (count($this->mutLog) > $m) {
                [$pos, $tok] = array_pop($this->mutLog);
                $this->t[$pos] = $tok;
            }
            return null;
        }
    }

    // ---------------------------------------------------------------- 型(読み飛ばし)

    private function skipBalanced(): void
    {
        $depth = 0;
        for (;;) {
            $t = $this->t[$this->i];
            if ($t[0] === 'eof') {
                $this->err('unexpected end of input in type');
            }
            $this->i++;
            if ($t[0] === 'p') {
                $v = $t[1];
                if ($v === '(' || $v === '[' || $v === '{') {
                    $depth++;
                } elseif ($v === ')' || $v === ']' || $v === '}') {
                    if (--$depth === 0) {
                        return;
                    }
                }
            }
        }
    }

    /** `<...>` を読み飛ばす(型引数・型パラメータ)。 */
    private function skipTypeArgs(): void
    {
        $this->expectP('<');
        $depth = 1;
        for (;;) {
            $t = $this->t[$this->i];
            if ($t[0] === 'id' || $t[0] === 'str' || $t[0] === 'num' || $t[0] === 'tpl') {
                $this->i++;
                continue;
            }
            if ($t[0] !== 'p') {
                $this->err('type expected');
            }
            $v = $t[1];
            if ($v === '(' || $v === '[' || $v === '{') {
                $this->skipBalanced();
                continue;
            }
            if ($v === '<') {
                $depth++;
            } elseif ($v === '>' || $v === '>>' || $v === '>>>') {
                $depth -= strlen($v);
                if ($depth < 0) {
                    $this->err("unexpected '>'");
                }
            } elseif ($v === '>=' || $v === '>>=' || $v === '>>>=') {
                // 例: `let m: Map<string, number>= x` の `>=` を `>` と `=` に分ける
                $depth -= strlen($v) - 1;
                if ($depth !== 0) {
                    $this->err("unexpected '{$v}'");
                }
                $this->mutLog[] = [$this->i, $t];
                $this->t[$this->i] = ['p', '=', $t[2], false];
                return;
            } elseif (!isset(self::TYPE_ARG_PUNCT[$v])) {
                $this->err('type expected but found ' . $this->describe($t));
            }
            $this->i++;
            if ($depth === 0) {
                return;
            }
        }
    }

    private function skipType(): void
    {
        $this->enter();
        if (!$this->eatP('|')) {
            $this->eatP('&');
        }
        $this->skipTypeOperand();
        for (;;) {
            if ($this->eatP('|') || $this->eatP('&')) {
                $this->skipTypeOperand();
            } elseif ($this->isId('extends') && !$this->t[$this->i][3]) {
                $this->i++;
                $this->skipType();
                $this->expectP('?');
                $this->skipType();
                $this->expectP(':');
                $this->skipType();
            } elseif ($this->isId('is') && !$this->t[$this->i][3]) {
                $this->i++;
                $this->skipType();
            } else {
                break;
            }
        }
        $this->depth--;
    }

    private function skipTypeOperand(): void
    {
        while ($this->t[$this->i][0] === 'id' && isset(self::TYPE_PREFIX[$this->t[$this->i][1]])) {
            $nx = $this->t[$this->i + 1];
            if ($nx[0] === 'id' || $nx[0] === 'str' || ($nx[0] === 'p' && ($nx[1] === '(' || $nx[1] === '[' || $nx[1] === '{' || $nx[1] === '<'))) {
                $this->i++;
            } else {
                break;
            }
        }
        $t = $this->t[$this->i];
        if ($t[0] === 'p') {
            switch ($t[1]) {
                case '(':
                    $this->skipBalanced();
                    if ($this->eatP('=>')) {
                        $this->skipType();
                        return;
                    }
                    break;
                case '{': case '[':
                    $this->skipBalanced();
                    break;
                case '<':
                    $this->skipTypeArgs();
                    if (!$this->isP('(')) {
                        $this->err('function type expected');
                    }
                    $this->skipBalanced();
                    $this->expectP('=>');
                    $this->skipType();
                    return;
                case '-':
                    $this->i++;
                    if ($this->t[$this->i][0] !== 'num') {
                        $this->err('type expected');
                    }
                    $this->i++;
                    break;
                default:
                    $this->err('type expected but found ' . $this->describe($t));
            }
        } elseif ($t[0] === 'id') {
            $this->i++;
            while ($this->isP('.')) {
                $this->i++;
                $this->propName();
            }
            if ($this->isP('<') && !$this->t[$this->i][3]) {
                $this->skipTypeArgs();
            }
        } elseif ($t[0] === 'str' || $t[0] === 'num' || $t[0] === 'tpl') {
            $this->i++;
        } else {
            $this->err('type expected but found ' . $this->describe($t));
        }
        while ($this->isP('[') && !$this->t[$this->i][3]) {
            $this->skipBalanced();
        }
    }

    // ---------------------------------------------------------------- 文

    private function statement(): array
    {
        $this->enter();
        $st = $this->statementInner();
        $this->depth--;
        return $st;
    }

    private function statementInner(): array
    {
        $t = $this->t[$this->i];
        $line = $t[2];
        if ($t[0] === 'p') {
            if ($t[1] === '{') {
                return $this->n('Block', $line, ['body' => $this->blockBody()]);
            }
            if ($t[1] === ';') {
                $this->i++;
                return $this->n('Empty', $line);
            }
            if ($t[1] === '@') {
                $this->err('decorators are not supported');
            }
        } elseif ($t[0] === 'id') {
            $nx = $this->t[$this->i + 1];
            if ($nx[0] === 'p' && $nx[1] === ':' && !isset(self::RESERVED[$t[1]])) {
                $this->i += 2;
                return $this->n('Labeled', $line, ['label' => $t[1], 'body' => $this->statement()]);
            }
            switch ($t[1]) {
                case 'const':
                    if ($nx[0] === 'id' && $nx[1] === 'enum') {
                        $this->i++;
                        return $this->enumDecl();
                    }
                    // fallthrough
                case 'let':
                    if ($nx[0] === 'id' || ($nx[0] === 'p' && ($nx[1] === '{' || $nx[1] === '['))) {
                        $this->i++;
                        $st = $this->varDeclRest($t[1], $line, null);
                        $this->consumeSemi();
                        return $st;
                    }
                    break;
                case 'var':
                    $this->err("'var' is not supported; use 'let' or 'const'");
                case 'async':
                    if ($nx[0] === 'id' && $nx[1] === 'function' && !$nx[3]) {
                        $this->i++;
                        return $this->functionDecl(true);
                    }
                    break;
                case 'function':
                    return $this->functionDecl();
                case 'abstract':
                    if ($nx[0] === 'id' && $nx[1] === 'class') {
                        $this->i++;
                        return $this->classDecl();
                    }
                    break;
                case 'class':
                    return $this->classDecl();
                case 'if':
                    $this->i++;
                    $this->expectP('(');
                    $test = $this->expression();
                    $this->expectP(')');
                    $then = $this->statement();
                    $else = $this->eatId('else') ? $this->statement() : null;
                    return $this->n('If', $line, ['test' => $test, 'then' => $then, 'else' => $else]);
                case 'for':
                    return $this->forStatement();
                case 'while':
                    $this->i++;
                    $this->expectP('(');
                    $test = $this->expression();
                    $this->expectP(')');
                    return $this->n('While', $line, ['test' => $test, 'body' => $this->statement()]);
                case 'do':
                    $this->i++;
                    $body = $this->statement();
                    $this->expectId('while');
                    $this->expectP('(');
                    $test = $this->expression();
                    $this->expectP(')');
                    $this->eatP(';');
                    return $this->n('DoWhile', $line, ['test' => $test, 'body' => $body]);
                case 'return':
                    $this->i++;
                    $c = $this->t[$this->i];
                    $arg = null;
                    if (!($c[0] === 'eof' || $c[3] || ($c[0] === 'p' && ($c[1] === ';' || $c[1] === '}')))) {
                        $arg = $this->expression();
                    }
                    $this->consumeSemi();
                    return $this->n('Return', $line, ['arg' => $arg]);
                case 'break': case 'continue':
                    $this->i++;
                    $c = $this->t[$this->i];
                    $label = null;
                    if ($c[0] === 'id' && !$c[3] && !isset(self::RESERVED[$c[1]])) {
                        $label = $c[1];
                        $this->i++;
                    }
                    $this->consumeSemi();
                    return $this->n($t[1] === 'break' ? 'Break' : 'Continue', $line, ['label' => $label]);
                case 'throw':
                    $this->i++;
                    if ($this->t[$this->i][3]) {
                        $this->err('expression expected after throw');
                    }
                    $arg = $this->expression();
                    $this->consumeSemi();
                    return $this->n('Throw', $line, ['arg' => $arg]);
                case 'try':
                    return $this->tryStatement();
                case 'switch':
                    return $this->switchStatement();
                case 'import':
                    if (!($nx[0] === 'p' && ($nx[1] === '(' || $nx[1] === '.'))) {
                        return $this->importStatement();
                    }
                    break;
                case 'export':
                    return $this->exportStatement();
                case 'interface':
                    if ($nx[0] === 'id' && !$nx[3]) {
                        $this->i += 2;
                        if ($this->isP('<')) {
                            $this->skipTypeArgs();
                        }
                        if ($this->eatId('extends')) {
                            do {
                                $this->skipType();
                            } while ($this->eatP(','));
                        }
                        if (!$this->isP('{')) {
                            $this->err("'{' expected");
                        }
                        $this->skipBalanced();
                        return $this->n('Empty', $line);
                    }
                    break;
                case 'type':
                    $n2 = $this->t[$this->i + 2] ?? ['eof'];
                    if ($nx[0] === 'id' && !$nx[3] && $n2[0] === 'p' && ($n2[1] === '=' || $n2[1] === '<')) {
                        $this->i += 2;
                        if ($this->isP('<')) {
                            $this->skipTypeArgs();
                        }
                        $this->expectP('=');
                        $this->skipType();
                        $this->consumeSemi();
                        return $this->n('Empty', $line);
                    }
                    break;
                case 'enum':
                    if ($nx[0] === 'id' && !$nx[3]) {
                        return $this->enumDecl();
                    }
                    break;
                case 'namespace': case 'module':
                    if ($nx[0] === 'id' && !$nx[3] && ($n2 = $this->t[$this->i + 2])[0] === 'p' && $n2[1] === '{') {
                        $this->i++;
                        $name = $this->ident();
                        return $this->n('Namespace', $line, ['name' => $name, 'body' => $this->blockBody()]);
                    }
                    break;
                case 'declare':
                    if ($nx[0] === 'id' && !$nx[3]) {
                        $this->err("'{$t[1]}' is not supported");
                    }
                    break;
                case 'with': case 'debugger':
                    $this->err("'{$t[1]}' is not supported");
            }
        }
        $expr = $this->expression();
        $this->consumeSemi();
        return $this->n('Expr', $line, ['expr' => $expr]);
    }

    private function enumDecl(): array
    {
        $line = $this->t[$this->i][2];
        $this->expectId('enum');
        $name = $this->ident();
        $this->expectP('{');
        $members = [];
        while (!$this->isP('}')) {
            $k = $this->t[$this->i];
            if ($k[0] === 'str') {
                $this->i++;
                $key = $k[1];
            } else {
                $key = $this->propName();
            }
            $members[] = ['key' => $key, 'init' => $this->eatP('=') ? $this->assignment() : null];
            if (!$this->eatP(',')) {
                break;
            }
        }
        $this->expectP('}');
        return $this->n('Enum', $line, ['name' => $name, 'members' => $members]);
    }

    /** @return list<array> */
    private function blockBody(): array
    {
        $this->expectP('{');
        $body = [];
        while (!$this->isP('}')) {
            if ($this->t[$this->i][0] === 'eof') {
                $this->err("'}' expected");
            }
            $body[] = $this->statement();
        }
        $this->i++;
        return $body;
    }

    private function varDeclRest(string $kind, int $line, ?array $first): array
    {
        $decls = [];
        for (;;) {
            $target = $first ?? $this->bindingTarget();
            $first = null;
            $this->eatP('!');
            if ($this->eatP(':')) {
                $this->skipType();
            }
            $init = $this->eatP('=') ? $this->assignment() : null;
            if ($init === null && ($kind === 'const' || $target['op'] !== 'Ident')) {
                $this->err('declaration must have an initializer');
            }
            $decls[] = ['target' => $target, 'init' => $init];
            if (!$this->eatP(',')) {
                break;
            }
        }
        return $this->n('Let', $line, ['const' => $kind === 'const', 'decls' => $decls]);
    }

    private function bindingTarget(): array
    {
        $t = $this->t[$this->i];
        if ($t[0] === 'p' && $t[1] === '{') {
            $this->i++;
            $props = [];
            $rest = null;
            while (!$this->isP('}')) {
                if ($this->eatP('...')) {
                    $rest = $this->n('Ident', $t[2], ['name' => $this->ident()]);
                    break;
                }
                $k = $this->t[$this->i];
                $computed = null;
                $key = null;
                if ($k[0] === 'p' && $k[1] === '[') {
                    $this->i++;
                    $computed = $this->assignment();
                    $this->expectP(']');
                } elseif ($k[0] === 'str' || $k[0] === 'num') {
                    $this->i++;
                    $key = (string)$k[1];
                } else {
                    $key = $this->propName();
                }
                if ($this->eatP(':')) {
                    $target = $this->bindingTarget();
                } else {
                    if ($key === null || $k[0] !== 'id' || isset(self::RESERVED[$key])) {
                        $this->err("':' expected", $k);
                    }
                    $target = $this->n('Ident', $k[2], ['name' => $key]);
                }
                $default = $this->eatP('=') ? $this->assignment() : null;
                $props[] = ['key' => $key, 'computed' => $computed, 'target' => $target, 'default' => $default];
                if (!$this->eatP(',')) {
                    break;
                }
            }
            $this->expectP('}');
            return $this->n('ObjectPattern', $t[2], ['props' => $props, 'rest' => $rest]);
        }
        if ($t[0] === 'p' && $t[1] === '[') {
            $this->i++;
            $items = [];
            $rest = null;
            while (!$this->isP(']')) {
                if ($this->eatP(',')) {
                    $items[] = null;
                    continue;
                }
                if ($this->eatP('...')) {
                    $rest = $this->bindingTarget();
                    break;
                }
                $target = $this->bindingTarget();
                $default = $this->eatP('=') ? $this->assignment() : null;
                $items[] = ['target' => $target, 'default' => $default];
                if (!$this->eatP(',')) {
                    break;
                }
            }
            $this->expectP(']');
            return $this->n('ArrayPattern', $t[2], ['items' => $items, 'rest' => $rest]);
        }
        return $this->n('Ident', $t[2], ['name' => $this->ident()]);
    }

    private function functionDecl(bool $async = false): array
    {
        $line = $this->t[$this->i][2];
        $this->expectId('function');
        $gen = $this->eatP('*');
        $name = $this->ident();
        $fn = $this->functionRest($name, $line, $async, $gen);
        if ($fn === null) {
            return $this->n('Empty', $line); // オーバーロード宣言
        }
        return $this->n('FunctionDecl', $line, ['name' => $name, 'fn' => $fn]);
    }

    /** 関数名の後ろ(型引数・引数・戻り値の型・本体)を読む。本体が無ければ null。 */
    private function functionRest(?string $name, int $line, bool $async = false, bool $gen = false): ?array
    {
        if ($this->isP('<')) {
            $this->skipTypeArgs();
        }
        $params = $this->params();
        if ($this->eatP(':')) {
            $this->skipType();
        }
        if (!$this->isP('{')) {
            $this->consumeSemi();
            return null;
        }
        return $this->n('Function', $line, ['name' => $name, 'params' => $params, 'body' => $this->blockBody(), 'expr' => null, 'arrow' => false, 'async' => $async, 'generator' => $gen]);
    }

    /** @return list<array{target:array,default:?array,rest:bool,prop:bool}> */
    private function params(): array
    {
        $this->expectP('(');
        $ps = [];
        while (!$this->isP(')')) {
            $prop = false;
            for (;;) {
                $t = $this->t[$this->i];
                $nx = $this->t[$this->i + 1];
                if ($t[0] === 'id' && isset(self::MODIFIERS[$t[1]]) && ($nx[0] === 'id' || ($nx[0] === 'p' && ($nx[1] === '{' || $nx[1] === '[')))) {
                    $prop = true;
                    $this->i++;
                } else {
                    break;
                }
            }
            if ($this->isId('this') && ($nx = $this->t[$this->i + 1])[0] === 'p' && $nx[1] === ':') {
                $this->i += 2;
                $this->skipType();
                if (!$this->eatP(',')) {
                    break;
                }
                continue;
            }
            $rest = $this->eatP('...');
            $target = $this->bindingTarget();
            $this->eatP('?');
            if ($this->eatP(':')) {
                $this->skipType();
            }
            $default = $this->eatP('=') ? $this->assignment() : null;
            if ($prop && $target['op'] !== 'Ident') {
                $this->err('parameter property must be a simple name');
            }
            $ps[] = ['target' => $target, 'default' => $default, 'rest' => $rest, 'prop' => $prop];
            if (!$this->eatP(',')) {
                break;
            }
        }
        $this->expectP(')');
        return $ps;
    }

    private function classDecl(): array
    {
        $line = $this->t[$this->i][2];
        $cls = $this->classExpr();
        if ($cls['name'] === null) {
            $this->err('class name expected');
        }
        return $this->n('ClassDecl', $line, ['name' => $cls['name'], 'cls' => $cls]);
    }

    private function classExpr(): array
    {
        $line = $this->t[$this->i][2];
        $this->expectId('class');
        $name = null;
        $t = $this->t[$this->i];
        if ($t[0] === 'id' && $t[1] !== 'extends' && $t[1] !== 'implements') {
            $name = $this->ident();
        }
        if ($this->isP('<')) {
            $this->skipTypeArgs();
        }
        $parent = null;
        if ($this->eatId('extends')) {
            $parent = $this->memberOnly();
            if ($this->isP('<')) {
                $this->skipTypeArgs();
            }
        }
        if ($this->eatId('implements')) {
            do {
                $this->skipType();
            } while ($this->eatP(','));
        }
        $this->expectP('{');
        $ctor = null;
        $members = [];
        while (!$this->eatP('}')) {
            if ($this->eatP(';')) {
                continue;
            }
            $m = $this->t[$this->i];
            if ($m[0] === 'eof') {
                $this->err("'}' expected");
            }
            if ($m[0] === 'p' && $m[1] === '@') {
                $this->err('decorators are not supported');
            }
            $static = false;
            $skip = false;
            $async = false;
            for (;;) {
                $c = $this->t[$this->i];
                if ($c[0] !== 'id' || !isset(self::MODIFIERS[$c[1]]) || $this->endsMemberName($this->t[$this->i + 1])) {
                    break;
                }
                if ($c[1] === 'static') {
                    $static = true;
                } elseif ($c[1] === 'async') {
                    $async = true;
                } elseif ($c[1] === 'abstract' || $c[1] === 'declare') {
                    $skip = true;
                }
                $this->i++;
            }
            if ($static && $this->isP('{')) {
                $bl = $this->t[$this->i][2];
                $members[] = ['kind' => 'staticBlock', 'static' => true, 'key' => null, 'computed' => null,
                    'value' => $this->n('Function', $bl, ['name' => null, 'params' => [], 'body' => $this->blockBody(), 'expr' => null, 'arrow' => false, 'async' => false, 'generator' => false])];
                continue;
            }
            $gen = $this->eatP('*');
            $kind = 'method';
            $c = $this->t[$this->i];
            if ($c[0] === 'id' && ($c[1] === 'get' || $c[1] === 'set') && !$this->endsMemberName($this->t[$this->i + 1])) {
                $kind = $c[1];
                $this->i++;
            }
            // インデックスシグネチャ `[key: string]: T`
            $c = $this->t[$this->i];
            if ($c[0] === 'p' && $c[1] === '[' && $this->t[$this->i + 1][0] === 'id' && ($c2 = $this->t[$this->i + 2])[0] === 'p' && $c2[1] === ':') {
                $this->skipBalanced();
                $this->expectP(':');
                $this->skipType();
                $this->consumeSemi();
                continue;
            }
            $mline = $c[2];
            $computed = null;
            $key = null;
            if ($c[0] === 'p' && $c[1] === '[') {
                $this->i++;
                $computed = $this->assignment();
                $this->expectP(']');
            } elseif ($c[0] === 'str' || $c[0] === 'num') {
                $this->i++;
                $key = (string)$c[1];
            } else {
                $key = $this->propName();
            }
            if (!$this->eatP('?')) {
                $this->eatP('!');
            }
            if ($this->isP('(') || $this->isP('<')) {
                $fn = $this->functionRest($key, $mline, $async, $gen);
                if ($fn === null || $skip) {
                    continue;
                }
                if ($key === 'constructor' && !$static && $kind === 'method') {
                    $ctor = $fn;
                } else {
                    if ($kind !== 'method' && $static) {
                        $this->err('static accessors are not supported', $c);
                    }
                    $members[] = ['kind' => $kind, 'static' => $static, 'key' => $key, 'computed' => $computed, 'value' => $fn];
                }
                continue;
            }
            if ($kind !== 'method') {
                $this->err("'(' expected");
            }
            if ($this->eatP(':')) {
                $this->skipType();
            }
            $init = $this->eatP('=') ? $this->assignment() : null;
            $this->consumeSemi();
            if (!$skip) {
                $members[] = ['kind' => 'field', 'static' => $static, 'key' => $key, 'computed' => $computed, 'value' => $init];
            }
        }
        return $this->n('Class', $line, ['name' => $name, 'parent' => $parent, 'ctor' => $ctor, 'members' => $members]);
    }

    /** 修飾子や get/set に見える語が、実はメンバー名そのものかを次のトークンで判定する。 */
    private function endsMemberName(array $nx): bool
    {
        return $nx[0] === 'eof' || ($nx[0] === 'p' && in_array($nx[1], ['(', '=', ';', ':', '?', '!', '}', '<', ','], true));
    }

    private function forStatement(): array
    {
        $line = $this->t[$this->i][2];
        $this->i++;
        $await = $this->eatId('await');
        $this->expectP('(');
        $init = null;
        $t = $this->t[$this->i];
        $nx = $this->t[$this->i + 1];
        if ($t[0] === 'id' && $t[1] === 'var') {
            $this->err("'var' is not supported; use 'let' or 'const'");
        }
        if ($t[0] === 'id' && ($t[1] === 'let' || $t[1] === 'const') && ($nx[0] === 'id' || ($nx[0] === 'p' && ($nx[1] === '{' || $nx[1] === '[')))) {
            $this->i++;
            $target = $this->bindingTarget();
            if ($this->isId('of') || $this->isId('in')) {
                $op = $this->t[$this->i][1] === 'of' ? 'ForOf' : 'ForIn';
                $this->i++;
                $iter = $op === 'ForOf' ? $this->assignment() : $this->expression();
                $this->expectP(')');
                return $this->n($op, $line, ['decl' => true, 'const' => $t[1] === 'const', 'target' => $target, 'iter' => $iter, 'await' => $await, 'body' => $this->statement()]);
            }
            $init = $this->varDeclRest($t[1], $t[2], $target);
        } elseif (!$this->isP(';')) {
            $this->noIn = true;
            $e = $this->expression();
            $this->noIn = false;
            if ($this->isId('of') || $this->isId('in')) {
                $op = $this->t[$this->i][1] === 'of' ? 'ForOf' : 'ForIn';
                $this->i++;
                $iter = $op === 'ForOf' ? $this->assignment() : $this->expression();
                $this->expectP(')');
                return $this->n($op, $line, ['decl' => false, 'const' => false, 'target' => $this->toTarget($e, true), 'iter' => $iter, 'await' => $await, 'body' => $this->statement()]);
            }
            $init = $this->n('Expr', $t[2], ['expr' => $e]);
        }
        $this->expectP(';');
        $test = $this->isP(';') ? null : $this->expression();
        $this->expectP(';');
        $update = $this->isP(')') ? null : $this->expression();
        $this->expectP(')');
        return $this->n('For', $line, ['init' => $init, 'test' => $test, 'update' => $update, 'body' => $this->statement()]);
    }

    private function tryStatement(): array
    {
        $line = $this->t[$this->i][2];
        $this->i++;
        $block = $this->n('Block', $line, ['body' => $this->blockBody()]);
        $param = null;
        $handler = null;
        $finalizer = null;
        if ($this->isId('catch')) {
            $hl = $this->t[$this->i][2];
            $this->i++;
            if ($this->eatP('(')) {
                $param = $this->bindingTarget();
                if ($this->eatP(':')) {
                    $this->skipType();
                }
                $this->expectP(')');
            }
            $handler = $this->n('Block', $hl, ['body' => $this->blockBody()]);
        }
        if ($this->isId('finally')) {
            $fl = $this->t[$this->i][2];
            $this->i++;
            $finalizer = $this->n('Block', $fl, ['body' => $this->blockBody()]);
        }
        if ($handler === null && $finalizer === null) {
            $this->err('catch or finally expected');
        }
        return $this->n('Try', $line, ['block' => $block, 'param' => $param, 'handler' => $handler, 'finalizer' => $finalizer]);
    }

    private function switchStatement(): array
    {
        $line = $this->t[$this->i][2];
        $this->i++;
        $this->expectP('(');
        $disc = $this->expression();
        $this->expectP(')');
        $this->expectP('{');
        $cases = [];
        $hasDefault = false;
        while (!$this->eatP('}')) {
            if ($this->eatId('case')) {
                $test = $this->expression();
            } elseif ($this->eatId('default')) {
                if ($hasDefault) {
                    $this->err('more than one default clause');
                }
                $hasDefault = true;
                $test = null;
            } else {
                $this->err("'case' or 'default' expected");
            }
            $this->expectP(':');
            $body = [];
            while (!$this->isId('case') && !$this->isId('default') && !$this->isP('}')) {
                if ($this->t[$this->i][0] === 'eof') {
                    $this->err("'}' expected");
                }
                $body[] = $this->statement();
            }
            $cases[] = ['test' => $test, 'body' => $body];
        }
        return $this->n('Switch', $line, ['disc' => $disc, 'cases' => $cases]);
    }

    private function moduleSource(): string
    {
        $t = $this->t[$this->i];
        if ($t[0] !== 'str') {
            $this->err('module name expected');
        }
        $this->i++;
        return $t[1];
    }

    private function importStatement(): array
    {
        $line = $this->t[$this->i][2];
        $this->i++;
        $t = $this->t[$this->i];
        if ($t[0] === 'str') {
            $this->i++;
            $this->consumeSemi();
            return $this->n('Import', $line, ['source' => $t[1], 'default' => null, 'namespace' => null, 'names' => []]);
        }
        $nx = $this->t[$this->i + 1];
        $typeOnly = $t[0] === 'id' && $t[1] === 'type' && !($nx[0] === 'id' && $nx[1] === 'from') && !($nx[0] === 'p' && $nx[1] === ',');
        if ($typeOnly) {
            $this->i++;
        }
        $default = null;
        $namespace = null;
        $names = [];
        if ($this->t[$this->i][0] === 'id') {
            $default = $this->ident();
            if (!$this->eatP(',')) {
                goto from;
            }
        }
        if ($this->eatP('*')) {
            $this->expectId('as');
            $namespace = $this->ident();
        } else {
            $this->expectP('{');
            while (!$this->isP('}')) {
                $c = $this->t[$this->i];
                $n2 = $this->t[$this->i + 1];
                $isType = $c[0] === 'id' && $c[1] === 'type' && $n2[0] === 'id' && $n2[1] !== 'as';
                if ($isType) {
                    $this->i++;
                }
                $imported = $this->t[$this->i][0] === 'str' ? $this->moduleSource() : $this->propName();
                $local = $imported;
                if ($this->eatId('as')) {
                    $local = $this->ident();
                } elseif (isset(self::RESERVED[$local])) {
                    $this->err("'{$local}' is a reserved word");
                }
                if (!$isType) {
                    $names[] = [$imported, $local];
                }
                if (!$this->eatP(',')) {
                    break;
                }
            }
            $this->expectP('}');
        }
        from:
        $this->expectId('from');
        $source = $this->moduleSource();
        $this->consumeSemi();
        if ($typeOnly) {
            return $this->n('Empty', $line);
        }
        return $this->n('Import', $line, ['source' => $source, 'default' => $default, 'namespace' => $namespace, 'names' => $names]);
    }

    private function exportStatement(): array
    {
        $line = $this->t[$this->i][2];
        $this->i++;
        $t = $this->t[$this->i];
        if ($this->eatId('default')) {
            $c = $this->t[$this->i];
            $nx = $this->t[$this->i + 1];
            $name = null;
            if ($c[0] === 'id' && ($c[1] === 'function' || ($c[1] === 'async' && $nx[0] === 'id' && $nx[1] === 'function'))) {
                $expr = $this->primary();
                $name = $expr['name'];
                $expr['hoistName'] = $name;
            } elseif ($c[0] === 'id' && ($c[1] === 'class' || ($c[1] === 'abstract' && $nx[0] === 'id' && $nx[1] === 'class'))) {
                $this->eatId('abstract');
                $expr = $this->classExpr();
                $name = $expr['name'];
            } else {
                $expr = $this->assignment();
                $this->consumeSemi();
            }
            return $this->n('ExportDefault', $line, ['expr' => $expr, 'name' => $name]);
        }
        if ($t[0] === 'p' && $t[1] === '*') {
            $this->err("'export *' is not supported");
        }
        $typeOnly = $t[0] === 'id' && $t[1] === 'type' && ($nx = $this->t[$this->i + 1])[0] === 'p' && $nx[1] === '{';
        if ($typeOnly) {
            $this->i++;
        }
        if ($this->eatP('{')) {
            $names = [];
            while (!$this->isP('}')) {
                $c = $this->t[$this->i];
                $n2 = $this->t[$this->i + 1];
                $isType = $c[0] === 'id' && $c[1] === 'type' && $n2[0] === 'id' && $n2[1] !== 'as';
                if ($isType) {
                    $this->i++;
                }
                $local = $this->propName();
                $exported = $this->eatId('as') ? $this->propName() : $local;
                if (!$isType) {
                    $names[] = [$local, $exported];
                }
                if (!$this->eatP(',')) {
                    break;
                }
            }
            $this->expectP('}');
            if ($this->isId('from')) {
                if (!$typeOnly) {
                    $this->err('re-export is not supported');
                }
                $this->i++;
                $this->moduleSource();
            }
            $this->consumeSemi();
            return $typeOnly ? $this->n('Empty', $line) : $this->n('ExportNames', $line, ['names' => $names]);
        }
        $st = $this->statement();
        if (in_array($st['op'], ['Let', 'FunctionDecl', 'ClassDecl', 'Enum', 'Namespace'], true)) {
            $st['export'] = true;
        } elseif ($st['op'] !== 'Empty') {
            $this->err('declaration expected after export', $t);
        }
        return $st;
    }

    // ---------------------------------------------------------------- 式

    private function expression(): array
    {
        $e = $this->assignment();
        if ($this->isP(',')) {
            $list = [$e];
            while ($this->eatP(',')) {
                $list[] = $this->assignment();
            }
            return $this->n('Seq', $e['line'], ['exprs' => $list]);
        }
        return $e;
    }

    private function assignment(): array
    {
        $this->enter();
        $y = $this->t[$this->i];
        if ($y[0] === 'id' && $y[1] === 'yield') {
            $nx = $this->t[$this->i + 1];
            if (!($nx[0] === 'p' && in_array($nx[1], ['=', '.', '=>', '+=', '++', '--'], true))) {
                $this->i++;
                $delegate = $this->eatP('*');
                $c = $this->t[$this->i];
                $arg = null;
                if ($delegate || !($c[0] === 'eof' || $c[3] || ($c[0] === 'p' && in_array($c[1], [')', ']', '}', ',', ';', ':'], true)))) {
                    $arg = $this->assignment();
                }
                $this->depth--;
                return $this->n('Yield', $y[2], ['arg' => $arg, 'delegate' => $delegate]);
            }
        }
        $left = $this->binary(0);
        $t = $this->t[$this->i];
        if ($t[0] === 'p') {
            if ($t[1] === '?') {
                $this->i++;
                $noIn = $this->noIn;
                $this->noIn = false;
                $then = $this->assignment();
                $this->noIn = $noIn;
                $this->expectP(':');
                $else = $this->assignment();
                $left = $this->n('Cond', $left['line'], ['test' => $left, 'then' => $then, 'else' => $else]);
            } elseif (array_key_exists($t[1], self::ASSIGN)) {
                $operator = self::ASSIGN[$t[1]];
                $target = $this->toTarget($left, $operator === null);
                $this->i++;
                $left = $this->n('Assign', $left['line'], ['target' => $target, 'operator' => $operator, 'value' => $this->assignment()]);
            }
        }
        $this->depth--;
        return $left;
    }

    /** 式として読んだものを代入先(パターン)に読み替える。 */
    private function toTarget(array $e, bool $allowPattern): array
    {
        switch ($e['op']) {
            case 'Ident':
                return $e;
            case 'Member': case 'Index':
                if (empty($e['optional'])) {
                    return $e;
                }
                break;
            case 'Array':
                if (!$allowPattern) {
                    break;
                }
                $items = [];
                $rest = null;
                foreach ($e['items'] as $it) {
                    if ($rest !== null) {
                        $this->err('rest element must be last', null);
                    }
                    if ($it === null) {
                        $items[] = null;
                    } elseif ($it['op'] === 'Spread') {
                        $rest = $this->toTarget($it['arg'], true);
                    } elseif ($it['op'] === 'Assign' && $it['operator'] === null) {
                        $items[] = ['target' => $it['target'], 'default' => $it['value']];
                    } else {
                        $items[] = ['target' => $this->toTarget($it, true), 'default' => null];
                    }
                }
                return $this->n('ArrayPattern', $e['line'], ['items' => $items, 'rest' => $rest]);
            case 'Object':
                if (!$allowPattern) {
                    break;
                }
                $props = [];
                $rest = null;
                foreach ($e['props'] as $p) {
                    if ($p['kind'] === 'spread') {
                        $rest = $this->toTarget($p['value'], false);
                        continue;
                    }
                    $v = $p['value'];
                    if ($v['op'] === 'Assign' && $v['operator'] === null) {
                        $props[] = ['key' => $p['key'], 'computed' => $p['computed'], 'target' => $v['target'], 'default' => $v['value']];
                    } else {
                        $props[] = ['key' => $p['key'], 'computed' => $p['computed'], 'target' => $this->toTarget($v, true), 'default' => null];
                    }
                }
                return $this->n('ObjectPattern', $e['line'], ['props' => $props, 'rest' => $rest]);
        }
        throw new SyntaxError('invalid assignment target', $this->file, $e['line']);
    }

    private function binary(int $minPrec): array
    {
        $left = $this->unary();
        for (;;) {
            $t = $this->t[$this->i];
            if ($t[0] === 'p') {
                $info = self::BIN[$t[1]] ?? null;
            } elseif ($t[0] === 'id') {
                if (($t[1] === 'as' || $t[1] === 'satisfies') && !$t[3]) {
                    if ($minPrec > 8) {
                        break;
                    }
                    $this->i++;
                    $this->skipType();
                    continue;
                }
                $info = $t[1] === 'instanceof' ? [8, 'InstanceOf'] : ($t[1] === 'in' && !$this->noIn ? [8, 'In'] : null);
            } else {
                $info = null;
            }
            if ($info === null || $info[0] < $minPrec) {
                break;
            }
            $this->i++;
            // `**` は右結合、他は左結合
            $right = $this->binary($info[1] === 'Pow' ? $info[0] : $info[0] + 1);
            $left = $this->n($info[1], $t[2], ['left' => $left, 'right' => $right]);
        }
        return $left;
    }

    private function unary(): array
    {
        $t = $this->t[$this->i];
        if ($t[0] === 'p') {
            $op = match ($t[1]) {
                '!' => 'Not', '-' => 'Neg', '+' => 'Plus', '~' => 'BitNot', default => null,
            };
            if ($op !== null) {
                $this->enter();
                $this->i++;
                $arg = $this->unary();
                $this->depth--;
                return $this->n($op, $t[2], ['arg' => $arg]);
            }
            if ($t[1] === '++' || $t[1] === '--') {
                $this->i++;
                $arg = $this->unary();
                return $this->n('Update', $t[2], ['target' => $this->toTarget($arg, false), 'delta' => $t[1] === '++' ? 1 : -1, 'prefix' => true]);
            }
        } elseif ($t[0] === 'id') {
            $op = match ($t[1]) {
                'typeof' => 'TypeOf', 'void' => 'Void', 'delete' => 'Delete', default => null,
            };
            if ($op !== null) {
                $this->enter();
                $this->i++;
                $arg = $this->unary();
                $this->depth--;
                if ($op === 'Delete' && ($arg['op'] !== 'Member' && $arg['op'] !== 'Index')) {
                    $this->err('delete needs a property reference', $t);
                }
                return $this->n($op, $t[2], ['arg' => $arg]);
            }
            if ($t[1] === 'await') {
                $nx = $this->t[$this->i + 1];
                if (!($nx[0] === 'p' && in_array($nx[1], [')', ']', '}', ',', ';', '=', '.', ':'], true)) && $nx[0] !== 'eof') {
                    $this->enter();
                    $this->i++;
                    $arg = $this->unary();
                    $this->depth--;
                    return $this->n('Await', $t[2], ['arg' => $arg]);
                }
            }
        }
        $e = $this->callMember();
        $t = $this->t[$this->i];
        if ($t[0] === 'p' && ($t[1] === '++' || $t[1] === '--') && !$t[3]) {
            $this->i++;
            return $this->n('Update', $t[2], ['target' => $this->toTarget($e, false), 'delta' => $t[1] === '++' ? 1 : -1, 'prefix' => false]);
        }
        return $e;
    }

    /** `new` の対象や `extends` の親: メンバー参照だけを読む(呼び出しは読まない)。 */
    private function memberOnly(): array
    {
        $e = $this->primary();
        for (;;) {
            $t = $this->t[$this->i];
            if ($t[0] === 'p' && $t[1] === '.') {
                $this->i++;
                $e = $this->n('Member', $t[2], ['object' => $e, 'name' => $this->propName()]);
            } elseif ($t[0] === 'p' && $t[1] === '[') {
                $this->i++;
                $idx = $this->expression();
                $this->expectP(']');
                $e = $this->n('Index', $t[2], ['object' => $e, 'index' => $idx]);
            } else {
                return $e;
            }
        }
    }

    /** `<T>` の後ろに `(` が続くときだけ型引数として読み飛ばす。 */
    private function tryTypeArgsBeforeCall(): bool
    {
        return $this->attempt(function () {
            $this->skipTypeArgs();
            if (!$this->isP('(')) {
                $this->err("'(' expected");
            }
            return true;
        }) === true;
    }

    private function callMember(): array
    {
        $t = $this->t[$this->i];
        if ($t[0] === 'id' && $t[1] === 'new') {
            $this->i++;
            if ($this->isP('.')) {
                $this->err('new.target is not supported');
            }
            $callee = $this->memberOnly();
            if ($this->isP('<')) {
                $this->tryTypeArgsBeforeCall();
            }
            $e = $this->n('New', $t[2], ['callee' => $callee, 'args' => $this->isP('(') ? $this->args() : []]);
        } else {
            $e = $this->primary();
        }
        $chain = false;
        for (;;) {
            $t = $this->t[$this->i];
            if ($t[0] === 'tpl' && !$t[3]) {
                // タグつきテンプレート: tag`...${x}...`
                if ($chain) {
                    $this->err('tagged template cannot be used in an optional chain');
                }
                $tpl = $this->primary();
                $quasis = $tpl['op'] === 'String' ? [$tpl['value']] : $tpl['quasis'];
                $exprs = $tpl['op'] === 'String' ? [] : $tpl['exprs'];
                $e = $this->n('TaggedTemplate', $t[2], ['tag' => $e, 'quasis' => $quasis, 'exprs' => $exprs]);
                continue;
            }
            if ($t[0] !== 'p') {
                break;
            }
            $v = $t[1];
            if ($v === '.') {
                $this->i++;
                $name = $this->propName();
                $e = $e['op'] === 'Super'
                    ? $this->n('SuperMember', $t[2], ['name' => $name])
                    : $this->n('Member', $t[2], ['object' => $e, 'name' => $name]);
            } elseif ($v === '?.') {
                $this->i++;
                $chain = true;
                if ($this->isP('(')) {
                    $e = $this->n('Call', $t[2], ['callee' => $e, 'args' => $this->args(), 'optional' => true]);
                } elseif ($this->eatP('[')) {
                    $idx = $this->expression();
                    $this->expectP(']');
                    $e = $this->n('Index', $t[2], ['object' => $e, 'index' => $idx, 'optional' => true]);
                } else {
                    $e = $this->n('Member', $t[2], ['object' => $e, 'name' => $this->propName(), 'optional' => true]);
                }
            } elseif ($v === '[') {
                $this->i++;
                $noIn = $this->noIn;
                $this->noIn = false;
                $idx = $this->expression();
                $this->noIn = $noIn;
                $this->expectP(']');
                $e = $this->n('Index', $t[2], ['object' => $e, 'index' => $idx]);
            } elseif ($v === '(') {
                $args = $this->args();
                $e = $e['op'] === 'Super'
                    ? $this->n('SuperCall', $t[2], ['args' => $args])
                    : $this->n('Call', $t[2], ['callee' => $e, 'args' => $args]);
            } elseif ($v === '!' && !$t[3]) {
                $this->i++; // 非 null アサーション `x!`
            } elseif ($v === '<' && ($e['op'] === 'Ident' || $e['op'] === 'Member') && $this->tryTypeArgsBeforeCall()) {
                continue;
            } else {
                break;
            }
        }
        if ($e['op'] === 'Super') {
            $this->err("'super' must be followed by a call or a property access");
        }
        return $chain ? $this->n('OptChain', $e['line'], ['expr' => $e]) : $e;
    }

    /** @return list<array> */
    private function args(): array
    {
        $this->expectP('(');
        $noIn = $this->noIn;
        $this->noIn = false;
        $args = [];
        while (!$this->isP(')')) {
            $t = $this->t[$this->i];
            if ($this->eatP('...')) {
                $args[] = $this->n('Spread', $t[2], ['arg' => $this->assignment()]);
            } else {
                $args[] = $this->assignment();
            }
            if (!$this->eatP(',')) {
                break;
            }
        }
        $this->expectP(')');
        $this->noIn = $noIn;
        return $args;
    }

    private function arrowBody(array $params, int $line, bool $async = false): array
    {
        $this->expectP('=>');
        if ($this->isP('{')) {
            return $this->n('Function', $line, ['name' => null, 'params' => $params, 'body' => $this->blockBody(), 'expr' => null, 'arrow' => true, 'async' => $async, 'generator' => false]);
        }
        return $this->n('Function', $line, ['name' => null, 'params' => $params, 'body' => null, 'expr' => $this->assignment(), 'arrow' => true, 'async' => $async, 'generator' => false]);
    }

    /** `(` の位置からアロー関数の引数として読めるか試す。 */
    private function tryArrowParams(): ?array
    {
        return $this->attempt(function () {
            if ($this->isP('<')) {
                $this->skipTypeArgs();
            }
            $ps = $this->params();
            if ($this->eatP(':')) {
                $this->skipType();
            }
            if (!$this->isP('=>')) {
                $this->err("'=>' expected");
            }
            return $ps;
        });
    }

    private function primary(): array
    {
        $t = $this->t[$this->i];
        $line = $t[2];
        switch ($t[0]) {
            case 'num':
                $this->i++;
                return $this->n('Number', $line, ['value' => $t[1]]);
            case 'str':
                $this->i++;
                return $this->n('String', $line, ['value' => $t[1]]);
            case 'tpl':
                $this->i++;
                [$quasis, $exprTokens] = $t[1];
                if (!$exprTokens) {
                    return $this->n('String', $line, ['value' => $quasis[0]]);
                }
                $exprs = [];
                foreach ($exprTokens as $tokens) {
                    $sub = new self($tokens, $this->file);
                    $sub->depth = $this->depth + 1;
                    if ($sub->depth > self::MAX_DEPTH) {
                        $this->err('code is nested too deeply');
                    }
                    $exprs[] = $sub->expression();
                    if ($sub->t[$sub->i][0] !== 'eof') {
                        $sub->err("'}' expected in template literal");
                    }
                }
                return $this->n('Template', $line, ['quasis' => $quasis, 'exprs' => $exprs]);
            case 're':
                $this->i++;
                return $this->n('Regex', $line, ['pattern' => $t[1][0], 'flags' => $t[1][1]]);
            case 'p':
                switch ($t[1]) {
                    case '(':
                        $ps = $this->tryArrowParams();
                        if ($ps !== null) {
                            return $this->arrowBody($ps, $line);
                        }
                        $this->i++;
                        $noIn = $this->noIn;
                        $this->noIn = false;
                        $e = $this->expression();
                        $this->noIn = $noIn;
                        $this->expectP(')');
                        return $e;
                    case '<':
                        $ps = $this->tryArrowParams();
                        if ($ps === null) {
                            $this->skipTypeArgs();
                            return $this->unary();
                        }
                        return $this->arrowBody($ps, $line);
                    case '[':
                        return $this->arrayLiteral();
                    case '{':
                        return $this->objectLiteral();
                }
                break;
            case 'id':
                $nx = $this->t[$this->i + 1];
                switch ($t[1]) {
                    case 'function':
                        $this->i++;
                        $gen = $this->eatP('*');
                        $name = $this->t[$this->i][0] === 'id' ? $this->ident() : null;
                        $fn = $this->functionRest($name, $line, false, $gen);
                        if ($fn === null) {
                            $this->err('function body expected');
                        }
                        return $fn;
                    case 'class':
                        return $this->classExpr();
                    case 'async':
                        if ($nx[0] === 'id' && $nx[1] === 'function' && !$nx[3]) {
                            $this->i++;
                            $fn = $this->primary();
                            $fn['async'] = true;
                            return $fn;
                        }
                        if ($nx[0] === 'id' && !$nx[3] && ($n2 = $this->t[$this->i + 2])[0] === 'p' && $n2[1] === '=>') {
                            $this->i++;
                            $fn = $this->primary();
                            $fn['async'] = true;
                            return $fn;
                        }
                        if ($nx[0] === 'p' && $nx[1] === '(' && !$nx[3]) {
                            $this->i++;
                            $ps = $this->tryArrowParams();
                            if ($ps !== null) {
                                return $this->arrowBody($ps, $line, true);
                            }
                            $this->i--;
                        }
                        break;
                    case 'import':
                        if ($nx[0] === 'p' && $nx[1] === '(') {
                            $this->i += 2;
                            $arg = $this->assignment();
                            $this->eatP(',');
                            $this->expectP(')');
                            return $this->n('ImportCall', $line, ['arg' => $arg]);
                        }
                        break;
                    case 'this':
                        $this->i++;
                        return $this->n('This', $line);
                    case 'super':
                        $this->i++;
                        return $this->n('Super', $line);
                    case 'null':
                        $this->i++;
                        return $this->n('Null', $line);
                    case 'undefined':
                        $this->i++;
                        return $this->n('Undefined', $line);
                    case 'true': case 'false':
                        $this->i++;
                        return $this->n('Boolean', $line, ['value' => $t[1] === 'true']);
                }
                if ($nx[0] === 'p' && $nx[1] === '=>' && !isset(self::RESERVED[$t[1]])) {
                    $this->i++;
                    return $this->arrowBody([['target' => $this->n('Ident', $line, ['name' => $t[1]]), 'default' => null, 'rest' => false, 'prop' => false]], $line);
                }
                if ($t[1][0] === '#') {
                    $this->err('private name is not allowed here');
                }
                if (isset(self::RESERVED[$t[1]])) {
                    $this->err("unexpected '{$t[1]}'");
                }
                $this->i++;
                return $this->n('Ident', $line, ['name' => $t[1]]);
        }
        $this->err('expression expected but found ' . $this->describe($t));
    }

    private function arrayLiteral(): array
    {
        $line = $this->t[$this->i][2];
        $this->i++;
        $noIn = $this->noIn;
        $this->noIn = false;
        $items = [];
        while (!$this->isP(']')) {
            $t = $this->t[$this->i];
            if ($this->eatP(',')) {
                $items[] = null;
                continue;
            }
            if ($this->eatP('...')) {
                $items[] = $this->n('Spread', $t[2], ['arg' => $this->assignment()]);
            } else {
                $items[] = $this->assignment();
            }
            if (!$this->eatP(',')) {
                break;
            }
        }
        $this->expectP(']');
        $this->noIn = $noIn;
        return $this->n('Array', $line, ['items' => $items]);
    }

    private function objectLiteral(): array
    {
        $line = $this->t[$this->i][2];
        $this->i++;
        $noIn = $this->noIn;
        $this->noIn = false;
        $props = [];
        while (!$this->isP('}')) {
            $t = $this->t[$this->i];
            if ($this->eatP('...')) {
                $props[] = ['kind' => 'spread', 'key' => null, 'computed' => null, 'value' => $this->assignment()];
            } else {
                $nx = $this->t[$this->i + 1];
                $plain = $nx[0] === 'p' && in_array($nx[1], ['(', ':', ',', '}', '=', '<'], true);
                $async = false;
                $accessor = null;
                if ($t[0] === 'id' && !$plain) {
                    if ($t[1] === 'get' || $t[1] === 'set') {
                        $accessor = $t[1];
                        $this->i++;
                        $t = $this->t[$this->i];
                    } elseif ($t[1] === 'async') {
                        $async = true;
                        $this->i++;
                        $t = $this->t[$this->i];
                    }
                }
                $gen = $this->eatP('*');
                if ($gen) {
                    $t = $this->t[$this->i];
                }
                $computed = null;
                $key = null;
                if ($t[0] === 'p' && $t[1] === '[') {
                    $this->i++;
                    $computed = $this->assignment();
                    $this->expectP(']');
                } elseif ($t[0] === 'str' || $t[0] === 'num') {
                    $this->i++;
                    $key = is_float($t[1]) ? self::numKey($t[1]) : (string)$t[1];
                } else {
                    $key = $this->propName();
                }
                if ($this->isP('(') || $this->isP('<')) {
                    $fn = $this->functionRest($key, $t[2], $async, $gen);
                    if ($fn === null) {
                        $this->err('method body expected');
                    }
                    $fn['method'] = true;
                    $value = $fn;
                    if ($accessor !== null) {
                        $props[] = ['kind' => $accessor, 'key' => $key, 'computed' => $computed, 'value' => $value];
                        if (!$this->eatP(',')) {
                            break;
                        }
                        continue;
                    }
                } elseif ($this->eatP(':')) {
                    $value = $this->assignment();
                } else {
                    if ($key === null || $t[0] !== 'id' || isset(self::RESERVED[$key]) && !in_array($key, ['this'], true) || $key === 'this') {
                        $this->err("':' expected", $this->t[$this->i]);
                    }
                    $value = $this->n('Ident', $t[2], ['name' => $key]);
                    // `{ a = 1 }` は分割代入のパターンとしてだけ意味を持つ
                    if ($this->eatP('=')) {
                        $value = $this->n('Assign', $t[2], ['target' => $value, 'operator' => null, 'value' => $this->assignment()]);
                    }
                }
                $props[] = ['kind' => 'prop', 'key' => $key, 'computed' => $computed, 'value' => $value];
            }
            if (!$this->eatP(',')) {
                break;
            }
        }
        $this->expectP('}');
        $this->noIn = $noIn;
        return $this->n('Object', $line, ['props' => $props]);
    }

    private static function numKey(float $f): string
    {
        return $f == floor($f) && abs($f) < 1e15 ? (string)(int)$f : (string)$f;
    }
}
