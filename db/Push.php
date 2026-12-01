<?php
/**
 * db push(Prisma 互換): スキーマに合わせて、足りない表・列・索引・外部キーを作る。消すことはしない。
 * 表・索引・制約の名前の付け方は Prisma と同じ(Table_col_key / Table_col_idx / Table_col_fkey / _Relation)。
 */
declare(strict_types=1);

namespace NodePHP\Db;

final class Push
{
    public function __construct(private Client $c)
    {
    }

    /** @return list<string> 実行する SQL */
    public function plan(): array
    {
        $s = $this->c->schema;
        $tables = $this->existingTables();
        $indexes = $this->existingIndexes();
        $create = [];
        $later = [];
        foreach ($s->models as $m) {
            if (!isset($tables[strtolower($m->table)])) {
                [$sql, $fks] = $this->createTable($m);
                $create[] = $sql;
                array_push($later, ...$fks);
                continue;
            }
            $cols = $this->existingColumns($m->table);
            foreach ($m->scalars() as $f) {
                if (!isset($cols[strtolower($f->column)])) {
                    $create[] = 'ALTER TABLE ' . $this->c->q($m->table) . ' ADD COLUMN ' . $this->columnDef($m, $f, false);
                }
            }
        }
        foreach ($s->models as $m) {
            foreach ($m->uniques as $cols) {
                if (count($cols) === 1 && $m->fields[$cols[0]]->isId) {
                    continue;
                }
                $name = $m->table . '_' . implode('_', array_map(fn($c) => $m->fields[$c]->column, $cols)) . '_key';
                if (!isset($indexes[strtolower($name)])) {
                    $later[] = 'CREATE UNIQUE INDEX ' . $this->c->q($name) . ' ON ' . $this->c->q($m->table) . '(' . $this->colList($m, $cols) . ')';
                }
            }
            foreach ($m->indexes as $cols) {
                $name = $m->table . '_' . implode('_', array_map(fn($c) => $m->fields[$c]->column, $cols)) . '_idx';
                if (!isset($indexes[strtolower($name)])) {
                    $later[] = 'CREATE INDEX ' . $this->c->q($name) . ' ON ' . $this->c->q($m->table) . '(' . $this->colList($m, $cols) . ')';
                }
            }
            foreach ($m->fields as $f) {
                $r = $f->relation;
                if ($r === null || $r->kind !== 'm2m' || !$r->thisIsA || isset($tables[strtolower($r->joinTable)])) {
                    continue;
                }
                $tables[strtolower($r->joinTable)] = true;
                [$sql, $fks, $idx] = $this->joinTable($m, $s->model($r->target), $r->joinTable);
                $create[] = $sql;
                array_push($later, ...$fks, ...$idx);
            }
        }
        return [...$create, ...$later];
    }

    /** @return list<string> 実行した SQL */
    public function apply(): array
    {
        $plan = $this->plan();
        foreach ($plan as $sql) {
            $this->c->exec($sql);
        }
        return $plan;
    }

    private function colList(Model $m, array $cols): string
    {
        return implode(', ', array_map(fn($c) => $this->c->q($m->fields[$c]->column), $cols));
    }

    /** @return array{0:string,1:list<string>} CREATE TABLE と、あとで足す外部キー */
    private function createTable(Model $m): array
    {
        $lines = [];
        $singleAutoPk = count($m->id) === 1 && ($m->fields[$m->id[0]]->default['kind'] ?? '') === 'autoincrement';
        foreach ($m->scalars() as $f) {
            $lines[] = '    ' . $this->columnDef($m, $f, $singleAutoPk && $f->name === $m->id[0]);
        }
        if (!($singleAutoPk && $this->c->driver === 'sqlite')) {
            $lines[] = '    CONSTRAINT ' . $this->c->q($m->table . '_pkey') . ' PRIMARY KEY (' . $this->colList($m, $m->id) . ')';
        }
        $fks = [];
        foreach ($m->fields as $f) {
            if ($f->relation === null || $f->relation->kind !== 'toOne') {
                continue;
            }
            $fk = $this->foreignKey($m, $f);
            if ($this->c->driver === 'sqlite') {
                $lines[] = '    ' . $fk;
            } else {
                $fks[] = 'ALTER TABLE ' . $this->c->q($m->table) . ' ADD ' . $fk;
            }
        }
        return ['CREATE TABLE ' . $this->c->q($m->table) . " (\n" . implode(",\n", $lines) . "\n)", $fks];
    }

    private function foreignKey(Model $m, Field $f): string
    {
        $r = $f->relation;
        $t = $this->c->schema->model($r->target);
        $optional = false;
        foreach ($r->fields as $c) {
            $optional = $optional || $m->fields[$c]->optional;
        }
        $onDelete = $f->relationAttr['onDelete'] ?? ($optional ? 'SetNull' : 'Restrict');
        $onUpdate = $f->relationAttr['onUpdate'] ?? 'Cascade';
        $act = static fn(string $a) => match ($a) {
            'Cascade' => 'CASCADE',
            'SetNull' => 'SET NULL',
            'SetDefault' => 'SET DEFAULT',
            'NoAction' => 'NO ACTION',
            default => 'RESTRICT',
        };
        $name = $m->table . '_' . implode('_', array_map(fn($c) => $m->fields[$c]->column, $r->fields)) . '_fkey';
        return 'CONSTRAINT ' . $this->c->q($name) . ' FOREIGN KEY (' . $this->colList($m, $r->fields) . ') REFERENCES ' . $this->c->q($t->table)
            . ' (' . $this->colList($t, $r->references) . ') ON DELETE ' . $act($onDelete) . ' ON UPDATE ' . $act($onUpdate);
    }

    private function columnDef(Model $m, Field $f, bool $autoPk): string
    {
        $d = $this->c->driver;
        $type = $this->sqlType($f);
        if ($autoPk) {
            return match ($d) {
                'sqlite' => $this->c->q($f->column) . ' INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT',
                'pgsql' => $this->c->q($f->column) . ($f->type === 'BigInt' ? ' BIGSERIAL' : ' SERIAL') . ' NOT NULL',
                default => $this->c->q($f->column) . ' ' . $type . ' NOT NULL AUTO_INCREMENT',
            };
        }
        $out = $this->c->q($f->column) . ' ' . $type . ($f->optional ? '' : ' NOT NULL');
        if (($f->default['kind'] ?? '') === 'value') {
            $out .= ' DEFAULT ' . $this->literal($f, $f->default['value']);
        }
        return $out;
    }

    private function literal(Field $f, mixed $v): string
    {
        if (is_bool($v)) {
            return $this->c->driver === 'pgsql' ? ($v ? 'true' : 'false') : ($v ? '1' : '0');
        }
        if (is_int($v) || is_float($v)) {
            return (string)$v;
        }
        return "'" . str_replace("'", "''", (string)$v) . "'";
    }

    private function sqlType(Field $f): string
    {
        $d = $this->c->driver;
        if ($f->kind === 'enum') {
            return $d === 'mysql' ? 'VARCHAR(191)' : 'TEXT';
        }
        return match ($d) {
            'sqlite' => match ($f->type) {
                'Int' => 'INTEGER', 'BigInt' => 'BIGINT', 'Float' => 'REAL', 'Decimal' => 'DECIMAL',
                'Boolean' => 'BOOLEAN', 'DateTime' => 'DATETIME', 'Json' => 'JSONB', 'Bytes' => 'BLOB', default => 'TEXT',
            },
            'pgsql' => match ($f->type) {
                'Int' => 'INTEGER', 'BigInt' => 'BIGINT', 'Float' => 'DOUBLE PRECISION', 'Decimal' => 'DECIMAL(65,30)',
                'Boolean' => 'BOOLEAN', 'DateTime' => 'TIMESTAMP(3)', 'Json' => 'JSONB', 'Bytes' => 'BYTEA', default => 'TEXT',
            },
            default => match ($f->type) {
                'Int' => 'INTEGER', 'BigInt' => 'BIGINT', 'Float' => 'DOUBLE', 'Decimal' => 'DECIMAL(65,30)',
                'Boolean' => 'BOOLEAN', 'DateTime' => 'DATETIME(3)', 'Json' => 'JSON', 'Bytes' => 'LONGBLOB', default => 'VARCHAR(191)',
            },
        };
    }

    /** @return array{0:string,1:list<string>,2:list<string>} */
    private function joinTable(Model $a, Model $b, string $name): array
    {
        $fa = $a->fields[$a->id[0]];
        $fb = $b->fields[$b->id[0]];
        $q = fn($x) => $this->c->q($x);
        $fkA = 'CONSTRAINT ' . $q($name . '_A_fkey') . ' FOREIGN KEY (' . $q('A') . ') REFERENCES ' . $q($a->table) . ' (' . $q($fa->column) . ') ON DELETE CASCADE ON UPDATE CASCADE';
        $fkB = 'CONSTRAINT ' . $q($name . '_B_fkey') . ' FOREIGN KEY (' . $q('B') . ') REFERENCES ' . $q($b->table) . ' (' . $q($fb->column) . ') ON DELETE CASCADE ON UPDATE CASCADE';
        $lines = ['    ' . $q('A') . ' ' . $this->sqlType($fa) . ' NOT NULL', '    ' . $q('B') . ' ' . $this->sqlType($fb) . ' NOT NULL'];
        $fks = [];
        if ($this->c->driver === 'sqlite') {
            $lines[] = '    ' . $fkA;
            $lines[] = '    ' . $fkB;
        } else {
            $fks[] = 'ALTER TABLE ' . $q($name) . ' ADD ' . $fkA;
            $fks[] = 'ALTER TABLE ' . $q($name) . ' ADD ' . $fkB;
        }
        $idx = [
            'CREATE UNIQUE INDEX ' . $q($name . '_AB_unique') . ' ON ' . $q($name) . '(' . $q('A') . ', ' . $q('B') . ')',
            'CREATE INDEX ' . $q($name . '_B_index') . ' ON ' . $q($name) . '(' . $q('B') . ')',
        ];
        return ['CREATE TABLE ' . $q($name) . " (\n" . implode(",\n", $lines) . "\n)", $fks, $idx];
    }

    // ------------------------------------------------------------------ 今ある表を調べる

    /** @return array<string,true> 小文字の表名 */
    private function existingTables(): array
    {
        $sql = match ($this->c->driver) {
            'sqlite' => "SELECT name FROM sqlite_master WHERE type = 'table'",
            'pgsql' => 'SELECT table_name AS name FROM information_schema.tables WHERE table_schema = current_schema()',
            default => 'SELECT table_name AS name FROM information_schema.tables WHERE table_schema = DATABASE()',
        };
        $out = [];
        foreach ($this->c->exec($sql)->fetchAll() as $r) {
            $out[strtolower((string)($r['name'] ?? $r['NAME'] ?? reset($r)))] = true;
        }
        return $out;
    }

    /** @return array<string,true> */
    private function existingColumns(string $table): array
    {
        $out = [];
        if ($this->c->driver === 'sqlite') {
            foreach ($this->c->exec('PRAGMA table_info(' . $this->c->q($table) . ')')->fetchAll() as $r) {
                $out[strtolower((string)$r['name'])] = true;
            }
            return $out;
        }
        $schema = $this->c->driver === 'pgsql' ? 'current_schema()' : 'DATABASE()';
        foreach ($this->c->exec("SELECT column_name AS name FROM information_schema.columns WHERE table_schema = {$schema} AND table_name = ?", [$table])->fetchAll() as $r) {
            $out[strtolower((string)($r['name'] ?? reset($r)))] = true;
        }
        return $out;
    }

    /** @return array<string,true> */
    private function existingIndexes(): array
    {
        $sql = match ($this->c->driver) {
            'sqlite' => "SELECT name FROM sqlite_master WHERE type = 'index'",
            'pgsql' => 'SELECT indexname AS name FROM pg_indexes WHERE schemaname = current_schema()',
            default => 'SELECT DISTINCT index_name AS name FROM information_schema.statistics WHERE table_schema = DATABASE()',
        };
        $out = [];
        foreach ($this->c->exec($sql)->fetchAll() as $r) {
            $out[strtolower((string)($r['name'] ?? reset($r)))] = true;
        }
        return $out;
    }
}
