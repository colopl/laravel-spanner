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

namespace Colopl\Spanner\Tests;

use Colopl\Spanner\Connection;
use Colopl\Spanner\Events\MutatingData;
use Colopl\Spanner\Query\Nested;
use Colopl\Spanner\Schema\Grammar;
use Colopl\Spanner\TimestampBound\ExactStaleness;
use Colopl\Spanner\TimestampBound\MaxStaleness;
use Colopl\Spanner\TimestampBound\MinReadTimestamp;
use Colopl\Spanner\TimestampBound\ReadTimestamp;
use Colopl\Spanner\TimestampBound\StrongRead;
use Colopl\Spanner\Tests\Support\FakeSpannerConnection;
use Google\Cloud\Spanner\Batch\BatchClient;
use Google\Cloud\Spanner\Batch\BatchSnapshot;
use Google\Cloud\Spanner\Database;
use Google\Cloud\Spanner\KeySet;
use Google\Cloud\Spanner\Snapshot;
use Google\Cloud\Spanner\SpannerClient;
use Google\Cloud\Spanner\Timestamp;
use Google\Cloud\Spanner\Transaction;
use Google\Cloud\Spanner\V1\TransactionOptions\IsolationLevel;
use Google\Protobuf\Duration;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Throwable;

use function count;
use function dirname;
use function fileperms;
use function is_array;
use function sprintf;
use function substr;

class ConnectionTest extends TestCase
{
    public function testConnect(): void
    {
        $conn = $this->getDefaultConnection();
        $this->assertNotEmpty($conn->getName());
        $conn->disconnect();
    }

    public function testReconnect(): void
    {
        $conn = $this->getDefaultConnection();
        $conn->reconnect();
        $this->assertSame([12345], $conn->selectOne('SELECT 12345'));
    }

    public function test_isolation_level_set_via_laravel_default(): void
    {
        config()->set('database.connections.main.isolation_level', 'serializable');

        /** @var Connection $conn */
        $conn = $this->app->make('db')->connection('main');
        $conn->reconnect();

        $db = $conn->getSpannerDatabase();
        $ref = new ReflectionProperty($db, 'isolationLevel');
        $this->assertSame(IsolationLevel::SERIALIZABLE, $ref->getValue($db));
    }

    public function test_isolation_level_set_via_spanner_specific(): void
    {
        config()->set('database.connections.main.isolation_level', 'REPEATABLE READ');

        /** @var Connection $conn */
        $conn = $this->app->make('db')->connection('main');
        $conn->reconnect();

        $db = $conn->getSpannerDatabase();
        $ref = new ReflectionProperty($db, 'isolationLevel');
        $this->assertSame(IsolationLevel::REPEATABLE_READ, $ref->getValue($db));
    }

    public function test_isolation_level_defaults_to_unspecified_when_not_configured(): void
    {
        // Ensure isolation_level is not set
        config()->offsetUnset('database.connections.main.isolation_level');

        /** @var Connection $conn */
        $conn = $this->app->make('db')->connection('main');
        $conn->reconnect();

        $db = $conn->getSpannerDatabase();
        $ref = new ReflectionProperty($db, 'isolationLevel');
        $this->assertSame(IsolationLevel::ISOLATION_LEVEL_UNSPECIFIED, $ref->getValue($db));
    }

    public function test_isolation_level_throws_on_invalid_string(): void
    {
        config()->set('database.connections.main.isolation_level', 'INVALID_LEVEL');

        /** @var Connection $conn */
        $conn = $this->app->make('db')->connection('main');

        $this->expectException(\InvalidArgumentException::class);
        $conn->reconnect();
    }

    public function testQueryLog(): void
    {
        $conn = $this->getDefaultConnection();
        $conn->enableQueryLog();

        $conn->select('SELECT 1');
        $this->assertCount(1, $conn->getQueryLog());

        $conn->select('SELECT 2');
        $this->assertCount(2, $conn->getQueryLog());
    }

    public function test_select(): void
    {
        $conn = $this->getDefaultConnection();
        $values = $conn->select('SELECT 12345');
        $this->assertCount(1, $values);
        $this->assertSame(12345, $values[0][0]);
    }

    public function test_select_throws_on_fetchUsing(): void
    {
        $conn = $this->getDefaultConnection();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('$fetchUsing is not supported by Cloud Spanner');
        $conn->select('SELECT 1', [], true, ['foo' => 'bar']);
    }

    public function test_cursor_throws_on_fetchUsing(): void
    {
        $conn = $this->getDefaultConnection();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('$fetchUsing is not supported by Cloud Spanner');
        $conn->cursor('SELECT 1', [], true, ['foo' => 'bar']);
    }

    public function test_selectWithOptions(): void
    {
        $conn = $this->getDefaultConnection();
        $uuid = $this->generateUuid();
        $conn->table(self::TABLE_NAME_USER)->insert(['userId' => $uuid, 'name' => __FUNCTION__]);
        $values = $conn->selectWithOptions(
            'SELECT * FROM ' . self::TABLE_NAME_USER . ' WHERE userId=?',
            [$uuid],
            ['exactStaleness' => new Duration(['seconds' => 10])],
        );
        $this->assertEmpty($values);
    }

    public function test_cursorWithOptions(): void
    {
        $conn = $this->getDefaultConnection();
        $uuid = $this->generateUuid();
        $conn->table(self::TABLE_NAME_USER)->insert(['userId' => $uuid, 'name' => __FUNCTION__]);
        $cursor = $conn->cursorWithOptions(
            'SELECT * FROM ' . self::TABLE_NAME_USER . ' WHERE userId=?',
            [$uuid],
            ['exactStaleness' => new Duration(['seconds' => 10])],
        );
        $this->assertNull($cursor->current());
    }

    public function test_statement_with_select(): void
    {
        $executedCount = 0;
        $this->app['events']->listen(QueryExecuted::class, function () use (&$executedCount) {
            $executedCount++;
        });

        $conn = $this->getDefaultConnection();
        $res = $conn->statement('SELECT ?', ['12345']);

        $this->assertTrue($res);
        $this->assertSame(1, $executedCount);
    }

    public function test_statement_with_dml(): void
    {
        $conn = $this->getDefaultConnection();
        $userId = $this->generateUuid();
        $executedCount = 0;
        $this->app['events']->listen(QueryExecuted::class, function () use (&$executedCount) {
            $executedCount++;
        });

        $res[] = $conn->statement('INSERT ' . self::TABLE_NAME_USER . ' (`userId`, `name`) VALUES (?,?)', [$userId, __FUNCTION__]);
        $res[] = $conn->statement('UPDATE ' . self::TABLE_NAME_USER . ' SET `name`=? WHERE `userId`=?', [__FUNCTION__ . '2', $userId]);
        $res[] = $conn->statement('DELETE ' . self::TABLE_NAME_USER . ' WHERE `userId`=?', [$this->generateUuid()]);

        $this->assertTrue($res[0]);
        $this->assertTrue($res[1]);
        $this->assertTrue($res[2]);
        $this->assertSame(3, $executedCount);
    }

    public function test_unprepared_with_select(): void
    {
        $executedCount = 0;
        $this->app['events']->listen(QueryExecuted::class, function () use (&$executedCount) {
            $executedCount++;
        });

        $conn = $this->getDefaultConnection();
        $res = $conn->unprepared('SELECT 12345');

        $this->assertTrue($res);
        $this->assertSame(1, $executedCount);
    }

    public function test_unprepared_with_dml(): void
    {
        $conn = $this->getDefaultConnection();
        $userId = $this->generateUuid();
        $executedCount = 0;
        $this->app['events']->listen(QueryExecuted::class, function () use (&$executedCount) {
            $executedCount++;
        });

        $res[] = $conn->unprepared('INSERT ' . self::TABLE_NAME_USER . ' (`userId`, `name`) VALUES (\'' . $userId . '\',\'' . __FUNCTION__ . '\')');
        $res[] = $conn->unprepared('UPDATE ' . self::TABLE_NAME_USER . ' SET `name`=\'' . __FUNCTION__ . '2' . '\' WHERE `userId`=\'' . $userId . '\'');
        $res[] = $conn->unprepared('DELETE ' . self::TABLE_NAME_USER . ' WHERE `userId`=\'' . $userId . '\'');

        $this->assertTrue($res[0]);
        $this->assertTrue($res[1]);
        $this->assertTrue($res[2]);
        $this->assertSame(3, $executedCount);
    }

    public function test_pretend(): void
    {
        $conn = $this->getDefaultConnection();

        $executedCount = 0;
        $this->app['events']->listen(QueryExecuted::class, function ($e) use (&$executedCount) {
            $executedCount++;
        });

        $uuid = $this->generateUuid();
        $conn->pretend(function (Connection $conn) use ($uuid) {
            $resSelect = $conn->select('SELECT 12345');
            $this->assertSame([], $resSelect);

            $resInsert = $conn->table(self::TABLE_NAME_USER)->insert(['userId' => $uuid, 'name' => __FUNCTION__]);
            $this->assertTrue($resInsert);
        });
        $this->assertSame(2, $executedCount);
        $this->assertFalse($conn->table(self::TABLE_NAME_USER)->where('userId', $uuid)->exists());
    }

    public function testInsertUsingMutationWithTransaction(): void
    {
        Event::fake();

        $userId = $this->generateUuid();
        $conn = $this->getDefaultConnection();
        $conn->transaction(function () use ($conn, $userId) {
            $conn->insertUsingMutation(self::TABLE_NAME_USER, ['userId' => $userId, 'name' => 'test']);
        });

        $this->assertCount(1, $conn->table(self::TABLE_NAME_USER)->where('userId', $userId)->get());
        Event::assertDispatchedTimes(TransactionBeginning::class);
        Event::assertDispatchedTimes(MutatingData::class);
        Event::assertDispatchedTimes(TransactionCommitted::class);
    }

    public function testInsertUsingMutationWithoutTransaction(): void
    {
        Event::fake();

        $userId = $this->generateUuid();
        $conn = $this->getDefaultConnection();
        $conn->insertUsingMutation(self::TABLE_NAME_USER, ['userId' => $userId, 'name' => 'test']);

        $this->assertCount(1, $conn->table(self::TABLE_NAME_USER)->where('userId', $userId)->get());
        Event::assertDispatchedTimes(TransactionBeginning::class);
        Event::assertDispatchedTimes(MutatingData::class);
        Event::assertDispatchedTimes(TransactionCommitted::class);
    }

    public function testUpdateUsingMutationWithTransaction(): void
    {
        Event::fake();

        $userId = $this->generateUuid();
        $conn = $this->getDefaultConnection();
        $conn->insertUsingMutation(self::TABLE_NAME_USER, ['userId' => $userId, 'name' => 'test']);
        $conn->transaction(function () use ($conn, $userId) {
            $conn->updateUsingMutation(self::TABLE_NAME_USER, ['userId' => $userId, 'name' => 'tester']);
        });

        $this->assertSame(['userId' => $userId, 'name' => 'tester'], $conn->table(self::TABLE_NAME_USER)->where('userId', $userId)->first());
        Event::assertDispatchedTimes(TransactionBeginning::class, 2);
        Event::assertDispatchedTimes(MutatingData::class, 2);
        Event::assertDispatchedTimes(TransactionCommitted::class, 2);
    }

    public function testUpdateUsingMutationWithoutTransaction(): void
    {
        Event::fake();

        $userId = $this->generateUuid();
        $conn = $this->getDefaultConnection();
        $conn->insertUsingMutation(self::TABLE_NAME_USER, ['userId' => $userId, 'name' => 'test']);
        $conn->updateUsingMutation(self::TABLE_NAME_USER, ['userId' => $userId, 'name' => 'tester']);

        $this->assertSame(['userId' => $userId, 'name' => 'tester'], $conn->table(self::TABLE_NAME_USER)->where('userId', $userId)->first());
        Event::assertDispatchedTimes(TransactionBeginning::class, 2);
        Event::assertDispatchedTimes(MutatingData::class, 2);
        Event::assertDispatchedTimes(TransactionCommitted::class, 2);
    }

    public function testInsertOrUpdateUsingMutationWithTransaction(): void
    {
        Event::fake();

        $userId1 = $this->generateUuid();
        $userId2 = $this->generateUuid();
        $conn = $this->getDefaultConnection();

        $conn->insertUsingMutation(self::TABLE_NAME_USER, ['userId' => $userId1, 'name' => 'test1']);

        $conn->transaction(function () use ($conn, $userId1, $userId2) {
            $conn->insertOrUpdateUsingMutation(self::TABLE_NAME_USER, [
                ['userId' => $userId1, 'name' => 'tester1'],
                ['userId' => $userId2, 'name' => 'tester2'],
            ]);
        });

        $this->assertSame(['userId' => $userId1, 'name' => 'tester1'], $conn->table(self::TABLE_NAME_USER)->where('userId', $userId1)->first());
        $this->assertSame(['userId' => $userId2, 'name' => 'tester2'], $conn->table(self::TABLE_NAME_USER)->where('userId', $userId2)->first());
        Event::assertDispatchedTimes(TransactionBeginning::class, 2);
        Event::assertDispatchedTimes(MutatingData::class, 2);
        Event::assertDispatchedTimes(TransactionCommitted::class, 2);
    }

    public function testInsertOrUpdateUsingMutationWithoutTransaction(): void
    {
        Event::fake();

        $userId1 = $this->generateUuid();
        $userId2 = $this->generateUuid();
        $conn = $this->getDefaultConnection();

        $conn->insertUsingMutation(self::TABLE_NAME_USER, ['userId' => $userId1, 'name' => 'test1']);
        $conn->insertOrUpdateUsingMutation(self::TABLE_NAME_USER, [
            ['userId' => $userId1, 'name' => 'tester1'],
            ['userId' => $userId2, 'name' => 'tester2'],
        ]);

        $this->assertSame(['userId' => $userId1, 'name' => 'tester1'], $conn->table(self::TABLE_NAME_USER)->where('userId', $userId1)->first());
        $this->assertSame(['userId' => $userId2, 'name' => 'tester2'], $conn->table(self::TABLE_NAME_USER)->where('userId', $userId2)->first());
        Event::assertDispatchedTimes(TransactionBeginning::class, 2);
        Event::assertDispatchedTimes(MutatingData::class, 2);
        Event::assertDispatchedTimes(TransactionCommitted::class, 2);
    }

    public function testDeleteUsingMutationWithTransaction(): void
    {
        Event::fake();

        $userId = $this->generateUuid();
        $conn = $this->getDefaultConnection();
        $conn->insertUsingMutation(self::TABLE_NAME_USER, ['userId' => $userId, 'name' => 'test']);
        $conn->transaction(function () use ($conn, $userId) {
            $conn->deleteUsingMutation(self::TABLE_NAME_USER, $userId);
        });

        $this->assertNull($conn->table(self::TABLE_NAME_USER)->where('userId', $userId)->first());
        Event::assertDispatchedTimes(TransactionBeginning::class, 2);
        Event::assertDispatchedTimes(MutatingData::class, 2);
        Event::assertDispatchedTimes(TransactionCommitted::class, 2);
    }

    public function testDeleteUsingMutationWithoutTransaction(): void
    {
        Event::fake();

        $userId = $this->generateUuid();
        $conn = $this->getDefaultConnection();
        $conn->insertUsingMutation(self::TABLE_NAME_USER, ['userId' => $userId, 'name' => 'test']);
        $conn->deleteUsingMutation(self::TABLE_NAME_USER, $userId);

        $this->assertNull($conn->table(self::TABLE_NAME_USER)->where('userId', $userId)->first());
        Event::assertDispatchedTimes(TransactionBeginning::class, 2);
        Event::assertDispatchedTimes(MutatingData::class, 2);
        Event::assertDispatchedTimes(TransactionCommitted::class, 2);
    }

    public function testDeleteUsingMutationWithDifferentArgs(): void
    {
        $conn = $this->getDefaultConnection();
        $userIds = collect(range(0, 4))->map(function () {
            return $this->generateUuid();
        });
        $conn->transaction(function () use ($conn, $userIds) {
            $dataSet = $userIds->map(function ($userId) {
                return ['userId' => $userId, 'name' => 'test'];
            })->all();
            $conn->insertUsingMutation(self::TABLE_NAME_USER, $dataSet);
        });

        $targetUserId = $userIds->splice(0, 1)->first();
        $conn->deleteUsingMutation(self::TABLE_NAME_USER, $targetUserId);
        $this->assertEmpty($conn->table(self::TABLE_NAME_USER)->where('userId', $targetUserId)->get());

        $targetUserIds = $userIds->splice(0, 2)->all();
        $conn->deleteUsingMutation(self::TABLE_NAME_USER, $targetUserIds);
        $this->assertEmpty($conn->table(self::TABLE_NAME_USER)->whereIn('userId', $targetUserIds)->get());

        $targetUserIds = $userIds->splice(0, 2)->all();
        $conn->deleteUsingMutation(self::TABLE_NAME_USER, new KeySet(['keys' => $targetUserIds]));
        $this->assertEmpty($conn->table(self::TABLE_NAME_USER)->whereIn('userId', $targetUserIds)->get());
    }

    public function testQueryExecutedEvent(): void
    {
        $conn = $this->getDefaultConnection();

        $executedCount = 0;
        $this->app['events']->listen(QueryExecuted::class, function () use (&$executedCount) {
            $executedCount++;
        });

        $conn->selectOne('SELECT 1');
        $conn->select('SELECT 1');
        $tableName = self::TABLE_NAME_USER;
        $uuid = $this->generateUuid();
        $name = 'test';
        $conn->insert("INSERT INTO {$tableName} (`userId`, `name`) VALUES ('{$uuid}', '{$name}')");
        $afterName = 'test2';
        $conn->update("UPDATE {$tableName} SET `name` = '{$afterName}' WHERE `userId` = '{$uuid}'");
        $conn->delete("DELETE FROM {$tableName} WHERE `userId` = '{$uuid}'");

        $this->assertSame(5, $executedCount);
    }

    public function test_session_exists(): void
    {
        $conn = $this->getDefaultConnection();
        $this->assertNotEmpty($conn->getSessionName(), 'After executing some query, session is created.');
    }

    public function test_AuthCache_works(): void
    {
        if (getenv('SPANNER_EMULATOR_HOST')) {
            $this->markTestSkipped('AuthCache is not used when connecting to the Spanner Emulator. Skipping test.');
        }

        $config = $this->app['config']->get('database.connections.main');

        $authCache = new ArrayAdapter();
        $sessionCache = new ArrayAdapter();
        $conn = new Connection($config['instance'], $config['database'], '', $config, $authCache, $sessionCache);
        $this->setUpDatabaseOnce($conn);

        $conn->selectOne('SELECT 1');

        $this->assertInstanceOf(Connection::class, $conn);
        $this->assertNotEmpty($authCache->getValues(), 'After executing some query, auth cache is populated.');
    }

    public function test_AuthCache_with_FileSystemAdapter(): void
    {
        $this->app->useStoragePath('/tmp/laravel-spanner');

        $conn = $this->getDefaultConnection();
        $conn->select('SELECT 1');

        $outputPath = $this->app->storagePath("framework/spanner");
        $this->assertFileExists($outputPath);
        $this->assertSame('0755', substr(sprintf('%o', fileperms(dirname($outputPath))), -4));
        $this->assertSame('0755', substr(sprintf('%o', fileperms($outputPath)), -4));
    }

    public function test_session_cache(): void
    {
        $config = $this->app['config']->get('database.connections.main');

        $cacheItemPool = new ArrayAdapter();
        $conn = new Connection($config['instance'], $config['database'], '', $config, null, $cacheItemPool);
        $this->setUpDatabaseOnce($conn);
        $this->assertInstanceOf(Connection::class, $conn);

        $conn->selectOne('SELECT 1');
        $cacheValuesBefore = $cacheItemPool->getValues();
        $this->assertNotEmpty($cacheValuesBefore, 'After executing some query, session is cached.');

        $conn->refreshSession();
        // In v2, refreshSession creates a new session rather than clearing the cache.
        $this->assertNotEmpty($cacheItemPool->getValues(), 'After refreshing the session, a new session is cached.');
    }

    public function test_session_cache_via_client_config(): void
    {
        $config = $this->app['config']->get('database.connections.main');

        $cacheItemPool = new ArrayAdapter();
        $config['client']['cacheItemPool'] = $cacheItemPool;
        $conn = new Connection($config['instance'], $config['database'], '', $config);
        $this->setUpDatabaseOnce($conn);

        $conn->selectOne('SELECT 1');
        $this->assertNotEmpty($cacheItemPool->getValues(), 'A cacheItemPool given via client config must be used to cache the session.');
    }

    public function test_explicit_sessionCache_takes_precedence_over_client_config(): void
    {
        $config = $this->app['config']->get('database.connections.main');

        $explicitSessionCache = new ArrayAdapter();
        $config['client']['cacheItemPool'] = new ArrayAdapter();
        $conn = new Connection($config['instance'], $config['database'], '', $config, null, $explicitSessionCache);

        $ref = new ReflectionProperty($conn, 'sessionCache');
        $this->assertSame($explicitSessionCache, $ref->getValue($conn), 'The explicitly passed sessionCache must not be overridden by client config.');
    }

    public function test_session_cache_with_FileSystemAdapter(): void
    {
        $this->app->useStoragePath('/tmp/laravel-spanner');

        $conn = $this->getDefaultConnection();
        $conn->select('SELECT 1');

        $outputPath = $this->app->storagePath("framework/spanner");
        $this->assertFileExists($outputPath);
        $this->assertSame('0755', substr(sprintf('%o', fileperms(dirname($outputPath))), -4));
        $this->assertSame('0755', substr(sprintf('%o', fileperms($outputPath)), -4));
    }

    public function test_refreshSession(): void
    {
        $conn = $this->getDefaultConnection();
        $old = $conn->getSessionName();
        $conn->refreshSession();
        $this->assertNotSame($old, $conn->getSessionName());
    }

    public function test_stale_reads(): void
    {
        $conn = $this->getDefaultConnection();
        $tableName = self::TABLE_NAME_USER;
        $uuid = $this->generateUuid();

        $db = (new SpannerClient([
            'cacheItemPool' => new ArrayAdapter(),
        ]))->connect(
            config('database.connections.main.instance'),
            config('database.connections.main.database'),
        );
        /** @var Timestamp|null $timestamp */
        $timestamp = null;
        $db->runTransaction(function (Transaction $tx) use ($tableName, $uuid, &$timestamp) {
            $name = 'first';
            $tx->executeUpdate("INSERT INTO {$tableName} (`userId`, `name`) VALUES ('{$uuid}', '{$name}')");
            $timestamp = $tx->commit();
        });
        $this->assertNotEmpty($timestamp);

        $timestampBound = new StrongRead();
        $rows = $conn->selectWithOptions("SELECT * FROM {$tableName} WHERE userId = ?", [$uuid], $timestampBound->transactionOptions());
        $this->assertCount(1, $rows);
        $this->assertSame($uuid, $rows[0]['userId']);
        $this->assertSame('first', $rows[0]['name']);

        $oldDatetime = Carbon::instance($timestamp->get())->subSecond();

        $timestampBound = new ReadTimestamp($oldDatetime);
        $rows = $conn->selectWithOptions("SELECT * FROM {$tableName} WHERE userId = ?", [$uuid], $timestampBound->transactionOptions());
        $this->assertEmpty($rows);

        $timestampBound = new ExactStaleness(10);
        $rows = $conn->selectWithOptions("SELECT * FROM {$tableName} WHERE userId = ?", [$uuid], $timestampBound->transactionOptions());
        $this->assertEmpty($rows);

        $timestampBound = new MaxStaleness(10);
        $rows = $conn->selectWithOptions("SELECT * FROM {$tableName} WHERE userId = ?", [$uuid], $timestampBound->transactionOptions());
        $this->assertCount(1, $rows);
        $this->assertSame($uuid, $rows[0]['userId']);
        $this->assertSame('first', $rows[0]['name']);

        $timestampBound = new MinReadTimestamp($oldDatetime);
        $rows = $conn->selectWithOptions("SELECT * FROM {$tableName} WHERE userId = ?", [$uuid], $timestampBound->transactionOptions());
        $this->assertCount(1, $rows);
        $this->assertSame($uuid, $rows[0]['userId']);
        $this->assertSame('first', $rows[0]['name']);
    }

    public function test_stale_reads_in_transaction(): void
    {
        $conn = $this->getDefaultConnection();
        $tableName = self::TABLE_NAME_USER;
        $uuid = $this->generateUuid();

        $conn->transaction(function (Connection $conn) use ($tableName, $uuid) {
            $conn->insert("INSERT INTO {$tableName} (`userId`, `name`) VALUES ('{$uuid}', 'first')");

            $oldDatetime = now()->subSecond();

            $bounds = [
                new StrongRead(),
                new ExactStaleness(10),
                new MaxStaleness(10),
                new ReadTimestamp($oldDatetime),
                new MinReadTimestamp($oldDatetime),
            ];
            foreach ($bounds as $timestampBound) {
                $rows = $conn->selectWithOptions("SELECT * FROM {$tableName} WHERE userId = ?", [$uuid], $timestampBound->transactionOptions());
                $this->assertEmpty($rows);
            }
        });
    }

    public function test_stale_reads_with_dataBoost(): void
    {
        $conn = $this->getDefaultConnection();
        $tableName = self::TABLE_NAME_USER;
        $uuid = $this->generateUuid();

        $db = (new SpannerClient([
            'cacheItemPool' => new ArrayAdapter(),
        ]))->connect(
            config('database.connections.main.instance'),
            config('database.connections.main.database'),
        );
        /** @var Timestamp|null $timestamp */
        $timestamp = null;
        $db->runTransaction(function (Transaction $tx) use ($tableName, $uuid, &$timestamp) {
            $name = 'first';
            $tx->executeUpdate("INSERT INTO {$tableName} (`userId`, `name`) VALUES ('{$uuid}', '{$name}')");
            $timestamp = $tx->commit();
        });
        $this->assertNotEmpty($timestamp);

        $oldDatetime = Carbon::instance($timestamp->get())->subSecond();

        $query = "SELECT * FROM {$tableName} WHERE userId = ?";
        $params = [$uuid];
        $options = ['dataBoostEnabled' => true];

        $timestampBound = new StrongRead();
        $rows = $conn->selectWithOptions($query, $params, $options + $timestampBound->transactionOptions());
        $this->assertCount(1, $rows);
        $this->assertSame($uuid, $rows[0]['userId']);
        $this->assertSame('first', $rows[0]['name']);

        $timestampBound = new ReadTimestamp($oldDatetime);
        $rows = $conn->selectWithOptions($query, $params, $options + $timestampBound->transactionOptions());
        $this->assertEmpty($rows);

        $timestampBound = new ExactStaleness(10);
        $rows = $conn->selectWithOptions($query, $params, $options + $timestampBound->transactionOptions());
        $this->assertEmpty($rows);
    }

    public function testEventListenOrder(): void
    {
        $conn = $this->getDefaultConnection();

        $receivedEventClasses = [];
        $this->app['events']->listen(TransactionBeginning::class, function () use (&$receivedEventClasses) {
            $receivedEventClasses[] = TransactionBeginning::class;
        });
        $this->app['events']->listen(QueryExecuted::class, function ($e) use (&$receivedEventClasses) {
            $receivedEventClasses[] = QueryExecuted::class;
        });
        $this->app['events']->listen(TransactionCommitted::class, function () use (&$receivedEventClasses) {
            $receivedEventClasses[] = TransactionCommitted::class;
        });

        $tableName = self::TABLE_NAME_USER;
        $uuid = $this->generateUuid();
        $name = 'test';
        $conn->insert("INSERT INTO {$tableName} (`userId`, `name`) VALUES ('{$uuid}', '{$name}')");

        $this->assertCount(3, $receivedEventClasses);
        $this->assertSame(TransactionBeginning::class, $receivedEventClasses[0]);
        $this->assertSame(QueryExecuted::class, $receivedEventClasses[1]);
        $this->assertSame(TransactionCommitted::class, $receivedEventClasses[2]);
    }

    public function test_escape(): void
    {
        $conn = $this->getDefaultConnection();

        $this->assertSame('true', $conn->escape(true));
        $this->assertSame('false', $conn->escape(false));
        $this->assertSame('1', $conn->escape(1));
        $this->assertSame('0', $conn->escape(0));
        $this->assertSame('-1', $conn->escape(-1));
        $this->assertSame('1.1', $conn->escape(1.1));
        $this->assertSame('"a"', $conn->escape('a'));
        $this->assertSame('"\"a\\\\\\""', $conn->escape('"a\\"'));
        $this->assertSame('r"""' . "\n" . '"""', $conn->escape("\n"));
        $this->assertSame('[]', $conn->escape([]));
        $this->assertSame('["a"]', $conn->escape(['a']));
        $this->assertSame('[false]', $conn->escape([false]));
        $this->assertSame('[1]', $conn->escape([1]));
        $this->assertSame('[1.1]', $conn->escape([1.1]));
    }

    public function test_escape_nested_array(): void
    {
        $this->expectExceptionMessage('Nested arrays are not supported by Cloud Spanner');
        $this->expectException(LogicException::class);

        $conn = $this->getDefaultConnection();
        $this->assertSame('[]', $conn->escape([[]]));
    }

    public function test_escape_nested_object(): void
    {
        $conn = $this->getDefaultConnection();
        $this->assertSame(
            "[false, true, 0, 1, \"a\", 1.1]",
            $conn->escape(new Nested([false, true, 0, 1, "a", 1.1])),
        );
    }

    public function test_getTablePrefix(): void
    {
        config()->set('database.connections.main.prefix', 'test_');
        $tablePrefix = $this->getConnection('main')->getTablePrefix();
        $this->assertSame('test_', $tablePrefix);
    }

    public function test_getQueryGrammar(): void
    {
        $conn = $this->getConnection('main');
        $this->assertInstanceOf(\Colopl\Spanner\Query\Grammar::class, $conn->getQueryGrammar());
    }

    public function test_getSchemaGrammar(): void
    {
        $conn = $this->getConnection('main');
        $conn->useDefaultSchemaGrammar();
        $this->assertInstanceOf(Grammar::class, $conn->getSchemaGrammar());
    }

    public function test_binding_mutable_carbon_doesnt_change_timezone(): void
    {
        $conn = $this->getDefaultConnection();
        $now = now()->setTimezone('Asia/Tokyo');
        $conn->select('SELECT ?', [$now]);
        $this->assertSame('Asia/Tokyo', $now->getTimezone()->getName());
    }

    /**
     * Marker used to abort the RPC as soon as the driver hands the options
     * over to the Google client, so no network call is ever made.
     */
    private const CAPTURE_MARKER = '__options_captured__';

    /**
     * @param array<string, mixed>|null $captured
     * @return Database&Stub
     */
    private function fakeDatabaseCapturing(string $method, ?array &$captured): Database
    {
        $database = $this->createStub(Database::class);
        $database->method($method)->willReturnCallback(
            function (mixed ...$args) use (&$captured): never {
                $options = end($args);
                $captured = is_array($options) ? $options : [];
                throw new RuntimeException(self::CAPTURE_MARKER);
            },
        );

        return $database;
    }

    /**
     * @param array<string, mixed>|null $captured
     * @return Transaction&Stub
     */
    private function fakeTransactionCapturing(string $method, ?array &$captured): Transaction
    {
        $transaction = $this->createStub(Transaction::class);
        $transaction->method($method)->willReturnCallback(
            function (mixed ...$args) use (&$captured): never {
                $options = end($args);
                $captured = is_array($options) ? $options : [];
                throw new RuntimeException(self::CAPTURE_MARKER);
            },
        );

        return $transaction;
    }

    private function assertCaptureMarker(Throwable $e): void
    {
        $messages = [];
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            $messages[] = $current->getMessage();
        }

        $this->assertStringContainsString(
            self::CAPTURE_MARKER,
            implode(' | ', $messages),
            'Expected the RPC to be aborted by the capturing test double.',
        );
    }

    public function test_connection_with_default_timeout_seconds(): void
    {
        $captured = null;
        $database = $this->fakeDatabaseCapturing('execute', $captured);
        $conn = new FakeSpannerConnection($database, ['client' => ['requestTimeout' => 1.5]]);

        try {
            $conn->select('SELECT 1');
            $this->fail('Expected the capturing test double to abort the query.');
        } catch (Throwable $e) {
            $this->assertCaptureMarker($e);
        }

        $this->assertIsArray($captured);
        $this->assertSame(1500, $captured['timeoutMillis']);
    }

    public function test_connection_with_default_timeout_seconds_covers_dml(): void
    {
        $captured = null;
        $transaction = $this->fakeTransactionCapturing('executeUpdate', $captured);
        $conn = new FakeSpannerConnection(
            $this->createStub(Database::class),
            ['client' => ['requestTimeout' => 1.5]],
        );

        try {
            $conn->callExecuteDml($transaction, 'UPDATE `User` SET `name` = ? WHERE true', ['x']);
            $this->fail('Expected the capturing test double to abort the DML.');
        } catch (Throwable $e) {
            $this->assertCaptureMarker($e);
        }

        $this->assertIsArray($captured);
        $this->assertSame(1500, $captured['timeoutMillis']);
    }

    public function test_connection_with_default_timeout_seconds_covers_batch_dml(): void
    {
        $captured = null;
        $transaction = $this->fakeTransactionCapturing('executeUpdateBatch', $captured);
        $conn = new FakeSpannerConnection(
            $this->createStub(Database::class),
            ['client' => ['requestTimeout' => 1.5]],
        );

        try {
            $conn->callExecuteBatchDml($transaction, 'INSERT OR IGNORE `User` (`userId`) VALUES (?)', ['x']);
            $this->fail('Expected the capturing test double to abort the batch DML.');
        } catch (Throwable $e) {
            $this->assertCaptureMarker($e);
        }

        $this->assertIsArray($captured);
        $this->assertSame(1500, $captured['timeoutMillis']);
    }

    public function test_connection_with_default_timeout_seconds_covers_partitioned_dml(): void
    {
        $captured = null;
        $database = $this->fakeDatabaseCapturing('executePartitionedUpdate', $captured);
        $conn = new FakeSpannerConnection($database, ['client' => ['requestTimeout' => 1.5]]);

        try {
            $conn->runPartitionedDml('UPDATE `User` SET `name` = `name` WHERE true');
            $this->fail('Expected the capturing test double to abort the partitioned DML.');
        } catch (Throwable $e) {
            $this->assertCaptureMarker($e);
        }

        $this->assertIsArray($captured);
        $this->assertSame(1500, $captured['timeoutMillis']);
    }

    /**
     * @return array<string, array{string, callable(FakeSpannerConnection): void}>
     */
    public static function mutationMethodProvider(): array
    {
        return [
            'insert' => ['insertBatch', static fn(FakeSpannerConnection $conn) => $conn->insertUsingMutation('User', ['userId' => 'x'])],
            'update' => ['updateBatch', static fn(FakeSpannerConnection $conn) => $conn->updateUsingMutation('User', ['userId' => 'x'])],
            'insertOrUpdate' => ['insertOrUpdateBatch', static fn(FakeSpannerConnection $conn) => $conn->insertOrUpdateUsingMutation('User', ['userId' => 'x'])],
            'delete' => ['delete', static fn(FakeSpannerConnection $conn) => $conn->deleteUsingMutation('User', ['x'])],
        ];
    }

    /**
     * @param callable(FakeSpannerConnection): void $mutate
     */
    #[DataProvider('mutationMethodProvider')]
    public function test_connection_with_default_timeout_seconds_covers_mutations(string $method, callable $mutate): void
    {
        $captured = null;
        $database = $this->fakeDatabaseCapturing($method, $captured);
        $conn = new FakeSpannerConnection($database, ['client' => ['requestTimeout' => 1.5]]);

        try {
            $mutate($conn);
            $this->fail('Expected the capturing test double to abort the mutation.');
        } catch (Throwable $e) {
            $this->assertCaptureMarker($e);
        }

        $this->assertIsArray($captured);
        $this->assertSame(1500, $captured['timeoutMillis']);
    }

    public function test_connection_with_default_timeout_seconds_covers_transaction_begin_and_commit(): void
    {
        $captured = null;
        $database = $this->fakeDatabaseCapturing('runTransaction', $captured);
        $conn = new FakeSpannerConnection($database, ['client' => ['requestTimeout' => 1.5]]);

        try {
            $conn->transaction(fn() => null);
            $this->fail('Expected the capturing test double to abort the transaction.');
        } catch (Throwable $e) {
            $this->assertCaptureMarker($e);
        }

        $this->assertIsArray($captured);
        $this->assertSame(1500, $captured['timeoutMillis']);
        $this->assertSame(1500, $conn->getCommitOptions()['timeoutMillis']);
    }

    /**
     * `Database::snapshot()` starts a read-only transaction with its own RPC, so it must
     * also carry the connection's default timeout.
     *
     * @param array<string, mixed>|null $captured
     * @return Database&Stub
     */
    private function fakeDatabaseCapturingSnapshot(?array &$captured): Database
    {
        $database = $this->createStub(Database::class);
        $database->method('snapshot')->willReturnCallback(
            function (array $options = []) use (&$captured): Snapshot {
                $captured = $options;
                return $this->createStub(Snapshot::class);
            },
        );

        return $database;
    }

    public function test_connection_with_default_timeout_seconds_covers_snapshot(): void
    {
        $captured = null;
        $conn = new FakeSpannerConnection(
            $this->fakeDatabaseCapturingSnapshot($captured),
            ['client' => ['requestTimeout' => 1.5]],
        );

        $result = $conn->snapshot(new StrongRead(), static fn() => 'done');

        $this->assertSame('done', $result);
        $this->assertIsArray($captured);
        $this->assertSame(['strong' => true, 'timeoutMillis' => 1500], $captured);
        $this->assertFalse($conn->inSnapshot());
    }

    public function test_connection_with_default_timeout_seconds_covers_snapshot_with_timestamp_bound(): void
    {
        $captured = null;
        $conn = new FakeSpannerConnection(
            $this->fakeDatabaseCapturingSnapshot($captured),
            ['client' => ['requestTimeout' => 1.5]],
        );

        $duration = new Duration(['seconds' => 10]);
        $conn->snapshot(new ExactStaleness($duration), static fn() => null);

        $this->assertIsArray($captured);
        $this->assertSame(1500, $captured['timeoutMillis']);
        $this->assertSame(
            $duration,
            $captured['exactStaleness'],
            'The timestamp bound options must be preserved alongside the timeout.',
        );
    }

    public function test_connection_without_default_timeout_seconds_covers_snapshot(): void
    {
        $captured = null;
        $conn = new FakeSpannerConnection($this->fakeDatabaseCapturingSnapshot($captured), []);

        $conn->snapshot(new StrongRead(), static fn() => null);

        $this->assertIsArray($captured);
        $this->assertArrayHasKey('timeoutMillis', $captured);
        $this->assertNull($captured['timeoutMillis']);
    }

    /**
     * `Database::transaction()` is the RPC issued by `beginTransaction()`, which is a
     * separate path from `runTransaction()` used by `transaction()`.
     *
     * @param list<array<string, mixed>> $captured
     * @param list<Throwable> $throwOnCall exception to throw for the nth call, or null
     * @return Database&Stub
     */
    private function fakeDatabaseCapturingTransaction(array &$captured, array $throwOnCall = []): Database
    {
        $database = $this->createStub(Database::class);
        $database->method('transaction')->willReturnCallback(
            function (array $options = []) use (&$captured, $throwOnCall): Transaction {
                $captured[] = $options;
                $exception = $throwOnCall[count($captured) - 1] ?? null;
                if ($exception !== null) {
                    throw $exception;
                }
                return $this->createStub(Transaction::class);
            },
        );

        return $database;
    }

    public function test_connection_with_default_timeout_seconds_covers_begin_transaction(): void
    {
        $captured = [];
        $conn = new FakeSpannerConnection(
            $this->fakeDatabaseCapturingTransaction($captured),
            ['client' => ['requestTimeout' => 1.5]],
        );

        $conn->beginTransaction();

        $this->assertCount(1, $captured);
        $this->assertSame(['timeoutMillis' => 1500], $captured[0]);
        $this->assertTrue($conn->inTransaction());
    }

    public function test_connection_without_default_timeout_seconds_covers_begin_transaction(): void
    {
        $captured = [];
        $conn = new FakeSpannerConnection($this->fakeDatabaseCapturingTransaction($captured), []);

        $conn->beginTransaction();

        $this->assertCount(1, $captured);
        $this->assertArrayHasKey('timeoutMillis', $captured[0]);
        $this->assertNull($captured[0]['timeoutMillis']);
    }

    public function test_connection_with_default_timeout_seconds_covers_begin_transaction_retry_after_lost_connection(): void
    {
        $captured = [];
        $conn = new FakeSpannerConnection(
            $this->fakeDatabaseCapturingTransaction($captured, [new RuntimeException('server has gone away')]),
            ['client' => ['requestTimeout' => 1.5]],
        );

        $conn->beginTransaction();

        $this->assertCount(2, $captured, 'The lost connection must be retried once.');
        $this->assertSame(['timeoutMillis' => 1500], $captured[0]);
        $this->assertSame(
            ['timeoutMillis' => 1500],
            $captured[1],
            'The retry after reconnecting must also carry the default timeout.',
        );
        $this->assertTrue($conn->inTransaction());
    }

    public function test_partitioned_query_splits_batch_and_snapshot_options(): void
    {
        $batchOptions = null;
        $snapshotOptions = null;

        $batchSnapshot = $this->createStub(BatchSnapshot::class);
        $batchSnapshot->method('partitionQuery')->willReturn([]);

        $batchClient = $this->createStub(BatchClient::class);
        $batchClient->method('snapshot')->willReturnCallback(
            function (array $options = []) use (&$snapshotOptions, $batchSnapshot): BatchSnapshot {
                $snapshotOptions = $options;
                return $batchSnapshot;
            },
        );

        $client = $this->createStub(SpannerClient::class);
        $client->method('batch')->willReturnCallback(
            function (string $instanceId, string $database, array $options = []) use (&$batchOptions, $batchClient): BatchClient {
                $batchOptions = $options;
                return $batchClient;
            },
        );

        $conn = new FakeSpannerConnection($this->createStub(Database::class), [], $client);

        $duration = new Duration(['seconds' => 10]);
        $rows = $conn->selectWithOptions('SELECT 1', [], [
            'dataBoostEnabled' => true,
            'databaseRole' => 'reader',
            'exactStaleness' => $duration,
        ]);

        $this->assertSame([], $rows);
        $this->assertSame(
            ['databaseRole' => 'reader'],
            $batchOptions,
            'databaseRole belongs to the BatchClient, not the snapshot.',
        );
        $this->assertSame(
            ['transactionOptions' => ['exactStaleness' => $duration]],
            $snapshotOptions,
            'Timestamp bounds must be nested under transactionOptions for the batch snapshot.',
        );
    }

    /**
     * @param array<string, mixed>|null $captured
     * @return Transaction&Stub
     */
    private function fakeActiveTransactionCapturingRollback(?array &$captured): Transaction
    {
        $transaction = $this->createStub(Transaction::class);
        $transaction->method('state')->willReturn(Transaction::STATE_ACTIVE);
        $transaction->method('id')->willReturn('fake-transaction-id');
        $transaction->method('rollBack')->willReturnCallback(
            function (mixed ...$args) use (&$captured): void {
                $options = $args[0] ?? [];
                $captured = is_array($options) ? $options : [];
            },
        );

        return $transaction;
    }

    public function test_connection_with_default_timeout_seconds_covers_rollback(): void
    {
        $captured = null;
        $transaction = $this->fakeActiveTransactionCapturingRollback($captured);
        $conn = new FakeSpannerConnection(
            $this->createStub(Database::class),
            ['client' => ['requestTimeout' => 1.5]],
        );

        $conn->callPerformRollBack($transaction);

        $this->assertIsArray($captured);
        $this->assertSame(1500, $captured['timeoutMillis']);
        $this->assertFalse($conn->inTransaction());
    }

    public function test_connection_without_default_timeout_seconds_covers_rollback(): void
    {
        $captured = null;
        $transaction = $this->fakeActiveTransactionCapturingRollback($captured);
        $conn = new FakeSpannerConnection($this->createStub(Database::class), []);

        $conn->callPerformRollBack($transaction);

        $this->assertIsArray($captured);
        $this->assertNull($captured['timeoutMillis']);
    }

    public function test_rollback_is_skipped_when_transaction_is_not_active(): void
    {
        $captured = null;
        $transaction = $this->createStub(Transaction::class);
        $transaction->method('state')->willReturn(Transaction::STATE_ROLLED_BACK);
        $transaction->method('id')->willReturn('fake-transaction-id');
        $transaction->method('rollBack')->willReturnCallback(
            function (mixed ...$args) use (&$captured): void {
                $captured = $args;
            },
        );

        $conn = new FakeSpannerConnection(
            $this->createStub(Database::class),
            ['client' => ['requestTimeout' => 1.5]],
        );

        $conn->callPerformRollBack($transaction);

        $this->assertNull($captured, 'rollBack() must not be called on an inactive transaction.');
        $this->assertFalse($conn->inTransaction());
    }

    public function test_connection_without_default_timeout_seconds_sends_no_timeout(): void
    {
        $captured = null;
        $database = $this->fakeDatabaseCapturing('execute', $captured);
        $conn = new FakeSpannerConnection($database, []);

        try {
            $conn->select('SELECT 1');
            $this->fail('Expected the capturing test double to abort the query.');
        } catch (Throwable $e) {
            $this->assertCaptureMarker($e);
        }

        $this->assertIsArray($captured);
        $this->assertNull($captured['timeoutMillis']);
    }

    public function test_connection_with_default_timeout_below_one_millisecond_is_rejected(): void
    {
        $conn = new FakeSpannerConnection(
            $this->createStub(Database::class),
            ['client' => ['requestTimeout' => 0.0009]],
        );

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Request timeout must be >= 1ms.');

        $conn->select('SELECT 1');
    }
}
