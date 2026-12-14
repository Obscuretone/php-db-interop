# Test results and reproduction

[Overview](../README.md) · [Specification](../proposed/database.md) · [Rationale](../proposed/database-meta.md) · [Integration guide](database-usage.md) · **Test results**

## Driver results

The [reference run](https://github.com/Obscuretone/php-db-interop/blob/4a76d20856aa03589e057fe9215d2a63820c5e59/docs/database-tests.md#results)
used 64-bit PHP 8.4.1, Doctrine DBAL 4.4.5 and Illuminate Database 13.46.0.
Each configuration ran the same [16 scenarios](#shared-scenarios).
A separate PDO connection checked the stored rows. To reproduce a result,
[run the suite](#run-the-suite) for that engine.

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

The unchanged update assigned a column its existing value on one matching
row. The duplicate insert violated a primary key. The last two columns
record what the driver reported in that configuration. They illustrate
why a library cannot assume a uniform count or error code.

These 128 runs exercise one prototype. The adapters share code for
bindings, cursor state and connection lifetime. Independent adoption and full
conformance remain unverified.

## Run the suite

Use the repository root, 64-bit PHP 8.4 with PDO SQLite and the development
dependencies in [composer.lock](../composer.lock). Run the default suite
before adding a server.

```sh
composer install
composer test:database
```

The default command runs the [documentation checks](../tests/database-docs.php),
two SQLite configurations and five [host checks](#host-checks). It requires no server.
For the application example alone, run `php example/inventory.php`
without installing dependencies.

Both optional launchers require a regular non-root user on a Unix-like
system, temporary storage and private Unix sockets. Each starts its
own database with TCP disabled and removes it on exit. Neither uses
an application DSN.

### PostgreSQL

Enable `pdo_pgsql` and `pgsql`. The [launcher](../tests/run-postgres-fixture.sh)
needs shared memory and a server binary directory containing `initdb` and
`pg_ctl`. Pass that directory directly if `pg_config` points to a client
installation.

```sh
/bin/sh tests/run-postgres-fixture.sh "$(pg_config --bindir)" --database-only
```

Expect 64 scenario passes across four configurations. Omitting
`--database-only` also runs the [transaction and delivery studies](research/experiments.md).

### MySQL

Enable `pdo_mysql`. Pass the directory containing MySQL 8.4's `mysqld`.
This command assumes the server binary is on the shell path.

```sh
/bin/sh tests/run-mysql-fixture.sh "$(dirname "$(command -v mysqld)")"
```

Expect 32 scenario passes across two configurations. The
[launcher](../tests/run-mysql-fixture.sh) ignores machine defaults,
disables the X Plugin and file import/export, and uses a passwordless
local account inside a private temporary directory.

## Shared scenarios

The rows follow [`exerciseDatabase()`](../tests/database.php) in execution
order. Each row groups several assertions. The linked clause defines
the contract. Several checks also record a driver choice or a restriction
of this particular adapter.

| Run | What the fixture checks | Clause |
| ---: | --- | --- |
| 1 | Import three products, reserve stock, reject an oversell, run the report and verify stock independently. | [2.1 Execution](../proposed/database.md#21-reading-and-writing) |
| 2 | Keep the driver's count for an unchanged update. | [2.1 Counts](../proposed/database.md#21-reading-and-writing) |
| 3 | Call `query()` on an update. Confirm the write ran once despite the exception. Reject a row set passed to `execute()`. | [2.1 Result shape](../proposed/database.md#21-reading-and-writing) |
| 4 | Reorder names, bind zero and Unicode, reject missing and surplus keys, close twice and reject reuse. | [4 Statements](../proposed/database.md#4-prepared-statements) |
| 5 | Read labels on an empty result, ignore marker text in literals and comments, then reuse the statement. | [3.1 Markers](../proposed/database.md#31-markers) |
| 6 | Reject mixed and malformed markers, unsupported inputs, invalid text and non-finite floats. | [3.2 Values](../proposed/database.md#32-values) |
| 7 | Reject duplicate and numeric labels before advancing. Recover both columns by position. | [5.1 Labels](../proposed/database.md#51-labels-and-rows) |
| 8 | Stop early, reject competing commands, close the result or its statement and run the next command. | [5.3 Lifetime](../proposed/database.md#53-cursor-lifetime) |
| 9 | Preserve dots and embedded quotes in one identifier. Reject an empty name and NUL. | [2.3 Identifiers](../proposed/database.md#23-dialects-and-identifiers) |
| 10 | Round-trip binary data, decimal text, booleans and floats. Distinguish SQL NULL, empty bytes and empty text. | [5.2 Values](../proposed/database.md#52-values) |
| 11 | Preserve `9007199254740993` and a double with PHP serialization precision set to three digits. | [3.2 Binding](../proposed/database.md#32-values) |
| 12 | Obtain the generated key for a single insert on the same writer and verify one receipt independently. | [2 Session](../proposed/database.md#2-connection) |
| 13 | Inspect columns, nullability, a missing table and composite key order. | [7.2 Schema](../proposed/database.md#72-schema-inspection) |
| 14 | Inspect a duplicate-key failure, leave an application error unclassified and run another query. | [7.3 Diagnostics](../proposed/database.md#73-driver-diagnostics) |
| 15 | Reject a different fiber and a concurrent lease of the same driver object. | [2 Access](../proposed/database.md#2-connection) |
| 16 | Expire borrowed handles, then open a new lease and read successfully. | [7.1 Providers](../proposed/database.md#71-connection-providers) |

## Host checks

The [host suite](../tests/database-hosts.php) runs separately on SQLite.

| Case | Observation |
| --- | --- |
| Direct write | The borrowed writer saw stock 2 while an Illuminate read still saw 12. |
| Host-controlled routing | Recording the next writer lease as modified routed a sticky read to the writer, where stock was 4. |
| Tenant change | Two jobs opened and released two leases. A statement retained from the first job failed in the second context. |
| Interrupted export | When the export and release both threw, the [original failure](../proposed/database.md#6-failures) reached the caller. The next job could read. |
| Atomic work | The [SQLite manager](../example/Database/SQLiteTransactions.php) committed, rolled back, rejected nesting and remained usable. |

## Limits of the prototype

- The [provider](../example/Database/Provider.php) accepts one active
  result per lease. The host must prevent aliases to the same physical
  session and discard unsafe sessions. The tests use separate SQLite
  snapshots for routing and separate databases for tenants. Production
  pooling, failover and framework event forwarding remain untested.
- The [parser](../example/Database/Sql.php) translates repeated names
  to distinct positional or numbered bindings. The trial excludes
  dollar-quoted bodies, question-mark operators, backslash-escaped
  literals, nested comments, executable MySQL comments and scripts.
- The [drivers](../example/Database/Drivers.php) keep PDO and DBAL scalar
  conversions. Native PostgreSQL returns most scalars as text, decodes
  booleans and converts `bytea` to bytes. SQLite and MySQL can return
  booleans as integers. Binary values are materialized. The native
  PostgreSQL path buffers rows. There is no measured memory bound.
- MySQL ran with emulated prepares and multiple statements disabled and
  the default changed-row policy. The [generated key examples](database-usage.md#generated-keys)
  cover a single insert. The suite establishes no general rule for
  multi-row keys or DDL counts.
- The [catalog](../example/Database/Catalog.php) inspects SQLite `main`,
  the current PostgreSQL schema or the current MySQL database. It reports
  unknown nullability for inconclusive SQLite key declarations. Restricted
  visibility and permission failures need separate tests.
- The optional transaction manager covers root transactions on PDO SQLite
  only. Other hosts retain their existing transaction managers.

## Evaluating another adapter

Run the same consumer against a fresh schema and use a second connection
to verify writes. The runner constructs this prototype's provider, catalog
and diagnostics directly. An independent implementation needs to adapt
that setup and distinguish unsupported services from core failures.

Report the [configuration and limitations](../proposed/database.md#8-conformance-and-compatibility).
For a discrepancy, include the clause, SQL with synthetic inputs, expected
result, observed result and the independent read. Preserve any difference
between an observed driver convention and a requirement of the proposal.

`composer test` also runs the [separate transaction and delivery research](research/README.md).
Its checks and completion traces are outside the driver matrix above.
