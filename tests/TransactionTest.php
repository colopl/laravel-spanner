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
use Exception;
use Google\Cloud\Core\Exception\AbortedException;
use Google\Cloud\Core\Exception\NotFoundException;
use Google\Cloud\Spanner\Transaction;
use Google\Cloud\Spanner\TransactionalReadInterface;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

class TransactionTest extends TestCase
{
    public function testBegin(): void
    {
        Event::fake();
        $conn = $this->getDefaultConnection();

        $conn->beginTransaction();
        $t = $conn->getCurrentTransaction();
        $this->assertInstanceOf(Transaction::class, $t);
        $this->assertSame(TransactionalReadInterface::STATE_ACTIVE, $t->state());

        $conn->commit();
        $this->assertSame(TransactionalReadInterface::STATE_COMMITTED, $t->state());
        Event::assertDispatchedTimes(TransactionBeginning::class);
        Event::assertDispatchedTimes(TransactionCommitting::class);
        Event::assertDispatchedTimes(TransactionCommitted::class);
        Event::assertDispatchedTimes(TransactionRolledBack::class, 0);
    }

    public function testCallback(): void
    {
        Event::fake();
        $conn = $this->getDefaultConnection();
        $result = $conn->transaction(function (Connection $conn) {
            $this->assertSame(TransactionalReadInterface::STATE_ACTIVE, $conn->getCurrentTransaction()?->state());
            return 1;
        });
        $this->assertSame(1, $result);
        Event::assertDispatchedTimes(TransactionBeginning::class);
        Event::assertDispatchedTimes(TransactionCommitting::class);
        Event::assertDispatchedTimes(TransactionCommitted::class);
        Event::assertDispatchedTimes(TransactionRolledBack::class, 0);
    }

    public function testCommit(): void
    {
        Event::fake();
        $conn = $this->getDefaultConnection();
        $tableName = self::TABLE_NAME_USER;
        $qb = $conn->table($tableName);
        $insertRow = [
            'userId' => $this->generateUuid(),
            'name' => 'test',
        ];

        $conn->transaction(function (Connection $conn) use ($qb, $insertRow) {
            $this->assertSame(TransactionalReadInterface::STATE_ACTIVE, $conn->getCurrentTransaction()?->state());
            $qb->insert($insertRow);
        });

        $this->assertDatabaseHas($tableName, $insertRow);

        Event::assertDispatchedTimes(TransactionBeginning::class);
        Event::assertDispatchedTimes(TransactionCommitting::class);
        Event::assertDispatchedTimes(TransactionCommitted::class);
        Event::assertDispatchedTimes(TransactionRolledBack::class, 0);
    }

    public function test_commit_with_options(): void
    {
        $conn = $this->getDefaultConnection();
        /** @var Transaction $tx */
        $tx = $conn->transaction(function (Connection $conn) {
            return $conn->getCurrentTransaction();
        });
        $this->assertNotNull($tx);
        $this->assertNull($tx->getCommitStats());
        $this->assertSame(['timeoutMillis' => 600000], $conn->getCommitOptions());

        $newOptions = ['returnCommitStats' => true, 'timeoutMillis' => 600000];
        $conn->setCommitOptions($newOptions);
        $this->assertSame($newOptions, $conn->getCommitOptions());

        // True test for commit with options only works on the real Spanner.
        if (getenv('SPANNER_EMULATOR_HOST')) {
            $this->markTestSkipped(
                'Cannot fully verify commit options on emulator. ' .
                'Feature request for emulator: https://github.com/GoogleCloudPlatform/cloud-spanner-emulator/issues/184',
            );
        }

        /** @var Transaction $tx */
        $tx = $conn->transaction(function (Connection $conn) {
            $conn->table(self::TABLE_NAME_USER)->insert(['userId' => $this->generateUuid(), 'name' => 'test']);
            return $conn->getCurrentTransaction();
        });
        $this->assertSame(2, $tx->getCommitStats()->getMutationCount());
    }

    public function testRollbackBeforeCommit(): void
    {
        Event::fake();
        $conn = $this->getDefaultConnection();
        $tableName = self::TABLE_NAME_USER;
        $insertRow = [
            'userId' => $this->generateUuid(),
            'name' => 'test',
        ];

        try {
            $conn->transaction(function (Connection $conn) {
                $this->assertSame(TransactionalReadInterface::STATE_ACTIVE, $conn->getCurrentTransaction()?->state());
                throw new RuntimeException('abort test');
            });
        } catch (RuntimeException $ex) {
            if (!Str::contains($ex->getMessage(), 'abort test')) {
                throw $ex;
            }
        }

        $this->assertDatabaseMissing($tableName, $insertRow);

        Event::assertDispatchedTimes(TransactionBeginning::class);
        Event::assertDispatchedTimes(TransactionCommitting::class, 0);
        Event::assertDispatchedTimes(TransactionCommitted::class, 0);
        Event::assertDispatchedTimes(TransactionRolledBack::class);
    }

    public function testNestedTransaction(): void
    {
        Event::fake();
        $conn = $this->getDefaultConnection();
        $tableName = self::TABLE_NAME_USER;
        $qb = $conn->table($tableName);

        $insertRow = [
            'userId' => $this->generateUuid(),
            'name' => 'test',
        ];

        $conn->transaction(function () use ($conn, $qb, $insertRow) {
            $this->assertSame(1, $conn->transactionLevel());
            $conn->transaction(function () use ($conn, $qb, $insertRow) {
                $this->assertSame(2, $conn->transactionLevel());
                $conn->transaction(function () use ($conn, $qb, $insertRow) {
                    $this->assertSame(3, $conn->transactionLevel());
                    $qb->insert($insertRow);
                });
                $this->assertSame(2, $conn->transactionLevel());
            });
            $this->assertSame(1, $conn->transactionLevel());
        });
        $this->assertDatabaseHas($tableName, $insertRow);
        Event::assertDispatchedTimes(TransactionCommitting::class);
        Event::assertDispatchedTimes(TransactionCommitted::class, 3);

        $cnt = 0;
        $conn->transaction(function () use ($conn, &$cnt) {
            $cnt++;
            $conn->transaction(function () use (&$cnt) {
                if ($cnt < 2) {
                    throw new AbortedException('aborted');
                }
            });
        });
        $this->assertSame(2, $cnt);
        Event::assertDispatchedTimes(TransactionCommitting::class, 2);
        Event::assertDispatchedTimes(TransactionCommitted::class, 5);
    }

    public function testReadOnTransaction(): void
    {
        $conn = $this->getDefaultConnection();

        $tableName = self::TABLE_NAME_USER;
        $qb = $conn->table($tableName);

        $insertRow = [
            'userId' => $this->generateUuid(),
            'name' => 'test',
        ];

        $conn->transaction(function () use ($qb, $insertRow) {
            $qb->insert($insertRow);
        });

        $this->assertDatabaseHas($tableName, $insertRow);
    }

    public function test_afterCommit(): void
    {
        $conn = $this->getDefaultConnection();

        $tableName = self::TABLE_NAME_USER;
        $qb = $conn->table($tableName);

        $count = 0;
        $conn->transaction(function (Connection $conn) use ($qb, &$count) {
            $qb->insert(['userId' => $this->generateUuid(), 'name' => 't']);
            $conn->afterCommit(static function () use (&$count) {
                $count++;
            });
        });

        // Should not be called on second try.
        $conn->transaction(function () use ($qb) {
            $qb->insert(['userId' => $this->generateUuid(), 'name' => 't']);
        });

        $this->assertSame(1, $count);
    }

    public function test_afterCommit_not_called_on_rollback(): void
    {
        $conn = $this->getDefaultConnection();

        $tableName = self::TABLE_NAME_USER;
        $qb = $conn->table($tableName);

        $count = 0;
        try {
            $conn->transaction(function (Connection $conn) use ($qb, &$count) {
                $qb->insert(['userId' => $this->generateUuid(), 'name' => 't']);
                $conn->afterCommit(static function () use (&$count) {
                    $count++;
                });
                throw new RuntimeException('fail');
            });
        } catch (RuntimeException) {
            // do nothing
        }

        $this->assertSame(0, $count);
    }

    public function test_afterCommit_can_write(): void
    {
        $conn = $this->getDefaultConnection();

        $tableName = self::TABLE_NAME_USER;
        $insertRow = ['userId' => $this->generateUuid(), 'name' => 't'];

        $conn->transaction(function (Connection $conn) use ($tableName, $insertRow) {
            $conn->afterCommit(static function () use ($conn, $tableName, $insertRow) {
                $conn->table($tableName)->insert($insertRow);
            });
        });

        $this->assertDatabaseHas($tableName, $insertRow);
    }

    public function test_afterCommit_can_write_with_deprecated_commit(): void
    {
        $conn = $this->getDefaultConnection();

        $tableName = self::TABLE_NAME_USER;
        $insertRow = ['userId' => $this->generateUuid(), 'name' => 't'];

        $conn->beginTransaction();
        $conn->afterCommit(static function () use ($conn, $tableName, $insertRow) {
            $conn->table($tableName)->insert($insertRow);
        });
        $conn->commit();

        $this->assertDatabaseHas($tableName, $insertRow);
    }

    public function test_afterCommit_called_once_after_retry(): void
    {
        $conn = $this->getDefaultConnection();

        $tableName = self::TABLE_NAME_USER;
        $insertRow = ['userId' => $this->generateUuid(), 'name' => 't'];

        $attempts = 0;
        $count = 0;
        $conn->transaction(function (Connection $conn) use ($tableName, $insertRow, &$attempts, &$count) {
            $attempts++;
            $conn->afterCommit(static function () use ($conn, $tableName, $insertRow, &$count) {
                $count++;
                $conn->table($tableName)->insert($insertRow);
            });
            if ($attempts < 2) {
                throw new AbortedException('aborted');
            }
        });

        $this->assertSame(2, $attempts);
        $this->assertSame(1, $count);
        $this->assertDatabaseHas($tableName, $insertRow);
    }

    public function test_afterCommit_aborted_does_not_retry_committed_transaction(): void
    {
        $conn = $this->getDefaultConnection();

        $tableName = self::TABLE_NAME_USER;
        $insertRow = ['userId' => $this->generateUuid(), 'name' => 't'];

        $attempts = 0;
        $count = 0;
        $caught = null;
        try {
            $conn->transaction(function (Connection $conn) use ($tableName, $insertRow, &$attempts, &$count) {
                $attempts++;
                $conn->table($tableName)->insert($insertRow);
                $conn->afterCommit(static function () use (&$count) {
                    $count++;
                    throw new AbortedException('aborted');
                });
            });
        } catch (AbortedException $e) {
            $caught = $e;
        }

        $this->assertInstanceOf(AbortedException::class, $caught);
        $this->assertSame(1, $attempts);
        $this->assertSame(1, $count);
        $this->assertSame(0, $conn->transactionLevel());
        $this->assertDatabaseHas($tableName, $insertRow);
    }

    public function testRetrySuccess(): void
    {
        Event::fake();
        $conn = $this->getDefaultConnection();

        $tableName = self::TABLE_NAME_USER;
        $qb = $conn->table($tableName);

        $insertRow = [
            'userId' => $this->generateUuid(),
            'name' => 'test',
        ];

        $maxAttempts = 4;
        $cnt = 0;
        $conn->transaction(function () use ($qb, $insertRow, &$cnt) {
            $cnt++;
            if ($cnt < 4) {
                throw new AbortedException('mock aborted exception');
            }
            // will success on the 4th try
            $qb->insert($insertRow);
        }, $maxAttempts);

        $this->assertDatabaseHas($tableName, $insertRow);
        Event::assertDispatchedTimes(TransactionBeginning::class, $maxAttempts);
        Event::assertDispatchedTimes(TransactionCommitting::class, 1);
        Event::assertDispatchedTimes(TransactionCommitted::class, 1);
        Event::assertDispatchedTimes(TransactionRolledBack::class, $maxAttempts - 1);
    }

    /**
     * NOTE: This test will take at least 10 seconds to complete
     */
    public function test_lock_timeout(): void
    {
        if (getenv('SPANNER_EMULATOR_HOST')) {
            $this->markTestSkipped('Cannot test lock on emulator since emulator only supports 1 transaction.');
        }

        Event::fake();

        $conn = $this->getDefaultConnection();
        $conn2 = $this->getAlternativeConnection();

        $tableName = self::TABLE_NAME_USER;
        $userId = $this->generateUuid();

        $insertRow = [
            'userId' => $userId,
            'name' => 'test',
        ];
        $qb = $conn->table($tableName);
        $qb2 = $conn2->table($tableName);

        $qb->insert($insertRow);

        $caughtException = null;
        try {
            $conn->transaction(function () use ($conn2, $qb, $qb2, $userId) {
                // SELECTing within a read-write transaction causes row to acquire shared lock
                $qb->where('userId', $userId)->first();

                $conn2->transaction(function () use ($qb2, $userId) {
                    // This will time out and result in AbortedException since row is locked
                    $qb2->where('userId', $userId)->update(['name' => 'updated']);
                }, 1);
            }, 1);
        } catch (Exception $ex) {
            $caughtException = $ex;
        }

        $this->assertSame('updated', $qb->where('userId', $userId)->first()['name']);
        $this->assertInstanceOf(AbortedException::class, $caughtException);
        $this->assertStringContainsString('ABORTED', $caughtException->getMessage());
        Event::assertDispatchedTimes(TransactionBeginning::class, 2);
        Event::assertDispatchedTimes(TransactionCommitting::class, 2);
        Event::assertDispatchedTimes(TransactionCommitted::class, 1);
        Event::assertDispatchedTimes(TransactionRolledBack::class, 1);
    }

    public function test_default_attempts(): void
    {
        $events = Event::fake();
        $conn = $this->getDefaultConnection();
        $aborted = false;
        $attempts = 11;
        try {
            $conn->transaction(fn() => throw new AbortedException('abort'));
        } catch (AbortedException) {
            $aborted = true;
        }

        $this->assertTrue($aborted);
        $events->assertDispatchedTimes(TransactionBeginning::class, $attempts);
        $events->assertDispatchedTimes(TransactionCommitting::class, 0);
        $events->assertDispatchedTimes(TransactionCommitted::class, 0);
        $events->assertDispatchedTimes(TransactionRolledBack::class, $attempts);
        $this->assertSame($attempts, $conn->getDefaultMaxTransactionAttempts());
    }

    public function test_user_defined_attempts(): void
    {
        $events = Event::fake();
        $conn = $this->getDefaultConnection();
        $aborted = false;
        $attempts = 3;
        try {
            $conn->transaction(fn() => throw new AbortedException('abort'), $attempts);
        } catch (AbortedException) {
            $aborted = true;
        }

        $this->assertTrue($aborted);
        $events->assertDispatchedTimes(TransactionBeginning::class, $attempts);
        $events->assertDispatchedTimes(TransactionCommitting::class, 0);
        $events->assertDispatchedTimes(TransactionCommitted::class, 0);
        $events->assertDispatchedTimes(TransactionRolledBack::class, $attempts);
        $this->assertSame(11, $conn->getDefaultMaxTransactionAttempts());
    }

    public function test_setDefaultMaxTransactionAttempts(): void
    {
        $events = Event::fake();
        $attempts = 2;
        $conn = $this->getDefaultConnection();
        $conn->setDefaultMaxTransactionAttempts($attempts);
        $aborted = false;
        try {
            $conn->transaction(fn() => throw new AbortedException('abort'));
        } catch (AbortedException) {
            $aborted = true;
        }

        $this->assertTrue($aborted);
        $this->assertSame($attempts, $conn->getDefaultMaxTransactionAttempts());
        $events->assertDispatchedTimes(TransactionBeginning::class, $attempts);
        $events->assertDispatchedTimes(TransactionCommitting::class, 0);
        $events->assertDispatchedTimes(TransactionCommitted::class, 0);
        $events->assertDispatchedTimes(TransactionRolledBack::class, $attempts);
    }

    public function test_reset_on_exceptions(): void
    {
        $conn = $this->getDefaultConnection();
        $exceptionThrown = false;
        try {
            $conn->transaction(function (Connection $conn) {
                $this->assertSame(1, $conn->transactionLevel());
                throw new NotFoundException('NG');
            });
        } catch (NotFoundException) {
            $exceptionThrown = true;
        }

        $this->assertTrue($exceptionThrown);
        $this->assertfalse($conn->inTransaction());
        $this->assertSame(0, $conn->transactionLevel());
    }

    public function test_reset_on_rollback_exceptions(): void
    {
        $base = $this->getDefaultConnection();
        $aborted = false;

        $conn = new class ($base) extends Connection {
            public function __construct(Connection $base)
            {
                parent::__construct(
                    $base->instanceId,
                    $base->database,
                    $base->tablePrefix,
                    $base->config,
                    $base->authCache,
                    $base->sessionCache,
                );
            }

            protected function performRollBack($toLevel): void
            {
                $this->currentTransaction = null;
                throw new AbortedException('NG');
            }
        };

        try {
            $conn->transaction(function (Connection $conn): mixed {
                $this->assertTrue($conn->inTransaction());
                $this->assertSame(1, $conn->transactionLevel());
                throw new RuntimeException('Trigger rollback');
            });
        } catch (AbortedException) {
            // do nothing.
            $aborted = true;
        }

        $this->assertTrue($aborted);
        $this->assertFalse($conn->inTransaction());
        $this->assertSame(0, $conn->transactionLevel());
    }

    private int $transactionOpsRun = 0;

    /**
     * Property: for random nestings of transaction(), beginTransaction()/commit()/rollBack()
     * and inserts, transactionLevel() always equals the nesting depth, inTransaction() is true
     * exactly when that depth is above 0, the rows left in the table are those of the
     * outermost blocks that committed, and the connection still works afterwards.
     *
     * Cloud Spanner has no savepoints, so an inner rollBack() or a caught exception from an
     * inner transaction() only lowers the level: the inner writes stay in the outer
     * transaction and are committed or rolled back with it.
     *
     * Operations, as printed on failure:
     * - ['insert', id]
     * - ['tx', end, children]: $conn->transaction(), with end one of
     *   return, throw, abort-once (AbortedException on the first attempt only),
     *   abort-always (AbortedException on every attempt, with 2 attempts)
     * - ['manual', end, children]: beginTransaction(), the children, then end: one of
     *   commit, rollBack, rollBackTo (rollBack() given the level from before beginTransaction())
     * An exception from a 'throw' or 'abort-*' block is caught right after that block.
     *
     * Inputs come from a fixed seed so failures reproduce; change the seed to explore.
     */
    public function testRandomOperationSequences(): void
    {
        $seed = 20261217;
        $cases = 60;
        $random = new Randomizer(new Mt19937($seed));
        $name = (string) $this->getDefaultConnection()->getName();

        for ($i = 0; $i < $cases; $i++) {
            $nextId = 0;
            $ops = $this->randomTransactionOps($random, 0, $nextId);
            if ($this->transactionOpsFailure($name, $ops) === null) {
                continue;
            }
            $ops = $this->shrinkTransactionOps($name, $ops);
            $this->fail(sprintf(
                "seed %d, case %d: %s\noperations: %s",
                $seed,
                $i,
                $this->transactionOpsFailure($name, $ops),
                json_encode($ops),
            ));
        }

        $this->addToAssertionCount($cases);
    }

    /**
     * @return list<array<int, mixed>>
     */
    private function randomTransactionOps(Randomizer $random, int $depth, int &$nextId): array
    {
        $txEnds = ['return', 'return', 'throw', 'abort-once', 'abort-always'];
        $manualEnds = ['commit', 'commit', 'rollBack', 'rollBackTo'];
        $ops = [];
        $count = $random->getInt(1, 4);
        for ($i = 0; $i < $count; $i++) {
            $kind = $depth < 3 ? $random->getInt(0, 5) : 0;
            if ($kind <= 1) {
                $ops[] = ['insert', $nextId++];
            } elseif ($kind <= 3) {
                $end = $txEnds[$random->getInt(0, count($txEnds) - 1)];
                $ops[] = ['tx', $end, $this->randomTransactionOps($random, $depth + 1, $nextId)];
            } else {
                $end = $manualEnds[$random->getInt(0, count($manualEnds) - 1)];
                $ops[] = ['manual', $end, $this->randomTransactionOps($random, $depth + 1, $nextId)];
            }
        }
        return $ops;
    }

    /**
     * Runs the operations on a fresh connection.
     *
     * @param list<array<int, mixed>> $ops
     * @return string|null why the run failed, or null when it matched the model
     */
    private function transactionOpsFailure(string $name, array $ops): ?string
    {
        // A fresh connection, so a run that left the connection broken does not affect the next one.
        $this->app['db']->purge($name);
        $conn = $this->app['db']->connection($name);
        assert($conn instanceof Connection);
        $prefix = 'pbt' . (++$this->transactionOpsRun) . '-';

        try {
            $this->runTransactionOps($conn, $ops, 0, $prefix);

            $expected = [];
            foreach ($this->committedTransactionOpIds($ops) as $id) {
                $expected[] = $prefix . $id;
            }
            sort($expected);
            $actual = $conn->table(self::TABLE_NAME_USER)
                ->where('userId', 'like', $prefix . '%')
                ->pluck('userId')
                ->all();
            sort($actual);
            if ($actual !== $expected) {
                return 'committed rows ' . json_encode($actual) . ', expected ' . json_encode($expected);
            }

            // The connection must still work for the next transaction.
            $conn->transaction(function (Connection $conn) use ($prefix) {
                $conn->table(self::TABLE_NAME_USER)->insert(['userId' => $prefix . 'after', 'name' => 'pbt']);
            });
            if ($conn->table(self::TABLE_NAME_USER)->where('userId', $prefix . 'after')->count() !== 1) {
                return 'a transaction after the operations did not commit';
            }
            $this->checkTransactionLevel($conn, 0, 'the transaction after the operations');
        } catch (Throwable $e) {
            return $e::class . ': ' . strtok($e->getMessage(), "\n");
        }
        return null;
    }

    /**
     * @param list<array<int, mixed>> $ops
     */
    private function runTransactionOps(Connection $conn, array $ops, int $depth, string $prefix): void
    {
        foreach ($ops as $op) {
            /** @var list<array<int, mixed>> $children */
            $children = $op[2] ?? [];
            $end = $op[1];
            switch ($op[0]) {
                case 'insert':
                    $conn->table(self::TABLE_NAME_USER)->insert(['userId' => $prefix . $op[1], 'name' => 'pbt']);
                    break;
                case 'tx':
                    $calls = 0;
                    try {
                        $conn->transaction(function (Connection $conn) use ($children, $depth, $prefix, $end, &$calls) {
                            $calls++;
                            $this->checkTransactionLevel($conn, $depth + 1, 'start of transaction()');
                            $this->runTransactionOps($conn, $children, $depth + 1, $prefix);
                            if ($end === 'throw') {
                                throw new RuntimeException('intended');
                            }
                            if ($end === 'abort-always' || ($end === 'abort-once' && $calls === 1)) {
                                throw new AbortedException('intended');
                            }
                        }, $end === 'abort-always' ? 2 : -1);
                    } catch (RuntimeException|AbortedException $e) {
                        if ($e->getMessage() !== 'intended' && !$e instanceof AbortedException) {
                            throw $e;
                        }
                    }
                    break;
                case 'manual':
                    $conn->beginTransaction();
                    $this->checkTransactionLevel($conn, $depth + 1, 'beginTransaction()');
                    $this->runTransactionOps($conn, $children, $depth + 1, $prefix);
                    match ($end) {
                        'commit' => $conn->commit(),
                        'rollBack' => $conn->rollBack(),
                        'rollBackTo' => $conn->rollBack($depth),
                        default => throw new UnexpectedValueException("unknown end {$end}"),
                    };
                    break;
            }
            $this->checkTransactionLevel($conn, $depth, 'after ' . json_encode($op));
        }
    }

    private function checkTransactionLevel(Connection $conn, int $expected, string $where): void
    {
        $level = $conn->transactionLevel();
        $inTransaction = $conn->inTransaction();
        if ($level !== $expected || $inTransaction !== ($expected > 0)) {
            throw new UnexpectedValueException(sprintf(
                '%s: transactionLevel() is %d and inTransaction() is %s, expected level %d',
                $where,
                $level,
                var_export($inTransaction, true),
                $expected,
            ));
        }
    }

    /**
     * The model: without savepoints, an outermost block commits or drops every insert inside it.
     *
     * @param list<array<int, mixed>> $ops
     * @return list<int>
     */
    private function committedTransactionOpIds(array $ops): array
    {
        $ids = [];
        foreach ($ops as $op) {
            $commits = $op[0] === 'insert'
                || ($op[0] === 'tx' && in_array($op[1], ['return', 'abort-once'], true))
                || ($op[0] === 'manual' && $op[1] === 'commit');
            if ($commits) {
                array_push($ids, ...$this->allTransactionOpIds([$op]));
            }
        }
        return $ids;
    }

    /**
     * @param list<array<int, mixed>> $ops
     * @return list<int>
     */
    private function allTransactionOpIds(array $ops): array
    {
        $ids = [];
        foreach ($ops as $op) {
            if ($op[0] === 'insert') {
                assert(is_int($op[1]));
                $ids[] = $op[1];
            } else {
                /** @var list<array<int, mixed>> $children */
                $children = $op[2];
                array_push($ids, ...$this->allTransactionOpIds($children));
            }
        }
        return $ids;
    }

    /**
     * Make a failing sequence smaller while it keeps failing: drop an operation, replace a
     * block with its children, or give a block the plain end (return / commit).
     *
     * @param list<array<int, mixed>> $ops
     * @return list<array<int, mixed>>
     */
    private function shrinkTransactionOps(string $name, array $ops): array
    {
        $shrunk = true;
        while ($shrunk) {
            $shrunk = false;
            foreach ($this->smallerTransactionOps($ops) as $candidate) {
                if ($this->transactionOpsFailure($name, $candidate) !== null) {
                    $ops = $candidate;
                    $shrunk = true;
                    break;
                }
            }
        }
        return $ops;
    }

    /**
     * @param list<array<int, mixed>> $ops
     * @return list<list<array<int, mixed>>>
     */
    private function smallerTransactionOps(array $ops): array
    {
        $candidates = [];
        foreach ($ops as $i => $op) {
            $candidate = $ops;
            array_splice($candidate, $i, 1);
            $candidates[] = $candidate;
            if ($op[0] === 'insert') {
                continue;
            }
            /** @var list<array<int, mixed>> $children */
            $children = $op[2];
            $candidate = $ops;
            array_splice($candidate, $i, 1, $children);
            $candidates[] = $candidate;
            $plainEnd = $op[0] === 'tx' ? 'return' : 'commit';
            if ($op[1] !== $plainEnd) {
                $candidate = $ops;
                $candidate[$i][1] = $plainEnd;
                $candidates[] = $candidate;
            }
            foreach ($this->smallerTransactionOps($children) as $smallerChildren) {
                $candidate = $ops;
                $candidate[$i][2] = $smallerChildren;
                $candidates[] = $candidate;
            }
        }
        return $candidates;
    }
}
