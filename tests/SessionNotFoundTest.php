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
use Google\Cloud\Spanner\V1\Session;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

use function assert;

class SessionNotFoundTest extends TestCase
{
    protected CacheItemPoolInterface $sessionPool;

    private function getSessionNotFoundConnection(): Connection
    {
        $config = $this->app['config']->get('database.connections.main');

        $this->sessionPool = new ArrayAdapter();
        $conn = new Connection($config['instance'], $config['database'], '', $config, null, $this->sessionPool);
        $this->setUpDatabaseOnce($conn);

        // force creation of session.
        $conn->selectOne('SELECT 1');

        return $conn;
    }

    private function deleteSession(Connection $conn): void
    {
        // Replace the session in the session cache with a deleted session to simulate a session not found error.
        $sessionCache = $conn->getSpannerDatabase()->session();
        $refClass = new \ReflectionClass($sessionCache);
        $sessionProp = $refClass->getProperty('session');
        $session = $sessionProp->getValue($sessionCache);
        assert($session instanceof Session);
        $sessionClass = new \ReflectionClass($session);
        $nameProp = $sessionClass->getProperty('name');
        $nameProp->setValue($session, $session->getName() . '_deleted');

        // Also update the session to replicate real world scenario where the session is deleted from the server and
        // the cache reflects that condition.
        $item = $this->sessionPool->getItem(array_key_first($this->sessionPool->getValues()));
        $session->mergeFromString($item->get());
        $session->setName($session->getName() . '_deleted');
        $item->set($session->serializeToString());
        $this->sessionPool->save($item);
    }

    public function test_session_not_found_handling(): void
    {
        $conn = $this->getSessionNotFoundConnection();

        $conn->selectOne('SELECT 1');

        $this->deleteSession($conn);

        $this->assertSame([12345], $conn->selectOne('SELECT 12345'));
    }

    public function test_session_not_found_in_transaction(): void
    {
        $conn = $this->getSessionNotFoundConnection();

        $passes = 0;

        $conn->transaction(function () use ($conn, &$passes) {

            if ($passes === 0) {
                $this->deleteSession($conn);
                $passes++;
            }

            $this->assertSame([12345], $conn->selectOne('SELECT 12345'));

            $passes++;
        });
        $this->assertSame(2, $passes, 'Transaction should be called twice');
    }

    public function test_session_not_found_when_committing(): void
    {
        $conn = $this->getSessionNotFoundConnection();

        $passes = 0;

        $conn->transaction(function () use ($conn, &$passes) {

            $this->assertSame([12345], $conn->selectOne('SELECT 12345'));

            if ($passes === 0) {
                $this->deleteSession($conn);
            }
            $passes++;
        });
        $this->assertSame(2, $passes, 'Transaction should be called twice');
    }

    public function test_session_not_found_when_rolling_back(): void
    {
        $conn = $this->getSessionNotFoundConnection();

        $passes = 0;

        $conn->transaction(function () use ($conn, &$passes) {

            $this->assertSame([12345], $conn->selectOne('SELECT 12345'));

            if ($passes === 0) {
                $this->deleteSession($conn);
            }
            $passes++;
            // explicit rollback should force rerunning of code
            $conn->rollback();
        });
        $this->assertSame(2, $passes, 'Transaction should be called twice');
    }

    public function test_session_not_found_on_nested_transaction(): void
    {
        $conn = $this->getSessionNotFoundConnection();

        $passes = 0;

        $conn->transaction(function () use ($conn, &$passes) {
            $conn->transaction(function () use ($conn, &$passes) {
                $this->assertSame([12345], $conn->selectOne('SELECT 12345'));

                if ($passes === 0) {
                    $this->deleteSession($conn);
                }
                $passes++;
            });
        });
        $this->assertSame(2, $passes, 'Transaction should be called twice');
    }

    public function test_session_not_found_on_cursor(): void
    {
        $conn = $this->getSessionNotFoundConnection();

        $passes = 0;

        $conn->transaction(function () use ($conn, &$passes) {
            if ($passes === 0) {
                $this->deleteSession($conn);
                $passes++;
            }

            $cursor = $conn->cursor('SELECT 12345');

            $this->assertSame([12345], $cursor->current());

            $passes++;
        });
        $this->assertSame(2, $passes, 'Transaction should be called twice');
    }
}
