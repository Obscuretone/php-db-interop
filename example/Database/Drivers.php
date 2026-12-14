<?php

declare(strict_types=1);

namespace DatabaseExample;

use Closure;
use Doctrine\DBAL\Connection as Dbal;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use InvalidArgumentException;
use Obscuretone\Database\Binary;
use PDO;
use PgSql\Connection as Pg;
use RuntimeException;
use Throwable;

/** Three driver paths. None substitutes application values into SQL text. */
final class Drivers
{
    public static function dialect(PDO|Dbal|Pg $handle): string
    {
        if ($handle instanceof Pg) {
            return 'postgresql';
        }
        if ($handle instanceof PDO) {
            if ($handle->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION
                || $handle->getAttribute(PDO::ATTR_CASE) !== PDO::CASE_NATURAL
                || $handle->getAttribute(PDO::ATTR_ORACLE_NULLS) !== PDO::NULL_NATURAL) {
                throw new InvalidArgumentException('Use PDO exception mode with natural column names and nulls.');
            }
            return match ($handle->getAttribute(PDO::ATTR_DRIVER_NAME)) {
                'sqlite' => 'sqlite',
                'pgsql' => 'postgresql',
                'mysql' => 'mysql',
                default => throw new InvalidArgumentException('Unsupported PDO driver.'),
            };
        }
        $platform = $handle->getDatabasePlatform();
        return match (true) {
            $platform instanceof SQLitePlatform => 'sqlite',
            $platform instanceof PostgreSQLPlatform => 'postgresql',
            $platform instanceof MySQLPlatform => 'mysql',
            default => throw new InvalidArgumentException('Unsupported DBAL platform.'),
        };
    }

    public static function prepare(PDO|Dbal|Pg $handle, Sql $sql): Closure
    {
        if ($handle instanceof PDO) {
            return self::pdo($handle, $sql);
        }
        if ($handle instanceof Dbal) {
            return self::dbal($handle, $sql);
        }
        return static fn (array $values) => self::postgres($handle, $sql, $values);
    }

    private static function scalar(mixed $value): mixed
    {
        return match (true) {
            $value instanceof Binary => $value->bytes,
            // Locale-independent, round-trippable binary64. Host JSON settings
            // such as serialize_precision must not change database bindings.
            is_float($value) => sprintf('%.17h', $value),
            default => $value,
        };
    }

    private static function count(int|string $value): ?int
    {
        if (is_int($value)) {
            return $value < 0 ? null : $value;
        }
        return (string) (int) $value === $value && (int) $value >= 0 ? (int) $value : null;
    }

    private static function pdo(PDO $db, Sql $sql): Closure
    {
        $stmt = $db->prepare($sql->positional);
        return static function (array $values) use ($stmt): Cursor {
            foreach ($values as $i => $value) {
                $type = match (true) {
                    $value === null => PDO::PARAM_NULL,
                    is_bool($value) => PDO::PARAM_BOOL,
                    is_int($value) => PDO::PARAM_INT,
                    $value instanceof Binary => PDO::PARAM_LOB,
                    default => PDO::PARAM_STR,
                };
                $stmt->bindValue($i + 1, self::scalar($value), $type);
            }
            $stmt->execute();
            try {
                $labels = [];
                $n = $stmt->columnCount();
                for ($i = 0; $i < $n; ++$i) {
                    $labels[] = $stmt->getColumnMeta($i)['name'] ?? throw new RuntimeException('No column label.');
                }
                return new Cursor(
                    $labels,
                    static fn () => $stmt->fetch(PDO::FETCH_NUM),
                    $stmt->closeCursor(...),
                    $n === 0 ? self::count($stmt->rowCount()) : null
                );
            } catch (Throwable $failure) {
                $stmt->closeCursor();
                throw $failure;
            }
        };
    }

    private static function dbal(Dbal $db, Sql $sql): Closure
    {
        $stmt = $db->prepare($sql->positional);
        return static function (array $values) use ($stmt): Cursor {
            foreach ($values as $i => $value) {
                $type = match (true) {
                    $value === null => ParameterType::NULL,
                    is_bool($value) => ParameterType::BOOLEAN,
                    is_int($value) => ParameterType::INTEGER,
                    $value instanceof Binary => ParameterType::BINARY,
                    default => ParameterType::STRING,
                };
                $stmt->bindValue($i + 1, self::scalar($value), $type);
            }
            // DBAL's Result exposes both the column count and the affected rows.
            $result = $stmt->executeQuery();
            try {
                $labels = [];
                $n = $result->columnCount();
                for ($i = 0; $i < $n; ++$i) {
                    $labels[] = $result->getColumnName($i);
                }
                return new Cursor(
                    $labels,
                    $result->fetchNumeric(...),
                    $result->free(...),
                    $n === 0 ? self::count($result->rowCount()) : null
                );
            } catch (Throwable $failure) {
                $result->free();
                throw $failure;
            }
        };
    }

    private static function postgres(Pg $db, Sql $sql, array $values): Cursor
    {
        // The extended protocol binds $1, $2, ... without reserving a named
        // server statement or leaving session state for the next borrower.
        $params = array_map(static fn ($v) => match (true) {
            $v instanceof Binary => '\\x' . bin2hex($v->bytes),
            is_bool($v) => $v ? 't' : 'f',
            default => self::scalar($v),
        }, $values);

        if (!pg_send_query_params($db, $sql->postgres, $params)) {
            throw new PgFailure(pg_last_error($db), null);
        }
        $reply = pg_get_result($db);
        if (!$reply || pg_get_result($db) !== false) {
            throw new PgFailure('Expected a single PostgreSQL response.', null);
        }
        $status = pg_result_status($reply);
        if ($status !== PGSQL_TUPLES_OK && $status !== PGSQL_COMMAND_OK) {
            $state = pg_result_error_field($reply, PGSQL_DIAG_SQLSTATE);
            $message = pg_result_error($reply);
            pg_free_result($reply);
            throw new PgFailure($message, is_string($state) ? $state : null);
        }
        $labels = $binary = $booleans = [];
        for ($i = 0; $i < pg_num_fields($reply); ++$i) {
            $labels[] = pg_field_name($reply, $i);
            if (pg_field_type($reply, $i) === 'bytea') {
                $binary[] = $i;
            } elseif (pg_field_type($reply, $i) === 'bool') {
                $booleans[] = $i;
            }
        }
        return new Cursor(
            $labels,
            static function () use ($reply, $binary, $booleans): array|false {
                $row = pg_fetch_row($reply);
                foreach ($booleans as $index) {
                    if (isset($row[$index])) {
                        $row[$index] = $row[$index] === 't';
                    }
                }
                foreach ($binary as $index) {
                    if (isset($row[$index])) {
                        $row[$index] = pg_unescape_bytea($row[$index]);
                    }
                }
                return $row;
            },
            static fn () => pg_free_result($reply),
            $labels === [] ? self::count(pg_affected_rows($reply)) : null
        );
    }
}
