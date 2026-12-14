# Database Access for PHP

[Overview](../README.md) · **Specification** · [Rationale](database-meta.md) · [Integration guide](../docs/database-usage.md) · [Test results](../docs/database-tests.md)

This proposal defines how a PHP library runs SQL on a connection supplied
by an application. The host can change drivers while
the library keeps the same PHP calls. The library still chooses SQL
and data types appropriate to the database.

This is an independent PSR pre-draft. PHP-FIG has not assigned it a number.
The [declarations](../src/Database) use the experimental namespace
`Obscuretone\Database`.

| Contract | Sections |
| --- | --- |
| Core | [Connection](#2-connection), [SQL and parameters](#3-sql-and-parameters), [prepared statements](#4-prepared-statements), [results](#5-results), [failures](#6-failures) |
| Optional services | [Connection providers](#71-connection-providers), [schema inspection](#72-schema-inspection), [driver diagnostics](#73-driver-diagnostics), [atomic work](#74-atomic-units-of-work) |
| Implementation requirements | [Conformance and compatibility](#8-conformance-and-compatibility) |

## 1. Scope and terminology

The contract covers synchronous access to a relational database, one SQL
statement and at most one result set per execution. It leaves SQL dialects,
connection configuration, replication policy, query builders, object
mapping, migrations and asynchronous execution to other APIs.

- The **host** is the application or framework that owns the database
  session. It chooses the database, credentials, tenant and read or write role.
- The **adapter** implements these interfaces for the host. The **consumer**
  is the code that calls them.
- A **connection** is borrowed access to one logical database session.
  Its **lease** is the period for which the host grants that access.
- A **statement** is a reusable SQL template. An **execution** uses one
  complete set of parameter values.
- A **result** is a forward-only cursor. A **label** is a column name or
  alias reported by the driver.

Sections 2 through 8 define the requirements. The words MUST, MUST NOT,
SHOULD, SHOULD NOT and MAY have their BCP 14 meanings only in uppercase,
as specified in [RFC 2119](https://www.rfc-editor.org/rfc/rfc2119) and
[RFC 8174](https://www.rfc-editor.org/rfc/rfc8174). The rationale, guide
and tests are informative.

## 2. Connection

```php
<?php

declare(strict_types=1);

namespace Obscuretone\Database;

interface ConnectionInterface
{
    /** @param array<int|string, null|bool|int|float|string|Binary> $parameters */
    public function query(string $sql, array $parameters = []): ResultInterface;

    /** @param array<int|string, null|bool|int|float|string|Binary> $parameters */
    public function execute(string $sql, array $parameters = []): ?int;

    public function prepare(string $sql): StatementInterface;

    public function dialect(): string;

    public function quoteIdentifier(string $name): string;
}
```

The host MUST supply a connection for the intended database, tenant and
role. It MUST document the lease and which tasks may use it. The adapter
MAY open the session lazily. Once acquired, the session MUST stay the
same for the lease. The adapter MUST reject a command from an unauthorized
task or an expired handle before submission. It MUST NOT reconnect,
redirect to a replica or replay a command silently.

The consumer MUST respect the delegated role. It MUST NOT close or
replace the host's connection or change session or transaction policy
without authorization. A host lending a connection to code that can issue
arbitrary SQL exposes the privileges of the underlying session.

### 2.1 Reading and writing

The consumer MUST select the method by the result the statement produces.

| Statement | Method | Successful return |
| --- | --- | --- |
| Produces columns, including `SELECT` and `INSERT … RETURNING` | `query()` | A `ResultInterface`, even when there are no rows |
| Produces no columns, such as an ordinary `UPDATE` | `execute()` | An affected-row count when available, otherwise `null` |

The adapter MUST execute the statement once on success. If it detects a
mismatch, it MUST release the execution's resources and throw. The write
may already have taken effect. The adapter MUST NOT retry using the other
method.

For a data change, `execute()` MUST return the driver count when it fits
a nonnegative PHP integer. A known zero MUST remain `0`. If the driver
cannot supply a count or it does not fit, the adapter MUST return `null`.
It MUST document whether the count refers to matched or changed rows.
Consumers MUST NOT assume uniform counts for unchanged rows, conflict
updates, trigger effects or DDL.

An adapter MAY allow only one open result on a connection. It MUST reject
a conflicting operation before submission and leave the open result intact.

### 2.2 Preparation

`prepare()` MUST return a [statement](#4-prepared-statements) bound to
this lease. It MUST NOT execute the SQL. The adapter MAY defer driver
preparation until execution. Preparation alone guarantees neither SQL
validation nor server-side plan reuse.

### 2.3 Dialects and identifiers

`dialect()` MUST return a stable lowercase SQL family name. SQLite,
PostgreSQL and MySQL use `sqlite`, `postgresql` and `mysql` respectively.
Other names MUST match `[a-z][a-z0-9_-]*`. A family name conveys no
server version or extension list.

`quoteIdentifier()` MUST quote one component using the session's dialect
and escape embedded delimiters. A dot is part of the name. The adapter
MUST reject empty names, invalid UTF-8, NUL bytes and names it cannot
represent. It MUST NOT interpret the input as an expression, list,
wildcard or sort direction.

The consumer MUST authorize the selected name and quote the components
of a qualified name separately. For example, `quoteIdentifier('a.b')`
denotes one name containing a dot. To qualify `b` with schema `a`, use
`$db->quoteIdentifier('a') . '.' . $db->quoteIdentifier('b')`.

## 3. SQL and parameters

### 3.1 Markers

The consumer MUST supply one nonempty UTF-8 SQL statement without NUL
bytes. It MUST use trusted SQL structure and bind untrusted values. A
marker represents one value. Identifiers, expressions and lists require
separate handling. For an `IN` list the consumer supplies one marker per
element and decides what an empty list means.

| Syntax | Required PHP array | Binding |
| --- | --- | --- |
| `?` | A zero-based list | One entry per occurrence, in SQL order |
| `:name` | Keys without the colon | One entry per distinct case-sensitive name, shared by all its occurrences |
| No markers | `[]` | No bindings |

Names MUST match `[A-Za-z_][A-Za-z0-9_]*`. The adapter MUST reject mixed
marker styles, missing or surplus keys, non-list positional arrays and
unsupported values before execution. An explicit `null` counts as supplied.
An execution MUST NOT inherit bindings from a previous call.

An adapter MUST ignore marker-like text inside single-quoted literals,
double-quoted names, its own delimited identifiers, `-- ` line comments
and non-nested `/* … */` comments. A doubled delimiter escapes that
delimiter. A PostgreSQL `::` cast does not introduce a marker.

An adapter that translates markers MUST preserve the meaning of the
remaining SQL and the correspondence between markers and values. It MUST
reject syntax it cannot translate unambiguously. Vendor operators, dollar
quoting, executable comments, backslash escapes, procedural bodies and
native numbered markers fall outside the portable subset.

### 3.2 Values

```php
<?php

declare(strict_types=1);

namespace Obscuretone\Database;

final readonly class Binary
{
    public function __construct(public string $bytes)
    {
    }
}
```

The adapter MUST use a driver parameter facility. It MUST NOT interpolate
application values into SQL, truncate input or introduce precision loss
during binding. The consumer MUST supply the SQL type context, including
any necessary casts.

| PHP input | Required interpretation |
| --- | --- |
| `null` | SQL NULL |
| `bool` | Logical true or false in a representation accepted by the driver |
| `int` | An integer in PHP's range, without an intermediate float |
| Finite `float` | An approximate number with a locale-independent representation |
| `string` | UTF-8 text without NUL, including empty text |
| `Binary` | The exact bytes supplied, including NUL and invalid UTF-8 |

The adapter MUST reject other objects, arrays, resources, invalid text
and non-finite floats. Consumers SHOULD pass exact decimals and integers
outside PHP's range as strings to a suitable database type. Column types
can still cause conversion in the database. The consumer defines the
representation of dates, time zones, UUIDs, JSON and domain objects.

## 4. Prepared statements

```php
<?php

declare(strict_types=1);

namespace Obscuretone\Database;

interface StatementInterface
{
    /** @param array<int|string, null|bool|int|float|string|Binary> $parameters */
    public function query(array $parameters = []): ResultInterface;

    /** @param array<int|string, null|bool|int|float|string|Binary> $parameters */
    public function execute(array $parameters = []): ?int;

    public function close(): void;
}
```

A statement's `query()` and `execute()` MUST have the same observable
[execution](#21-reading-and-writing), [binding](#3-sql-and-parameters)
and [failure](#6-failures) behavior as the corresponding connection
methods. The adapter MUST bind parameters by value for one call. A later call MAY
supply a different value type where the SQL permits it.

| Statement state | Required behavior |
| --- | --- |
| Ready | Accept a complete set of bindings for a new execution. |
| Has an open result | Reject another execution before submission. Exhausting or closing that result makes the statement reusable if the session remains usable. |
| Closed or expired | Reject execution. Repeating `close()` has no effect. |

`close()` MUST close the statement's current result, release the binding
resources and prevent further execution. The adapter MUST release all
remaining statements when the lease ends.

## 5. Results

```php
<?php

declare(strict_types=1);

namespace Obscuretone\Database;

/** @extends \IteratorAggregate<int, array<string, null|bool|int|float|string>> */
interface ResultInterface extends \IteratorAggregate
{
    /** @return list<string> */
    public function columns(): array;

    /** @return array<string, null|bool|int|float|string>|null */
    public function fetch(): ?array;

    /** @return list<null|bool|int|float|string>|null */
    public function fetchNumeric(): ?array;

    /** @return \Traversable<int, array<string, null|bool|int|float|string>> */
    public function getIterator(): \Traversable;

    public function close(): void;
}
```

### 5.1 Labels and rows

`columns()` MUST return the driver's labels in column order, with their
original spelling, case and duplicates. It MUST work before the first
fetch, on an empty result and after close.

`fetchNumeric()` MUST return a zero-based list in column order. `fetch()`
MUST return the same values keyed by their exact labels. If a duplicate
label or PHP array-key conversion prevents an exact mapping, associative
access MUST throw before consuming a row. The result MUST remain available
to `fetchNumeric()`. For example, a join returning two `id` columns can be
read by position or written with distinct aliases.

Both fetch methods and iteration MUST share one cursor. A successful fetch
consumes one row. Each iterator MUST yield the remaining associative rows
in order with consecutive keys starting at zero. Obtaining an iterator
MUST NOT rewind the cursor or rerun the statement.

### 5.2 Values

Each cell MUST be `null`, `bool`, `int`, `float` or `string`. Adapters MUST
preserve SQL NULL, empty strings and binary bytes. They MUST materialize
binary streams as bytes or decline that mode. They MUST document numeric
and boolean conversions and MUST NOT introduce lossy casts to normalize
driver output. Consumers MUST validate the types their domain requires.

For `SELECT NULL AS note`, the first associative fetch returns
`['note' => null]`. A subsequent fetch returns `null` because there is
no second row.

### 5.3 Cursor lifetime

| Event | Required behavior |
| --- | --- |
| The driver reports end of data | Release the cursor. Fetches return `null` and iteration ends. |
| The consumer stops early | The consumer MUST call `close()`. Further attempts to read rows MUST throw. |
| The statement closes or its lease ends with an open result | Close the result as for an early stop. |
| The driver fails during fetch | Throw and release the cursor. Invalidate the session if release cannot be confirmed. |
| The consumer closes an already released result | Leave the result in its existing state. |

The label check in section 5.1 applies to every associative read. A label
error leaves the cursor untouched. A consumer that can stop early SHOULD
close in `finally`. The driver or server may buffer rows even when the
consumer reads them one at a time.

## 6. Failures

The adapter MUST throw on failure to open, prepare, bind, execute, fetch
or release. It MUST NOT return an empty result, end of data, zero,
`null` or success in place of an operational failure.

| Condition | Caller can rely on |
| --- | --- |
| Invalid bindings, an expired handle or a conflicting open result | The adapter MUST reject the operation before executing the statement. |
| The server or driver reports a failure | The adapter MUST preserve the driver failure, either directly or as a cause. If the driver supplies diagnostics separately, capture them before another command can overwrite them. |
| Cleanup fails while handling a failure | The original failure MUST remain primary. The host MUST discard a session whose safe reuse it cannot establish. |
| A write fails after submission or the reply is lost | The adapter MUST NOT replay it. The caller MUST establish the outcome or use an application protocol that makes replay safe. |

An adapter SHOULD use `InvalidArgumentException` for invalid input and
`LogicException` for invalid object state. This proposal assigns no common
exception hierarchy to database errors. The [SQLSTATE service](#73-driver-diagnostics)
can expose a driver's code when one exists.

A consumer MUST NOT infer whether a write persisted or whether a retry
is safe from an exception or SQLSTATE alone. Hosts and consumers SHOULD
omit credentials, bound values and sensitive SQL from logs and public
error messages. Native diagnostic text can contain all three.

## 7. Optional interfaces

A host MAY supply each service independently. Consumers MUST declare the
services they require. An adapter MUST NOT advertise a service in a
configuration where it cannot meet that service's requirements.

### 7.1 Connection providers

```php
<?php

declare(strict_types=1);

namespace Obscuretone\Database;

interface ConnectionProviderInterface
{
    /**
     * @template T
     * @param \Closure(ConnectionInterface): T $work
     * @return T
     */
    public function withConnection(\Closure $work): mixed;
}
```

The host configures a provider for a database, tenant and role. The
provider MUST follow this sequence for each `withConnection()` call.

1. Acquire a lease. If acquisition fails, throw without calling `$work`.
2. Call `$work` once with the borrowed connection. Isolate the lease
   from other tasks or refuse concurrent use.
3. On every exit, end the lease and release outstanding results and
   statements before returning a session for reuse. A later lease of
   the same physical session MUST NOT revive old handles.
4. Return the callback's value after successful release. Propagate a
   failure from the callback or release according to [section 6](#6-failures).

Consumers MUST finish lazy reads inside the callback. Returning a generator
does not extend a lease. The host MUST keep its routing and session
bookkeeping consistent with writes made through a borrowed connection.
Pool size, timeouts, reset policy and replica lag remain host decisions.

### 7.2 Schema inspection

```php
<?php

declare(strict_types=1);

namespace Obscuretone\Database;

interface SchemaInspectorInterface
{
    /** @return list<string> */
    public function tables(): array;

    /** @return list<Column> */
    public function columns(string $table): array;
}

final readonly class Column
{
    public function __construct(
        public string $name,
        public string $nativeType,
        public ?bool $nullable,
        public ?int $primaryKeyPosition,
    ) {
    }
}
```

`tables()` MUST list visible base tables within the documented catalog and
schema, excluding internal tables and views. `columns()` MUST take a literal
table name and return columns in declaration order. An absent or invisible
table yields an empty list. If the server reports a permission error the
inspector MUST propagate it.

| Field | Meaning |
| --- | --- |
| `name` | Column name reported by the database |
| `nativeType` | Engine type description, possibly empty for an untyped column |
| `nullable` | `true` if nullable, `false` if non-nullable, `null` if indeterminate |
| `primaryKeyPosition` | One-based position in the primary key, or `null` outside it |

Primary key order can differ from declaration order. Schema changes use
the host's SQL dialect and privileges.

### 7.3 Driver diagnostics

```php
<?php

declare(strict_types=1);

namespace Obscuretone\Database;

interface SqlStateProviderInterface
{
    public function sqlState(\Throwable $failure): ?string;
}
```

`sqlState()` MUST inspect the supplied failure or its causes. It MUST
return the associated five-character uppercase alphanumeric SQLSTATE
if available, otherwise `null`. It MUST NOT guess from message text or
consult mutable last-error state on a connection.

### 7.4 Atomic units of work

```php
<?php

declare(strict_types=1);

namespace Obscuretone\Database;

interface TransactionManagerInterface
{
    /**
     * @template T
     * @param \Closure(ConnectionInterface): T $work
     * @return T
     */
    public function transactional(\Closure $work): mixed;
}
```

`transactional()` MUST bind supported work to one write session and call
`$work` once after successful entry. A root call MUST return the callback's
value only after confirmed commit. If the callback throws, the manager
MUST attempt rollback, preserve the original failure and discard an unsafe
session. A rejected or uncertain commit MUST surface a failure. The manager
MUST NOT silently retry.

A manager MUST document whether nested calls join the outer unit, create a
savepoint or fail before invoking the callback. A nested return remains
provisional until the root commits. The manager MUST state its restrictions
on DDL, implicit commits and nontransactional storage. Consumers MUST
leave transaction control to the owner.

## 8. Conformance and compatibility

A core implementation MUST provide `ConnectionInterface`, `StatementInterface`,
`ResultInterface` and `Binary` with the behavior in sections 2 through 6.
The PHP signatures and parameter names form part of the contract.
Implementations MAY add methods. Consumers relying on this contract MUST
work through the declared interfaces.

Each service claimed under [section 7](#7-optional-interfaces) MUST satisfy
its own subsection in every advertised configuration. A claim for schema
inspection includes `Column`. A host may also use its own transaction
manager and supply only a connection.

A conformance report MUST document the following for each configuration.

- Engine, driver and version, SQL subset, binding rules and type conversions.
- Affected-row semantics, cursor limits, lease lifetime, task isolation
  and role selection.
- Failure reporting, available diagnostics, optional services and all
  known restrictions.

The [test results](../docs/database-tests.md) record observations for
specific configurations. A passing run alone does not establish conformance.
