<?php
/**
 * DB ドライバの本体(PDO のラッパー)。Prisma 互換の問い合わせ(findMany など)を検査して SQL に組み立て、PDO で実行する。
 *
 * - 表名・列名はスキーマにあるものだけ。名前は DB の書き方で囲む。
 * - 値はすべて型つきのプレースホルダーで渡す。LIKE の % と _ はエスケープする。
 * - 特定の DB に特化しない。DB ごとに違うのは、名前の囲み方・真偽値と日時の保存形式・自動採番の取り方だけ。
 */
declare(strict_types=1);

namespace NodePHP\Db;

use PDO;

/** TS に渡すエラー。kind: known(Prisma の P コードあり)/ validation(呼び方の誤り)/ unsafe(使えない口) */
final class DbError extends \RuntimeException
{
    public function __construct(string $message, public string $kind = 'known', public string $prismaCode = '', public array $meta = [])
    {
        parent::__construct($message);
    }

    public static function validation(string $message): self
    {
        return new self($message, 'validation');
    }

    public static function notFound(string $what): self
    {
        return new self("An operation failed because it depends on one or more records that were required but not found. {$what}", 'known', 'P2025', ['cause' => $what]);
    }
}

final class Client
{
    private const MAX_IN = 30000;

    public string $driver;
    private int $txDepth = 0;
    private int $alias = 0;
    /** @var \Closure(string):mixed|null Decimal の値を TS の Decimal にする */
    public ?\Closure $makeDecimal = null;
    /** @var \Closure(float):mixed TS の Date を作る */
    public \Closure $makeDate;
    /** @var \Closure(string):mixed|null BigInt の値を TS の BigInt にする */
    public ?\Closure $makeBigInt = null;

    public function __construct(public PDO $pdo, public Schema $schema)
    {
        $this->driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($this->driver === 'sqlite') {
            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec('PRAGMA busy_timeout = 5000');
        }
        $this->makeDate = static fn(float $ms) => $ms;
    }

    // ------------------------------------------------------------------ 接続

    /**
     * Prisma の接続 URL を PDO の DSN にして接続する。
     *   file:./dev.sqlite(相対は $base が基準。ファイルが無ければ動かない)
     *   mysql://user:pass@host:3306/db?socket=/path
     *   postgresql://user:pass@host:5432/db?schema=public
     */
    public static function connect(string $url, string $base): PDO
    {
        $opts = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ];
        if (str_starts_with($url, 'file:')) {
            $path = substr($url, 5);
            $path = explode('?', $path, 2)[0];
            if ($path === '') {
                throw DbError::validation('datasource url: the sqlite file is empty');
            }
            if ($path[0] !== '/') {
                $path = rtrim($base, '/') . '/' . $path;
            }
            $real = realpath($path);
            if ($real === false || !is_file($real)) {
                throw new DbError("Error opening the database: the sqlite file does not exist: {$path} (the driver does not create it; create it with `php nodephp/bin/db.php push --schema <file> --create`)", 'known', 'P1003', ['database_file_path' => $path]);
            }
            return new PDO('sqlite:' . $real, null, null, $opts);
        }
        $u = parse_url($url);
        if ($u === false || !isset($u['scheme'])) {
            throw DbError::validation('datasource url is not valid');
        }
        parse_str($u['query'] ?? '', $q);
        $user = isset($u['user']) ? rawurldecode($u['user']) : null;
        $pass = isset($u['pass']) ? rawurldecode($u['pass']) : null;
        $db = ltrim(rawurldecode($u['path'] ?? ''), '/');
        $host = $u['host'] ?? 'localhost';
        switch ($u['scheme']) {
            case 'mysql':
            case 'mariadb':
                $dsn = isset($q['socket']) ? 'mysql:unix_socket=' . $q['socket'] : 'mysql:host=' . $host . ';port=' . ($u['port'] ?? 3306);
                $pdo = new PDO($dsn . ';dbname=' . $db . ';charset=utf8mb4', $user, $pass, $opts);
                $pdo->exec("SET time_zone = '+00:00'");
                return $pdo;
            case 'postgres':
            case 'postgresql':
                $pdo = new PDO('pgsql:host=' . $host . ';port=' . ($u['port'] ?? 5432) . ';dbname=' . $db, $user, $pass, $opts);
                $pdo->exec("SET TIME ZONE 'UTC'");
                if (isset($q['schema']) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string)$q['schema'])) {
                    $pdo->exec('SET search_path TO "' . $q['schema'] . '"');
                }
                return $pdo;
            default:
                throw DbError::validation("datasource url: the provider '{$u['scheme']}' is not supported (file:, mysql://, postgresql://)");
        }
    }

    // ------------------------------------------------------------------ 小さな道具

    public function q(string $name): string
    {
        return $this->driver === 'mysql' ? '`' . str_replace('`', '``', $name) . '`' : '"' . str_replace('"', '""', $name) . '"';
    }

    private function nextAlias(): string
    {
        return 't' . $this->alias++;
    }

    /** @param list<mixed> $params */
    public function exec(string $sql, array $params = []): \PDOStatement
    {
        try {
            $st = $this->pdo->prepare($sql);
            $i = 1;
            foreach ($params as $v) {
                $st->bindValue($i++, $v, match (true) {
                    $v === null => PDO::PARAM_NULL,
                    is_bool($v) => PDO::PARAM_BOOL,
                    is_int($v) => PDO::PARAM_INT,
                    default => PDO::PARAM_STR,
                });
            }
            $st->execute();
            return $st;
        } catch (\PDOException $e) {
            throw $this->mapError($e);
        }
    }

    private function mapError(\PDOException $e): DbError
    {
        $state = (string)($e->errorInfo[0] ?? $e->getCode());
        $code = (int)($e->errorInfo[1] ?? 0);
        $msg = (string)($e->errorInfo[2] ?? $e->getMessage());
        if ($state === '23505' || $code === 1062 || str_contains($msg, 'UNIQUE constraint failed')) {
            $target = [];
            if (preg_match('/UNIQUE constraint failed: (.+)$/', $msg, $m)) {
                foreach (explode(',', $m[1]) as $c) {
                    $target[] = trim(substr(trim($c), (int)strrpos(trim($c), '.') + 1));
                }
            }
            return new DbError('Unique constraint failed on the fields: (' . implode(',', $target) . ')', 'known', 'P2002', ['target' => $target]);
        }
        if ($state === '23503' || $code === 1451 || $code === 1452 || str_contains($msg, 'FOREIGN KEY constraint failed')) {
            return new DbError('Foreign key constraint failed', 'known', 'P2003', []);
        }
        if ($state === '23502' || $code === 1048 || str_contains($msg, 'NOT NULL constraint failed')) {
            return new DbError('Null constraint violation: ' . $msg, 'known', 'P2011', []);
        }
        return new DbError('Database error: ' . $msg, 'known', 'P2010', ['code' => $state]);
    }

    public function begin(): void
    {
        if ($this->txDepth === 0) {
            $this->pdo->beginTransaction();
        } else {
            $this->pdo->exec('SAVEPOINT nodephp_' . $this->txDepth);
        }
        $this->txDepth++;
    }

    public function commit(): void
    {
        if ($this->txDepth === 0) {
            return;
        }
        $this->txDepth--;
        if ($this->txDepth === 0) {
            $this->pdo->commit();
        } else {
            $this->pdo->exec('RELEASE SAVEPOINT nodephp_' . $this->txDepth);
        }
    }

    public function rollback(): void
    {
        if ($this->txDepth === 0) {
            return;
        }
        $this->txDepth--;
        if ($this->txDepth === 0) {
            $this->pdo->rollBack();
        } else {
            $this->pdo->exec('ROLLBACK TO SAVEPOINT nodephp_' . $this->txDepth);
        }
    }

    /** @template T @param callable():T $f @return T */
    private function atomic(callable $f): mixed
    {
        $this->begin();
        try {
            $r = $f();
            $this->commit();
            return $r;
        } catch (\Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    // ------------------------------------------------------------------ 値の変換

    /** TS から来た値を、項目の型に合わせて DB に入れる値にする。 */
    public function toDb(Model $m, Field $f, mixed $v): mixed
    {
        if ($v === null) {
            return null;
        }
        $where = "{$m->name}.{$f->name}";
        if ($f->kind === 'enum') {
            if (!is_string($v) || !in_array($v, $this->schema->enums[$f->type], true)) {
                throw DbError::validation("Invalid value for {$where}: expected one of " . implode(', ', $this->schema->enums[$f->type]));
            }
            return $v;
        }
        switch ($f->type) {
            case 'Int':
            case 'BigInt':
                if (is_float($v) && floor($v) === $v && abs($v) < 2 ** 53) {
                    $v = (int)$v;
                }
                if (is_string($v) && $f->type === 'BigInt' && preg_match('/^-?\d{1,19}$/', $v)) {
                    return $v;
                }
                if (!is_int($v)) {
                    throw DbError::validation("Invalid value for {$where}: expected an integer");
                }
                return $v;
            case 'Float':
                if (!is_int($v) && !is_float($v)) {
                    throw DbError::validation("Invalid value for {$where}: expected a number");
                }
                return is_int($v) ? $v : self::floatStr($v);
            case 'Decimal':
                if (is_int($v)) {
                    return (string)$v;
                }
                if (is_float($v)) {
                    return self::floatStr($v);
                }
                if (is_string($v) && preg_match('/^-?\d+(\.\d+)?$/', $v)) {
                    return $v;
                }
                throw DbError::validation("Invalid value for {$where}: expected a decimal number");
            case 'String':
                if (!is_string($v)) {
                    throw DbError::validation("Invalid value for {$where}: expected a string");
                }
                return $v;
            case 'Boolean':
                if (!is_bool($v)) {
                    throw DbError::validation("Invalid value for {$where}: expected a boolean");
                }
                return $this->driver === 'pgsql' ? $v : ($v ? 1 : 0);
            case 'DateTime':
                $ms = $this->dateMs($v);
                if ($ms === null) {
                    throw DbError::validation("Invalid value for {$where}: expected a Date or an ISO-8601 string");
                }
                return $this->dateStore($ms);
            case 'Json':
                return json_encode($v instanceof DateValue ? $v->ms : $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
            default:
                throw DbError::validation("{$where}: the type {$f->type} is not supported");
        }
    }

    private static function floatStr(float $v): string
    {
        $s = var_export($v, true);
        return str_contains($s, 'E') ? sprintf('%.17g', $v) : $s;
    }

    private function dateMs(mixed $v): ?float
    {
        if ($v instanceof DateValue) {
            return $v->ms;
        }
        if (is_string($v)) {
            $d = date_create($v, new \DateTimeZone('UTC'));
            return $d === false ? null : (float)$d->format('U') * 1000 + (float)$d->format('v');
        }
        return null;
    }

    /** 日時の保存形式(Prisma 互換): sqlite は 1970 年からのミリ秒、それ以外は UTC の 'Y-m-d H:i:s.v' */
    private function dateStore(float $ms): int|string
    {
        if ($this->driver === 'sqlite') {
            return (int)$ms;
        }
        $sec = (int)floor($ms / 1000);
        return gmdate('Y-m-d H:i:s', $sec) . sprintf('.%03d', (int)$ms - $sec * 1000);
    }

    /** DB の値を TS に返す値にする。 */
    public function fromDb(Field $f, mixed $v): mixed
    {
        if ($v === null) {
            return null;
        }
        if ($f->kind === 'enum') {
            return (string)$v;
        }
        switch ($f->type) {
            case 'Int':
                return (int)$v;
            case 'BigInt':
                $s = is_int($v) ? (string)$v : (is_float($v) ? sprintf('%.0f', $v) : (string)$v);
                return $this->makeBigInt !== null ? ($this->makeBigInt)($s) : (int)$s;
            case 'Float':
                return (float)$v;
            case 'Decimal':
                $s = is_float($v) ? self::floatStr($v) : (string)$v;
                return $this->makeDecimal !== null ? ($this->makeDecimal)($s) : $s;
            case 'Boolean':
                return (bool)$v;
            case 'DateTime':
                if (is_int($v) || is_float($v) || (is_string($v) && preg_match('/^-?\d+$/', $v))) {
                    return ($this->makeDate)((float)$v);
                }
                $d = date_create((string)$v, new \DateTimeZone('UTC'));
                return ($this->makeDate)($d === false ? NAN : (float)$d->format('U') * 1000 + (float)$d->format('v'));
            case 'Json':
                return new JsonValue(json_decode((string)$v, false, 512, JSON_BIGINT_AS_STRING));
            default:
                return is_string($v) ? $v : (string)$v;
        }
    }

    /** TS の空のオブジェクト {}(Json の値のために区別して受け取る)を、条件などの中では [] として扱う。 */
    private static function obj(mixed $v): mixed
    {
        return $v instanceof EmptyObject ? [] : $v;
    }

    // ------------------------------------------------------------------ where

    /**
     * @param list<mixed> $params
     */
    public function where(Model $m, string $a, mixed $where, array &$params): string
    {
        $where = self::obj($where);
        if ($where === null) {
            return '1=1';
        }
        if (!is_array($where) || ($where !== [] && array_is_list($where))) {
            throw DbError::validation("Argument `where` on {$m->name} must be an object");
        }
        $parts = [];
        foreach ($where as $key => $cond) {
            $key = (string)$key;
            if ($key === 'AND' || $key === 'OR' || $key === 'NOT') {
                $list = is_array($cond) && array_is_list($cond) ? $cond : [$cond];
                $sub = [];
                foreach ($list as $c) {
                    $sub[] = '(' . $this->where($m, $a, $c, $params) . ')';
                }
                if ($key === 'AND') {
                    $parts[] = $sub ? implode(' AND ', $sub) : '1=1';
                } elseif ($key === 'OR') {
                    $parts[] = $sub ? '(' . implode(' OR ', $sub) . ')' : '1=0';
                } else {
                    $parts[] = $sub ? 'NOT (' . implode(' AND ', $sub) . ')' : '1=1';
                }
                continue;
            }
            $f = $m->field($key);
            if ($f === null) {
                $compound = $this->compoundKey($m, $key);
                if ($compound === null) {
                    throw DbError::validation("Unknown argument `{$key}` in where of {$m->name}");
                }
                if (!is_array($cond)) {
                    throw DbError::validation("Argument `{$key}` must be an object");
                }
                foreach ($compound as $c) {
                    if (!array_key_exists($c, $cond)) {
                        throw DbError::validation("Argument `{$key}.{$c}` is missing");
                    }
                    $parts[] = $this->scalarFilter($m, $m->fields[$c], $a, $cond[$c], $params);
                }
                continue;
            }
            $parts[] = $f->kind === 'object'
                ? $this->relationFilter($m, $f, $a, $cond, $params)
                : $this->scalarFilter($m, $f, $a, $cond, $params);
        }
        return $parts ? implode(' AND ', $parts) : '1=1';
    }

    /** a_b のような複合の一意キーの名前なら、その項目の並びを返す。 */
    private function compoundKey(Model $m, string $key): ?array
    {
        foreach ([$m->id, ...$m->uniques] as $cols) {
            if (count($cols) > 1 && implode('_', $cols) === $key) {
                return $cols;
            }
        }
        return null;
    }

    private const OPS = ['equals', 'not', 'in', 'notIn', 'lt', 'lte', 'gt', 'gte', 'contains', 'startsWith', 'endsWith', 'mode'];

    /** @param list<mixed> $params */
    private function scalarFilter(Model $m, Field $f, string $a, mixed $cond, array &$params): string
    {
        $col = $a . '.' . $this->q($f->column);
        $isFilter = is_array($cond) && $cond !== [] && !array_is_list($cond) && $f->type !== 'Json'
            ? !array_diff(array_keys($cond), self::OPS)
            : (is_array($cond) && $f->type === 'Json' && isset($cond['equals']));
        if (!$isFilter) {
            $cond = ['equals' => $cond];
        }
        $insensitive = ($cond['mode'] ?? null) === 'insensitive';
        unset($cond['mode']);
        $out = [];
        foreach ($cond as $op => $v) {
            switch ($op) {
                case 'equals':
                    if ($v === null) {
                        $out[] = "{$col} IS NULL";
                    } else {
                        $params[] = $this->toDb($m, $f, $v);
                        $out[] = $insensitive ? "LOWER({$col}) = LOWER(?)" : "{$col} = ?";
                    }
                    break;
                case 'not':
                    if ($v === null) {
                        $out[] = "{$col} IS NOT NULL";
                    } elseif (is_array($v) && !array_is_list($v) && $v !== [] && !array_diff(array_keys($v), self::OPS)) {
                        $out[] = 'NOT (' . $this->scalarFilter($m, $f, $a, $v, $params) . ')';
                    } else {
                        $params[] = $this->toDb($m, $f, $v);
                        $out[] = "{$col} <> ?";
                    }
                    break;
                case 'in':
                case 'notIn':
                    if (!is_array($v) || !array_is_list($v)) {
                        throw DbError::validation("Argument `{$op}` on {$m->name}.{$f->name} must be an array");
                    }
                    if (count($v) > self::MAX_IN) {
                        throw DbError::validation("Argument `{$op}` has too many values");
                    }
                    if ($v === []) {
                        $out[] = $op === 'in' ? '1=0' : '1=1';
                        break;
                    }
                    foreach ($v as $x) {
                        $params[] = $this->toDb($m, $f, $x);
                    }
                    $out[] = "{$col} " . ($op === 'in' ? 'IN' : 'NOT IN') . ' (' . implode(',', array_fill(0, count($v), '?')) . ')';
                    break;
                case 'lt':
                case 'lte':
                case 'gt':
                case 'gte':
                    $params[] = $this->toDb($m, $f, $v);
                    $out[] = "{$col} " . ['lt' => '<', 'lte' => '<=', 'gt' => '>', 'gte' => '>='][$op] . ' ?';
                    break;
                case 'contains':
                case 'startsWith':
                case 'endsWith':
                    if (!is_string($v)) {
                        throw DbError::validation("Argument `{$op}` on {$m->name}.{$f->name} must be a string");
                    }
                    $e = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $v);
                    $params[] = ($op === 'startsWith' ? '' : '%') . $e . ($op === 'endsWith' ? '' : '%');
                    $out[] = ($insensitive ? "LOWER({$col}) LIKE LOWER(?)" : "{$col} LIKE ?") . " ESCAPE '!'";
                    break;
            }
        }
        return $out ? implode(' AND ', $out) : '1=1';
    }

    /** @param list<mixed> $params */
    private function relationFilter(Model $m, Field $f, string $a, mixed $cond, array &$params): string
    {
        $cond = self::obj($cond);
        $r = $f->relation;
        $t = $this->schema->model($r->target);
        $b = $this->nextAlias();
        $from = $this->q($t->table) . ' ' . $b;
        if ($r->kind === 'm2m') {
            [$mine, $other] = $r->thisIsA ? ['A', 'B'] : ['B', 'A'];
            $j = $this->nextAlias();
            $from = $this->q($r->joinTable) . " {$j} JOIN " . $this->q($t->table) . " {$b} ON {$b}." . $this->q($t->fields[$t->id[0]]->column) . " = {$j}.{$this->q($other)}";
            $link = "{$j}.{$this->q($mine)} = {$a}." . $this->q($m->fields[$m->id[0]]->column);
        } elseif ($r->kind === 'toOne') {
            $link = $this->joinOn($t, $b, $r->references, $m, $a, $r->fields);
        } else {
            $link = $this->joinOn($t, $b, $r->fields, $m, $a, $r->references);
        }
        $exists = static fn(string $sub) => "EXISTS (SELECT 1 FROM {$from} WHERE {$link} AND ({$sub}))";
        if ($f->list) {
            if (!is_array($cond) || array_is_list($cond)) {
                throw DbError::validation("Argument `{$f->name}` must be an object with some / every / none");
            }
            $out = [];
            foreach ($cond as $op => $sub) {
                $w = $this->where($t, $b, $sub, $params);
                $out[] = match ($op) {
                    'some' => $exists($w),
                    'every' => 'NOT ' . $exists("NOT ({$w})"),
                    'none' => 'NOT ' . $exists($w),
                    default => throw DbError::validation("Unknown argument `{$op}` on {$m->name}.{$f->name} (some / every / none)"),
                };
            }
            return $out ? implode(' AND ', $out) : '1=1';
        }
        // 1 件の関連: is / isNot / そのまま条件 / null
        if ($cond === null) {
            return $r->kind === 'toOne' ? $this->nullCheck($m, $a, $r->fields, true) : 'NOT ' . $exists('1=1');
        }
        if (!is_array($cond)) {
            throw DbError::validation("Argument `{$f->name}` must be an object");
        }
        if (array_key_exists('is', $cond) || array_key_exists('isNot', $cond)) {
            $out = [];
            foreach ($cond as $op => $sub) {
                if ($op !== 'is' && $op !== 'isNot') {
                    throw DbError::validation("Unknown argument `{$op}` on {$m->name}.{$f->name} (is / isNot)");
                }
                if ($sub === null) {
                    $out[] = $r->kind === 'toOne' ? $this->nullCheck($m, $a, $r->fields, $op === 'is') : ($op === 'is' ? 'NOT ' : '') . $exists('1=1');
                } else {
                    $w = $this->where($t, $b, $sub, $params);
                    $out[] = ($op === 'isNot' ? 'NOT ' : '') . $exists($w);
                }
            }
            return implode(' AND ', $out);
        }
        return $exists($this->where($t, $b, $cond, $params));
    }

    private function nullCheck(Model $m, string $a, array $fields, bool $isNull): string
    {
        $out = [];
        foreach ($fields as $c) {
            $out[] = "{$a}." . $this->q($m->fields[$c]->column) . ($isNull ? ' IS NULL' : ' IS NOT NULL');
        }
        return '(' . implode($isNull ? ' OR ' : ' AND ', $out) . ')';
    }

    private function joinOn(Model $x, string $xa, array $xf, Model $y, string $ya, array $yf): string
    {
        $out = [];
        foreach ($xf as $i => $c) {
            $out[] = "{$xa}." . $this->q($x->fields[$c]->column) . " = {$ya}." . $this->q($y->fields[$yf[$i]]->column);
        }
        return implode(' AND ', $out);
    }

    private function orderBy(Model $m, string $a, mixed $orderBy): string
    {
        if ($orderBy === null || $orderBy === []) {
            return '';
        }
        $list = array_is_list((array)$orderBy) ? (array)$orderBy : [$orderBy];
        $out = [];
        foreach ($list as $o) {
            if (!is_array($o)) {
                throw DbError::validation('Argument `orderBy` must be an object or an array of objects');
            }
            foreach ($o as $k => $dir) {
                $f = $m->field((string)$k);
                if ($f === null || $f->kind === 'object') {
                    throw DbError::validation("Unknown or unsupported field `{$k}` in orderBy of {$m->name}");
                }
                $nulls = null;
                if (is_array($dir)) {
                    $nulls = $dir['nulls'] ?? null;
                    $dir = $dir['sort'] ?? 'asc';
                }
                if ($dir !== 'asc' && $dir !== 'desc') {
                    throw DbError::validation("orderBy {$k}: use 'asc' or 'desc'");
                }
                $col = "{$a}." . $this->q($f->column);
                if ($nulls === 'first' || $nulls === 'last') {
                    $out[] = "CASE WHEN {$col} IS NULL THEN " . ($nulls === 'first' ? '0' : '1') . ' ELSE ' . ($nulls === 'first' ? '1' : '0') . ' END';
                }
                $out[] = $col . ($dir === 'desc' ? ' DESC' : ' ASC');
            }
        }
        return $out ? ' ORDER BY ' . implode(', ', $out) : '';
    }

    private static function intArg(mixed $v, string $name): ?int
    {
        if ($v === null) {
            return null;
        }
        if (is_float($v) && floor($v) === $v) {
            $v = (int)$v;
        }
        if (!is_int($v) || $v < 0) {
            throw DbError::validation("Argument `{$name}` must be a non-negative integer");
        }
        return $v;
    }

    private function limit(?int $take, ?int $skip): string
    {
        if ($take === null && $skip === null) {
            return '';
        }
        $lim = $take !== null ? (string)$take : match ($this->driver) {
            'mysql' => '18446744073709551615',
            'pgsql' => 'ALL',
            default => '-1',
        };
        return " LIMIT {$lim}" . ($skip ? " OFFSET {$skip}" : '');
    }

    // ------------------------------------------------------------------ 読み出し

    private function selectCols(Model $m, string $a): string
    {
        $out = [];
        foreach ($m->scalars() as $f) {
            $out[] = "{$a}." . $this->q($f->column) . ' AS ' . $this->q($f->name);
        }
        return implode(', ', $out);
    }

    /** @return list<array<string,mixed>> 項目名 → DB の生の値 */
    private function rawRows(Model $m, array $args, string $extraWhere = '', array $extraParams = [], ?string $from = null, string $a = 't0x', string $extraSelect = ''): array
    {
        $params = $extraParams;
        $w = $this->where($m, $a, $args['where'] ?? null, $params);
        if ($extraWhere !== '') {
            $w = "({$extraWhere}) AND ({$w})";
        }
        $take = self::intArg($args['take'] ?? null, 'take');
        $skip = self::intArg($args['skip'] ?? null, 'skip');
        $sql = 'SELECT ' . $this->selectCols($m, $a) . $extraSelect . ' FROM ' . ($from ?? $this->q($m->table) . " {$a}") . " WHERE {$w}" . $this->orderBy($m, $a, $args['orderBy'] ?? null) . $this->limit($take, $skip);
        return $this->exec($sql, $params)->fetchAll();
    }

    /**
     * select / include を読んで、返す項目と読み込む関連を決める。
     * @return array{scalars:list<string>,relations:array<string,array>,count:?array}
     */
    private function selection(Model $m, array $args): array
    {
        if (isset($args['select']) && isset($args['include'])) {
            throw DbError::validation('Please either use `include` or `select`, but not both at the same time.');
        }
        $scalars = [];
        $relations = [];
        $count = null;
        if (isset($args['select'])) {
            foreach ((array)$args['select'] as $k => $v) {
                if ($v === false || $v === null) {
                    continue;
                }
                if ($k === '_count') {
                    $count = $v;
                    continue;
                }
                $f = $m->field((string)$k);
                if ($f === null) {
                    throw DbError::validation("Unknown field `{$k}` for select statement on model {$m->name}");
                }
                if ($f->kind === 'object') {
                    $relations[$k] = is_array($v) ? $v : [];
                } else {
                    $scalars[] = $f->name;
                }
            }
        } else {
            foreach ($m->scalars() as $f) {
                $scalars[] = $f->name;
            }
            foreach ((array)($args['include'] ?? []) as $k => $v) {
                if ($v === false || $v === null) {
                    continue;
                }
                if ($k === '_count') {
                    $count = $v;
                    continue;
                }
                $f = $m->field((string)$k);
                if ($f === null || $f->kind !== 'object') {
                    throw DbError::validation("Unknown field `{$k}` for include statement on model {$m->name}");
                }
                $relations[$k] = is_array($v) ? $v : [];
            }
        }
        return ['scalars' => $scalars, 'relations' => $relations, 'count' => $count];
    }

    /**
     * 生の行を、選んだ項目と関連つきの結果にする。
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function shape(Model $m, array $rows, array $args): array
    {
        if (!$rows) {
            return [];
        }
        $sel = $this->selection($m, $args);
        $loaded = [];
        foreach ($sel['relations'] as $name => $sub) {
            $loaded[$name] = $this->loadRelation($m, $m->fields[$name], $rows, $sub);
        }
        $counts = $sel['count'] !== null ? $this->loadCounts($m, $rows, $sel['count']) : null;
        $out = [];
        foreach ($rows as $i => $r) {
            $o = [];
            foreach ($sel['scalars'] as $name) {
                $o[$name] = $this->fromDb($m->fields[$name], $r[$name]);
            }
            foreach ($loaded as $name => $vals) {
                $o[$name] = $vals[$i];
            }
            if ($counts !== null) {
                $o['_count'] = $counts[$i];
            }
            $out[] = $o;
        }
        return $out;
    }

    /** @return list<mixed> 行ごとの関連の値 */
    private function loadRelation(Model $m, Field $f, array $rows, array $sub): array
    {
        $r = $f->relation;
        $t = $this->schema->model($r->target);
        if ($r->kind === 'toOne' || $r->kind === 'oneBack' || $r->kind === 'many') {
            // 自分の側のキー → 相手の側のキー
            [$mine, $theirs] = $r->kind === 'toOne' ? [$r->fields, $r->references] : [$r->references, $r->fields];
            if (count($mine) !== 1) {
                throw DbError::validation("{$m->name}.{$f->name}: loading relations with compound keys is not supported");
            }
            $keys = [];
            foreach ($rows as $row) {
                if ($row[$mine[0]] !== null) {
                    $keys[(string)$row[$mine[0]]] = $row[$mine[0]];
                }
            }
            $byKey = [];
            if ($keys) {
                $a = $this->nextAlias();
                $col = "{$a}." . $this->q($t->fields[$theirs[0]]->column);
                $q = $r->kind === 'many' ? $sub : ['select' => $sub['select'] ?? null, 'include' => $sub['include'] ?? null];
                $q = array_filter($q, static fn($v) => $v !== null);
                $inner = $q;
                unset($inner['take'], $inner['skip']);
                $raw = $this->rawRows($t, $inner, "{$col} IN (" . implode(',', array_fill(0, count($keys), '?')) . ')', array_values($keys), null, $a);
                $shaped = $this->shape($t, $raw, $q);
                foreach ($raw as $i => $row) {
                    $byKey[(string)$row[$theirs[0]]][] = $shaped[$i];
                }
            }
            $out = [];
            foreach ($rows as $row) {
                $list = $row[$mine[0]] === null ? [] : ($byKey[(string)$row[$mine[0]]] ?? []);
                if ($r->kind === 'many') {
                    $out[] = self::page($list, $sub);
                } else {
                    $out[] = $list[0] ?? null;
                }
            }
            return $out;
        }
        // 多対多
        [$mineCol, $otherCol] = $r->thisIsA ? ['A', 'B'] : ['B', 'A'];
        $idName = $m->id[0];
        $ids = [];
        foreach ($rows as $row) {
            $ids[(string)$row[$idName]] = $row[$idName];
        }
        $a = $this->nextAlias();
        $j = $this->nextAlias();
        $from = $this->q($t->table) . " {$a} JOIN " . $this->q($r->joinTable) . " {$j} ON {$j}." . $this->q($otherCol) . " = {$a}." . $this->q($t->fields[$t->id[0]]->column);
        $inner = $sub;
        unset($inner['take'], $inner['skip']);
        $raw = $this->rawRows($t, $inner, "{$j}." . $this->q($mineCol) . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', array_values($ids), $from, $a, ", {$j}." . $this->q($mineCol) . ' AS ' . $this->q('__parent'));
        $shaped = $this->shape($t, $raw, $sub);
        $by = [];
        foreach ($raw as $i => $row) {
            $by[(string)$row['__parent']][] = $shaped[$i];
        }
        $out = [];
        foreach ($rows as $row) {
            $out[] = self::page($by[(string)$row[$idName]] ?? [], $sub);
        }
        return $out;
    }

    private static function page(array $list, array $sub): array
    {
        $skip = self::intArg($sub['skip'] ?? null, 'skip') ?? 0;
        $take = self::intArg($sub['take'] ?? null, 'take');
        return array_slice($list, $skip, $take);
    }

    /** _count: true / { select: { posts: true } } */
    private function loadCounts(Model $m, array $rows, mixed $spec): array
    {
        $names = [];
        if ($spec === true) {
            foreach ($m->fields as $f) {
                if ($f->kind === 'object' && $f->list) {
                    $names[$f->name] = [];
                }
            }
        } elseif (is_array($spec) && isset($spec['select'])) {
            foreach ((array)$spec['select'] as $k => $v) {
                $f = $m->field((string)$k);
                if ($f === null || $f->kind !== 'object' || !$f->list) {
                    throw DbError::validation("Unknown relation `{$k}` in _count of {$m->name}");
                }
                if ($v) {
                    $names[$k] = is_array($v) ? (array)($v['where'] ?? []) : [];
                }
            }
        } else {
            throw DbError::validation('Argument `_count` must be true or { select: { ... } }');
        }
        $idName = $m->id[0];
        $ids = array_values(array_unique(array_map(static fn($r) => $r[$idName], $rows), SORT_REGULAR));
        $res = [];
        foreach ($names as $name => $where) {
            $r = $m->fields[$name]->relation;
            $t = $this->schema->model($r->target);
            $a = $this->nextAlias();
            $params = $ids;
            $in = implode(',', array_fill(0, count($ids), '?'));
            if ($r->kind === 'm2m') {
                [$mine, $other] = $r->thisIsA ? ['A', 'B'] : ['B', 'A'];
                $j = $this->nextAlias();
                $w = $this->where($t, $a, $where ?: null, $params);
                $sql = "SELECT {$j}." . $this->q($mine) . " AS k, COUNT(*) AS n FROM " . $this->q($r->joinTable) . " {$j} JOIN " . $this->q($t->table) . " {$a} ON {$a}." . $this->q($t->fields[$t->id[0]]->column) . " = {$j}." . $this->q($other)
                    . " WHERE {$j}." . $this->q($mine) . " IN ({$in}) AND ({$w}) GROUP BY {$j}." . $this->q($mine);
            } else {
                $fk = "{$a}." . $this->q($t->fields[$r->fields[0]]->column);
                $w = $this->where($t, $a, $where ?: null, $params);
                $sql = "SELECT {$fk} AS k, COUNT(*) AS n FROM " . $this->q($t->table) . " {$a} WHERE {$fk} IN ({$in}) AND ({$w}) GROUP BY {$fk}";
            }
            foreach ($this->exec($sql, $params)->fetchAll() as $row) {
                $res[$name][(string)$row['k']] = (int)$row['n'];
            }
        }
        $out = [];
        foreach ($rows as $row) {
            $c = [];
            foreach ($names as $name => $_) {
                $c[$name] = $res[$name][(string)$row[$idName]] ?? 0;
            }
            $out[] = $c;
        }
        return $out;
    }

    public function findMany(Model $m, array $args): array
    {
        self::allowOnly($args, ['where', 'select', 'include', 'orderBy', 'take', 'skip', 'distinct', 'cursor'], "findMany on {$m->name}");
        if (isset($args['cursor']) || isset($args['distinct'])) {
            throw DbError::validation('`cursor` and `distinct` are not supported yet');
        }
        return $this->shape($m, $this->rawRows($m, $args), $args);
    }

    public function findFirst(Model $m, array $args): ?array
    {
        self::allowOnly($args, ['where', 'select', 'include', 'orderBy', 'take', 'skip', 'distinct', 'cursor'], "findFirst on {$m->name}");
        $args['take'] = 1;
        return $this->findMany($m, $args)[0] ?? null;
    }

    public function findUnique(Model $m, array $args): ?array
    {
        self::allowOnly($args, ['where', 'select', 'include'], "findUnique on {$m->name}");
        $this->requireUnique($m, $args['where'] ?? null, 'findUnique');
        return $this->findMany($m, $args + ['take' => 1])[0] ?? null;
    }

    /** where に一意の項目(@id・@unique・複合の一意キー)が入っているか確かめる。 */
    private function requireUnique(Model $m, mixed $where, string $op): void
    {
        if (!is_array($where) || $where === []) {
            throw DbError::validation("Argument `where` of {$op} on {$m->name} needs at least one unique field");
        }
        foreach ([$m->id, ...$m->uniques] as $cols) {
            $name = count($cols) === 1 ? $cols[0] : implode('_', $cols);
            if (array_key_exists($name, $where) && $where[$name] !== null) {
                return;
            }
        }
        throw DbError::validation("Argument `where` of {$op} on {$m->name} needs at least one of: " . implode(', ', array_map(static fn($c) => implode('_', $c), [$m->id, ...$m->uniques])));
    }

    private static function allowOnly(array $args, array $keys, string $what): void
    {
        foreach (array_keys($args) as $k) {
            if (!in_array($k, $keys, true)) {
                throw DbError::validation("Unknown argument `{$k}` in {$what}");
            }
        }
    }

    // ------------------------------------------------------------------ 件数と集計

    public function count(Model $m, array $args): mixed
    {
        self::allowOnly($args, ['where', 'select', 'orderBy', 'take', 'skip', 'cursor'], "count on {$m->name}");
        $params = [];
        $a = $this->nextAlias();
        $w = $this->where($m, $a, $args['where'] ?? null, $params);
        $inner = 'SELECT 1 FROM ' . $this->q($m->table) . " {$a} WHERE {$w}" . $this->limit(self::intArg($args['take'] ?? null, 'take'), self::intArg($args['skip'] ?? null, 'skip'));
        if (isset($args['select']) && is_array($args['select'])) {
            $cols = [];
            foreach ($args['select'] as $k => $v) {
                if (!$v) {
                    continue;
                }
                if ($k === '_all') {
                    $cols['_all'] = 'COUNT(*)';
                    continue;
                }
                $f = $m->field((string)$k);
                if ($f === null || $f->kind === 'object') {
                    throw DbError::validation("Unknown field `{$k}` in count select");
                }
                $cols[$k] = 'COUNT(' . "{$a}." . $this->q($f->column) . ')';
            }
            $sql = 'SELECT ' . implode(', ', array_map(fn($k, $e) => "{$e} AS " . $this->q($k), array_keys($cols), $cols)) . ' FROM ' . $this->q($m->table) . " {$a} WHERE {$w}";
            $row = $this->exec($sql, $params)->fetch() ?: [];
            return array_map('intval', $row);
        }
        return (int)$this->exec("SELECT COUNT(*) FROM ({$inner}) sub", $params)->fetchColumn();
    }

    /** @return array{0:list<string>,1:array} SELECT に並べる式と、結果の組み立て方 */
    private function aggSelect(Model $m, string $a, array $args): array
    {
        $exprs = [];
        $plan = [];
        foreach (['_count', '_sum', '_avg', '_min', '_max'] as $agg) {
            if (!isset($args[$agg]) || $args[$agg] === false) {
                continue;
            }
            if ($agg === '_count' && $args[$agg] === true) {
                $alias = '__count___all';
                $exprs[] = "COUNT(*) AS {$this->q($alias)}";
                $plan[] = [$agg, null, $alias, null];
                continue;
            }
            foreach ((array)$args[$agg] as $k => $v) {
                if (!$v) {
                    continue;
                }
                $alias = "__{$agg}__{$k}";
                if ($agg === '_count' && $k === '_all') {
                    $exprs[] = "COUNT(*) AS {$this->q($alias)}";
                    $plan[] = [$agg, '_all', $alias, null];
                    continue;
                }
                $f = $m->field((string)$k);
                if ($f === null || $f->kind === 'object') {
                    throw DbError::validation("Unknown field `{$k}` in {$agg}");
                }
                $fn = ['_count' => 'COUNT', '_sum' => 'SUM', '_avg' => 'AVG', '_min' => 'MIN', '_max' => 'MAX'][$agg];
                $exprs[] = "{$fn}({$a}." . $this->q($f->column) . ") AS {$this->q($alias)}";
                $plan[] = [$agg, $k, $alias, $f];
            }
        }
        return [$exprs, $plan];
    }

    private function aggResult(array $row, array $plan): array
    {
        $out = [];
        foreach ($plan as [$agg, $k, $alias, $f]) {
            $v = $row[$alias] ?? null;
            if ($agg === '_count') {
                if ($k === null) {
                    $out['_count'] = (int)$v;
                } else {
                    $out['_count'][$k] = (int)$v;
                }
                continue;
            }
            if ($v !== null && ($agg === '_avg' || ($f !== null && $f->type === 'Float'))) {
                $v = (float)$v;
            } elseif ($v !== null && $f !== null && ($agg === '_min' || $agg === '_max')) {
                $v = $this->fromDb($f, $v);
            } elseif ($v !== null && $f !== null && $f->type === 'Int') {
                $v = (int)$v;
            }
            $out[$agg][$k] = $v;
        }
        return $out;
    }

    public function aggregate(Model $m, array $args): array
    {
        self::allowOnly($args, ['where', 'orderBy', 'take', 'skip', 'cursor', '_count', '_sum', '_avg', '_min', '_max'], "aggregate on {$m->name}");
        $a = $this->nextAlias();
        [$exprs, $plan] = $this->aggSelect($m, $a, $args);
        if (!$exprs) {
            return [];
        }
        $params = [];
        $w = $this->where($m, $a, $args['where'] ?? null, $params);
        $sql = 'SELECT ' . implode(', ', $exprs) . ' FROM ' . $this->q($m->table) . " {$a} WHERE {$w}";
        return $this->aggResult($this->exec($sql, $params)->fetch() ?: [], $plan);
    }

    public function groupBy(Model $m, array $args): array
    {
        self::allowOnly($args, ['by', 'where', 'having', 'orderBy', 'take', 'skip', '_count', '_sum', '_avg', '_min', '_max'], "groupBy on {$m->name}");
        if (isset($args['having'])) {
            throw DbError::validation('`having` is not supported yet');
        }
        $by = is_array($args['by'] ?? null) ? $args['by'] : (isset($args['by']) ? [$args['by']] : []);
        if (!$by) {
            throw DbError::validation('Argument `by` is missing');
        }
        $a = $this->nextAlias();
        $cols = [];
        $byFields = [];
        foreach ($by as $k) {
            $f = $m->field((string)$k);
            if ($f === null || $f->kind === 'object') {
                throw DbError::validation("Unknown field `{$k}` in by");
            }
            $byFields[] = $f;
            $cols[] = "{$a}." . $this->q($f->column);
        }
        [$exprs, $plan] = $this->aggSelect($m, $a, $args);
        $params = [];
        $w = $this->where($m, $a, $args['where'] ?? null, $params);
        $select = [];
        foreach ($byFields as $i => $f) {
            $select[] = $cols[$i] . ' AS ' . $this->q($f->name);
        }
        $order = '';
        if (isset($args['orderBy'])) {
            $order = $this->orderBy($m, $a, $args['orderBy']);
        }
        $sql = 'SELECT ' . implode(', ', [...$select, ...$exprs]) . ' FROM ' . $this->q($m->table) . " {$a} WHERE {$w} GROUP BY " . implode(', ', $cols) . $order
            . $this->limit(self::intArg($args['take'] ?? null, 'take'), self::intArg($args['skip'] ?? null, 'skip'));
        $out = [];
        foreach ($this->exec($sql, $params)->fetchAll() as $row) {
            $o = [];
            foreach ($byFields as $f) {
                $o[$f->name] = $this->fromDb($f, $row[$f->name]);
            }
            $out[] = $o + $this->aggResult($row, $plan);
        }
        return $out;
    }

    // ------------------------------------------------------------------ 書き込み

    private function newId(string $kind): string
    {
        if ($kind === 'uuid') {
            $b = random_bytes(16);
            $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
            $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
            return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
        }
        // cuid 風: c + 時刻 + 乱数(英小文字と数字の 25 文字)
        $s = 'c' . base_convert((string)(int)(microtime(true) * 1000), 10, 36);
        while (strlen($s) < 25) {
            $s .= base_convert((string)random_int(0, 35), 10, 36);
        }
        return substr($s, 0, 25);
    }

    private function nowStore(): int|string
    {
        return $this->dateStore(floor(microtime(true) * 1000));
    }

    /**
     * 作る。入れ子の connect / create / connectOrCreate / createMany に対応。
     * @return array<string,mixed> 項目名 → DB の生の値(id を含む)
     */
    private function insert(Model $m, array $data, array $parentFk = []): array
    {
        $cols = $parentFk; // 項目名 → DB の値
        $after = [];       // 作ったあとで処理する関連
        foreach ($data as $k => $v) {
            $f = $m->field((string)$k);
            if ($f === null) {
                throw DbError::validation("Unknown argument `{$k}` in data of {$m->name}.create");
            }
            if ($f->kind !== 'object') {
                $cols[$f->name] = $this->toDb($m, $f, $v);
                continue;
            }
            $r = $f->relation;
            if ($r->kind === 'toOne') {
                $t = $this->schema->model($r->target);
                $target = $this->nestedToOne($t, $f, $v);
                foreach ($r->fields as $i => $c) {
                    $cols[$c] = $target[$r->references[$i]];
                }
            } else {
                $after[$k] = $v;
            }
        }
        foreach ($m->scalars() as $f) {
            if (array_key_exists($f->name, $cols)) {
                continue;
            }
            if ($f->updatedAt) {
                $cols[$f->name] = $this->nowStore();
            } elseif ($f->default !== null) {
                $cols[$f->name] = match ($f->default['kind']) {
                    'now' => $this->nowStore(),
                    'uuid', 'cuid' => $this->newId($f->default['kind']),
                    'value' => $this->toDb($m, $f, $f->default['value']),
                    default => null, // autoincrement・dbgenerated は DB に任せる
                };
                if ($cols[$f->name] === null) {
                    unset($cols[$f->name]);
                }
            } elseif (!$f->optional) {
                throw DbError::validation("Argument `{$f->name}` is missing in data of {$m->name}.create");
            }
        }
        $names = array_keys($cols);
        $qc = implode(', ', array_map(fn($n) => $this->q($m->fields[$n]->column), $names));
        $sql = 'INSERT INTO ' . $this->q($m->table) . ($names ? " ({$qc}) VALUES (" . implode(', ', array_fill(0, count($names), '?')) . ')' : ($this->driver === 'mysql' ? ' () VALUES ()' : ' DEFAULT VALUES'));
        $auto = null;
        foreach ($m->id as $idf) {
            if (!array_key_exists($idf, $cols)) {
                $auto = $idf;
            }
        }
        if ($auto !== null && $this->driver === 'pgsql') {
            $sql .= ' RETURNING ' . $this->q($m->fields[$auto]->column);
            $cols[$auto] = $this->exec($sql, array_values($cols))->fetchColumn();
        } else {
            $this->exec($sql, array_values($cols));
            if ($auto !== null) {
                $cols[$auto] = (int)$this->pdo->lastInsertId();
            }
        }
        $id = [];
        foreach ($m->id as $idf) {
            $id[$idf] = $cols[$idf];
        }
        foreach ($after as $k => $v) {
            $this->nestedMany($m, $m->fields[$k], $id, $v, true);
        }
        return $id;
    }

    /** 1 件の関連(この側に外部キー)への connect / create / connectOrCreate。相手の行(参照される項目の値)を返す。 */
    private function nestedToOne(Model $t, Field $f, mixed $v): array
    {
        $v = self::obj($v);
        if (!is_array($v) || count($v) !== 1) {
            throw DbError::validation("Argument `{$f->name}` must have exactly one of connect / create / connectOrCreate");
        }
        $op = (string)array_key_first($v);
        $arg = $v[$op];
        $r = $f->relation;
        switch ($op) {
            case 'connect':
                $row = $this->rawUnique($t, $arg, 'connect');
                break;
            case 'create':
                $row = $this->rawById($t, $this->insert($t, (array)$arg));
                break;
            case 'connectOrCreate':
                $row = $this->rawUniqueOrNull($t, $arg['where'] ?? null) ?? $this->rawById($t, $this->insert($t, (array)($arg['create'] ?? [])));
                break;
            default:
                throw DbError::validation("Unknown argument `{$op}` on {$f->name}");
        }
        $out = [];
        foreach ($r->references as $c) {
            $out[$c] = $this->toDb($t, $t->fields[$c], $this->fromDb($t->fields[$c], $row[$c]));
        }
        return $out;
    }

    private function rawById(Model $m, array $id): array
    {
        $params = [];
        $a = $this->nextAlias();
        $w = [];
        foreach ($id as $k => $v) {
            $w[] = "{$a}." . $this->q($m->fields[$k]->column) . ' = ?';
            $params[] = $v;
        }
        $row = $this->exec('SELECT ' . $this->selectCols($m, $a) . ' FROM ' . $this->q($m->table) . " {$a} WHERE " . implode(' AND ', $w), $params)->fetch();
        if ($row === false) {
            throw DbError::notFound("No {$m->name} found.");
        }
        return $row;
    }

    private function rawUniqueOrNull(Model $m, mixed $where): ?array
    {
        $this->requireUnique($m, $where, 'where');
        return $this->rawRows($m, ['where' => $where, 'take' => 1], '', [], null, $this->nextAlias())[0] ?? null;
    }

    private function rawUnique(Model $m, mixed $where, string $op): array
    {
        $row = $this->rawUniqueOrNull($m, $where);
        if ($row === null) {
            throw DbError::notFound("No '{$m->name}' record(s) was found for a nested {$op} on '{$m->name}'.");
        }
        return $row;
    }

    private function idOf(Model $m, array $row): array
    {
        $id = [];
        foreach ($m->id as $c) {
            $id[$c] = $row[$c];
        }
        return $id;
    }

    /**
     * 相手が外部キーを持つ関連(1 対多・1 対 1 の逆側)と多対多への入れ子の書き込み。
     * @param array<string,mixed> $id この行の id
     */
    private function nestedMany(Model $m, Field $f, array $id, mixed $v, bool $creating): void
    {
        $v = self::obj($v);
        if (!is_array($v)) {
            throw DbError::validation("Argument `{$f->name}` must be an object");
        }
        $r = $f->relation;
        $t = $this->schema->model($r->target);
        $self = $this->rawById($m, $id);
        $fk = [];
        if ($r->kind !== 'm2m') {
            foreach ($r->fields as $i => $c) {
                $fk[$c] = $self[$r->references[$i]];
            }
        }
        $list = static fn($x) => is_array($x) && array_is_list($x) ? $x : [$x];
        $allowed = $creating ? ['create', 'createMany', 'connect', 'connectOrCreate'] : ['create', 'createMany', 'connect', 'connectOrCreate', 'disconnect', 'set', 'delete', 'deleteMany', 'update', 'updateMany'];
        foreach ($v as $op => $arg) {
            if (!in_array($op, $allowed, true)) {
                throw DbError::validation("Unknown argument `{$op}` on {$m->name}.{$f->name}");
            }
            if ($r->kind === 'm2m') {
                $this->m2mOp($m, $f, $t, $self, (string)$op, $arg, $list);
                continue;
            }
            switch ($op) {
                case 'create':
                    foreach ($list($arg) as $d) {
                        $this->insert($t, (array)$d, $fk);
                    }
                    break;
                case 'createMany':
                    foreach ((array)($arg['data'] ?? []) as $d) {
                        $this->insert($t, (array)$d, $fk);
                    }
                    break;
                case 'connectOrCreate':
                    foreach ($list($arg) as $x) {
                        $row = $this->rawUniqueOrNull($t, $x['where'] ?? null);
                        if ($row === null) {
                            $this->insert($t, (array)($x['create'] ?? []), $fk);
                        } else {
                            $this->setFk($t, $this->idOf($t, $row), $fk);
                        }
                    }
                    break;
                case 'connect':
                    foreach ($list($arg) as $w) {
                        $this->setFk($t, $this->idOf($t, $this->rawUnique($t, $w, 'connect')), $fk);
                    }
                    break;
                case 'set':
                    $this->clearFk($t, $fk, null);
                    foreach ($list($arg) as $w) {
                        $this->setFk($t, $this->idOf($t, $this->rawUnique($t, $w, 'set')), $fk);
                    }
                    break;
                case 'disconnect':
                    if ($arg === true) {
                        $this->clearFk($t, $fk, null);
                    } else {
                        foreach ($list($arg) as $w) {
                            $this->clearFk($t, $fk, $w);
                        }
                    }
                    break;
                case 'delete':
                    foreach ($list($arg) as $w) {
                        $this->deleteMany($t, ['where' => ['AND' => [$this->fkWhere($fk), $w === true ? [] : $w]]]);
                    }
                    break;
                case 'deleteMany':
                    foreach ($list($arg) as $w) {
                        $this->deleteMany($t, ['where' => ['AND' => [$this->fkWhere($fk), $w ?? []]]]);
                    }
                    break;
                case 'update':
                case 'updateMany':
                    foreach ($list($arg) as $x) {
                        $this->updateMany($t, ['where' => ['AND' => [$this->fkWhere($fk), $x['where'] ?? []]], 'data' => $x['data'] ?? []]);
                    }
                    break;
            }
        }
    }

    /** 外部キーの値(DB の値)を where の形にする */
    private function fkWhere(array $fk): array
    {
        $w = [];
        foreach ($fk as $c => $v) {
            $w[$c] = $v;
        }
        return $w;
    }

    private function setFk(Model $t, array $id, array $fk): void
    {
        $set = [];
        $params = [];
        foreach ($fk as $c => $v) {
            $set[] = $this->q($t->fields[$c]->column) . ' = ?';
            $params[] = $v;
        }
        $w = [];
        foreach ($id as $c => $v) {
            $w[] = $this->q($t->fields[$c]->column) . ' = ?';
            $params[] = $v;
        }
        $this->exec('UPDATE ' . $this->q($t->table) . ' SET ' . implode(', ', $set) . ' WHERE ' . implode(' AND ', $w), $params);
    }

    private function clearFk(Model $t, array $fk, mixed $where): void
    {
        foreach (array_keys($fk) as $c) {
            if (!$t->fields[$c]->optional) {
                throw new DbError("The change you are trying to make would violate the required relation on {$t->name}.{$c}", 'known', 'P2014');
            }
        }
        $params = [];
        $set = implode(', ', array_map(fn($c) => $this->q($t->fields[$c]->column) . ' = NULL', array_keys($fk)));
        $w = [];
        foreach ($fk as $c => $v) {
            $w[] = $this->q($t->fields[$c]->column) . ' = ?';
            $params[] = $v;
        }
        $a = $this->nextAlias();
        $extra = $where === null ? '' : ' AND ' . $this->q($t->fields[$t->id[0]]->column) . ' IN (SELECT ' . "{$a}." . $this->q($t->fields[$t->id[0]]->column) . ' FROM ' . $this->q($t->table) . " {$a} WHERE " . $this->where($t, $a, $where, $params) . ')';
        $this->exec('UPDATE ' . $this->q($t->table) . " SET {$set} WHERE " . implode(' AND ', $w) . $extra, $params);
    }

    private function m2mOp(Model $m, Field $f, Model $t, array $self, string $op, mixed $arg, \Closure $list): void
    {
        $r = $f->relation;
        [$mine, $other] = $r->thisIsA ? ['A', 'B'] : ['B', 'A'];
        $me = $self[$m->id[0]];
        $jt = $this->q($r->joinTable);
        $link = function (mixed $targetId) use ($jt, $mine, $other, $me): void {
            $exists = $this->exec("SELECT 1 FROM {$jt} WHERE {$this->q($mine)} = ? AND {$this->q($other)} = ?", [$me, $targetId])->fetchColumn();
            if ($exists === false) {
                $this->exec("INSERT INTO {$jt} ({$this->q($mine)}, {$this->q($other)}) VALUES (?, ?)", [$me, $targetId]);
            }
        };
        $tid = $t->id[0];
        switch ($op) {
            case 'create':
                foreach ($list($arg) as $d) {
                    $link($this->insert($t, (array)$d)[$tid]);
                }
                break;
            case 'createMany':
                foreach ((array)($arg['data'] ?? []) as $d) {
                    $link($this->insert($t, (array)$d)[$tid]);
                }
                break;
            case 'connect':
                foreach ($list($arg) as $w) {
                    $link($this->rawUnique($t, $w, 'connect')[$tid]);
                }
                break;
            case 'connectOrCreate':
                foreach ($list($arg) as $x) {
                    $row = $this->rawUniqueOrNull($t, $x['where'] ?? null);
                    $link($row === null ? $this->insert($t, (array)($x['create'] ?? []))[$tid] : $row[$tid]);
                }
                break;
            case 'set':
                $this->exec("DELETE FROM {$jt} WHERE {$this->q($mine)} = ?", [$me]);
                foreach ($list($arg) as $w) {
                    $link($this->rawUnique($t, $w, 'set')[$tid]);
                }
                break;
            case 'disconnect':
                foreach ($list($arg) as $w) {
                    $row = $this->rawUniqueOrNull($t, $w);
                    if ($row !== null) {
                        $this->exec("DELETE FROM {$jt} WHERE {$this->q($mine)} = ? AND {$this->q($other)} = ?", [$me, $row[$tid]]);
                    }
                }
                break;
            default:
                throw DbError::validation("`{$op}` is not supported on many-to-many relation {$m->name}.{$f->name}");
        }
    }

    public function create(Model $m, array $args): array
    {
        self::allowOnly($args, ['data', 'select', 'include'], "create on {$m->name}");
        $args['data'] = self::obj($args['data'] ?? null);
        if (!is_array($args['data'])) {
            throw DbError::validation("Argument `data` is missing in create on {$m->name}");
        }
        return $this->atomic(function () use ($m, $args) {
            $id = $this->insert($m, $args['data']);
            return $this->shape($m, [$this->rawById($m, $id)], $args)[0];
        });
    }

    public function createMany(Model $m, array $args): array
    {
        self::allowOnly($args, ['data', 'skipDuplicates'], "createMany on {$m->name}");
        $list = $args['data'] ?? [];
        if (!is_array($list)) {
            throw DbError::validation('Argument `data` must be an array');
        }
        $list = array_is_list($list) ? $list : [$list];
        return $this->atomic(function () use ($m, $list, $args) {
            $n = 0;
            foreach ($list as $d) {
                foreach (array_keys((array)$d) as $k) {
                    if (($m->field((string)$k)?->kind ?? '') === 'object') {
                        throw DbError::validation('createMany does not accept relations');
                    }
                }
                try {
                    $this->begin();
                    $this->insert($m, (array)$d);
                    $this->commit();
                    $n++;
                } catch (DbError $e) {
                    $this->rollback();
                    if (!($e->prismaCode === 'P2002' && !empty($args['skipDuplicates']))) {
                        throw $e;
                    }
                }
            }
            return ['count' => $n];
        });
    }

    /**
     * @param array<string,mixed> $data
     * @return array{0:list<string>,1:list<mixed>,2:array} SET の式、値、あとで処理する関連
     */
    private function updateSet(Model $m, array $data): array
    {
        $set = [];
        $params = [];
        $rel = [];
        foreach ($data as $k => $v) {
            $f = $m->field((string)$k);
            if ($f === null) {
                throw DbError::validation("Unknown argument `{$k}` in data of {$m->name}.update");
            }
            if ($f->kind === 'object') {
                $rel[$k] = $v;
                continue;
            }
            $col = $this->q($f->column);
            if (is_array($v) && !array_is_list($v) && count($v) === 1 && in_array(array_key_first($v), ['set', 'increment', 'decrement', 'multiply', 'divide'], true) && $f->type !== 'Json') {
                $op = (string)array_key_first($v);
                $x = $v[$op];
                if ($op === 'set') {
                    $set[] = "{$col} = ?";
                    $params[] = $this->toDb($m, $f, $x);
                } else {
                    if (!in_array($f->type, ['Int', 'BigInt', 'Float', 'Decimal'], true)) {
                        throw DbError::validation("`{$op}` is only for number fields ({$m->name}.{$f->name})");
                    }
                    $set[] = "{$col} = {$col} " . ['increment' => '+', 'decrement' => '-', 'multiply' => '*', 'divide' => '/'][$op] . ' ?';
                    $params[] = $this->toDb($m, $f, $x);
                }
                continue;
            }
            $set[] = "{$col} = ?";
            $params[] = $this->toDb($m, $f, $v);
        }
        foreach ($m->scalars() as $f) {
            if ($f->updatedAt && !array_key_exists($f->name, $data)) {
                $set[] = $this->q($f->column) . ' = ?';
                $params[] = $this->nowStore();
            }
        }
        return [$set, $params, $rel];
    }

    public function update(Model $m, array $args): array
    {
        self::allowOnly($args, ['where', 'data', 'select', 'include'], "update on {$m->name}");
        $this->requireUnique($m, $args['where'] ?? null, 'update');
        return $this->atomic(function () use ($m, $args) {
            $row = $this->rawUniqueOrNull($m, $args['where']);
            if ($row === null) {
                throw DbError::notFound('Record to update not found.');
            }
            $id = $this->idOf($m, $row);
            $id = $this->updateRow($m, $id, (array)($args['data'] ?? []));
            return $this->shape($m, [$this->rawById($m, $id)], $args)[0];
        });
    }

    /** 1 行を更新する。id が変わったら新しい id を返す。 */
    private function updateRow(Model $m, array $id, array $data): array
    {
        [$set, $params, $rel] = $this->updateSet($m, $data);
        foreach ($rel as $k => $v) {
            $f = $m->fields[$k];
            if ($f->relation->kind === 'toOne') {
                [$s2, $p2] = $this->toOneUpdate($m, $f, $id, $v);
                array_push($set, ...$s2);
                array_push($params, ...$p2);
            }
        }
        if ($set) {
            $w = [];
            foreach ($id as $c => $v) {
                $w[] = $this->q($m->fields[$c]->column) . ' = ?';
                $params[] = $v;
            }
            $this->exec('UPDATE ' . $this->q($m->table) . ' SET ' . implode(', ', $set) . ' WHERE ' . implode(' AND ', $w), $params);
            foreach ($id as $c => $_) {
                if (array_key_exists($c, $data) && !is_array($data[$c])) {
                    $id[$c] = $this->toDb($m, $m->fields[$c], $data[$c]);
                }
            }
        }
        foreach ($rel as $k => $v) {
            if ($m->fields[$k]->relation->kind !== 'toOne') {
                $this->nestedMany($m, $m->fields[$k], $id, $v, false);
            }
        }
        return $id;
    }

    /** @return array{0:list<string>,1:list<mixed>} */
    private function toOneUpdate(Model $m, Field $f, array $id, mixed $v): array
    {
        $v = self::obj($v);
        $r = $f->relation;
        $t = $this->schema->model($r->target);
        if (!is_array($v) || count($v) !== 1) {
            throw DbError::validation("Argument `{$f->name}` must have exactly one operation");
        }
        $op = (string)array_key_first($v);
        $arg = $v[$op];
        $set = [];
        $params = [];
        if ($op === 'disconnect') {
            if ($arg !== true) {
                return [[], []];
            }
            foreach ($r->fields as $c) {
                if (!$m->fields[$c]->optional) {
                    throw new DbError("The change you are trying to make would violate the required relation {$m->name}.{$f->name}", 'known', 'P2014');
                }
                $set[] = $this->q($m->fields[$c]->column) . ' = NULL';
            }
            return [$set, []];
        }
        if ($op === 'update' || $op === 'upsert') {
            $self = $this->rawById($m, $id);
            $tid = [];
            foreach ($r->fields as $i => $c) {
                $tid[$r->references[$i]] = $self[$c];
            }
            $target = $this->rawRows($t, ['where' => $tid, 'take' => 1], '', [], null, $this->nextAlias())[0] ?? null;
            if ($op === 'update' || $target !== null) {
                if ($target === null) {
                    throw DbError::notFound("No {$t->name} record was found for a nested update.");
                }
                $this->updateRow($t, $this->idOf($t, $target), (array)($op === 'update' ? (isset($arg['data']) ? $arg['data'] : $arg) : ($arg['update'] ?? [])));
                return [[], []];
            }
            $arg = $arg['create'] ?? [];
            $op = 'create';
        }
        if ($op === 'delete') {
            $self = $this->rawById($m, $id);
            $tid = [];
            foreach ($r->fields as $i => $c) {
                $tid[$r->references[$i]] = $self[$c];
            }
            $this->deleteMany($t, ['where' => $tid]);
            return [[], []];
        }
        $target = $this->nestedToOne($t, $f, [$op => $arg]);
        foreach ($r->fields as $i => $c) {
            $set[] = $this->q($m->fields[$c]->column) . ' = ?';
            $params[] = $target[$r->references[$i]];
        }
        return [$set, $params];
    }

    public function updateMany(Model $m, array $args): array
    {
        self::allowOnly($args, ['where', 'data', 'limit'], "updateMany on {$m->name}");
        [$set, $params, $rel] = $this->updateSet($m, (array)($args['data'] ?? []));
        if ($rel) {
            throw DbError::validation('updateMany does not accept relations');
        }
        if (!$set) {
            return ['count' => 0];
        }
        $a = $this->nextAlias();
        $w = $this->where($m, $a, $args['where'] ?? null, $params);
        $sub = 'SELECT ' . "{$a}." . $this->q($m->fields[$m->id[0]]->column) . ' FROM ' . $this->q($m->table) . " {$a} WHERE {$w}";
        if ($this->driver === 'mysql') {
            $sub = "SELECT * FROM ({$sub}) {$a}x";
        }
        $n = $this->exec('UPDATE ' . $this->q($m->table) . ' SET ' . implode(', ', $set) . ' WHERE ' . $this->q($m->fields[$m->id[0]]->column) . " IN ({$sub})", $params)->rowCount();
        return ['count' => $n];
    }

    public function upsert(Model $m, array $args): array
    {
        self::allowOnly($args, ['where', 'create', 'update', 'select', 'include'], "upsert on {$m->name}");
        $this->requireUnique($m, $args['where'] ?? null, 'upsert');
        return $this->atomic(function () use ($m, $args) {
            $row = $this->rawUniqueOrNull($m, $args['where']);
            $id = $row === null ? $this->insert($m, (array)($args['create'] ?? [])) : $this->updateRow($m, $this->idOf($m, $row), (array)($args['update'] ?? []));
            return $this->shape($m, [$this->rawById($m, $id)], $args)[0];
        });
    }

    public function delete(Model $m, array $args): array
    {
        self::allowOnly($args, ['where', 'select', 'include'], "delete on {$m->name}");
        $this->requireUnique($m, $args['where'] ?? null, 'delete');
        return $this->atomic(function () use ($m, $args) {
            $row = $this->rawUniqueOrNull($m, $args['where']);
            if ($row === null) {
                throw DbError::notFound('Record to delete does not exist.');
            }
            $out = $this->shape($m, [$row], $args)[0];
            $params = [];
            $w = [];
            foreach ($this->idOf($m, $row) as $c => $v) {
                $w[] = $this->q($m->fields[$c]->column) . ' = ?';
                $params[] = $v;
            }
            $this->exec('DELETE FROM ' . $this->q($m->table) . ' WHERE ' . implode(' AND ', $w), $params);
            return $out;
        });
    }

    public function deleteMany(Model $m, array $args): array
    {
        self::allowOnly($args, ['where', 'limit'], "deleteMany on {$m->name}");
        $params = [];
        $a = $this->nextAlias();
        $w = $this->where($m, $a, $args['where'] ?? null, $params);
        $sub = 'SELECT ' . "{$a}." . $this->q($m->fields[$m->id[0]]->column) . ' FROM ' . $this->q($m->table) . " {$a} WHERE {$w}";
        if ($this->driver === 'mysql') {
            $sub = "SELECT * FROM ({$sub}) {$a}x";
        }
        $n = $this->exec('DELETE FROM ' . $this->q($m->table) . ' WHERE ' . $this->q($m->fields[$m->id[0]]->column) . " IN ({$sub})", $params)->rowCount();
        return ['count' => $n];
    }

    // ------------------------------------------------------------------ 入口

    public function run(string $model, string $action, array $args): mixed
    {
        $m = $this->schema->model($model);
        return match ($action) {
            'findMany' => $this->findMany($m, $args),
            'findFirst' => $this->findFirst($m, $args),
            'findFirstOrThrow' => $this->findFirst($m, $args) ?? throw DbError::notFound("No {$m->name} found"),
            'findUnique' => $this->findUnique($m, $args),
            'findUniqueOrThrow' => $this->findUnique($m, $args) ?? throw DbError::notFound("No {$m->name} found"),
            'count' => $this->count($m, $args),
            'aggregate' => $this->aggregate($m, $args),
            'groupBy' => $this->groupBy($m, $args),
            'create' => $this->create($m, $args),
            'createMany' => $this->createMany($m, $args),
            'update' => $this->update($m, $args),
            'updateMany' => $this->updateMany($m, $args),
            'upsert' => $this->upsert($m, $args),
            'delete' => $this->delete($m, $args),
            'deleteMany' => $this->deleteMany($m, $args),
            default => throw DbError::validation("Unknown operation {$action}"),
        };
    }

    /**
     * 生の SQL(タグ付きテンプレートから組み立てたもの)。
     * @param list<mixed> $params
     */
    public function raw(string $sql, array $params, bool $query): mixed
    {
        $st = $this->exec($sql, $params);
        return $query ? $st->fetchAll() : $st->rowCount();
    }
}

/** TS の Date から受け取った日時(ミリ秒) */
final class DateValue
{
    public function __construct(public float $ms)
    {
    }
}

/** TS の空のオブジェクト {}。json_encode すると {} になる(空の配列 [] と区別するため) */
final class EmptyObject
{
}

/** Json の項目の値(TS に返すとき、配列やオブジェクトとして渡す印) */
final class JsonValue
{
    public function __construct(public mixed $value)
    {
    }
}
