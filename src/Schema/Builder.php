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

namespace Colopl\Spanner\Schema;

use Closure;
use Colopl\Spanner\Connection;
use Illuminate\Database\Schema\Builder as BaseBuilder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

use function assert;
use function count;
use function in_array;
use function is_bool;
use function is_null;
use function is_string;

/**
 * @phpstan-type TQueue array{
 *     name: string,
 *     schema: string|null,
 *     schema_qualified_name: string,
 *     parent: string|null,
 * }
 * @property Grammar $grammar
 */
class Builder extends BaseBuilder
{
    /**
     * The default binary length for migrations.
     *
     * @var int
     */
    public static $defaultBinaryLength = 255;

    /**
     * The default relationship morph key type.
     *
     * @inheritDoc
     */
    public static $defaultMorphKeyType = 'uuid';

    /**
     * @param array<string, scalar|null> $options
     * @return void
     */
    public function setDatabaseOptions(array $options): void
    {
        $connection = $this->connection;
        $name = Str::afterLast($connection->getDatabaseName(), '/');
        $line = implode(', ', Arr::map($options, fn($v, $k) => "$k = " . match (true) {
            is_null($v) => 'null',
            is_bool($v) => $v ? 'true' : 'false',
            is_string($v) => $this->grammar->quoteString($v),
            default => $v,
        }));
        $connection->statement("ALTER DATABASE `{$name}` SET OPTIONS ({$line})");
    }

    /**
     * Create a named schema with the given name.
     *
     * @param string $name
     * @return void
     */
    public function createNamedSchema(string $name): void
    {
        $this->connection->statement("CREATE SCHEMA {$this->grammar->wrap($name)}");
    }

    /**
     * Create a new queue.
     *
     * The callback also receives the definition of the queue, which is where
     * options such as `disableSend` are set as the queue is created.
     *
     * @see https://cloud.google.com/spanner/docs/queues/queues-overview
     * @param string $queue
     * @param Closure(Blueprint, QueueDefinition): void $callback
     * @return void
     */
    public function createQueue(string $queue, Closure $callback): void
    {
        $this->buildQueue($queue, static function (Blueprint $blueprint) use ($callback): void {
            $definition = $blueprint->createQueue();
            $callback($blueprint, $definition);
        });
    }

    /**
     * Create a new queue if it doesn't already exist.
     *
     * @param string $queue
     * @param Closure(Blueprint, QueueDefinition): void $callback
     * @return void
     */
    public function createQueueIfNotExists(string $queue, Closure $callback): void
    {
        $this->buildQueue($queue, static function (Blueprint $blueprint) use ($callback): void {
            $definition = $blueprint->createQueueIfNotExists();
            $callback($blueprint, $definition);
        });
    }

    /**
     * @param string $queue
     * @return void
     */
    public function dropQueue(string $queue): void
    {
        $this->buildQueue($queue, static function (Blueprint $blueprint): void {
            $blueprint->dropQueue();
        });
    }

    /**
     * @param string $queue
     * @return void
     */
    public function dropQueueIfExists(string $queue): void
    {
        $this->buildQueue($queue, static function (Blueprint $blueprint): void {
            $blueprint->dropQueueIfExists();
        });
    }

    /**
     * Get the queues that belong to the connection.
     *
     * Queues are not tables, so they are left out of {@see self::getTables()}.
     *
     * @param string|string[]|null $schema
     * @return list<TQueue>
     */
    public function getQueues($schema = null): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->connection->selectFromWriteConnection($this->grammar->compileQueues($schema));

        /** @var list<TQueue> */
        return $this->connection->getPostProcessor()->processTables($rows);
    }

    /**
     * Determine if the given queue exists.
     *
     * @param string $queue
     * @return bool
     */
    public function hasQueue(string $queue): bool
    {
        [$schema, $queue] = $this->parseSchemaAndTable($queue);

        $queue = $this->connection->getTablePrefix() . $queue;

        foreach ($this->getQueues($schema ?? $this->getCurrentSchemaName()) as $value) {
            if (strtolower($queue) === strtolower($value['name'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string $queue
     * @param Closure(Blueprint): void $callback
     * @return void
     */
    protected function buildQueue(string $queue, Closure $callback): void
    {
        $blueprint = $this->createBlueprint($queue);
        assert($blueprint instanceof Blueprint);
        $callback($blueprint);
        $this->build($blueprint);
    }

    /**
     * @deprecated Use Blueprint::dropIndex() instead. Will be removed in v10.0.
     *
     * @param string $table
     * @param string $name
     * @return void
     */
    public function dropIndex($table, $name)
    {
        $blueprint = $this->createBlueprint($table);
        $blueprint->dropIndex($name);
        $this->build($blueprint);
    }

    /**
     * @deprecated Use Blueprint::dropIndex() instead. Will be removed in v10.0.
     *
     * @param string $table
     * @param string $name
     * @return void
     */
    public function dropIndexIfExist($table, $name)
    {
        if (in_array($name, $this->getIndexListing($table), true)) {
            $blueprint = $this->createBlueprint($table);
            $blueprint->dropIndex($name);
            $this->build($blueprint);
        }
    }

    /**
     * @inheritDoc
     */
    protected function createBlueprint($table, ?Closure $callback = null)
    {
        return isset($this->resolver)
            ? ($this->resolver)($this->connection, $table, $callback)
            : new Blueprint($this->connection, $table, $callback);
    }

    /**
     * @inheritDoc
     *
     * Queues are dropped too, as they are created alongside tables, and since
     * a table cannot be dropped while a queue is interleaved in it.
     */
    public function dropAllTables()
    {
        // getTables() reports the names as stored, prefix included, so it must not be applied to them again.
        $this->connection->withoutTablePrefix(function () {
            $this->dropAllQueues();
            $this->dropAllTablesAsListed();
        });
    }

    protected function dropAllTablesAsListed(): void
    {
        $connection = $this->connection;
        /** @var list<array{
         *     name: string,
         *     schema: string|null,
         *     schema_qualified_name: string,
         *     size: int|null,
         *     comment: string|null,
         *     collation: string|null,
         *     engine: string|null,
         *     parent: string|null
         * }> $tables
         */
        $tables = $this->getTables();

        if (count($tables) === 0) {
            return;
        }

        $sortedTables = [];

        // add parents counter
        foreach ($tables as $table) {
            $sortedTables[$table['schema_qualified_name']] = ['parents' => 0, ...$table];
        }

        // loop through all tables and count how many parents they have
        foreach ($sortedTables as $key => $table) {
            if (!$table['parent']) {
                continue;
            }

            $current = $table;
            while ($current['parent']) {
                $table['parents'] += 1;
                $current = $sortedTables[$current['parent']];
            }
            $sortedTables[$key] = $table;
        }

        // sort tables desc based on parent count
        usort($sortedTables, static fn($a, $b) => $b['parents'] <=> $a['parents']);

        // drop foreign keys first (otherwise index queries will include them)
        $queries = [];
        foreach ($sortedTables as $tableData) {
            $sqn = $tableData['schema_qualified_name'];
            $foreigns = $this->getForeignKeys($sqn);
            $blueprint = $this->createBlueprint($sqn);
            foreach ($foreigns as $foreign) {
                if (isset($foreign['name'])) {
                    $blueprint->dropForeign($foreign['name']);
                }
            }
            array_push($queries, ...$blueprint->toSql());
        }
        /** @var Connection $connection */
        $connection->runDdlBatch($queries);

        // drop indexes and tables
        $queries = [];
        foreach ($sortedTables as $tableData) {
            $schema = $tableData['schema'] ?? null;
            $sqn = $tableData['schema_qualified_name'];
            $indexes = $this->getIndexListing($sqn);
            $blueprint = $this->createBlueprint($sqn);
            foreach ($indexes as $index) {
                if ($index === 'PRIMARY_KEY') {
                    continue;
                }
                if ($schema !== null) {
                    $index = $schema . '.' . $index;
                }
                $blueprint->dropIndex($index);
            }
            $blueprint->drop();
            array_push($queries, ...$blueprint->toSql());
        }

        $connection->runDdlBatch($queries);
    }

    /**
     * @return void
     */
    protected function dropAllQueues(): void
    {
        $queries = [];
        foreach ($this->getQueues() as $queue) {
            $blueprint = $this->createBlueprint($queue['schema_qualified_name']);
            assert($blueprint instanceof Blueprint);
            $blueprint->dropQueue();
            array_push($queries, ...$blueprint->toSql());
        }

        /** @var Connection $connection */
        $connection = $this->connection;
        $connection->runDdlBatch($queries);
    }
}
