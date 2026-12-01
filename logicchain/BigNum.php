<?php
/**
 * 桁数に上限のない 10 進数の計算(BigInt と、DB ドライバの Decimal で使う)。値は "-123.45" のような文字列。
 * BCMath があれば使い、無ければ純粋な PHP で計算する(結果は同じ)。
 */
declare(strict_types=1);

namespace LogicPHP\LogicChain;

final class BigNum
{
    private static ?bool $bc = null;

    private static function bc(): bool
    {
        return self::$bc ??= function_exists('bcadd');
    }

    /** 文字列を正しい 10 進数の形にそろえる(先頭の 0・末尾の小数の 0 を落とす)。 */
    public static function norm(string $s): string
    {
        $s = trim($s);
        if (preg_match('/^([+-]?)(\d+)(?:\.(\d+))?[eE]([+-]?\d+)$/', $s, $m)) {
            // 指数表記を展開する
            $digits = $m[2] . ($m[3] ?? '');
            $point = strlen($m[2]) + (int)$m[4];
            if ($point <= 0) {
                $s = $m[1] . '0.' . str_repeat('0', -$point) . $digits;
            } elseif ($point >= strlen($digits)) {
                $s = $m[1] . $digits . str_repeat('0', $point - strlen($digits));
            } else {
                $s = $m[1] . substr($digits, 0, $point) . '.' . substr($digits, $point);
            }
        }
        if (!preg_match('/^([+-]?)(\d*)(?:\.(\d*))?$/', $s, $m) || ($m[2] === '' && ($m[3] ?? '') === '')) {
            throw new \InvalidArgumentException("not a number: '{$s}'");
        }
        $int = ltrim($m[2], '0');
        $frac = rtrim($m[3] ?? '', '0');
        $out = ($int === '' ? '0' : $int) . ($frac === '' ? '' : '.' . $frac);
        return ($m[1] === '-' && $out !== '0') ? '-' . $out : $out;
    }

    private static function scaleOf(string $s): int
    {
        $p = strpos($s, '.');
        return $p === false ? 0 : strlen($s) - $p - 1;
    }

    /** "12.3", scale 3 → 整数 "12300"(符号つき) */
    private static function toInt(string $s, int $scale): string
    {
        $neg = $s[0] === '-';
        $s = ltrim($s, '-');
        [$i, $f] = array_pad(explode('.', $s, 2), 2, '');
        $digits = ltrim($i . str_pad($f, $scale, '0'), '0');
        return $digits === '' ? '0' : ($neg ? '-' : '') . $digits;
    }

    /** 整数 "12300"、scale 3 → "12.3" */
    private static function fromInt(string $n, int $scale): string
    {
        $neg = $n[0] === '-';
        $n = ltrim($n, '-');
        if ($scale > 0) {
            $n = str_pad($n, $scale + 1, '0', STR_PAD_LEFT);
            $n = substr($n, 0, -$scale) . '.' . substr($n, -$scale);
        }
        return self::norm(($neg ? '-' : '') . $n);
    }

    public static function add(string $a, string $b): string
    {
        $a = self::norm($a);
        $b = self::norm($b);
        $sc = max(self::scaleOf($a), self::scaleOf($b));
        if (self::bc()) {
            return self::norm(bcadd($a, $b, $sc));
        }
        return self::fromInt(self::iadd(self::toInt($a, $sc), self::toInt($b, $sc)), $sc);
    }

    public static function sub(string $a, string $b): string
    {
        return self::add($a, self::neg(self::norm($b)));
    }

    public static function mul(string $a, string $b): string
    {
        $a = self::norm($a);
        $b = self::norm($b);
        $sa = self::scaleOf($a);
        $sb = self::scaleOf($b);
        if (self::bc()) {
            return self::norm(bcmul($a, $b, $sa + $sb));
        }
        return self::fromInt(self::imul(self::toInt($a, $sa), self::toInt($b, $sb)), $sa + $sb);
    }

    /** 割り算。小数 $scale 桁で切り捨て。 */
    public static function div(string $a, string $b, int $scale): string
    {
        $a = self::norm($a);
        $b = self::norm($b);
        if ($b === '0') {
            throw new \InvalidArgumentException('division by zero');
        }
        if (self::bc()) {
            return self::norm(bcdiv($a, $b, $scale));
        }
        $sc = max(self::scaleOf($a), self::scaleOf($b));
        $x = self::toInt($a, $sc + $scale);
        $y = self::toInt($b, $sc);
        return self::fromInt(self::idiv($x, $y)[0], $scale);
    }

    public static function cmp(string $a, string $b): int
    {
        $a = self::norm($a);
        $b = self::norm($b);
        $sc = max(self::scaleOf($a), self::scaleOf($b));
        if (self::bc()) {
            return bccomp($a, $b, $sc);
        }
        return self::icmp(self::toInt($a, $sc), self::toInt($b, $sc));
    }

    public static function neg(string $a): string
    {
        return $a === '0' ? '0' : ($a[0] === '-' ? substr($a, 1) : '-' . $a);
    }

    // ------------------------------------------------------------------ 整数(BigInt でも使う)

    /** 整数の文字列("123"・"0xff"・"0b101"・"0o17"・前後の空白・符号つき)を 10 進の文字列にする。読めなければ null。 */
    public static function parseInt(string $s): ?string
    {
        $s = trim($s, " \t\n\r\v\f");
        if ($s === '') {
            return '0';
        }
        if (preg_match('/^([+-]?)(\d+)$/', $s, $m)) {
            $d = ltrim($m[2], '0');
            return $d === '' ? '0' : ($m[1] === '-' ? '-' : '') . $d;
        }
        if (!preg_match('/^0([xXbBoO])([0-9a-fA-F]+)$/', $s, $m)) {
            return null;
        }
        $base = ['x' => 16, 'b' => 2, 'o' => 8][strtolower($m[1])];
        $out = '0';
        foreach (str_split(strtolower($m[2])) as $c) {
            $d = (int)base_convert($c, 16, 10);
            if ($d >= $base) {
                return null;
            }
            $out = self::iadd(self::imul($out, (string)$base), (string)$d);
        }
        return $out;
    }

    /** 10 進の整数の文字列を、基数 radix(2〜36)の文字列にする。 */
    public static function toRadix(string $v, int $radix): string
    {
        if ($radix === 10) {
            return $v;
        }
        $neg = $v[0] === '-';
        $u = ltrim($v, '-');
        if ($u === '0') {
            return '0';
        }
        $out = '';
        while ($u !== '0') {
            [$u, $r] = self::idiv($u, (string)$radix);
            $out = base_convert($r, 10, 36) . $out;
        }
        return ($neg ? '-' : '') . $out;
    }

    /** 累乗(指数は 0 以上の整数) */
    public static function ipow(string $a, string $e): string
    {
        if ($e[0] === '-') {
            throw new \InvalidArgumentException('Exponent must be non-negative');
        }
        if (strlen($e) > 7) {
            throw new \InvalidArgumentException('Maximum BigInt size exceeded');
        }
        $n = (int)$e;
        $result = '1';
        $base = $a;
        while ($n > 0) {
            if ($n & 1) {
                $result = self::imul($result, $base);
            }
            $n >>= 1;
            if ($n > 0) {
                $base = self::imul($base, $base);
            }
            if (strlen($result) > 1000000 || strlen($base) > 1000000) {
                throw new \InvalidArgumentException('Maximum BigInt size exceeded');
            }
        }
        return $result;
    }

    public static function icmp(string $a, string $b): int
    {
        $na = $a[0] === '-';
        $nb = $b[0] === '-';
        if ($na !== $nb) {
            return $na ? -1 : 1;
        }
        $c = self::ucmp(ltrim($a, '-'), ltrim($b, '-'));
        return $na ? -$c : $c;
    }

    public static function iadd(string $a, string $b): string
    {
        if (self::bc()) {
            return bcadd($a, $b, 0);
        }
        $na = $a[0] === '-';
        $nb = $b[0] === '-';
        $ua = ltrim($a, '-');
        $ub = ltrim($b, '-');
        if ($na === $nb) {
            return self::sign(self::uadd($ua, $ub), $na);
        }
        $c = self::ucmp($ua, $ub);
        if ($c === 0) {
            return '0';
        }
        return $c > 0 ? self::sign(self::usub($ua, $ub), $na) : self::sign(self::usub($ub, $ua), $nb);
    }

    public static function isub(string $a, string $b): string
    {
        return self::iadd($a, self::neg($b));
    }

    public static function imul(string $a, string $b): string
    {
        if (self::bc()) {
            return bcmul($a, $b, 0);
        }
        $neg = ($a[0] === '-') !== ($b[0] === '-');
        return self::sign(self::umul(ltrim($a, '-'), ltrim($b, '-')), $neg);
    }

    /** 0 に向かって切り捨てる割り算と余り(BigInt と同じ) @return array{0:string,1:string} */
    public static function idiv(string $a, string $b): array
    {
        if (ltrim($b, '-') === '0') {
            throw new \InvalidArgumentException('division by zero');
        }
        if (self::bc()) {
            return [bcdiv($a, $b, 0), bcmod($a, $b, 0)];
        }
        $na = $a[0] === '-';
        $nb = $b[0] === '-';
        [$q, $r] = self::udivmod(ltrim($a, '-'), ltrim($b, '-'));
        return [self::sign($q, $na !== $nb), self::sign($r, $na)];
    }

    private static function sign(string $u, bool $neg): string
    {
        $u = ltrim($u, '0');
        if ($u === '') {
            return '0';
        }
        return $neg ? '-' . $u : $u;
    }

    private static function ucmp(string $a, string $b): int
    {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');
        if (strlen($a) !== strlen($b)) {
            return strlen($a) <=> strlen($b);
        }
        return $a <=> $b;
    }

    private static function uadd(string $a, string $b): string
    {
        $out = '';
        $carry = 0;
        $i = strlen($a);
        $j = strlen($b);
        while ($i > 0 || $j > 0 || $carry) {
            $x = $i >= 9 ? (int)substr($a, $i - 9, 9) : ($i > 0 ? (int)substr($a, 0, $i) : 0);
            $y = $j >= 9 ? (int)substr($b, $j - 9, 9) : ($j > 0 ? (int)substr($b, 0, $j) : 0);
            $s = $x + $y + $carry;
            $carry = intdiv($s, 1000000000);
            $out = str_pad((string)($s % 1000000000), 9, '0', STR_PAD_LEFT) . $out;
            $i -= 9;
            $j -= 9;
        }
        $out = ltrim($out, '0');
        return $out === '' ? '0' : $out;
    }

    /** a >= b */
    private static function usub(string $a, string $b): string
    {
        $out = '';
        $borrow = 0;
        $i = strlen($a);
        $j = strlen($b);
        while ($i > 0) {
            $x = $i >= 9 ? (int)substr($a, $i - 9, 9) : (int)substr($a, 0, $i);
            $y = $j >= 9 ? (int)substr($b, $j - 9, 9) : ($j > 0 ? (int)substr($b, 0, $j) : 0);
            $d = $x - $y - $borrow;
            $borrow = $d < 0 ? 1 : 0;
            if ($d < 0) {
                $d += 1000000000;
            }
            $out = str_pad((string)$d, 9, '0', STR_PAD_LEFT) . $out;
            $i -= 9;
            $j -= 9;
        }
        $out = ltrim($out, '0');
        return $out === '' ? '0' : $out;
    }

    private static function umul(string $a, string $b): string
    {
        // 4 桁ずつに分けて掛ける(途中の値が int に収まるように)
        $ca = array_map('intval', str_split(str_pad($a, (int)(ceil(strlen($a) / 4) * 4), '0', STR_PAD_LEFT), 4));
        $cb = array_map('intval', str_split(str_pad($b, (int)(ceil(strlen($b) / 4) * 4), '0', STR_PAD_LEFT), 4));
        $ca = array_reverse($ca);
        $cb = array_reverse($cb);
        $res = array_fill(0, count($ca) + count($cb), 0);
        foreach ($ca as $i => $x) {
            if ($x === 0) {
                continue;
            }
            $carry = 0;
            foreach ($cb as $j => $y) {
                $t = $res[$i + $j] + $x * $y + $carry;
                $res[$i + $j] = $t % 10000;
                $carry = intdiv($t, 10000);
            }
            $k = $i + count($cb);
            while ($carry) {
                $t = $res[$k] + $carry;
                $res[$k] = $t % 10000;
                $carry = intdiv($t, 10000);
                $k++;
            }
        }
        $out = '';
        foreach (array_reverse($res) as $c) {
            $out .= str_pad((string)$c, 4, '0', STR_PAD_LEFT);
        }
        $out = ltrim($out, '0');
        return $out === '' ? '0' : $out;
    }

    /** @return array{0:string,1:string} */
    private static function udivmod(string $a, string $b): array
    {
        $b = ltrim($b, '0');
        if (strlen($b) <= 15) {
            // 割る数が小さいときは 1 桁ずつ
            $d = (int)$b;
            $q = '';
            $r = 0;
            if (strlen($b) <= 9) {
                for ($i = 0, $n = strlen($a); $i < $n; $i++) {
                    $r = $r * 10 + (int)$a[$i];
                    $q .= (string)intdiv($r, $d);
                    $r %= $d;
                }
                $q = ltrim($q, '0');
                return [$q === '' ? '0' : $q, (string)$r];
            }
        }
        $q = '';
        $r = '0';
        for ($i = 0, $n = strlen($a); $i < $n; $i++) {
            $r = ltrim($r . $a[$i], '0');
            if ($r === '') {
                $r = '0';
            }
            $digit = 0;
            while (self::ucmp($r, $b) >= 0) {
                $r = self::usub($r, $b);
                $digit++;
            }
            $q .= (string)$digit;
        }
        $q = ltrim($q, '0');
        return [$q === '' ? '0' : $q, $r];
    }
}
