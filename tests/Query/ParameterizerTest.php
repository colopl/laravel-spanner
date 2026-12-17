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

namespace Colopl\Spanner\Tests\Query;

use Colopl\Spanner\Connection;
use Colopl\Spanner\Query\Parameterizer;
use Colopl\Spanner\Tests\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Throwable;

class ParameterizerTest extends TestCase
{
    public function testParameterizeQuery(): void
    {
        $parameterizer = new Parameterizer();
        $bindings = [$this->generateUuid(), 'test-name', null, 0, [1, 2, 3], []];
        [$query, $newBindings] = $parameterizer->parameterizeQuery('INSERT INTO `Test` (ID, Name, Nullable, Int, IntList, EmptyList) VALUES (?, ?, ?, ?, ?, ?)', $bindings);
        $this->assertSame('INSERT INTO `Test` (ID, Name, Nullable, Int, IntList, EmptyList) VALUES (@p0, @p1, NULL, @p3, @p4, [])', $query);
        $this->assertSame($bindings[0], $newBindings['p0']);
        $this->assertSame($bindings[1], $newBindings['p1']);
        $this->assertSame($bindings[3], $newBindings['p3']);
        $this->assertSame($bindings[4], $newBindings['p4']);
    }

    /**
     * @see https://cloud.google.com/spanner/docs/functions-and-operators#comparison-operators
     */
    public function testParameterizeLikeClause(): void
    {
        $parameterizer = new Parameterizer();

        // \% (escaped) should be treated as normal string and should be converted to @p0
        // % should be treated as multi-string wildcard
        $bindings = ['normal\%string', '\'--injection%', '%' . chr(0xbf) . chr(0x27), 'test'];
        [$query, $newBindings] = $parameterizer->parameterizeQuery('SELECT * FROM `User` WHERE `Col1` LIKE ? AND `Col2` LIKE ? AND `Col3` LIKE ? AND `Col4` LIKE ?', $bindings);
        $this->assertSame("SELECT * FROM `User` WHERE `Col1` LIKE @p0 AND `Col2` LIKE '\'--injection%' AND `Col3` LIKE '%\xbf\\\x27' AND `Col4` LIKE @p3", $query);
        $this->assertSame($bindings[0], $newBindings['p0']);

        // queries that do not have LIKE will not embed anything
        [$query, $newBindings] = $parameterizer->parameterizeQuery('INSERT INTO `User` (`ID`, `Name`) VALUES (?, ?, ?, ?)', $bindings);
        $this->assertSame("INSERT INTO `User` (`ID`, `Name`) VALUES (@p0, @p1, @p2, @p3)", $query);

        // \_ (escaped) should be treated as normal string and should be converted to @p0
        // _ should be treated as single-string wildcard
        $bindings = ['normal\_string', 'wildcard_', '_wildcard', 'wil_card'];
        [$query, $newBindings] = $parameterizer->parameterizeQuery('LIKE ? ? ? ?', $bindings);
        $this->assertSame("LIKE @p0 'wildcard_' '_wildcard' 'wil_card'", $query);
    }

    public function testParameterizeLikeClauseIsCaseInsensitive(): void
    {
        $parameterizer = new Parameterizer();

        $bindings = ['%a', 'b%', 'test'];
        [$query, $newBindings] = $parameterizer->parameterizeQuery('select * from `User` where `Col1` like ? and `Col2` Like ? and `Col3` = ?', $bindings);
        $this->assertSame("select * from `User` where `Col1` like '%a' and `Col2` Like 'b%' and `Col3` = @p2", $query);
        $this->assertSame(['p2' => 'test'], $newBindings);
    }

    /**
     * new lines and other control characters cannot appear raw in a quoted string, so they are escaped
     * @see https://cloud.google.com/spanner/docs/lexical?hl=en#string-and-bytes-literals
     */
    public function testParameterContainsNewLine(): void
    {
        $parameterizer = new Parameterizer();

        $bindings = ["%\ntest\r\0"];
        [$query, $options] = $parameterizer->parameterizeQuery('LIKE ?', $bindings);

        $this->assertSame("LIKE '%\\ntest\\r\\000'", $query);
    }

    /**
     * Property: whatever the parameterizer does with a binding (bind it as @pN,
     * or write it into the SQL as NULL or a string literal), `SELECT ?, ?, ...`
     * must return exactly the values that were bound.
     *
     * The query is run once without "LIKE" (strings are bound as parameters) and
     * once with it (strings containing % or _ are written inline as literals).
     * Inputs come from a fixed seed so failures reproduce; change the seed to explore.
     */
    public function testRandomBindingsRoundTrip(): void
    {
        $seed = 20261217;
        $cases = 200;
        $random = new Randomizer(new Mt19937($seed));
        $conn = $this->getDefaultConnection();

        for ($i = 0; $i < $cases; $i++) {
            $values = [];
            $count = $random->getInt(1, 6);
            for ($j = 0; $j < $count; $j++) {
                $values[] = $this->randomBinding($random);
            }

            foreach ([false, true] as $withLike) {
                if ($this->roundTripFailure($conn, $values, $withLike) === null) {
                    continue;
                }
                $values = $this->shrinkBindings($conn, $values, $withLike);
                $this->fail(sprintf(
                    "seed %d, case %d, %s LIKE: %s\nbindings: %s",
                    $seed,
                    $i,
                    $withLike ? 'with' : 'without',
                    $this->roundTripFailure($conn, $values, $withLike),
                    var_export($values, true),
                ));
            }
        }

        $this->addToAssertionCount($cases * 2);
    }

    private function randomBinding(Randomizer $random): int|string|null
    {
        // digits matter after escapes: "\0" followed by "12" once became the octal escape \012
        $chars = ['a', 'B', '0', '1', '8', ' ', '%', '_', '\\', "'", '"', '`', '?', '@', "\n", "\r", "\t", "\0", 'é', '日', '😀'];
        switch ($random->getInt(0, 3)) {
            case 0:
                return null;
            case 1:
                return $random->getInt(PHP_INT_MIN, PHP_INT_MAX);
            default:
                $string = '';
                $length = $random->getInt(0, 8);
                for ($k = 0; $k < $length; $k++) {
                    $string .= $chars[$random->getInt(0, count($chars) - 1)];
                }
                return $string;
        }
    }

    /**
     * @param list<int|string|null> $values
     * @return string|null why the round trip failed, or null when it succeeded
     */
    private function roundTripFailure(Connection $conn, array $values, bool $withLike): ?string
    {
        $columns = [];
        foreach (array_keys($values) as $i) {
            $columns[] = "? AS c{$i}";
        }
        $query = 'SELECT ' . implode(', ', $columns);
        if ($withLike) {
            $query .= " FROM UNNEST([1]) WHERE 'a' LIKE 'a'";
        }

        try {
            $row = $conn->selectOne($query, $values);
        } catch (Throwable $e) {
            return $e::class . ': ' . $e->getMessage();
        }

        $actual = array_values((array) $row);
        if ($actual !== $values) {
            return 'returned ' . var_export($actual, true);
        }
        return null;
    }

    /**
     * Make a failing input smaller while it keeps failing: drop whole bindings,
     * then single characters of strings, then replace integers with 0.
     *
     * @param list<int|string|null> $values
     * @return list<int|string|null>
     */
    private function shrinkBindings(Connection $conn, array $values, bool $withLike): array
    {
        $shrunk = true;
        while ($shrunk) {
            $shrunk = false;
            $candidates = [];
            if (count($values) > 1) {
                foreach (array_keys($values) as $i) {
                    $candidate = $values;
                    array_splice($candidate, $i, 1);
                    $candidates[] = $candidate;
                }
            }
            foreach ($values as $i => $value) {
                if (is_string($value)) {
                    $chars = mb_str_split($value);
                    foreach (array_keys($chars) as $c) {
                        $shorter = $chars;
                        array_splice($shorter, $c, 1);
                        $candidate = $values;
                        $candidate[$i] = implode('', $shorter);
                        $candidates[] = $candidate;
                    }
                } elseif (is_int($value) && $value !== 0) {
                    $candidate = $values;
                    $candidate[$i] = 0;
                    $candidates[] = $candidate;
                }
            }
            foreach ($candidates as $candidate) {
                if ($this->roundTripFailure($conn, $candidate, $withLike) !== null) {
                    $values = $candidate;
                    $shrunk = true;
                    break;
                }
            }
        }
        return $values;
    }
}
