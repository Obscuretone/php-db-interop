# Database tests

[Project](../README.md) · [Specification](../proposed/database.md) · [Usage](database-usage.md) · [Design decisions](../proposed/database-meta.md)

## Results

The reference run used 64-bit PHP 8.4.1, Doctrine DBAL 4.4.5 and Illuminate
Database 13.46.0. The same [16 scenarios](../tests/database.php) ran against
each adapter below. Each scenario contains several assertions. A separate
PDO connection checks stored data.

| Engine | Application connection | Scenarios passed | Unchanged update | Duplicate SQLSTATE |
| --- | --- | ---: | ---: | --- |
| SQLite 3.53.2 | PDO SQLite | 16/16 | 1 | `23000` |
| SQLite 3.53.2 | DBAL over PDO SQLite | 16/16 | 1 | `23000` |
| PostgreSQL 17.9 | PDO PostgreSQL | 16/16 | 1 | `23505` |
| PostgreSQL 17.9 | DBAL over PDO PostgreSQL | 16/16 | 1 | `23505` |
| PostgreSQL 17.9 | DBAL over ext-pgsql | 16/16 | 1 | `23505` |
| PostgreSQL 17.9 | Native ext-pgsql | 16/16 | 1 | `23505` |
| MySQL 8.4.13 | PDO MySQL | 16/16 | 0 | `23000` |
| MySQL 8.4.13 | DBAL over PDO MySQL | 16/16 | 0 | `23000` |

That gives 128 scenario runs, five [host integration checks](../tests/database-hosts.php)
and three [documentation checks](../tests/database-docs.php). The adapters share
code. These are eight configurations of one prototype. No framework has
adopted this API on the strength of these tests.

## Reproduce the runs

Run from the repository root. Use the [lock file](../composer.lock) with
development dependencies enabled. The SQLite suite needs PHP 8.4 with PDO
SQLite. The server fixtures also need a Unix-like environment, a regular
non-root user and permission to create private sockets and temporary databases.

```sh
composer install
composer test:database
```

The database suite runs the documentation checks, both SQLite adapter paths
and the host integration checks. For just the [inventory demo](../example/inventory.php),
run `php example/inventory.php` without Composer.

### PostgreSQL

Use the server directory containing `initdb` and `pg_ctl`. Enable the PHP
`pdo_pgsql` and `pgsql` extensions. The launcher needs shared memory and
starts a fresh cluster on a private Unix socket with TCP disabled.

```sh
/bin/sh tests/run-postgres-fixture.sh "$(pg_config --bindir)" --database-only
```

Leave off `--database-only` for the additional
[transaction and delivery experiments](experiments.md). Those tests also
require `proc_open` and Unix sockets.

### MySQL

Use MySQL 8.4 server binaries and PHP `pdo_mysql`. Pass the directory
containing `mysqld`. The following example assumes it is on the shell path.

```sh
/bin/sh tests/run-mysql-fixture.sh "$(dirname "$(command -v mysqld)")"
```

The [launcher](../tests/run-mysql-fixture.sh) ignores machine defaults and
initializes a temporary data directory with a private Unix socket. TCP,
the X Plugin and file import/export are disabled. The temporary server
uses a passwordless local account within that private directory. It stops
and removes its own data on exit. Neither launcher reads an application DSN.

## What the shared suite checks

| Subject | Checks |
| --- | --- |
| Consumer | Import rows, reserve stock, reject overselling, read through the same report and check the stored quantity independently. |
| Counts | Update one matching row without changing its value. Preserve the driver's answer. |
| Wrong result shape | Run a write through `query()`. Confirm it took effect exactly once despite the error. Reject a row set through `execute()`. |
| Reuse | Change binding order, bind zero, use quoted Unicode text, omit a key, add an extra key, close twice and reject stale execution. |
| Metadata | Read labels before the first row of an empty result. Ignore marker-like text in comments and quoted literals. |
| Validation | Reject mixed markers, surplus arguments, arrays, invalid text, unsupported values and non-finite floats. |
| Joins | Reject a duplicate label and a numeric key before fetching. Recover all values by position. |
| Cursor lifetime | Break iteration, reject competing commands, close, reuse the connection and cascade statement closure. |
| Identifiers | Quote a single name containing a dot and a quote. Reject an empty name and a NUL. |
| Values | Round-trip bytes, empty bytes, exact decimal text, floats, booleans, SQL NULL and empty text. |
| Numeric precision | Store and fetch 9,007,199,254,740,993 and a double with PHP serialization precision reduced to three digits. |
| Generated keys | Check a single generated ID on the same session, then count receipts independently. |
| Schema | Discover tables and ordered columns, nullability, absent tables and composite key position. |
| Diagnostics | Capture the driver's duplicate error and run another query. Keep unrelated application errors unclassified. |
| Tasks | Reject a different PHP fiber and an overlapping lease of the same driver object. |
| Lease expiry | Retain a connection, statement and result across a callback boundary. Reject stale access and run a new lease. |

## Host and adapter limits

- **Sessions.** The [provider](../example/Database/Provider.php) calls a host
  factory once per callback and permits one active result per lease. The
  host must supply an exclusive handle, coordinate other users of that
  session and retire an unsafe connection. The worker test uses separate
  in-memory databases. It does not exercise a production pool.
- **Frameworks.** The DBAL path uses DBAL statements. The Illuminate fixture
  exercises sticky routing with a primary and a separate snapshot. It does
  not implement a full Laravel driver. Authentication, replica failover,
  pooling and query event forwarding need host-specific tests.
- **Binding.** [Sql](../example/Database/Sql.php) rewrites the documented
  marker subset to positional markers or numbered PostgreSQL parameters.
  Named repetitions get distinct physical bindings. Dollar-quoted bodies,
  vendor question-mark operators, backslash-escaped literals, nested
  comments, executable MySQL comments and multi-statement scripts are
  outside the trial. Use trusted SQL. The parser cannot police privileges.
- **Types.** Numeric columns may arrive as numbers or strings. Native
  PostgreSQL returns text for most scalars, decodes boolean fields and
  converts `bytea` to bytes. PDO and DBAL retain their normal scalar
  conversions. SQLite and MySQL booleans can be integers. Exact text and
  binary examples use dedicated column types. Large objects are materialized.
- **Execution.** The MySQL run disables emulated prepares and multiple
  statements, with the default changed-row policy. PostgreSQL uses
  `RETURNING` and MySQL reads `LAST_INSERT_ID()` on the writer. The suite
  makes no guarantee about multi-row key retrieval or DDL counts.
- **Metadata.** [Catalog](../example/Database/Catalog.php) uses SQLite
  `main`, PostgreSQL's current schema or MySQL's current database. It reports
  SQLite key nullability as unknown when the declaration is inconclusive.
  It does not describe views, routines or a full migration plan.
- **Atomic work.** The optional [manager](../example/Database/SQLiteTransactions.php)
  supports root-only SQLite transactions. DBAL, PostgreSQL and MySQL hosts
  keep their own managers. The [completion tests](completion-traces.md) are
  separate from the database access matrix.
- **Performance.** Iteration is forward-only. The native PostgreSQL path
  buffers its result in the driver. No memory bound, benchmark or support
  for asynchronous cancellation is claimed.

The project-wide command `composer test` includes the default database
suite plus the [earlier research fixtures](experiments.md). A passing
regression test can demonstrate a known failure mode in a particular host.
