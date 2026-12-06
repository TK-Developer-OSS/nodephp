<?php
/**
 * DB ドライバの PHP 側の窓口(nodephp:db/native)。NodePHP に組み込みの TS(lib/db.ts)からだけ読み込める。
 * TS の値を受け取って Client に渡し、結果を TS の値にして返す。
 */
declare(strict_types=1);

namespace NodePHP\Db;

use LogicPHP\LogicChain\BigNum;
use LogicPHP\LogicChain\JsArray;
use LogicPHP\LogicChain\JsBigInt;
use LogicPHP\LogicChain\JsClass;
use LogicPHP\LogicChain\JsObject;
use LogicPHP\LogicChain\Rt;
use LogicPHP\LogicChain\TemplateStringsNode;
use LogicPHP\LogicChain\Undef;
use NodePHP\Bridge;

final class Native
{
    /** @var array<int,Client> */
    private static array $clients = [];
    /** @var array<string,\PDO> 同じ接続先は 1 つの接続を使い回す */
    private static array $pdos = [];
    private const JOIN_SEPARATORS = [',', ', ', ' AND ', ' OR ', ' ', '; '];

    /** スキーマのファイル(既定はアプリの最上位の schema.nodephp) */
    public static ?string $schemaFile = null;

    public static function reset(): void
    {
        self::$clients = [];
        self::$pdos = [];
    }

    /** @return array<string,mixed> */
    public static function exports(): array
    {
        return [
            'open' => Bridge::fn('open', static fn(array $a) => self::guard(static fn() => self::open($a))),
            'models' => Bridge::fn('models', static fn(array $a) => new JsArray(array_keys(self::client($a)->schema->models))),
            'run' => Bridge::fn('run', static fn(array $a) => self::guard(static function () use ($a) {
                $c = self::client($a);
                $model = Rt::arg($a, 1);
                $action = Rt::arg($a, 2);
                if (!is_string($model) || !is_string($action)) {
                    throw DbError::validation('run: bad arguments');
                }
                $raw = Rt::arg($a, 3);
                // keep は普通のクロージャで渡す。self::keep(...) で渡すと、変換中の throw(NaN など)で PHP 8.3.6 が落ちた(2026-12-06)
                $args = $raw === Undef::U || $raw === null ? [] : self::values(Bridge::to($raw, 0, static fn($v) => self::keep($v)));
                if ($args instanceof EmptyObject) {
                    $args = [];
                }
                if (!is_array($args) || ($args !== [] && array_is_list($args))) {
                    throw DbError::validation("{$model}.{$action}: the argument must be an object");
                }
                return self::out($c->run($model, $action, $args));
            })),
            'raw' => Bridge::fn('raw', static fn(array $a) => self::guard(static function () use ($a) {
                $c = self::client($a);
                $params = [];
                $sql = self::flatten($c, Rt::arg($a, 2), $params, 0);
                return self::out($c->raw($sql, $params, Rt::arg($a, 1) === true));
            })),
            'tx' => Bridge::fn('tx', static fn(array $a) => self::guard(static function () use ($a) {
                $c = self::client($a);
                match (Rt::arg($a, 1)) {
                    'begin' => $c->begin(),
                    'commit' => $c->commit(),
                    'rollback' => $c->rollback(),
                    default => throw DbError::validation('tx: begin / commit / rollback'),
                };
                return Undef::U;
            })),
            'join' => Bridge::fn('join', static function (array $a) {
                $values = Rt::arg($a, 0);
                $sep = Rt::arg($a, 1);
                $sep = $sep === Undef::U ? ',' : $sep;
                if (!$values instanceof JsArray) {
                    throw Rt::err('TypeError', 'Prisma.join: an array is expected');
                }
                if (!is_string($sep) || !in_array($sep, self::JOIN_SEPARATORS, true)) {
                    throw Rt::err('TypeError', 'Prisma.join: the separator must be one of ' . implode(' | ', array_map(static fn($s) => json_encode($s), self::JOIN_SEPARATORS)));
                }
                $o = new JsObject();
                $o->in = new RawJoin($values->a, $sep);
                $o->frozen = true;
                return $o;
            }),
            'unsafe' => Bridge::fn('unsafe', static function (array $a): never {
                $name = Rt::toStr(Rt::arg($a, 0));
                throw self::jsError(new DbError(self::unsafeMessage($name), 'unsafe', 'NODEPHP_UNSAFE'));
            }),
            'unsupported' => Bridge::fn('unsupported', static function (array $a): never {
                throw Rt::err('Error', Rt::toStr(Rt::arg($a, 0)) . ' is not supported by the NodePHP DB driver yet');
            }),
            'decimal' => Bridge::fn('decimal', static function (array $a) {
                $op = Rt::arg($a, 0);
                $x = Rt::toStr(Rt::arg($a, 1));
                $y = Rt::arg($a, 2) === Undef::U ? '0' : Rt::toStr(Rt::arg($a, 2));
                try {
                    return match ($op) {
                        'norm' => BigNum::norm($x),
                        'add' => BigNum::add($x, $y),
                        'sub' => BigNum::sub($x, $y),
                        'mul' => BigNum::mul($x, $y),
                        'div' => BigNum::div($x, $y, 20),
                        'cmp' => BigNum::cmp($x, $y),
                        default => throw Rt::err('TypeError', 'decimal: unknown operation'),
                    };
                } catch (\InvalidArgumentException $e) {
                    throw Rt::err('Error', 'Decimal: ' . $e->getMessage());
                }
            }),
        ];
    }

    private static function unsafeMessage(string $name): string
    {
        $bar = str_repeat('=', 72);
        return "\n{$bar}\n"
            . "  !!! {$name} は使えません / {$name} is disabled in NodePHP !!!\n"
            . "{$bar}\n"
            . "  理由: 文字列をつないで作った SQL は、SQL インジェクションの穴になります。\n"
            . "        NodePHP の DB ドライバは、この口を意図して止めています。\n"
            . "  Reason: SQL built from strings is an SQL injection hole.\n"
            . "\n"
            . "  代わりに / Use instead:\n"
            . "    prisma.\$queryRaw`SELECT * FROM \"User\" WHERE id = \${id}`\n"
            . "    prisma.\$executeRaw`UPDATE \"User\" SET name = \${name} WHERE id = \${id}`\n"
            . "    値の並び / lists:  Prisma.join(ids)   条件の組み立て / fragments:  Prisma.sql`...`\n"
            . "{$bar}";
    }

    /** DbError などを TS の Error にする。 */
    private static function guard(\Closure $f): mixed
    {
        try {
            return $f();
        } catch (DbError $e) {
            throw self::jsError($e);
        } catch (SchemaError $e) {
            throw self::jsError(new DbError('Schema error: ' . $e->getMessage(), 'init', 'P1012'));
        } catch (\PDOException $e) {
            throw self::jsError(new DbError("Can't reach the database: " . $e->getMessage(), 'init', 'P1001'));
        }
    }

    private static function jsError(DbError $e): \LogicPHP\LogicChain\JsThrow
    {
        $t = Rt::err('Error', $e->getMessage());
        $o = $t->value;
        $o->p['kind'] = $e->kind;
        $o->p['code'] = $e->prismaCode;
        $o->p['meta'] = Bridge::from($e->meta ?: new \stdClass());
        return $t;
    }

    private static function client(array $a): Client
    {
        $h = Rt::arg($a, 0);
        if (!is_int($h) || !isset(self::$clients[$h])) {
            throw Rt::err('Error', 'the database client is closed or invalid');
        }
        return self::$clients[$h];
    }

    /**
     * open({ url?, schema? }, DecimalClass?) → 番号
     */
    private static function open(array $a): int
    {
        $opts = Bridge::objArg($a, 0, 'open');
        $base = Rt::$root;
        if (isset($opts['schema'])) {
            if (!is_array($opts['schema'])) {
                throw DbError::validation('schema must be an object');
            }
            $schema = Schema::fromArray($opts['schema']);
        } else {
            $file = self::$schemaFile ?? ($base . '/schema.nodephp');
            $base = dirname($file);
            $schema = Schema::parseFile($file);
        }
        $url = $opts['url'] ?? null;
        if ($url === null || $url === '') {
            $url = $schema->url;
            if ($url === null && $schema->urlEnv !== null) {
                $url = self::env($schema->urlEnv, $base);
                if ($url === null) {
                    throw new DbError("Environment variable not found: {$schema->urlEnv}.", 'init', 'P1012');
                }
            }
        }
        if (!is_string($url) || $url === '') {
            throw new DbError('No database url: pass { datasourceUrl } or set url in the schema datasource', 'init', 'P1012');
        }
        $key = $base . "\0" . $url;
        $pdo = self::$pdos[$key] ??= Client::connect($url, $base);
        $c = new Client($pdo, $schema);
        $dateClass = Rt::$classes['Date'];
        $c->makeDate = static function (float $ms) use ($dateClass): JsObject {
            $d = new JsObject($dateClass);
            $d->in = $ms;
            return $d;
        };
        $c->makeBigInt = static fn(string $s) => new JsBigInt($s);
        $dec = Rt::arg($a, 1);
        if ($dec !== Undef::U && $dec !== null) {
            $c->makeDecimal = static fn(string $s) => Rt::construct($dec, [$s]);
        }
        self::$clients[] = $c;
        return array_key_last(self::$clients);
    }

    /** 環境変数。無ければ base の .env を読む。 */
    private static function env(string $name, string $base): ?string
    {
        $v = getenv($name);
        if (is_string($v) && $v !== '') {
            return $v;
        }
        $file = $base . '/.env';
        if (is_file($file)) {
            foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                if (preg_match('/^\s*' . preg_quote($name, '/') . '\s*=\s*(.*)$/', $line, $m)) {
                    return trim(trim($m[1]), "\"'");
                }
            }
        }
        return null;
    }

    /** TS の値のうち、Date と Decimal はそのまま受け取る(あとで DateValue と文字列にする)。 */
    private static function keep(mixed $v): bool
    {
        if ($v instanceof JsObject && $v->c === null && $v->in === null && $v->p === []) {
            return true; // 空のオブジェクト {}(Json で [] と区別する)
        }
        if ($v instanceof JsBigInt) {
            return true;
        }
        return $v instanceof JsObject && $v->c instanceof JsClass && ($v->c === Rt::$classes['Date'] || $v->c->name === 'Decimal');
    }

    private static function values(mixed $v): mixed
    {
        if ($v instanceof JsBigInt) {
            return $v->v;
        }
        if ($v instanceof JsObject) {
            if ($v->c === null) {
                return new EmptyObject();
            }
            if ($v->c === Rt::$classes['Date']) {
                return new DateValue((float)$v->in);
            }
            return (string)($v->p['__decimal'] ?? '0');
        }
        if (is_array($v)) {
            foreach ($v as $k => $x) {
                $v[$k] = self::values($x);
            }
        }
        return $v;
    }

    /** 結果を TS の値にする。 */
    private static function out(mixed $v): mixed
    {
        if ($v instanceof JsonValue) {
            return Bridge::from($v->value);
        }
        if (is_array($v)) {
            if (array_is_list($v)) {
                return new JsArray(array_map([self::class, 'out'], $v));
            }
            $o = new JsObject();
            foreach ($v as $k => $x) {
                $o->p[$k] = self::out($x);
            }
            Rt::sortIntKeys($o);
            return $o;
        }
        if ($v instanceof \stdClass) {
            return Bridge::from($v);
        }
        return $v;
    }

    /**
     * Prisma.sql / $queryRaw の値を SQL とパラメーターにする。文字列の部分は本物のタグ付きテンプレートだけを受け付ける。
     * @param list<mixed> $params
     */
    private static function flatten(Client $c, mixed $sql, array &$params, int $depth): string
    {
        if ($depth > 32) {
            throw DbError::validation('raw SQL is nested too deeply');
        }
        if ($sql instanceof JsObject && $sql->in instanceof RawJoin) {
            $parts = [];
            foreach ($sql->in->values as $v) {
                $parts[] = self::piece($c, $v, $params, $depth);
            }
            return implode($sql->in->sep, $parts);
        }
        if (!$sql instanceof JsObject || !$sql->c instanceof JsClass || $sql->c->name !== 'Sql') {
            throw DbError::validation('raw SQL must be written as a tagged template: prisma.$queryRaw`...`');
        }
        $q = TemplateStringsNode::isSite($sql->p['strings'] ?? null);
        if ($q === null) {
            throw new DbError(self::unsafeMessage('SQL built from a non-template string'), 'unsafe', 'NODEPHP_UNSAFE');
        }
        $values = $sql->p['values'] ?? null;
        $values = $values instanceof JsArray ? $values->a : [];
        if (count($values) !== count($q) - 1) {
            throw DbError::validation('raw SQL: the number of values does not match');
        }
        $out = $q[0];
        foreach ($values as $i => $v) {
            $out .= self::piece($c, $v, $params, $depth) . $q[$i + 1];
        }
        return $out;
    }

    private static function piece(Client $c, mixed $v, array &$params, int $depth): string
    {
        if ($v instanceof JsObject && ($v->in instanceof RawJoin || ($v->c instanceof JsClass && $v->c->name === 'Sql'))) {
            return self::flatten($c, $v, $params, $depth + 1);
        }
        if ($v === Undef::U || $v === null) {
            $params[] = null;
        } elseif (is_bool($v)) {
            $params[] = $c->driver === 'pgsql' ? $v : (int)$v;
        } elseif (is_int($v) || is_string($v)) {
            $params[] = $v;
        } elseif ($v instanceof JsBigInt) {
            $params[] = strlen($v->v) <= 18 ? (int)$v->v : $v->v;
        } elseif (is_float($v)) {
            $params[] = is_finite($v) ? (floor($v) === $v && abs($v) < 2 ** 53 ? (int)$v : (string)$v) : throw DbError::validation('NaN cannot be bound');
        } elseif ($v instanceof JsObject && $v->c === Rt::$classes['Date']) {
            $ms = (float)$v->in;
            $params[] = $c->driver === 'sqlite' ? (int)$ms : gmdate('Y-m-d H:i:s', (int)floor($ms / 1000)) . sprintf('.%03d', (int)$ms % 1000);
        } elseif ($v instanceof JsObject && $v->c instanceof JsClass && $v->c->name === 'Decimal') {
            $params[] = (string)($v->p['__decimal'] ?? '0');
        } else {
            throw DbError::validation('raw SQL: only strings, numbers, booleans, null, Date and Decimal can be bound (use Prisma.join for lists)');
        }
        return '?';
    }
}

/** Prisma.join の中身(NodePHP が作ったものだけ) */
final class RawJoin
{
    /** @param list<mixed> $values */
    public function __construct(public array $values, public string $sep)
    {
    }
}
