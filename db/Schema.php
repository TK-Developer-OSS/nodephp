<?php
/**
 * DB ドライバのスキーマ。Prisma のスキーマの書式(schema.nodephp)を読み、モデル・列・関連の表にする。
 * 書式と意味は Prisma 互換: model / enum / datasource / generator、@id @unique @default @map @updatedAt @relation、
 * @@id @@unique @@index @@map。データベース固有の型(@db.VarChar など)は読み飛ばす。
 */
declare(strict_types=1);

namespace NodePHP\Db;

final class SchemaError extends \RuntimeException
{
}

final class Field
{
    public string $column;
    public bool $optional = false;
    public bool $list = false;
    public bool $isId = false;
    public bool $isUnique = false;
    public bool $updatedAt = false;
    /** @var array{kind:string,value?:mixed}|null autoincrement / now / uuid / cuid / value / dbgenerated */
    public ?array $default = null;
    /** 'scalar' | 'enum' | 'object' */
    public string $kind = 'scalar';
    /** @var array{name:?string,fields:list<string>,references:list<string>,onDelete:?string,onUpdate:?string}|null */
    public ?array $relationAttr = null;
    /** 解決した関連(object の項目だけ) */
    public ?Relation $relation = null;

    public function __construct(public string $name, public string $type)
    {
        $this->column = $name;
    }
}

final class Relation
{
    /**
     * kind:
     *  'toOne'   この表が外部キーを持つ 1 対 1 / 多対 1(fields → references)
     *  'oneBack' 相手の表が外部キーを持つ 1 対 1 の逆側
     *  'many'    相手の表が外部キーを持つ 1 対多
     *  'm2m'     暗黙の多対多(中間の表 _<name>、列 A・B)
     * @param list<string> $fields この側の項目(toOne)/ 相手側の外部キーの項目(oneBack・many)
     * @param list<string> $references 参照される側の項目
     */
    public function __construct(
        public string $kind,
        public string $name,
        public string $target,
        public array $fields,
        public array $references,
        public ?string $joinTable = null,
        public bool $thisIsA = true,
    ) {
    }
}

final class Model
{
    public string $table;
    /** @var array<string,Field> */
    public array $fields = [];
    /** @var list<string> */
    public array $id = [];
    /** @var list<list<string>> */
    public array $uniques = [];
    /** @var list<list<string>> */
    public array $indexes = [];

    public function __construct(public string $name)
    {
        $this->table = $name;
    }

    public function field(string $name): ?Field
    {
        return $this->fields[$name] ?? null;
    }

    /** @return list<Field> 列を持つ項目(関連の項目を除く) */
    public function scalars(): array
    {
        return array_values(array_filter($this->fields, static fn(Field $f) => $f->kind !== 'object'));
    }
}

final class Schema
{
    public const SCALARS = ['Int', 'BigInt', 'Float', 'Decimal', 'String', 'Boolean', 'DateTime', 'Json', 'Bytes'];

    public string $provider = '';
    public ?string $url = null;
    /** env("X") で書かれていたときの変数名 */
    public ?string $urlEnv = null;
    /** @var array<string,Model> */
    public array $models = [];
    /** @var array<string,list<string>> */
    public array $enums = [];

    public function model(string $name): Model
    {
        if (!isset($this->models[$name])) {
            throw new SchemaError("unknown model '{$name}'");
        }
        return $this->models[$name];
    }

    // ------------------------------------------------------------------ 読み込み

    public static function parseFile(string $file): self
    {
        $src = @file_get_contents($file);
        if ($src === false) {
            throw new SchemaError("schema file not found: {$file}");
        }
        $key = 'nodephp-db-schema:' . md5($src);
        if (function_exists('apcu_enabled') && apcu_enabled()) {
            $hit = apcu_fetch($key, $ok);
            if ($ok && $hit instanceof self) {
                return $hit;
            }
        }
        $s = self::parse($src);
        if (function_exists('apcu_enabled') && apcu_enabled()) {
            apcu_store($key, $s);
        }
        return $s;
    }

    public static function parse(string $src): self
    {
        $s = new self();
        $lines = preg_split('/\R/', $src) ?: [];
        $block = null; // [kind, name]
        $model = null;
        foreach ($lines as $no => $raw) {
            $line = trim(self::stripComment($raw));
            if ($line === '') {
                continue;
            }
            $at = ' (line ' . ($no + 1) . ')';
            if ($block === null) {
                if (!preg_match('/^(model|enum|datasource|generator|view|type)\s+([A-Za-z_][A-Za-z0-9_]*)\s*\{$/', $line, $m)) {
                    throw new SchemaError("unexpected '{$line}'{$at}");
                }
                if ($m[1] === 'view' || $m[1] === 'type') {
                    throw new SchemaError("'{$m[1]}' blocks are not supported{$at}");
                }
                $block = [$m[1], $m[2]];
                if ($m[1] === 'model') {
                    if (isset($s->models[$m[2]])) {
                        throw new SchemaError("model '{$m[2]}' is defined twice{$at}");
                    }
                    $model = $s->models[$m[2]] = new Model($m[2]);
                } elseif ($m[1] === 'enum') {
                    $s->enums[$m[2]] = [];
                }
                continue;
            }
            if ($line === '}') {
                $block = null;
                $model = null;
                continue;
            }
            try {
                match ($block[0]) {
                    'model' => self::modelLine($s, $model, $line),
                    'enum' => self::enumLine($s, $block[1], $line),
                    'datasource' => self::datasourceLine($s, $line),
                    default => null, // generator は読み飛ばす
                };
            } catch (SchemaError $e) {
                throw new SchemaError($e->getMessage() . $at);
            }
        }
        if ($block !== null) {
            throw new SchemaError("block '{$block[1]}' is not closed");
        }
        $s->resolve();
        return $s;
    }

    /**
     * TS のオブジェクトで書いたスキーマ(DB の名前で使うとき)。
     * { datasource?: { provider, url }, enums?: { Role: ['A','B'] },
     *   models: { User: { id: 'Int @id @default(autoincrement())', name: 'String?', '@@map': '"users"' } } }
     * 項目の値は schema.nodephp の 1 行の「型と属性」と同じ書き方。'@@xxx' のキーはブロックの属性(値は括弧の中身)。
     */
    public static function fromArray(array $a): self
    {
        $src = '';
        if (isset($a['datasource']) && is_array($a['datasource'])) {
            $src .= "datasource db {\n";
            foreach (['provider', 'url'] as $k) {
                if (isset($a['datasource'][$k])) {
                    $src .= "  {$k} = " . json_encode((string)$a['datasource'][$k], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
                }
            }
            $src .= "}\n";
        }
        foreach ((array)($a['enums'] ?? []) as $name => $values) {
            $src .= 'enum ' . self::ident((string)$name) . " {\n";
            foreach ((array)$values as $v) {
                $src .= '  ' . self::ident((string)$v) . "\n";
            }
            $src .= "}\n";
        }
        foreach ((array)($a['models'] ?? []) as $name => $fields) {
            if (!is_array($fields)) {
                throw new SchemaError("model '{$name}' must be an object");
            }
            $src .= 'model ' . self::ident((string)$name) . " {\n";
            foreach ($fields as $f => $spec) {
                if (!is_string($spec) || str_contains($spec, "\n") || str_contains($spec, '}')) {
                    throw new SchemaError("bad definition for {$name}.{$f}");
                }
                if (str_starts_with((string)$f, '@@')) {
                    $src .= '  ' . $f . '(' . $spec . ")\n";
                } else {
                    $src .= '  ' . self::ident((string)$f) . ' ' . $spec . "\n";
                }
            }
            $src .= "}\n";
        }
        return self::parse($src);
    }

    private static function ident(string $s): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $s)) {
            throw new SchemaError("bad name '{$s}'");
        }
        return $s;
    }

    private static function stripComment(string $line): string
    {
        // 文字列の中の // は残す
        $out = '';
        $in = false;
        $n = strlen($line);
        for ($i = 0; $i < $n; $i++) {
            $c = $line[$i];
            if ($in) {
                $out .= $c;
                if ($c === '\\' && $i + 1 < $n) {
                    $out .= $line[++$i];
                } elseif ($c === '"') {
                    $in = false;
                }
                continue;
            }
            if ($c === '"') {
                $in = true;
            } elseif ($c === '/' && ($line[$i + 1] ?? '') === '/') {
                break;
            }
            $out .= $c;
        }
        return $out;
    }

    private static function datasourceLine(self $s, string $line): void
    {
        if (!preg_match('/^(\w+)\s*=\s*(.+)$/', $line, $m)) {
            throw new SchemaError("bad datasource line '{$line}'");
        }
        $p = new AttrParser($m[2]);
        $v = $p->value();
        if ($m[1] === 'provider') {
            $s->provider = (string)$v;
        } elseif ($m[1] === 'url') {
            if (is_array($v) && ($v['fn'] ?? '') === 'env') {
                $s->urlEnv = (string)($v['args'][0] ?? '');
            } else {
                $s->url = (string)$v;
            }
        }
    }

    private static function enumLine(self $s, string $enum, string $line): void
    {
        if (str_starts_with($line, '@@')) {
            return; // @@map など
        }
        if (!preg_match('/^([A-Za-z_][A-Za-z0-9_]*)(\s+@.*)?$/', $line, $m)) {
            throw new SchemaError("bad enum value '{$line}'");
        }
        $s->enums[$enum][] = $m[1];
    }

    private static function modelLine(self $s, Model $model, string $line): void
    {
        if (str_starts_with($line, '@@')) {
            $p = new AttrParser($line);
            foreach ($p->attributes() as [$name, $args]) {
                $first = $args[0] ?? ($args['fields'] ?? null);
                match ($name) {
                    '@@map' => $model->table = (string)($args[0] ?? $args['name'] ?? $model->table),
                    '@@id' => $model->id = self::names($first),
                    '@@unique' => $model->uniques[] = self::names($first),
                    '@@index' => $model->indexes[] = self::names($first),
                    default => null, // @@schema などは読み飛ばす
                };
            }
            return;
        }
        if (!preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s+([A-Za-z_][A-Za-z0-9_]*)(\[\])?(\?)?\s*(.*)$/', $line, $m)) {
            throw new SchemaError("bad field '{$line}'");
        }
        if (isset($model->fields[$m[1]])) {
            throw new SchemaError("field '{$m[1]}' is defined twice");
        }
        $f = new Field($m[1], $m[2]);
        $f->list = $m[3] === '[]';
        $f->optional = $m[4] === '?';
        $model->fields[$m[1]] = $f;
        $p = new AttrParser($m[5]);
        foreach ($p->attributes() as [$name, $args]) {
            switch ($name) {
                case '@id':
                    $f->isId = true;
                    $model->id = [$f->name];
                    break;
                case '@unique':
                    $f->isUnique = true;
                    $model->uniques[] = [$f->name];
                    break;
                case '@map':
                    $f->column = (string)($args[0] ?? $args['name'] ?? $f->name);
                    break;
                case '@updatedAt':
                    $f->updatedAt = true;
                    break;
                case '@default':
                    $v = $args[0] ?? null;
                    if (is_array($v) && isset($v['fn'])) {
                        $fn = $v['fn'];
                        if (!in_array($fn, ['autoincrement', 'now', 'uuid', 'cuid', 'dbgenerated', 'nanoid'], true)) {
                            throw new SchemaError("@default({$fn}()) is not supported");
                        }
                        $f->default = ['kind' => $fn === 'nanoid' ? 'cuid' : $fn];
                    } else {
                        $f->default = ['kind' => 'value', 'value' => $v];
                    }
                    break;
                case '@relation':
                    $f->relationAttr = [
                        'name' => isset($args[0]) && is_string($args[0]) ? $args[0] : (isset($args['name']) ? (string)$args['name'] : null),
                        'fields' => self::names($args['fields'] ?? []),
                        'references' => self::names($args['references'] ?? []),
                        'onDelete' => isset($args['onDelete']) ? (string)$args['onDelete'] : null,
                        'onUpdate' => isset($args['onUpdate']) ? (string)$args['onUpdate'] : null,
                    ];
                    break;
                default:
                    if (!str_starts_with($name, '@db.') && $name !== '@ignore' && $name !== '@createdAt') {
                        throw new SchemaError("attribute {$name} is not supported");
                    }
            }
        }
    }

    /** [a, b(sort: Desc)] → ['a', 'b'] */
    private static function names(mixed $v): array
    {
        $out = [];
        foreach ((array)$v as $x) {
            if (is_array($x) && isset($x['fn'])) {
                $out[] = (string)$x['fn'];
            } elseif (is_array($x) && isset($x['ident'])) {
                $out[] = (string)$x['ident'];
            } elseif (is_string($x)) {
                $out[] = $x;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ 関連の解決

    private function resolve(): void
    {
        foreach ($this->models as $m) {
            foreach ($m->fields as $f) {
                if (in_array($f->type, self::SCALARS, true)) {
                    $f->kind = 'scalar';
                    if ($f->list) {
                        throw new SchemaError("{$m->name}.{$f->name}: scalar lists are not supported");
                    }
                } elseif (isset($this->enums[$f->type])) {
                    $f->kind = 'enum';
                } elseif (isset($this->models[$f->type])) {
                    $f->kind = 'object';
                } else {
                    throw new SchemaError("{$m->name}.{$f->name}: unknown type '{$f->type}'");
                }
            }
            if (!$m->id) {
                throw new SchemaError("model {$m->name} has no @id or @@id");
            }
            foreach ([$m->id, ...$m->uniques, ...$m->indexes] as $cols) {
                foreach ($cols as $c) {
                    if (($m->fields[$c] ?? null)?->kind === 'object' || !isset($m->fields[$c])) {
                        throw new SchemaError("{$m->name}: unknown field '{$c}' in an index");
                    }
                }
            }
        }
        foreach ($this->models as $m) {
            foreach ($m->fields as $f) {
                if ($f->kind === 'object' && $f->relation === null) {
                    $this->resolveRelation($m, $f);
                }
            }
        }
    }

    private static function relationName(Model $a, Field $f, string $b): string
    {
        if ($f->relationAttr !== null && $f->relationAttr['name'] !== null) {
            return $f->relationAttr['name'];
        }
        $pair = [$a->name, $b];
        sort($pair, SORT_STRING);
        return $pair[0] . 'To' . $pair[1];
    }

    private function resolveRelation(Model $m, Field $f): void
    {
        $t = $this->models[$f->type];
        $name = self::relationName($m, $f, $t->name);
        $opp = null;
        foreach ($t->fields as $g) {
            if ($g->kind === 'object' && $g->type === $m->name && $g !== $f && self::relationName($t, $g, $m->name) === $name) {
                $opp = $g;
                break;
            }
        }
        if ($opp === null) {
            throw new SchemaError("{$m->name}.{$f->name}: the opposite relation field on {$t->name} is missing");
        }
        $mine = $f->relationAttr['fields'] ?? [];
        $theirs = $opp->relationAttr['fields'] ?? [];
        if ($mine) {
            $refs = $f->relationAttr['references'];
            if (count($refs) !== count($mine)) {
                throw new SchemaError("{$m->name}.{$f->name}: fields and references must have the same length");
            }
            foreach ($mine as $c) {
                if (!isset($m->fields[$c]) || $m->fields[$c]->kind === 'object') {
                    throw new SchemaError("{$m->name}.{$f->name}: unknown field '{$c}' in fields");
                }
            }
            foreach ($refs as $c) {
                if (!isset($t->fields[$c]) || $t->fields[$c]->kind === 'object') {
                    throw new SchemaError("{$m->name}.{$f->name}: unknown field '{$c}' in references");
                }
            }
            $f->relation = new Relation('toOne', $name, $t->name, $mine, $refs);
            $opp->relation = new Relation($opp->list ? 'many' : 'oneBack', $name, $m->name, $mine, $refs);
            return;
        }
        if ($theirs) {
            $this->resolveRelation($t, $opp);
            return;
        }
        if ($f->list && $opp->list) {
            if (count($m->id) !== 1 || count($t->id) !== 1) {
                throw new SchemaError("{$m->name}.{$f->name}: implicit many-to-many needs single-field ids");
            }
            $pair = [$m->name, $t->name];
            sort($pair, SORT_STRING);
            $join = '_' . $name;
            $f->relation = new Relation('m2m', $name, $t->name, [], [], $join, $pair[0] === $m->name);
            $opp->relation = new Relation('m2m', $name, $m->name, [], [], $join, $pair[0] === $t->name);
            if ($m->name === $t->name) {
                throw new SchemaError("{$m->name}.{$f->name}: self many-to-many is not supported");
            }
            return;
        }
        throw new SchemaError("{$m->name}.{$f->name}: one side of the relation needs @relation(fields: [...], references: [...])");
    }
}

/** 属性と値の小さな読み取り器。@name(args) の並び、"文字列"、数値、識別子、関数呼び出し、[配列]、name: value。 */
final class AttrParser
{
    private int $i = 0;
    private int $n;

    public function __construct(private string $s)
    {
        $this->n = strlen($s);
    }

    /** @return list<array{0:string,1:array}> */
    public function attributes(): array
    {
        $out = [];
        while (true) {
            $this->ws();
            if ($this->i >= $this->n) {
                return $out;
            }
            if ($this->s[$this->i] !== '@') {
                throw new SchemaError("unexpected '" . substr($this->s, $this->i) . "'");
            }
            $start = $this->i;
            $this->i++;
            if (($this->s[$this->i] ?? '') === '@') {
                $this->i++;
            }
            while ($this->i < $this->n && preg_match('/[A-Za-z0-9_.]/', $this->s[$this->i])) {
                $this->i++;
            }
            $name = substr($this->s, $start, $this->i - $start);
            $args = [];
            $this->ws();
            if (($this->s[$this->i] ?? '') === '(') {
                $args = $this->args();
            }
            $out[] = [$name, $args];
        }
    }

    /** ( ... ) の中身。位置の引数は 0,1,…、名前つきは name => 値。 */
    private function args(): array
    {
        $this->expect('(');
        $args = [];
        $pos = 0;
        $this->ws();
        if (($this->s[$this->i] ?? '') === ')') {
            $this->i++;
            return $args;
        }
        while (true) {
            $this->ws();
            if (preg_match('/\G([A-Za-z_][A-Za-z0-9_]*)\s*:/A', $this->s, $m, 0, $this->i)) {
                $this->i += strlen($m[0]);
                $args[$m[1]] = $this->value();
            } else {
                $args[$pos++] = $this->value();
            }
            $this->ws();
            $c = $this->s[$this->i] ?? '';
            if ($c === ',') {
                $this->i++;
                continue;
            }
            $this->expect(')');
            return $args;
        }
    }

    public function value(): mixed
    {
        $this->ws();
        $c = $this->s[$this->i] ?? '';
        if ($c === '"') {
            return $this->string();
        }
        if ($c === '[') {
            $this->i++;
            $list = [];
            $this->ws();
            if (($this->s[$this->i] ?? '') === ']') {
                $this->i++;
                return $list;
            }
            while (true) {
                $list[] = $this->value();
                $this->ws();
                $d = $this->s[$this->i] ?? '';
                if ($d === ',') {
                    $this->i++;
                    continue;
                }
                $this->expect(']');
                return $list;
            }
        }
        if (preg_match('/\G-?\d+(\.\d+)?/A', $this->s, $m, 0, $this->i)) {
            $this->i += strlen($m[0]);
            return isset($m[1]) ? (float)$m[0] : (int)$m[0];
        }
        if (preg_match('/\G[A-Za-z_][A-Za-z0-9_.]*/A', $this->s, $m, 0, $this->i)) {
            $this->i += strlen($m[0]);
            $id = $m[0];
            $this->ws();
            if (($this->s[$this->i] ?? '') === '(') {
                $args = $this->args();
                return ['fn' => $id, 'args' => $args];
            }
            return match ($id) {
                'true' => true,
                'false' => false,
                default => $id, // 識別子(項目名・enum の値・Cascade など)
            };
        }
        throw new SchemaError("unexpected '" . substr($this->s, $this->i) . "'");
    }

    private function string(): string
    {
        $this->i++;
        $out = '';
        while ($this->i < $this->n) {
            $c = $this->s[$this->i++];
            if ($c === '"') {
                return $out;
            }
            if ($c === '\\' && $this->i < $this->n) {
                $d = $this->s[$this->i++];
                $out .= match ($d) {
                    'n' => "\n",
                    't' => "\t",
                    default => $d,
                };
                continue;
            }
            $out .= $c;
        }
        throw new SchemaError('string is not closed');
    }

    private function ws(): void
    {
        while ($this->i < $this->n && ctype_space($this->s[$this->i])) {
            $this->i++;
        }
    }

    private function expect(string $c): void
    {
        $this->ws();
        if (($this->s[$this->i] ?? '') !== $c) {
            throw new SchemaError("'{$c}' is expected near '" . substr($this->s, $this->i, 20) . "'");
        }
        $this->i++;
    }
}
