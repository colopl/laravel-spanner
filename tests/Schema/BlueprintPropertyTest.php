<?php

/**
 * Copyright 2019 Colopl Inc. All Rights Reserved.
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *     http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 */

namespace Colopl\Spanner\Tests\Schema;

use Colopl\Spanner\Connection;
use Colopl\Spanner\Schema\Blueprint;
use Colopl\Spanner\Tests\TestCase;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Google\Cloud\Spanner\Date;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Throwable;

/**
 * Property test for Schema\Grammar through the Blueprint API.
 * Kept apart from BlueprintTest because most of it is the generator and shrinker.
 *
 * A table spec is a plain array:
 *  - columns: list of {name, type, length, nullable, invisible, hasDefault, default}
 *  - primary: list of column names
 *  - indexes: list of {columns, unique, nullFiltered}
 *  - interleave: whether the table is interleaved in a parent (adds a `pid` key column)
 *  - alter: {add: column|null, dropColumn: name|null, dropIndex: position|null}
 *
 * @phpstan-type ColumnSpec array{name: string, type: string, length: int|'max'|null, nullable: bool, invisible: bool, hasDefault: bool, default: mixed}
 * @phpstan-type IndexSpec array{columns: list<string>, unique: bool, nullFiltered: bool}
 * @phpstan-type AlterSpec array{add: ColumnSpec|null, dropColumn: string|null, dropIndex: int|null}
 * @phpstan-type TableSpec array{columns: list<ColumnSpec>, primary: list<string>, indexes: list<IndexSpec>, interleave: bool, alter: AlterSpec}
 */
class BlueprintPropertyTest extends TestCase
{
    private const KEY_TYPES = ['integer', 'string', 'uuid', 'boolean', 'date'];

    private const TYPES = [
        'integer', 'float', 'decimal', 'string', 'text', 'uuid', 'binary', 'json', 'boolean', 'date', 'timestamp',
        'integerArray', 'booleanArray', 'floatArray', 'decimalArray', 'stringArray', 'dateArray', 'timestampArray',
    ];

    /** Types the test can insert a value for, so a NOT NULL column of them needs no default. */
    private const SIMPLE_TYPES = ['integer', 'float', 'string', 'text', 'uuid', 'boolean'];

    /** Types Grammar::formatDefaultValue() has no literal for. */
    private const NO_DEFAULT_TYPES = ['binary', 'json'];

    private const PARENT_ID = '00000000-0000-4000-8000-000000000000';

    private int $tableCounter = 0;

    private string $parentTable = '';

    protected function getDefaultConnection(): Connection
    {
        $conn = parent::getDefaultConnection();
        $conn->useDefaultSchemaGrammar();
        return $conn;
    }

    /**
     * Property: for a random valid blueprint, the generated DDL is accepted by the emulator,
     * introspection (columns, indexes, parent table) matches the blueprint, a row inserted with
     * only the required columns reads back the declared defaults, and the same holds after
     * an alter (add column, drop column, drop index).
     */
    public function testRandomBlueprintsRoundTrip(): void
    {
        $seed = 20261217;
        $cases = 50;
        $random = new Randomizer(new Mt19937($seed));
        $conn = $this->getDefaultConnection();
        $schema = $conn->getSchemaBuilder();

        $this->parentTable = $this->generateTableName('PbtParent');
        $schema->create($this->parentTable, function (Blueprint $table) {
            $table->uuid('pid')->primary();
        });
        $conn->table($this->parentTable)->insert(['pid' => self::PARENT_ID]);

        try {
            for ($i = 0; $i < $cases; $i++) {
                $spec = $this->randomSpec($random);
                if ($this->runCase($conn, $spec) === null) {
                    continue;
                }
                $spec = $this->shrinkSpec($conn, $spec);
                $this->fail(sprintf(
                    "seed %d, case %d: %s\nspec: %s",
                    $seed,
                    $i,
                    $this->runCase($conn, $spec),
                    $this->describeSpec($spec),
                ));
            }
        } finally {
            $schema->dropIfExists($this->parentTable);
        }

        $this->addToAssertionCount($cases);
    }

    /**
     * @return TableSpec
     */
    private function randomSpec(Randomizer $random): array
    {
        $columns = [];
        $primary = [];

        $interleave = $random->getInt(0, 3) === 0;
        if ($interleave) {
            $columns[] = $this->makeColumn('pid', 'uuid', null, false, false);
            $primary[] = 'pid';
        }

        $keyCount = $random->getInt(1, 2);
        for ($k = 0; $k < $keyCount; $k++) {
            $type = $this->pick($random, self::KEY_TYPES);
            $length = $type === 'string' ? $random->getInt(1, 64) : null;
            $columns[] = $this->makeColumn("k{$k}", $type, $length, $random->getInt(0, 3) === 0, false);
            $primary[] = "k{$k}";
        }

        $count = $random->getInt(0, 6);
        for ($c = 0; $c < $count; $c++) {
            $columns[] = $this->randomColumn($random, "c{$c}");
        }

        $indexable = [];
        foreach ($columns as $column) {
            if (!str_ends_with($column['type'], 'Array') && $column['type'] !== 'json') {
                $indexable[] = $column['name'];
            }
        }
        $indexes = [];
        $indexCount = $random->getInt(0, 2);
        for ($x = 0; $x < $indexCount; $x++) {
            $picked = $random->pickArrayKeys(array_flip($indexable), min(count($indexable), $random->getInt(1, 2)));
            $indexes[] = [
                'columns' => array_values(array_map('strval', $random->shuffleArray($picked))),
                'unique' => $random->getInt(0, 1) === 1,
                'nullFiltered' => $random->getInt(0, 2) === 0,
            ];
        }

        $droppable = [];
        foreach ($columns as $column) {
            if (!in_array($column['name'], $primary, true) && !$this->isIndexed($indexes, $column['name'])) {
                $droppable[] = $column['name'];
            }
        }

        return [
            'columns' => $columns,
            'primary' => $primary,
            'indexes' => $indexes,
            'interleave' => $interleave,
            'alter' => [
                // a column added to a table with rows must be nullable or have a default
                'add' => $random->getInt(0, 1) === 1 ? $this->randomColumn($random, 'a0', true) : null,
                'dropColumn' => $droppable !== [] && $random->getInt(0, 1) === 1 ? $this->pick($random, $droppable) : null,
                'dropIndex' => $indexes !== [] && $random->getInt(0, 1) === 1 ? $random->getInt(0, count($indexes) - 1) : null,
            ],
        ];
    }

    /**
     * @return ColumnSpec
     */
    private function randomColumn(Randomizer $random, string $name, bool $mustBeFillable = false): array
    {
        $type = $this->pick($random, self::TYPES);
        $length = null;
        if (in_array($type, ['string', 'stringArray', 'binary'], true)) {
            $length = match ($random->getInt(0, 2)) {
                0 => null,
                1 => 'max',
                default => $random->getInt(1, 64),
            };
        }

        $canDefault = !in_array($type, self::NO_DEFAULT_TYPES, true);
        $nullable = !$canDefault || $random->getInt(0, 1) === 1;
        $hasDefault = $canDefault && ($random->getInt(0, 1) === 1
            || (!$nullable && ($mustBeFillable || !in_array($type, self::SIMPLE_TYPES, true))));

        $column = $this->makeColumn($name, $type, $length, $nullable, $random->getInt(0, 4) === 0);
        if ($hasDefault) {
            $column['hasDefault'] = true;
            $column['default'] = $this->randomValue($random, $type, $length);
        }
        return $column;
    }

    /**
     * @param int|'max'|null $length
     * @return ColumnSpec
     */
    private function makeColumn(string $name, string $type, int|string|null $length, bool $nullable, bool $invisible): array
    {
        return [
            'name' => $name,
            'type' => $type,
            'length' => $length,
            'nullable' => $nullable,
            'invisible' => $invisible,
            'hasDefault' => false,
            'default' => null,
        ];
    }

    /**
     * @param int|'max'|null $length
     */
    private function randomValue(Randomizer $random, string $type, int|string|null $length): mixed
    {
        if (str_ends_with($type, 'Array')) {
            $values = [];
            $count = $random->getInt(0, 3);
            for ($i = 0; $i < $count; $i++) {
                $values[] = $this->randomValue($random, substr($type, 0, -5), $length);
            }
            return $values;
        }

        switch ($type) {
            case 'integer':
                return $random->getInt(0, 1) === 0 ? $random->getInt(-100, 100) : $random->getInt(PHP_INT_MIN, PHP_INT_MAX);
            case 'float':
                return match ($random->getInt(0, 3)) {
                    0 => (float) $random->getInt(-100, 100),
                    1 => $random->getFloat(-1000, 1000),
                    2 => $random->getFloat(-1, 1) * 1e300,
                    default => $random->getFloat(-1, 1) * 1e-300,
                };
            case 'decimal':
                // canonical NUMERIC text: no leading zeros, no trailing fractional zeros, at most 29.9 digits
                $integer = (string) $random->getInt(0, 9);
                $digits = $random->getInt(0, 28);
                for ($i = 0; $i < $digits && $integer !== '0'; $i++) {
                    $integer .= (string) $random->getInt(0, 9);
                }
                $fraction = '';
                $places = $random->getInt(0, 9);
                for ($i = 0; $i < $places; $i++) {
                    $fraction .= (string) $random->getInt(0, 9);
                }
                $fraction = rtrim($fraction, '0');
                $value = $integer . ($fraction !== '' ? '.' . $fraction : '');
                return $value !== '0' && $random->getInt(0, 1) === 1 ? '-' . $value : $value;
            case 'string':
            case 'text':
            case 'uuid':
                $chars = ['a', 'Z', '0', ' ', '%', '\\', "'", '"', '`', "\n", "\r", "\t", "\0", "\x01", 'é', '日', '😀'];
                $max = is_int($length) ? min($length, 6) : 6;
                $string = '';
                $size = $random->getInt(0, $max);
                for ($i = 0; $i < $size; $i++) {
                    $string .= $this->pick($random, $chars);
                }
                return $string;
            case 'boolean':
                return $random->getInt(0, 1) === 1;
            case 'date':
                $date = sprintf('%04d-%02d-%02d', $random->getInt(1900, 2100), $random->getInt(1, 12), $random->getInt(1, 28));
                return $random->getInt(0, 1) === 1 ? $date : new DateTimeImmutable($date);
            case 'timestamp':
                $time = DateTimeImmutable::createFromFormat(
                    'U.u',
                    $random->getInt(0, 4102444800) . '.' . sprintf('%06d', $random->getInt(0, 999999)),
                );
                assert($time instanceof DateTimeImmutable);
                return $time->setTimezone(new DateTimeZone($this->pick($random, ['UTC', '+09:00', '-05:30'])));
        }
        $this->fail("no value generator for {$type}");
    }

    /**
     * @param TableSpec $spec
     * @return string|null why the case failed, or null when it passed
     */
    private function runCase(Connection $conn, array $spec): ?string
    {
        $schema = $conn->getSchemaBuilder();
        $table = $this->generateTableName('Pbt') . '_' . $this->tableCounter++;

        try {
            $schema->create($table, function (Blueprint $blueprint) use ($spec, $table) {
                foreach ($spec['columns'] as $column) {
                    $this->addColumn($blueprint, $column);
                }
                $blueprint->primary($spec['primary']);
                if ($spec['interleave']) {
                    $blueprint->interleaveInParent($this->parentTable);
                }
                foreach ($spec['indexes'] as $position => $index) {
                    $this->addIndex($blueprint, $table, $position, $index);
                }
            });

            $failure = $this->compareSchema($conn, $table, $spec['columns'], $spec['primary'], $spec['indexes'], $spec['interleave']);
            if ($failure !== null) {
                return 'after create: ' . $failure;
            }

            $row = [];
            foreach ($spec['columns'] as $column) {
                if ($column['name'] === 'pid') {
                    $row['pid'] = self::PARENT_ID;
                } elseif (in_array($column['name'], $spec['primary'], true)) {
                    $row[$column['name']] = $this->keyValue($column);
                } elseif (!$column['nullable'] && !$column['hasDefault']) {
                    $row[$column['name']] = $this->fillValue($column);
                }
            }
            $conn->table($table)->insert($row);

            $failure = $this->compareRow($conn, $table, $spec['columns'], array_keys($row));
            if ($failure !== null) {
                return 'after insert: ' . $failure;
            }

            $alter = $spec['alter'];
            if ($alter['add'] === null && $alter['dropColumn'] === null && $alter['dropIndex'] === null) {
                return null;
            }

            $schema->table($table, function (Blueprint $blueprint) use ($alter, $table) {
                if ($alter['add'] !== null) {
                    $this->addColumn($blueprint, $alter['add']);
                }
                if ($alter['dropIndex'] !== null) {
                    $blueprint->dropIndex($this->indexName($table, $alter['dropIndex']));
                }
                if ($alter['dropColumn'] !== null) {
                    $blueprint->dropColumn($alter['dropColumn']);
                }
            });

            $columns = [];
            foreach ($spec['columns'] as $column) {
                if ($column['name'] !== $alter['dropColumn']) {
                    $columns[] = $column;
                }
            }
            if ($alter['add'] !== null) {
                $columns[] = $alter['add'];
            }
            $indexes = $spec['indexes'];
            if ($alter['dropIndex'] !== null) {
                $indexes[$alter['dropIndex']] = null;
            }

            $failure = $this->compareSchema($conn, $table, $columns, $spec['primary'], $indexes, $spec['interleave']);
            if ($failure !== null) {
                return 'after alter: ' . $failure;
            }
            $failure = $this->compareRow($conn, $table, $columns, array_keys($row));
            if ($failure !== null) {
                return 'after alter: ' . $failure;
            }
            return null;
        } catch (Throwable $e) {
            return $e::class . ': ' . $e->getMessage();
        } finally {
            $this->dropTable($conn, $table);
        }
    }

    /**
     * @param ColumnSpec $column
     */
    private function addColumn(Blueprint $blueprint, array $column): void
    {
        $name = $column['name'];
        $length = $column['length'];
        $definition = match ($column['type']) {
            'integer' => $blueprint->integer($name),
            'float' => $blueprint->float($name),
            'decimal' => $blueprint->decimal($name),
            'string' => $blueprint->string($name, $length),
            'text' => $blueprint->text($name),
            'uuid' => $blueprint->uuid($name),
            'binary' => $blueprint->binary($name, $length),
            'json' => $blueprint->json($name),
            'boolean' => $blueprint->boolean($name),
            'date' => $blueprint->date($name),
            'timestamp' => $blueprint->timestamp($name),
            'integerArray' => $blueprint->integerArray($name),
            'booleanArray' => $blueprint->booleanArray($name),
            'floatArray' => $blueprint->floatArray($name),
            'decimalArray' => $blueprint->decimalArray($name),
            'stringArray' => $blueprint->stringArray($name, $length),
            'dateArray' => $blueprint->dateArray($name),
            'timestampArray' => $blueprint->timestampArray($name),
            default => $this->fail("unknown type {$column['type']}"),
        };
        if ($column['nullable']) {
            $definition->nullable();
        }
        if ($column['invisible']) {
            $definition->invisible();
        }
        if ($column['hasDefault']) {
            $definition->default($column['default']);
        }
    }

    /**
     * @param IndexSpec $index
     */
    private function addIndex(Blueprint $blueprint, string $table, int $position, array $index): void
    {
        $name = $this->indexName($table, $position);
        $definition = $index['unique']
            ? $blueprint->unique($index['columns'], $name)
            : $blueprint->index($index['columns'], $name);
        if ($index['nullFiltered']) {
            $definition->nullFiltered();
        }
    }

    private function indexName(string $table, int $position): string
    {
        return "{$table}_i{$position}";
    }

    /**
     * @param list<ColumnSpec> $columns
     * @param list<string> $primary
     * @param array<int, IndexSpec|null> $indexes null marks a dropped index
     */
    private function compareSchema(Connection $conn, string $table, array $columns, array $primary, array $indexes, bool $interleave): ?string
    {
        $schema = $conn->getSchemaBuilder();

        $expected = [];
        foreach ($columns as $column) {
            $expected[] = [$column['name'], $this->expectedType($column), $column['nullable']];
        }
        $actual = [];
        foreach ($schema->getColumns($table) as $column) {
            $actual[] = [$column['name'], $column['type'], $column['nullable']];
        }
        if ($actual !== $expected) {
            return 'columns ' . json_encode($actual) . ' expected ' . json_encode($expected);
        }

        $expected = ['PRIMARY_KEY' => [$primary, true]];
        foreach ($indexes as $position => $index) {
            if ($index !== null) {
                $expected[$this->indexName($table, $position)] = [$index['columns'], $index['unique']];
            }
        }
        $actual = [];
        foreach ($schema->getIndexes($table) as $index) {
            $actual[$index['name']] = [$index['columns'], $index['unique']];
        }
        ksort($expected);
        ksort($actual);
        if ($actual !== $expected) {
            return 'indexes ' . json_encode($actual) . ' expected ' . json_encode($expected);
        }

        foreach ($schema->getTables() as $info) {
            if ($info['name'] === $table) {
                $parent = $info['parent'] ?: null;
                $expectedParent = $interleave ? $this->parentTable : null;
                if ($parent !== $expectedParent) {
                    return 'parent ' . var_export($parent, true) . ' expected ' . var_export($expectedParent, true);
                }
            }
        }
        return null;
    }

    /**
     * @param list<ColumnSpec> $columns
     * @param list<string> $filled columns given a value on insert
     */
    private function compareRow(Connection $conn, string $table, array $columns, array $filled): ?string
    {
        $names = [];
        $visible = [];
        foreach ($columns as $column) {
            $names[] = $column['name'];
            if (!$column['invisible']) {
                $visible[] = $column['name'];
            }
        }

        /** @var array<string, mixed> $all */
        $all = (array) $conn->table($table)->sole();
        if (array_keys($all) !== $visible) {
            return 'select * returned ' . json_encode(array_keys($all)) . ' expected ' . json_encode($visible);
        }

        /** @var array<string, mixed> $row */
        $row = (array) $conn->table($table)->select($names)->sole();
        foreach ($columns as $column) {
            if (in_array($column['name'], $filled, true)) {
                continue;
            }
            $expected = $column['hasDefault'] ? $this->expectedValue($column['type'], $column['default']) : null;
            $actual = $this->normalize($row[$column['name']], $column['type']);
            if ($actual !== $expected) {
                return "{$column['name']} read back " . var_export($actual, true) . ' expected ' . var_export($expected, true);
            }
        }
        return null;
    }

    /**
     * @param ColumnSpec $column
     */
    private function expectedType(array $column): string
    {
        $length = strtoupper((string) ($column['length'] ?? 255));
        $type = $column['type'];
        $inner = str_ends_with($type, 'Array') ? substr($type, 0, -5) : $type;
        $scalar = match ($inner) {
            'integer' => 'INT64',
            'float' => 'FLOAT64',
            'decimal' => 'NUMERIC',
            'string' => "STRING({$length})",
            'text' => 'STRING(MAX)',
            'uuid' => 'STRING(36)',
            'binary' => "BYTES({$length})",
            'json' => 'JSON',
            'boolean' => 'BOOL',
            'date' => 'DATE',
            'timestamp' => 'TIMESTAMP',
            default => $this->fail("unknown type {$type}"),
        };
        return $inner !== $type ? "ARRAY<{$scalar}>" : $scalar;
    }

    private function expectedValue(string $type, mixed $value): mixed
    {
        if (is_array($value)) {
            $inner = substr($type, 0, -5);
            $list = [];
            foreach ($value as $each) {
                $list[] = $this->expectedValue($inner, $each);
            }
            return $list;
        }
        if ($type === 'date' && $value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        return $this->normalize($value, $type);
    }

    private function normalize(mixed $value, string $type): mixed
    {
        if (is_array($value)) {
            $inner = substr($type, 0, -5);
            $list = [];
            foreach ($value as $each) {
                $list[] = $this->normalize($each, $inner);
            }
            return $list;
        }
        // the client returns a FLOAT64 with an integral value (9.0) as an int (9)
        if ($type === 'float' && is_int($value)) {
            return (float) $value;
        }
        if ($value instanceof Date) {
            return $value->formatAsString();
        }
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s.u');
        }
        return $value;
    }

    /**
     * A key value that is unique enough for the single row each case inserts.
     *
     * @param ColumnSpec $column
     */
    private function keyValue(array $column): mixed
    {
        return match ($column['type']) {
            'integer' => 1,
            'string' => 'k',
            'uuid' => $this->generateUuid(),
            'boolean' => true,
            'date' => new Date(new DateTimeImmutable('2000-01-01')),
            default => $this->fail("not a key type: {$column['type']}"),
        };
    }

    /**
     * @param ColumnSpec $column
     */
    private function fillValue(array $column): mixed
    {
        return match ($column['type']) {
            'integer' => 2,
            'float' => 2.5,
            'string', 'text', 'uuid' => 'v',
            'boolean' => false,
            default => $this->fail("no fill value for {$column['type']}"),
        };
    }

    private function dropTable(Connection $conn, string $table): void
    {
        $statements = [];
        try {
            foreach ($conn->getSchemaBuilder()->getIndexes($table) as $index) {
                if (!$index['primary']) {
                    $statements[] = "drop index `{$index['name']}`";
                }
            }
            $statements[] = "drop table if exists `{$table}`";
            $conn->runDdlBatch($statements);
        } catch (Throwable) {
            // a table that failed to be created may not exist; nothing to clean up then
        }
    }

    /**
     * @param list<IndexSpec> $indexes
     */
    private function isIndexed(array $indexes, string $column): bool
    {
        foreach ($indexes as $index) {
            if (in_array($column, $index['columns'], true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Make a failing spec smaller while it keeps failing: drop the alter steps, the
     * interleave, indexes, columns and defaults, then shorten default values.
     *
     * @param TableSpec $spec
     * @return TableSpec
     */
    private function shrinkSpec(Connection $conn, array $spec): array
    {
        $shrunk = true;
        while ($shrunk) {
            $shrunk = false;
            foreach ($this->shrinkCandidates($spec) as $candidate) {
                if ($this->runCase($conn, $candidate) !== null) {
                    $spec = $candidate;
                    $shrunk = true;
                    break;
                }
            }
        }
        return $spec;
    }

    /**
     * @param TableSpec $spec
     * @return list<TableSpec>
     */
    private function shrinkCandidates(array $spec): array
    {
        $candidates = [];

        foreach (['add', 'dropColumn', 'dropIndex'] as $step) {
            if ($spec['alter'][$step] !== null) {
                $candidate = $spec;
                $candidate['alter'][$step] = null;
                $candidates[] = $candidate;
            }
        }

        if ($spec['interleave']) {
            $candidate = $spec;
            $candidate['interleave'] = false;
            $candidate['columns'] = array_values(array_filter($spec['columns'], fn($c) => $c['name'] !== 'pid'));
            $candidate['primary'] = array_values(array_diff($spec['primary'], ['pid']));
            foreach ($candidate['indexes'] as $x => $index) {
                $candidate['indexes'][$x]['columns'] = array_values(array_diff($index['columns'], ['pid']));
            }
            $candidates[] = $this->withoutEmptyIndexes($candidate);
        }

        foreach (array_keys($spec['indexes']) as $x) {
            $candidates[] = $this->withoutIndex($spec, $x);
        }

        foreach ($spec['columns'] as $c => $column) {
            if (in_array($column['name'], $spec['primary'], true)) {
                continue;
            }
            $candidate = $spec;
            array_splice($candidate['columns'], $c, 1);
            foreach ($candidate['indexes'] as $x => $index) {
                $candidate['indexes'][$x]['columns'] = array_values(array_diff($index['columns'], [$column['name']]));
            }
            if ($candidate['alter']['dropColumn'] === $column['name']) {
                $candidate['alter']['dropColumn'] = null;
            }
            $candidates[] = $this->withoutEmptyIndexes($candidate);
        }

        $all = $spec['columns'];
        if ($spec['alter']['add'] !== null) {
            $all['add'] = $spec['alter']['add'];
        }
        foreach ($all as $c => $column) {
            foreach ($this->smallerColumns($column) as $smaller) {
                $candidate = $spec;
                if ($c === 'add') {
                    $candidate['alter']['add'] = $smaller;
                } else {
                    $candidate['columns'][$c] = $smaller;
                }
                $candidates[] = $candidate;
            }
        }

        return $candidates;
    }

    /**
     * @param ColumnSpec $column
     * @return list<ColumnSpec>
     */
    private function smallerColumns(array $column): array
    {
        $smaller = [];
        if ($column['invisible']) {
            $smaller[] = ['invisible' => false] + $column;
        }
        if (!$column['hasDefault']) {
            return $smaller;
        }
        if ($column['nullable']) {
            $smaller[] = ['hasDefault' => false, 'default' => null] + $column;
        }
        $default = $column['default'];
        if (is_array($default)) {
            foreach (array_keys($default) as $i) {
                $shorter = $default;
                array_splice($shorter, $i, 1);
                $smaller[] = ['default' => $shorter] + $column;
            }
        } elseif (is_string($default) && !in_array($column['type'], ['decimal', 'date'], true)) {
            $chars = mb_str_split($default);
            foreach (array_keys($chars) as $i) {
                $shorter = $chars;
                array_splice($shorter, $i, 1);
                $smaller[] = ['default' => implode('', $shorter)] + $column;
            }
        }
        return $smaller;
    }

    /**
     * @param TableSpec $spec
     * @return TableSpec
     */
    private function withoutIndex(array $spec, int $position): array
    {
        array_splice($spec['indexes'], $position, 1);
        $drop = $spec['alter']['dropIndex'];
        if ($drop === $position) {
            $spec['alter']['dropIndex'] = null;
        } elseif ($drop !== null && $drop > $position) {
            $spec['alter']['dropIndex'] = $drop - 1;
        }
        return $spec;
    }

    /**
     * @param TableSpec $spec
     * @return TableSpec
     */
    private function withoutEmptyIndexes(array $spec): array
    {
        for ($x = count($spec['indexes']) - 1; $x >= 0; $x--) {
            if ($spec['indexes'][$x]['columns'] === []) {
                $spec = $this->withoutIndex($spec, $x);
            }
        }
        return $spec;
    }

    /**
     * @param TableSpec $spec
     */
    private function describeSpec(array $spec): string
    {
        $lines = [];
        foreach ($spec['columns'] as $column) {
            $lines[] = $this->describeColumn($column);
        }
        $lines[] = 'primary (' . implode(', ', $spec['primary']) . ')';
        foreach ($spec['indexes'] as $x => $index) {
            $lines[] = "index i{$x}" . ($index['unique'] ? ' unique' : '') . ($index['nullFiltered'] ? ' null_filtered' : '')
                . ' (' . implode(', ', $index['columns']) . ')';
        }
        if ($spec['interleave']) {
            $lines[] = 'interleave in parent';
        }
        if ($spec['alter']['add'] !== null) {
            $lines[] = 'alter: add ' . $this->describeColumn($spec['alter']['add']);
        }
        if ($spec['alter']['dropColumn'] !== null) {
            $lines[] = 'alter: drop column ' . $spec['alter']['dropColumn'];
        }
        if ($spec['alter']['dropIndex'] !== null) {
            $lines[] = 'alter: drop index i' . $spec['alter']['dropIndex'];
        }
        return "\n  " . implode("\n  ", $lines);
    }

    /**
     * @param ColumnSpec $column
     */
    private function describeColumn(array $column): string
    {
        return $column['name'] . ' ' . $column['type']
            . ($column['length'] !== null ? "({$column['length']})" : '')
            . ($column['nullable'] ? ' nullable' : ' not null')
            . ($column['invisible'] ? ' invisible' : '')
            . ($column['hasDefault'] ? ' default ' . $this->describeValue($column['default']) : '');
    }

    private function describeValue(mixed $value): string
    {
        if (is_array($value)) {
            return '[' . implode(', ', array_map($this->describeValue(...), $value)) . ']';
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d\TH:i:s.uP');
        }
        return var_export($value, true);
    }

    /**
     * @template T
     * @param array<array-key, T> $values
     * @return T
     */
    private function pick(Randomizer $random, array $values): mixed
    {
        $values = array_values($values);
        return $values[$random->getInt(0, count($values) - 1)];
    }
}
