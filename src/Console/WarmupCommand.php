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

namespace Colopl\Spanner\Console;

use Colopl\Spanner\Connection as SpannerConnection;
use Google\Cloud\Core\Exception\ServiceException;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;

use function count;

class WarmupCommand extends Command
{
    protected $signature = 'spanner:warmup {connections?* : The database connections to be warmed up}
               {--skip-on-error : Will skip the connection if error is thrown.}';

    protected $description = "Creates a new session for Spanner.";

    /**
     * @throws ServiceException
     */
    public function handle(DatabaseManager $db): void
    {
        $connectionNames = (array) $this->argument('connections');
        if (count($connectionNames) === 0) {
            $connectionNames = array_keys((array) config('database.connections'));
        }

        $spannerConnectionNames = array_filter(
            $connectionNames,
            static fn(string $name): bool => config("database.connections.{$name}.driver") === 'spanner',
        );

        $skipOnError = (bool) ($this->option('skip-on-error') ?? false);

        foreach ($spannerConnectionNames as $name) {
            $connection = $db->connection($name);

            if (!$connection instanceof SpannerConnection) {
                continue;
            }

            try {
                $connection->refreshSession();
                $this->info("Refreshed session for {$name}");
            } catch (ServiceException $e) {
                $skipOnError
                    ? $this->warn("Skipping session refresh for {$name} due to " . $e::class . ": {$e->getMessage()}")
                    : throw $e;
            }
        }
    }
}
