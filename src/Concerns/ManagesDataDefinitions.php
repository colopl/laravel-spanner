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

namespace Colopl\Spanner\Concerns;

use Google\Cloud\Core\LongRunning\LongRunningOperation;
use Google\Cloud\Spanner\Database;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;

use function count;
use function json_encode;

trait ManagesDataDefinitions
{
    /**
     * @return Database
     */
    abstract public function getSpannerDatabase(): Database;

    /**
     * @return CacheItemPoolInterface|null
     */
    abstract protected function getSessionCache(): ?CacheItemPoolInterface;

    /**
     * @return void
     */
    abstract public function disconnect();

    /**
     * @param list<string> $statements
     * @return mixed
     */
    public function runDdlBatch(array $statements): mixed
    {
        if (count($statements) === 0) {
            return [];
        }

        $start = microtime(true);
        $result = [];

        if (!$this->pretending()) {
            $result = $this->waitForOperation(
                $this->getSpannerDatabase()->updateDdlBatch($statements),
            );
        }

        foreach ($statements as $statement) {
            $this->logQuery($statement, [], $this->getElapsedTime($start));
        }

        return $result;
    }

    /**
     * @param array<string> $statements Additional DDL statements
     * @return void
     */
    public function createDatabase(array $statements = [])
    {
        $start = microtime(true);
        $database = $this->getSpannerDatabase();

        $this->waitForOperation(
            $database->create(['statements' => $statements]),
        );

        foreach ($statements as $statement) {
            $this->logQuery($statement, [], $this->getElapsedTime($start));
        }
    }

    /**
     * @return void
     */
    public function dropDatabase()
    {
        $this->getSpannerDatabase()->drop();

        // Clear the session cache to avoid using invalidated session.
        $this->getSessionCache()?->clear();

        // Disconnect to avoid using a dropped database connection.
        $this->disconnect();
    }

    /**
     * @return bool
     */
    public function databaseExists()
    {
        return $this->getSpannerDatabase()->exists();
    }

    /**
     * @template T = mixed
     * @param LongRunningOperation<T> $operation
     * @return mixed
     */
    protected function waitForOperation(LongRunningOperation $operation): mixed
    {
        $options = [];

        if (getenv('SPANNER_EMULATOR_HOST')) {
            $options['pollingIntervalSeconds'] = 0.001;
        }

        $result = $operation->pollUntilComplete($options);

        if ($operation->error() !== null) {
            throw new RuntimeException((string) json_encode($operation->error()));
        }

        return $result;
    }
}
