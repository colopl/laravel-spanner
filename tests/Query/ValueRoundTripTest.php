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
use Colopl\Spanner\Tests\TestCase;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Google\Cloud\Spanner\Bytes;
use Google\Cloud\Spanner\Date;
use Google\Cloud\Spanner\Numeric;
use Google\Cloud\Spanner\Timestamp;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Throwable;

/**
 * Property: a row written through the query builder and read back with first()
 * has the same values, for every column type in the `Test` and `ArrayTest` tables.
 *
 * Values are compared after these documented conversions (see normalize()):
 * - TIMESTAMP is written as DateTimeInterface or Timestamp and read as Carbon in PHP's default
 *   time zone. Compared as the UTC instant to the microsecond; nanoseconds are truncated on read.
 * - NUMERIC is written as Numeric and read as a string. Compared as a canonical decimal
 *   (no trailing fraction zeros, no "-0").
 * - DATE is written and read as Date. Compared as Y-m-d.
 * - BYTES is written and read as Bytes. Compared as base64. google/cloud-spanner returns an empty
 *   value as '' without decoding it, so empty BYTES is read as the string ''.
 * - FLOAT64 is compared bit for bit, except that any NaN equals any NaN. google/cloud-spanner decodes
 *   whole-number FLOAT64 values (0.0, 1.0, ...) as PHP int, so an int read back is compared as a float,
 *   and the sign of -0.0 is lost on the way (it comes back as int 0).
 *
 * Not generated: an array whose elements are all NULL. google/cloud-spanner infers the array's
 * element type from its elements and fails with "Array types must specify element type".
 */
class ValueRoundTripTest extends TestCase
{
    private const SEED = 20261217;

    private const TIME_ZONES = ['UTC', 'Asia/Tokyo', 'America/New_York', 'Asia/Kathmandu', 'Pacific/Chatham', 'Pacific/Kiritimati', 'Etc/GMT+12'];

    public function testRandomRowsRoundTrip(): void
    {
        $cases = 100;
        $random = new Randomizer(new Mt19937(self::SEED));
        $conn = $this->getDefaultConnection();
        $defaultTimeZone = date_default_timezone_get();

        try {
            for ($i = 0; $i < $cases; $i++) {
                // The time zone read timestamps are converted to.
                date_default_timezone_set($this->pick($random, self::TIME_ZONES));
                $row = $this->randomTestRow($random);
                if ($this->rowFailure($conn, self::TABLE_NAME_TEST, 'testId', $row) === null) {
                    continue;
                }
                $row = $this->shrinkTestRow($conn, $row);
                $this->fail(sprintf(
                    "seed %d, case %d, default time zone %s: %s\nrow: %s",
                    self::SEED,
                    $i,
                    date_default_timezone_get(),
                    $this->rowFailure($conn, self::TABLE_NAME_TEST, 'testId', $row),
                    $this->describe($row),
                ));
            }
        } finally {
            date_default_timezone_set($defaultTimeZone);
        }

        $this->addToAssertionCount($cases);
    }

    public function testRandomArraysRoundTrip(): void
    {
        $cases = 100;
        $random = new Randomizer(new Mt19937(self::SEED));
        $conn = $this->getDefaultConnection();

        for ($i = 0; $i < $cases; $i++) {
            $array = [];
            $length = $random->getInt(0, 5);
            for ($j = 0; $j < $length; $j++) {
                $array[] = $random->getInt(0, 3) === 0 ? null : $this->randomInt($random);
            }
            if ($array !== [] && array_filter($array, is_int(...)) === []) {
                // All NULL: the element type cannot be inferred (see the class comment).
                $array[0] = $this->randomInt($random);
            }
            // The array comes first: see the note in SpannerArrayTest::generateArrayTestRow().
            $row = ['int64Array' => $array, 'arrayTestId' => ''];
            if ($this->rowFailure($conn, self::TABLE_NAME_ARRAY_TEST, 'arrayTestId', $row) === null) {
                continue;
            }
            while (count($row['int64Array']) > 0) {
                $candidate = $row;
                array_pop($candidate['int64Array']);
                if ($this->rowFailure($conn, self::TABLE_NAME_ARRAY_TEST, 'arrayTestId', $candidate) === null) {
                    break;
                }
                $row = $candidate;
            }
            $this->fail(sprintf(
                "seed %d, case %d: %s\nrow: %s",
                self::SEED,
                $i,
                $this->rowFailure($conn, self::TABLE_NAME_ARRAY_TEST, 'arrayTestId', $row),
                $this->describe($row),
            ));
        }

        $this->addToAssertionCount($cases);
    }

    /**
     * @return array<string, mixed>
     */
    private function randomTestRow(Randomizer $random): array
    {
        $row = [
            // Keys are filled in by rowFailure().
            'testId' => '',
            'uniqueStringTest' => '',
            'stringTest' => $this->randomString($random),
            'intTest' => $this->randomInt($random),
            'floatTest' => $this->randomFloat($random),
            'numericTest' => $this->randomNumeric($random),
            'timestampTest' => $this->randomTimestamp($random),
            'dateTest' => $this->randomDate($random),
            'bytesTest' => $this->randomBytes($random),
        ];
        $row['nullableStringTest'] = $random->getInt(0, 1) === 0 ? null : $this->randomString($random);
        $row['nullableIntTest'] = $random->getInt(0, 1) === 0 ? null : $this->randomInt($random);
        $row['nullableFloatTest'] = $random->getInt(0, 1) === 0 ? null : $this->randomFloat($random);
        $row['nullableNumericTest'] = $random->getInt(0, 1) === 0 ? null : $this->randomNumeric($random);
        $row['nullableTimestampTest'] = $random->getInt(0, 1) === 0 ? null : $this->randomTimestamp($random);
        $row['nullableDateTest'] = $random->getInt(0, 1) === 0 ? null : $this->randomDate($random);
        $row['nullableBytesTest'] = $random->getInt(0, 1) === 0 ? null : $this->randomBytes($random);
        return $row;
    }

    private function randomString(Randomizer $random): string
    {
        $chars = ['a', 'Z', '0', ' ', "'", '"', '\\', '%', '_', '?', "\n", "\r", "\t", "\0", 'é', '日', '😀'];
        $string = '';
        $length = $random->getInt(0, 10);
        for ($i = 0; $i < $length; $i++) {
            $string .= $this->pick($random, $chars);
        }
        return $string;
    }

    private function randomInt(Randomizer $random): int
    {
        return $random->getInt(0, 2) === 0
            ? $this->pick($random, [PHP_INT_MIN, PHP_INT_MIN + 1, -1, 0, 1, PHP_INT_MAX - 1, PHP_INT_MAX])
            : $random->getInt(PHP_INT_MIN, PHP_INT_MAX);
    }

    private function randomFloat(Randomizer $random): float
    {
        if ($random->getInt(0, 1) === 0) {
            return $this->pick($random, [0.0, -0.0, 1.0, -1.0, 0.1, 1e-300, 5e-324, PHP_FLOAT_MIN, PHP_FLOAT_EPSILON, PHP_FLOAT_MAX, -PHP_FLOAT_MAX, INF, -INF, NAN]);
        }
        // Any 64-bit pattern, so subnormals, NaNs and infinities come up too.
        $float = unpack('E', $random->getBytes(8));
        assert($float !== false && is_float($float[1]));
        return $float[1];
    }

    private function randomNumeric(Randomizer $random): Numeric
    {
        // NUMERIC holds 29 integer digits and 9 fraction digits.
        if ($random->getInt(0, 2) === 0) {
            return new Numeric($this->pick($random, [
                '0',
                '0.000000001',
                '-0.000000001',
                '99999999999999999999999999999.999999999',
                '-99999999999999999999999999999.999999999',
                '1.500000000',
            ]));
        }
        $integer = (string) $random->getInt(0, 9);
        $digits = $random->getInt(0, 28);
        for ($i = 0; $i < $digits; $i++) {
            $integer .= $random->getInt(0, 9);
        }
        $fraction = '';
        $digits = $random->getInt(0, 9);
        for ($i = 0; $i < $digits; $i++) {
            $fraction .= $random->getInt(0, 9);
        }
        $sign = $random->getInt(0, 1) === 0 ? '-' : '';
        return new Numeric($sign . $integer . ($fraction !== '' ? '.' . $fraction : ''));
    }

    private function randomTimestamp(Randomizer $random): DateTimeInterface|Timestamp
    {
        $zone = new DateTimeZone($this->pick($random, self::TIME_ZONES));
        if ($random->getInt(0, 2) === 0) {
            $datetime = new DateTimeImmutable($this->pick($random, [
                '0001-01-01T00:00:00.000000Z',
                '9999-12-31T23:59:59.999999Z',
                '1970-01-01T00:00:00.000000Z',
                // Before the epoch with a fraction: the Unix timestamp is negative but microseconds are not.
                '1969-12-31T23:59:59.000001Z',
                '1969-12-31T23:59:59.999999Z',
                '2000-02-29T12:00:00.500000Z',
                // Daylight saving time change in New York.
                '2024-11-03T05:30:00.000000Z',
            ]));
            return $datetime->setTimezone($zone);
        }
        // Spanner's range is 0001-01-01T00:00:00Z to 9999-12-31T23:59:59.999999999Z.
        $seconds = $random->getInt(-62135596800, 253402300799);
        $datetime = (new DateTimeImmutable('@' . $seconds))->setTimezone($zone);
        if ($random->getInt(0, 1) === 0) {
            return new Timestamp($datetime, $random->getInt(0, 999999999));
        }
        return $datetime->modify('+' . $random->getInt(0, 999999) . ' microseconds');
    }

    private function randomDate(Randomizer $random): Date
    {
        if ($random->getInt(0, 2) === 0) {
            return new Date(new DateTimeImmutable($this->pick($random, ['0001-01-01', '9999-12-31', '1970-01-01', '1582-10-10', '2000-02-29'])));
        }
        $day = $random->getInt(0, 3652058); // days from 0001-01-01 to 9999-12-31
        return new Date((new DateTimeImmutable('0001-01-01'))->modify("+{$day} days"));
    }

    private function randomBytes(Randomizer $random): Bytes
    {
        if ($random->getInt(0, 2) === 0) {
            return new Bytes($this->pick($random, ['', "\0", "\xff\xfe\x80", "a\0b"]));
        }
        return new Bytes($random->getBytes($random->getInt(1, 16)));
    }

    /**
     * @param array<string, mixed> $row
     * @return string|null why the round trip failed, or null when it succeeded
     */
    private function rowFailure(Connection $conn, string $table, string $key, array $row): ?string
    {
        // Fresh keys on every attempt, so the same row can be inserted again while shrinking.
        $row[$key] = $this->generateUuid();
        if (array_key_exists('uniqueStringTest', $row)) {
            $row['uniqueStringTest'] = $this->generateUuid();
        }

        try {
            $conn->table($table)->insert($row);
            $read = $conn->table($table)->where($key, $row[$key])->first();
        } catch (Throwable $e) {
            return $e::class . ': ' . $e->getMessage();
        }

        if (!is_array($read)) {
            return 'row not found';
        }
        foreach ($row as $column => $value) {
            $expected = $this->normalize($value);
            $actual = $read[$column] ?? null;
            // NUMERIC is read as a plain string, so it is only recognisable by what was written.
            if ($value instanceof Numeric && is_string($actual)) {
                $actual = 'numeric ' . $this->canonicalDecimal($actual);
            } elseif ($value instanceof Bytes && $actual === '') {
                // Empty BYTES is not decoded (see the class comment).
                $actual = $this->normalize(new Bytes(''));
            } elseif (is_float($value) && is_int($actual)) {
                // Whole-number FLOAT64 decoded as int (see the class comment); -0.0 cannot survive that.
                $expected = $this->normalize($value === -0.0 ? 0.0 : $value);
                $actual = $this->normalize((float) $actual);
            } else {
                $actual = $this->normalize($actual);
            }
            if ($expected !== $actual) {
                return sprintf('%s: wrote %s, read %s', $column, var_export($expected, true), var_export($actual, true));
            }
        }
        return null;
    }

    private function normalize(mixed $value): mixed
    {
        if (is_array($value)) {
            $normalized = [];
            foreach ($value as $k => $v) {
                $normalized[$k] = $this->normalize($v);
            }
            return $normalized;
        }
        if (is_float($value)) {
            return is_nan($value) ? 'float NaN' : 'float ' . bin2hex(pack('E', $value)) . ' (' . var_export($value, true) . ')';
        }
        if ($value instanceof Timestamp) {
            // Keep the seconds of the DateTime and take the fraction from the nanoseconds, truncated to microseconds.
            $datetime = DateTimeImmutable::createFromInterface($value->get())->setTimezone(new DateTimeZone('UTC'));
            return 'timestamp ' . $datetime->format('Y-m-d\TH:i:s') . '.' . sprintf('%06d', intdiv($value->nanoSeconds(), 1000)) . 'Z';
        }
        if ($value instanceof DateTimeInterface) {
            $datetime = DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'));
            return 'timestamp ' . $datetime->format('Y-m-d\TH:i:s.u\Z');
        }
        if ($value instanceof Numeric) {
            return 'numeric ' . $this->canonicalDecimal($value->formatAsString());
        }
        if ($value instanceof Date) {
            return 'date ' . $value->formatAsString();
        }
        if ($value instanceof Bytes) {
            return 'bytes ' . $value->formatAsString();
        }
        return $value;
    }

    /**
     * "-007.500" and "7.5" are the same NUMERIC: drop leading integer zeros, trailing fraction zeros and the sign of zero.
     */
    private function canonicalDecimal(string $decimal): string
    {
        $negative = str_starts_with($decimal, '-');
        $parts = explode('.', ltrim($decimal, '-+'), 2);
        $integer = ltrim($parts[0], '0');
        $fraction = rtrim($parts[1] ?? '', '0');
        $canonical = ($integer === '' ? '0' : $integer) . ($fraction === '' ? '' : '.' . $fraction);
        return ($negative && $canonical !== '0') ? '-' . $canonical : $canonical;
    }

    /**
     * Make a failing row smaller while it keeps failing: set columns one by one to a plain value.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function shrinkTestRow(Connection $conn, array $row): array
    {
        $plain = [
            'stringTest' => '',
            'nullableStringTest' => null,
            'intTest' => 0,
            'nullableIntTest' => null,
            'floatTest' => 0.0,
            'nullableFloatTest' => null,
            'numericTest' => new Numeric('0'),
            'nullableNumericTest' => null,
            'timestampTest' => new DateTimeImmutable('2000-01-01T00:00:00Z'),
            'nullableTimestampTest' => null,
            'dateTest' => new Date(new DateTimeImmutable('2000-01-01')),
            'nullableDateTest' => null,
            'bytesTest' => new Bytes(''),
            'nullableBytesTest' => null,
        ];
        foreach ($plain as $column => $value) {
            $candidate = $row;
            $candidate[$column] = $value;
            if ($this->rowFailure($conn, self::TABLE_NAME_TEST, 'testId', $candidate) !== null) {
                $row = $candidate;
            }
        }
        return $row;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function describe(array $row): string
    {
        $lines = [];
        foreach ($row as $column => $value) {
            if (in_array($column, ['testId', 'uniqueStringTest', 'arrayTestId'], true)) {
                continue;
            }
            $lines[] = '  ' . $column . ' => ' . var_export($this->normalize($value), true);
        }
        return "[\n" . implode(",\n", $lines) . "\n]";
    }

    /**
     * @template T
     * @param list<T> $values
     * @return T
     */
    private function pick(Randomizer $random, array $values): mixed
    {
        return $values[$random->getInt(0, count($values) - 1)];
    }
}
