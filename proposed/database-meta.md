# Database Access Meta Document

**Independent PSR pre-draft** · [Specification](database.md) · [Working code](../example/Database) · [Driver tests](../docs/database-tests.md)

This document explains design choices. The specification defines the contract.

## 1. Summary

A PHP package imports products, generates a stock report and reserves units for
an order. One application uses PDO, another has Doctrine DBAL middleware and a
third uses PostgreSQL directly. All three can run the same inventory SQL.
The differences are in acquiring the right session, binding values, reading
rows and knowing when the connection can be reused.

The proposal gives the package a borrowed `ConnectionInterface`. The host
chooses a driver and an appropriate reader or writer. A library can use a
prepared statement and a result without pulling connection management,
metadata or transaction control into its public API.

## 2. Why bother?

[The report](../example/stock-report.php) takes a connection and a stock
threshold. The same function ran in [eight configurations](../docs/database-tests.md).
Most of the code we had to write was in the adapters. A common interface
only pays off if several libraries can reuse those adapters.

The tests found differences that a signature alone would hide.

| Operation | What happened | Consequence |
| --- | --- | --- |
| Set a column to its existing value | The tested MySQL connections reported zero affected rows. PostgreSQL and SQLite reported one. | Preserve the count. Only infer a business result when the SQL and configuration justify it. |
| Join two tables with the same column label | One PHP string key cannot hold both values. | Keep numeric access and reject ambiguous named access before advancing. |
| Borrow a writer from Illuminate | The writer saw stock 2. A subsequent framework read saw 12 from the separate read connection. | The host must maintain its own routing state. |
| Use the row-reading method for an update | The update took effect before the adapter could report the shape mismatch. | A thrown error is insufficient evidence for replay. |
| Retain a statement across jobs | The original handle could otherwise point at the wrong tenant. | Bind a statement to a lease and expire it on return. |

The routing test uses [Illuminate's connection class](https://github.com/laravel/framework/blob/v13.46.0/src/Illuminate/Database/Connection.php)
and two SQLite snapshots. It demonstrates the effect of bypassing
[sticky read bookkeeping](https://laravel.com/docs/13.x/database#the-sticky-option).
It does not simulate replication timing. The host binding marks a writer
lease as modified so a subsequent framework read goes to the writer.
[Fixture and control](../tests/database-hosts.php)

## 3. Scope

### 3.1 Goals

- Run ordinary reads, writes, prepared imports, exports and schema checks
  through an application-selected connection.
- Preserve the information a library needs to handle duplicate labels,
  empty results, NULL, large numbers, binary data and command failures.
- Give adapters testable responsibilities for cursor disposal, task
  boundaries, reuse and the lifetime of a borrowed connection.
- Let a host expose a provider, catalog, diagnostics or atomic work without
  forcing every consumer to take those dependencies.

### 3.2 Non-goals

The package owning a query knows its schema and decides which SQL it
supports. A migration tool can request a schema inspector and choose
appropriate DDL. An ORM can manage its identity map and change tracking.
Neither operation requires a common object model, query language or schema
diff engine here.

This pre-draft targets synchronous SQL. It makes no promise of portability
to document stores, key-value APIs, multiple result sets, driver-specific
bulk protocols, nonblocking streams or distributed commit. A driver may
buffer rows even though the PHP caller reads one at a time.

## 4. Approaches

### 4.1 Why not inject PDO?

For a PDO-only application, injecting PDO or a factory is often sufficient.
The [earlier PDO provider proposal](https://github.com/php-fig/fig-standards/pull/1348)
and [its discussion](https://groups.google.com/g/php-fig/c/bqkysNgw9k4)
identified lazy opening as a problem a factory can solve. That remains
the least work for a package whose public contract already requires PDO.

Exposing a managed PDO object can bypass the host's statement logging,
routing and transaction state. The [early commit test](../early-commit.php)
shows that even a general SQL executor can interfere with its owner.
SQL access is for cooperating code. An untrusted plugin should get a
restricted operation, such as `reserveStock()`, and appropriate database
privileges. The [Doctrine discussion](https://github.com/doctrine/dbal/issues/7331#issuecomment-4056727777)
is relevant to any design that shares a live session.

### 4.2 Existing database APIs

| Approach | What to keep | What to test before adding a common dependency |
| --- | --- | --- |
| [PDO](https://www.php.net/manual/en/class.pdo.php) | Broad driver support and familiar prepared statements. | A PDO-only library may be better served by a factory and a few fetch conventions. |
| [Doctrine DBAL](https://www.doctrine-project.org/projects/doctrine-dbal/en/4.4/reference/data-retrieval-and-manipulation.html) | Mature platform, type and schema support. | A project already using DBAL can often inject its connection directly. Our adapter uses its public statement and result APIs. |
| [Illuminate Database](https://laravel.com/docs/13.x/database) | Read/write selection, sticky reads and framework events. | A binding must account for host behavior lost by going straight to PDO. The example demonstrates only a host-controlled writer lease. |
| [Amp SQL](https://github.com/amphp/sql/blob/2.x/src/SqlExecutor.php) | A driver-independent executor with separate [result facilities](https://github.com/amphp/sql/blob/2.x/src/SqlResult.php). | Evaluate reuse before developing a separate abstraction for fibers or cancellation. No Amp compatibility is claimed. |
| A repository or callback | A smaller, domain-specific capability. | Prefer it when a library only needs one operation and never supplies SQL. |

### 4.3 Parameter binding

A repeated name is useful for stock checks. The reservation subtracts
`:units` only when at least `:units` remain. [PDO's prepare rules](https://www.php.net/manual/en/pdo.prepare.php)
vary with emulation. The trial numbers each occurrence and binds the same
value to each position, including in the
[native PostgreSQL path](https://www.php.net/manual/en/function.pg-query-params.php).

This adds real complexity. Marker translation has to understand quoted
text, comments and dialect operators. The [trial parser](../example/Database/Sql.php)
rejects syntax outside its documented subset. An alternative for evaluation
is to require positional markers alone. Compare how many real queries become
simpler against the cost of rewriting existing named queries.

Raw bytes have an explicit wrapper. Otherwise a PHP string containing a NUL
could be treated as text and the driver could lose data. Decimal text can
preserve digits that a float would discard. The database type still
determines storage precision.

### 4.4 Query results, writes and generated keys

Separating `query()` and `execute()` says what the consumer expects to
receive. A result set has no portable total row count. [PDO documents
the limitation](https://www.php.net/manual/en/pdostatement.rowcount.php).
A consumer needing a total can ask for one in SQL. The trial retains the
ordered labels even when no rows match, and a result can be closed after
one row without allocating an array of the rest in application code.

A successful write count belongs to its engine. MySQL's
[affected row rules](https://dev.mysql.com/doc/refman/8.4/en/information-functions.html#function_row-count)
can change with a client flag. The [reservation](../example/Database/Inventory.php)
uses a positive decrement and a unique key so a successful update always
changes exactly one row.

A generic `lastInsertId()` would have to account for sequences, multiple
rows, server-generated values, connection changes and drivers with no
applicable concept. [PDO describes these differences](https://www.php.net/manual/en/pdo.lastinsertid.php).
The [working patterns](../docs/database-usage.md#generated-keys) use a
returning query or the same session's identity function.

### 4.5 Failure reporting

[PSR-6](https://www.php-fig.org/psr/psr-6/#error-handling) and
[PSR-16](https://www.php-fig.org/psr/psr-16/) define observable outcomes
and small exception interfaces for caches. Database clients have to
distinguish a missing row from a broken query. Treating both as a miss
could cause an extra write.

This draft keeps driver exceptions and specifies when an operation fails.
The optional SQLSTATE lookup uses the actual failure. In the duplicate-key
test PostgreSQL reported `23505`. SQLite and MySQL reported `23000`.
Even the same code can accompany opposite persistence outcomes, as the
[interrupted write experiment](../docs/page-edit.md) demonstrates.
An application chooses which diagnostics to log and when to reconcile.

### 4.6 Compatibility and adoption

Existing code can start with a single read-only report and keep public
constructors intact by wrapping its existing integration at the application
boundary. Compare the output, number of statements, peak memory, latency,
routing and error paths. Retain the existing integration as a fallback
selected **before** running SQL. Never run a second write path just because
the first threw.

The trial uses PHP 8.4 and an experimental vendor namespace. A future
release would require compatibility decisions and the applicable
[PHP-FIG naming](https://www.php-fig.org/bylaws/psr-naming-conventions/)
and [licensing](https://www.php-fig.org/bylaws/licensing-policies/) rules.

## 5. Trial implementations and open questions

The [adapters](../example/Database) share binding and lifecycle code.
Eight passing configurations are a portability check within one codebase.
They are not independent implementations or evidence of upstream adoption.

Before advancing, have independently maintained libraries try a report,
an importer and a framework-owned write. Compare the total integration
code, including adapters, with a PDO factory, direct DBAL and a
domain-specific callback. Record unsupported SQL and any framework behavior
lost. Stop or narrow the proposal if the common API only moves equivalent
work into an extra layer.

Open questions include whether both marker styles justify their cost,
whether every driver can expose labels for empty results, whether metadata
belongs in a separate package and how an unbuffered or asynchronous client
can honor early close. The [completion experiment](transaction-completion-meta.md)
poses a separate question about callbacks after transactional work.

## 6. People

No PHP-FIG editor, sponsor or working group has been appointed for this
proposal. The referenced projects have not been asked to endorse it.

## 7. Votes

No entrance, readiness or acceptance vote has taken place. Under the
[PHP-FIG workflow](https://www.php-fig.org/bylaws/psr-workflow/), the
proposal would receive a number after a successful entrance vote. Formal
review later requires independent viable implementations.

## 8. Relevant links

- [PHP-FIG standards index](https://www.php-fig.org/psr/) and [proposal repository](https://github.com/php-fig/fig-standards/tree/master/proposed)
- [Normative specification](database.md) and [PHP source](../src/Database)
- [Integration guide](../docs/database-usage.md) and [reproducible scenarios](../docs/database-tests.md)
