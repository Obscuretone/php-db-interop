# Design rationale for database access

[Overview](../README.md) · [Specification](database.md) · **Rationale** · [Integration guide](../docs/database-usage.md) · [Test results](../docs/database-tests.md)

This meta document explains the design and the evidence still needed to
justify a PSR. The [specification](database.md) defines the requirements.

## Summary

A reporting package can accept a PDO connection today. If a second host
needs Doctrine middleware to see the query, extracting PDO from DBAL
bypasses that middleware. A third host using native PostgreSQL has no PDO
object to hand over. The SQL for a stock report can be identical in all
three applications.

The proposal gives the package a connection with a common execution and
result API. Each host chooses a suitable adapter. A reusable adapter is
worth maintaining if it replaces integration work across several packages.
The [prototype](../example/Database) shows that the report can stay the
same. Whether the total maintenance cost falls remains an open question.

## Why connection ownership matters

In the [Illuminate fixture](../tests/database-hosts.php) a writer starts
with five cables. A separate read connection holds an older snapshot
with twelve. The application enables [sticky reads](https://laravel.com/docs/13.x/database#the-sticky-option).

1. A library reserves three cables through the writer's PDO handle. Its
   report sees two.
2. The next framework read sees twelve. The direct PDO call never told
   Illuminate that the request had written anything.
3. A second operation adds two units. This time the host marks the writer
   lease as modified. The framework reads four from the writer.

The test isolates connection selection using two SQLite databases. It
does not measure replication delay. Marking every writer lease can send
unnecessary reads to the primary. It also leaves gaps in query logging
and events. Where those matter, the adapter has to execute through the
framework or decline the integration.

A host can lend a connection for one operation or supply a
[provider](database.md#71-connection-providers) that lends one per job.
A statement retained by a worker after the job ends cannot run against
the next tenant's session. A library that already receives a valid
connection needs no provider dependency.

## Scope and alternatives

The core covers synchronous SQL on one session. A library brings its own
queries and schema knowledge. It may need different SQL for different
engines. Object mapping, migrations, connection pools, async scheduling
and bulk transfer protocols have their own APIs and tradeoffs.

| Existing approach | When it is enough | What a common interface would have to add |
| --- | --- | --- |
| [PDO](https://www.php.net/manual/en/class.pdo.php) or a factory | Every supported application can lend PDO. A callable handles lazy opening. | Support a host that has to retain control of execution, or one with a different driver. |
| [Doctrine DBAL](https://www.doctrine-project.org/projects/doctrine-dbal/en/4.4/reference/data-retrieval-and-manipulation.html) | The package already needs its platform, types or schema tools. | Let other hosts run the same library without adopting DBAL. The trial uses DBAL's own statements and results. |
| [Illuminate Database](https://laravel.com/docs/13.x/database) | The package is specific to Laravel or needs its routing and events. | Keep those guarantees when a package also serves other hosts. The routing fixture covers only part of this. |
| [Amp SQL](https://github.com/amphp/sql/blob/2.x/src/SqlExecutor.php) | The application already shares Amp's execution and [result](https://github.com/amphp/sql/blob/2.x/src/SqlResult.php) model. | Establish whether a synchronous caller can close early and preserve column labels. The trial has no Amp adapter. |
| A domain operation | The library only needs to reserve stock or append a job. | SQL access is justified when the library owns the query. A narrower operation gives the host more control. |

The [earlier PDO provider proposal](https://github.com/php-fig/fig-standards/pull/1348)
and [its discussion](https://groups.google.com/g/php-fig/c/bqkysNgw9k4)
separate lazy opening from the harder question of sharing a live session.
[Doctrine's objection](https://github.com/doctrine/dbal/issues/7331#issuecomment-4056727777)
applies even to an interface that hides the native handle. The
[early commit example](../early-commit.php) shows that arbitrary SQL
can still change the owner's transaction. The design assumes cooperating
code and appropriate database privileges.

## Design decisions

### Parameter markers

The [reservation](../example/Database/Inventory.php) uses `:units` in
both the subtraction and the stock check. Giving those occurrences one
value prevents the two quantities from drifting apart. [PDO](https://www.php.net/manual/en/pdo.prepare.php)
can require distinct markers. [Native PostgreSQL](https://www.php.net/manual/en/function.pg-send-query-params.php)
uses numbered parameters. The [trial parser](../example/Database/Sql.php)
assigns each occurrence its own position and repeats the bound value.

Supporting both marker styles costs a parser that must understand quoting,
comments and vendor operators. A positional-only design would remove the
name mapping. It would still have to distinguish a placeholder from a
question mark used as an operator or inside a string.

### Values and rows

PHP strings can hold text or bytes. A `Binary` value tells the adapter
to preserve bytes even when they contain NUL or invalid UTF-8. Exact
decimal text keeps its digits during binding. The destination column can
still round it.

An associative array cannot hold two columns named `id`. PHP also turns
some numeric string keys into integers. Rejecting that mapping before
fetch lets a caller recover both values by position. Requiring labels
before the first row lets an exporter write headers even for an empty
result. That requirement depends on [driver metadata](https://www.php.net/manual/en/pdostatement.getcolumnmeta.php)
and needs testing beyond the current drivers.

### Results and affected rows

A caller uses `query()` when it expects columns, including on a write
with `RETURNING`. It uses `execute()` when it expects a count. A portable
total for a `SELECT` would require buffering or a second query on some
drivers. [PDO documents the difference](https://www.php.net/manual/en/pdostatement.rowcount.php).

For `UPDATE inventory SET stock = stock` on one matching row, the
[recorded runs](../docs/database-tests.md#driver-results) returned zero
on MySQL and one on PostgreSQL and SQLite. [MySQL's client flags](https://dev.mysql.com/doc/refman/8.4/en/information-functions.html#function_row-count)
can change that answer. The reservation uses a unique SKU and a positive
decrement so every matching row actually changes.

The API omits a common `lastInsertId()`. [Drivers vary](https://www.php.net/manual/en/pdo.lastinsertid.php)
in their use of identities and sequences. A single successful insert
can use a [returning clause or a session-local identity](../docs/database-usage.md#generated-keys).
Bulk inserts and trigger-generated values require engine-specific rules.

### Failures and diagnostics

[PSR-6](https://www.php-fig.org/psr/psr-6/#error-handling) and
[PSR-16](https://www.php-fig.org/psr/psr-16/) define cache outcomes and
small exception interfaces. A failed database read must remain distinct
from a successful lookup with no matching row. Treating both as a miss
could prompt a second insert.

The draft specifies when to throw and preserves the driver's failure.
An optional service reads SQLSTATE from that failure. The same duplicate
insert produced `23505` on PostgreSQL and `23000` on SQLite and MySQL.
In a separate [interrupted commit study](../docs/research/page-edit.md#what-if-the-commit-reply-never-arrives),
PDO reported `HY000` both when the edit survived and when it disappeared.
A code alone cannot determine whether a write is safe to repeat.

### Optional services

A stock report needs neither a catalog nor control of a transaction.
A migration check can ask for column metadata. A worker can request
a fresh connection per job. A host that already owns a transaction can
lend its writer directly. The optional manager covers callers that need
the host to run an atomic unit. [Completion observers](../docs/research/README.md)
are a separate experiment.

## Open questions

| Decision under review | Evidence that would change it |
| --- | --- |
| Does the shared API justify its cost? | Compare total integration and maintenance work for two independently maintained libraries against direct DBAL, a PDO factory and a domain callback. |
| Support named and positional markers in the core? | Compare the same import and filter queries with positional markers alone. Count rewrites, unsupported SQL and binding mistakes in both implementations. |
| Require labels on empty results? | Try an exporter with a driver that lacks early metadata. If obtaining labels requires another execution, consider a separate capability. |
| Keep schema inspection here? | Try a real schema check against composite keys, restricted visibility and vendor types. Split it out if consumers still need a platform-specific inspector for ordinary checks. |
| Require explicit early close? | Test a large unbuffered result. Measure time to the next command, memory and session usability after cancellation or an exception. |

## Compatibility and adoption

Start with a read-only report in an independently maintained library.
Keep the existing integration available and compare results, statement
count, latency, memory and framework events. Then try a prepared import
and a framework-owned write. Select one write path before execution.
A failure must never trigger the other path.

Count the adapters, tests and error paths added as well as the code
removed. Narrow or abandon the proposal if an existing option preserves
host behavior for equal or less work.

The [eight tested configurations](../docs/database-tests.md#driver-results)
share parsing and lifecycle code. Independent implementation and adoption
remain unproven. The prototype uses PHP 8.4 and a project namespace.
A release would need a supported PHP range and decisions on [package
naming](https://www.php-fig.org/bylaws/psr-naming-conventions/) and
[licensing](https://www.php-fig.org/bylaws/licensing-policies/).

## PHP-FIG status

This independent pre-draft has no appointed editor, sponsor or working
group. It has not been submitted or voted on. References to other projects describe their APIs and the tested
configurations. They imply no endorsement.

Under the [PHP-FIG workflow](https://www.php-fig.org/bylaws/psr-workflow/),
a successful entrance vote assigns a PSR number. Formal review later
requires at least four weeks and two independent viable trial
implementations.
