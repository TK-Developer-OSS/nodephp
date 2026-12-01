<?php
declare(strict_types=1);

namespace NodePHP;

/** 構文エラー(ファイル名と行番号つき)。 */
final class SyntaxError extends \Exception
{
    public function __construct(string $msg, public readonly string $srcFile, public readonly int $srcLine)
    {
        parent::__construct("{$srcFile}:{$srcLine}: {$msg}");
    }
}

/**
 * TypeScript サブセットの字句解析器。
 *
 * トークンは [種類, 値, 行, 直前に改行があったか] の配列。
 * 種類: id(識別子・キーワード) num str tpl(テンプレート) re(正規表現) p(記号) eof
 * テンプレートの値は [quasis(文字列の列), exprs(トークン列の列)]。
 */
final class Lexer
{
    public const MAX_SOURCE = 1048576;
    public const MAX_TOKENS = 300000;
    public const MAX_TEMPLATE_DEPTH = 32;

    private const PUNCT3 = ['>>>=' => 1, '...' => 1, '===' => 1, '!==' => 1, '**=' => 1, '<<=' => 1, '>>=' => 1, '>>>' => 1, '&&=' => 1, '||=' => 1, '??=' => 1];
    private const PUNCT2 = ['=>' => 1, '==' => 1, '!=' => 1, '<=' => 1, '>=' => 1, '&&' => 1, '||' => 1, '??' => 1, '?.' => 1, '++' => 1, '--' => 1, '+=' => 1, '-=' => 1, '*=' => 1, '/=' => 1, '%=' => 1, '&=' => 1, '|=' => 1, '^=' => 1, '<<' => 1, '>>' => 1, '**' => 1];
    private const PUNCT1 = '{}()[];,<>+-*/%&|^!~?:=.@';
    /** これらのキーワードの直後の `/` は正規表現の始まり。 */
    private const RE_AFTER = ['return' => 1, 'typeof' => 1, 'instanceof' => 1, 'in' => 1, 'of' => 1, 'new' => 1, 'delete' => 1, 'void' => 1, 'throw' => 1, 'case' => 1, 'do' => 1, 'else' => 1, 'await' => 1, 'yield' => 1];

    private string $s;
    private int $p = 0;
    private int $len;
    private int $line = 1;
    private int $count = 0;
    private int $tplDepth = 0;

    public function __construct(string $src, private string $file = '<src>')
    {
        if (strlen($src) > self::MAX_SOURCE) {
            throw new SyntaxError('source too large', $file, 1);
        }
        if (str_starts_with($src, "\xEF\xBB\xBF")) {
            $src = substr($src, 3);
        }
        $this->s = str_replace(["\r\n", "\r"], "\n", $src);
        $this->len = strlen($this->s);
    }

    /** @return list<array{0:string,1:mixed,2:int,3:bool}> */
    public function tokenize(): array
    {
        return $this->run(false);
    }

    private function err(string $msg): never
    {
        throw new SyntaxError($msg, $this->file, $this->line);
    }

    private function run(bool $inTpl): array
    {
        $s = $this->s;
        $len = $this->len;
        $out = [];
        $brace = 0;
        $prev = null;
        for (;;) {
            // 空白とコメント
            $nl = false;
            while ($this->p < $len) {
                $c = $s[$this->p];
                if ($c === "\n") {
                    $this->line++;
                    $nl = true;
                    $this->p++;
                } elseif ($c === ' ' || $c === "\t" || $c === "\f" || $c === "\v") {
                    $this->p++;
                } elseif ($c === '/' && ($s[$this->p + 1] ?? '') === '/') {
                    $e = strpos($s, "\n", $this->p);
                    $this->p = $e === false ? $len : $e;
                } elseif ($c === '/' && ($s[$this->p + 1] ?? '') === '*') {
                    $e = strpos($s, '*/', $this->p + 2);
                    if ($e === false) {
                        $this->err('unterminated comment');
                    }
                    $n = substr_count($s, "\n", $this->p, $e - $this->p);
                    if ($n > 0) {
                        $this->line += $n;
                        $nl = true;
                    }
                    $this->p = $e + 2;
                } elseif ($c === "\xC2" && ($s[$this->p + 1] ?? '') === "\xA0") {
                    $this->p += 2;
                } elseif ($c === "\xE3" && substr($s, $this->p, 3) === "\xE3\x80\x80") {
                    $this->p += 3; // 全角空白
                } else {
                    break;
                }
            }
            if (++$this->count > self::MAX_TOKENS) {
                $this->err('too many tokens');
            }
            $line = $this->line;
            if ($this->p >= $len) {
                if ($inTpl) {
                    $this->err('unterminated template literal');
                }
                $out[] = ['eof', null, $line, $nl];
                return $out;
            }
            $c = $s[$this->p];

            // 識別子・キーワード
            if (($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z') || $c === '_' || $c === '$' || $c >= "\x80" || $c === '#') {
                if (!preg_match('/\G#?[A-Za-z_$\x80-\xff][A-Za-z0-9_$\x80-\xff]*/', $s, $m, 0, $this->p)) {
                    $this->err("unexpected character '{$c}'");
                }
                $this->p += strlen($m[0]);
                $out[] = $prev = ['id', $m[0], $line, $nl];
                continue;
            }
            // 数値
            if (($c >= '0' && $c <= '9') || ($c === '.' && ($n1 = $s[$this->p + 1] ?? '') >= '0' && $n1 <= '9')) {
                $out[] = $prev = ['num', $this->number(), $line, $nl];
                continue;
            }
            // 文字列
            if ($c === '"' || $c === "'") {
                $this->p++;
                $out[] = $prev = ['str', $this->string($c), $line, $nl];
                continue;
            }
            // テンプレートリテラル
            if ($c === '`') {
                $this->p++;
                $out[] = $prev = ['tpl', $this->template(), $line, $nl];
                continue;
            }
            // 正規表現か割り算か
            if ($c === '/' && $this->regexAllowed($prev)) {
                $out[] = $prev = ['re', $this->regex(), $line, $nl];
                continue;
            }
            // 記号
            $four = substr($s, $this->p, 4);
            if ($four === '>>>=') {
                $v = $four;
            } elseif (isset(self::PUNCT3[$v = substr($four, 0, 3)])) {
            } elseif (isset(self::PUNCT2[$v = substr($four, 0, 2)])) {
                // `a ?.5 : b` は `?` と `.5`
                if ($v === '?.' && ($d = $four[2] ?? '') >= '0' && $d <= '9') {
                    $v = '?';
                }
            } elseif (strpos(self::PUNCT1, $c) !== false) {
                $v = $c;
            } else {
                $this->err("unexpected character '{$c}'");
            }
            if ($v === '{') {
                $brace++;
            } elseif ($v === '}') {
                if ($inTpl && $brace === 0) {
                    $this->p++;
                    $out[] = ['eof', null, $line, $nl];
                    return $out;
                }
                $brace--;
            }
            $this->p += strlen($v);
            $out[] = $prev = ['p', $v, $line, $nl];
        }
    }

    private function regexAllowed(?array $prev): bool
    {
        if ($prev === null) {
            return true;
        }
        switch ($prev[0]) {
            case 'num': case 'str': case 'tpl': case 're':
                return false;
            case 'id':
                return isset(self::RE_AFTER[$prev[1]]);
            default:
                $v = $prev[1];
                return !($v === ')' || $v === ']' || $v === '}' || $v === '++' || $v === '--');
        }
    }

    private function number(): int|float|\LogicPHP\LogicChain\JsBigInt
    {
        $s = $this->s;
        if (!preg_match('/\G(?:0[xX][0-9a-fA-F_]+|0[bB][01_]+|0[oO][0-7_]+|(?:\d[\d_]*(?:\.[\d_]*)?|\.\d[\d_]*)(?:[eE][+-]?\d+)?)/', $s, $m, 0, $this->p)) {
            $this->err('invalid number');
        }
        $this->p += strlen($m[0]);
        $nx = $s[$this->p] ?? '';
        if ($nx === 'n') {
            // BigInt のリテラル(123n・0xffn)。小数・指数は不可
            $t = str_replace('_', '', $m[0]);
            if (preg_match('/[.eE]/', $t) && !preg_match('/^0[xX]/', $t)) {
                $this->err('invalid BigInt literal');
            }
            $this->p++;
            return new \LogicPHP\LogicChain\JsBigInt(\LogicPHP\LogicChain\BigNum::parseInt($t));
        }
        if (($nx >= 'a' && $nx <= 'z') || ($nx >= 'A' && $nx <= 'Z') || $nx === '_' || $nx === '$') {
            $this->err('invalid number');
        }
        $t = str_replace('_', '', $m[0]);
        $pre = strtolower(substr($t, 0, 2));
        if ($pre === '0x') {
            return hexdec(substr($t, 2));
        }
        if ($pre === '0b') {
            return bindec(substr($t, 2));
        }
        if ($pre === '0o') {
            return octdec(substr($t, 2));
        }
        if (ctype_digit($t) && strlen($t) <= 15) {
            return (int)$t;
        }
        return (float)$t;
    }

    private function string(string $q): string
    {
        $s = $this->s;
        $buf = '';
        for (;;) {
            $n = strcspn($s, $q . "\\\n", $this->p);
            $buf .= substr($s, $this->p, $n);
            $this->p += $n;
            if ($this->p >= $this->len || $s[$this->p] === "\n") {
                $this->err('unterminated string');
            }
            if ($s[$this->p] === $q) {
                $this->p++;
                return $buf;
            }
            $buf .= $this->escape();
        }
    }

    /** @return array{0:list<string>,1:list<array>} */
    private function template(): array
    {
        if (++$this->tplDepth > self::MAX_TEMPLATE_DEPTH) {
            $this->err('template literals nested too deeply');
        }
        $s = $this->s;
        $quasis = [];
        $exprs = [];
        $buf = '';
        for (;;) {
            $n = strcspn($s, '`$\\', $this->p);
            if ($n > 0) {
                $chunk = substr($s, $this->p, $n);
                $this->line += substr_count($chunk, "\n");
                $buf .= $chunk;
                $this->p += $n;
            }
            if ($this->p >= $this->len) {
                $this->err('unterminated template literal');
            }
            $c = $s[$this->p];
            if ($c === '`') {
                $this->p++;
                $quasis[] = $buf;
                $this->tplDepth--;
                return [$quasis, $exprs];
            }
            if ($c === '\\') {
                $buf .= $this->escape();
            } elseif (($s[$this->p + 1] ?? '') === '{') {
                $this->p += 2;
                $quasis[] = $buf;
                $buf = '';
                $exprs[] = $this->run(true);
            } else {
                $buf .= '$';
                $this->p++;
            }
        }
    }

    /** バックスラッシュの位置から 1 つのエスケープを読む。 */
    private function escape(): string
    {
        $s = $this->s;
        $c = $s[$this->p + 1] ?? '';
        $this->p += 2;
        switch ($c) {
            case 'n': return "\n";
            case 't': return "\t";
            case 'r': return "\r";
            case 'b': return "\x08";
            case 'f': return "\f";
            case 'v': return "\v";
            case '0': return "\0";
            case "\n": $this->line++; return '';
            case 'x':
                if (!preg_match('/\G[0-9a-fA-F]{2}/', $s, $m, 0, $this->p)) {
                    $this->err('invalid \\x escape');
                }
                $this->p += 2;
                return mb_chr(hexdec($m[0]), 'UTF-8');
            case 'u':
                $cp = $this->unicodeEscape();
                // サロゲートペアを 1 文字にまとめる
                if ($cp >= 0xD800 && $cp <= 0xDBFF && substr($s, $this->p, 2) === '\\u') {
                    $save = $this->p;
                    $this->p += 2;
                    $lo = $this->unicodeEscape();
                    if ($lo >= 0xDC00 && $lo <= 0xDFFF) {
                        $cp = 0x10000 + (($cp - 0xD800) << 10) + ($lo - 0xDC00);
                    } else {
                        $this->p = $save;
                    }
                }
                $ch = mb_chr($cp, 'UTF-8');
                return $ch === false ? "\u{FFFD}" : $ch;
            case '':
                $this->err('unterminated string');
            default:
                if ($c >= "\x80") { // マルチバイト文字はそのまま
                    $this->p--;
                    return '';
                }
                return $c;
        }
    }

    private function unicodeEscape(): int
    {
        $s = $this->s;
        if (preg_match('/\G(?:\{([0-9a-fA-F]{1,6})\}|([0-9a-fA-F]{4}))/', $s, $m, 0, $this->p)) {
            $this->p += strlen($m[0]);
            return hexdec($m[1] !== '' ? $m[1] : $m[2]);
        }
        $this->err('invalid \\u escape');
    }

    /** @return array{0:string,1:string} [pattern, flags] */
    private function regex(): array
    {
        $s = $this->s;
        $i = $this->p + 1;
        $inClass = false;
        for (;; $i++) {
            $c = $s[$i] ?? "\n";
            if ($c === "\n") {
                $this->err('unterminated regular expression');
            }
            if ($c === '\\') {
                $i++;
            } elseif ($c === '[') {
                $inClass = true;
            } elseif ($c === ']') {
                $inClass = false;
            } elseif ($c === '/' && !$inClass) {
                break;
            }
        }
        $pattern = substr($s, $this->p + 1, $i - $this->p - 1);
        preg_match('/\G[a-z]*/', $s, $m, 0, $i + 1);
        $this->p = $i + 1 + strlen($m[0]);
        return [$pattern, $m[0]];
    }
}
