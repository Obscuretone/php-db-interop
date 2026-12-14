# Database Access

**Independent PSR pre-draft.** No PSR number has been assigned. This proposal
has not been submitted to or approved by PHP-FIG.

[Meta document](database-meta.md) · [PHP declarations](../src/Database) · [Usage](../docs/database-usage.md) · [Test matrix](../docs/database-tests.md)

A calling library can run parameterized SQL and consume results through a
connection supplied by an application. The application can replace its driver,
manage a pool or integrate a framework without changing the calling library's
PHP API.

## 1. Scope and terminology

This recommendation specifies synchronous access to relational databases.
It covers connection lifetime, SQL execution, reusable statements, parameter
binding, results, affected rows and failures. It also defines optional
contracts for acquiring a connection, discovering schema, retrieving SQLSTATE
and grouping work atomically.

It does not define a SQL dialect, object mapping, a query builder, a migration
language, replication consistency, connection configuration or an asynchronous
runtime. A library may still need different SQL for different database products.

The words MUST, MUST NOT, SHOULD, SHOULD NOT and MAY have their BCP 14 meanings
only in uppercase, as described by [RFC 2119](https://www.rfc-editor.org/rfc/rfc2119)
and [RFC 8174](https://www.rfc-editor.org/rfc/rfc8174).

- The **host** owns credentials, connection selection, pooling and framework
  integration. The **adapter** implements the interfaces for the host.
- The **consumer** is a library or application using those interfaces.
- A **session** is the database context in which commands observe session
  state. A **connection** is borrowed access to one such session for a
  bounded lifetime called a **lease**.
- A **statement** is a reusable SQL template. An **execution** submits that
  template and one complete set of input values.
- A **result** is a forward-only cursor over one set of rows. A **label**
  is the column name or alias reported by the database.

Sections 2–8 are normative. The declarations use the experimental
`Obscuretone\Database` namespace. Section 9 is informative.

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
read or write role. A connection MUST keep the same logical session throughout
its lease. A provider MAY acquire it lazily. The adapter MUST NOT silently
replace a failed session, switch to a replica or replay an execution.
The host MUST document the connection lifetime and concurrency model.
An adapter MUST reject use after expiration or from an unauthorized task.

A consumer MUST use a connection only for the work delegated by the host.
It MUST NOT close, reconnect or change the host's session or transaction
policy without explicit authorization. The absence of a raw connection
getter is not an access-control mechanism. SQL itself can change session state.

`dialect()` MUST return a stable lowercase identifier for the SQL family,
independent of the driver. This draft assigns `sqlite`, `postgresql` and
`mysql` to their respective engines. Other identifiers MUST match
`[a-z][a-z0-9_-]*`. A dialect name is not a server version or a guarantee
that an extension is installed.

`quoteIdentifier()` MUST delimit exactly one identifier component using
the current dialect and escape embedded delimiters. A dot in the input is
data. Callers MUST quote each component of a qualified name separately.
Empty names, NUL bytes and invalid UTF-8 MUST be rejected. The method MUST
reject names it cannot represent. It MUST NOT treat input as a SQL expression,
wildcard, sort direction or list. Applications remain responsible for deciding
which identifiers the caller may select.

### 2.1 Reading and writing

- `query()` MUST execute once and return a result for a row-producing
  statement, including a query yielding zero rows. This also covers a
  data-changing statement with a result such as `INSERT … RETURNING`.
- `execute()` MUST execute once for a statement without a result set. For
  data changes it MUST return the driver's affected count when known and
  representable as a nonnegative PHP integer. It MUST return `null` when the
  count is unavailable or outside that range. A known zero MUST remain `0`.
  Consumers MUST NOT infer a portable count for DDL, trigger side effects,
  matched-but-unchanged rows or conflict updates. Adapters MUST document
  the count semantics they expose.
- The consumer MUST choose the method by result shape. If an adapter detects
  a mismatch it MUST release resources and throw. Detection may occur **after**
  a write. The adapter MUST NOT try the statement again using the other method.
- An adapter MAY allow only one live result per connection. If a new operation
  conflicts with an active result, it MUST reject the operation before
  submission. It MUST NOT discard another consumer's rows.

`prepare()` MUST return a reusable statement bound to this connection.
The host MAY defer driver preparation until execution. It MUST NOT run
the SQL as part of preparing it. Preparing does not promise server-side
plan caching, SQL validation or successful future execution.

## 3. SQL and parameters

### 3.1 Markers

A call supplies one SQL statement as a nonempty UTF-8 string without NUL
bytes. The consumer MUST supply trusted SQL structure and use value markers
for untrusted data. This contract covers one result set per execution.
Adapters MAY reject unsupported syntax. This is not a SQL firewall.

| Marker form | PHP argument | Binding rule |
| --- | --- | --- |
| `?` | A zero-based list | Bind in order of appearance. Each marker consumes one entry. |
| `:name` | A map keyed by name without the colon | Bind by case-sensitive name. Repeated uses receive the same value. |
| No markers | `[]` | No values are carried over from earlier calls. |

Names MUST match `[A-Za-z_][A-Za-z0-9_]*`. Mixing marker forms, missing
or extra keys, non-list positional arrays and unsupported value types
MUST be rejected before statement execution. An explicit `null` counts
as a supplied value. An implementation MUST NOT silently supply nulls,
reuse an earlier binding or discard unused entries.

A marker stands for one value. It cannot represent a table name, an SQL
fragment or an entire list. Consumers MUST expand a variable-length list
to the corresponding number of markers and specify the empty-list policy.

Markers in single-quoted strings, double-quoted identifiers, ordinary SQL
line comments (`-- `) and non-nested block comments are literal text. Doubled
quote characters are escapes. A PostgreSQL `::` cast is not a named marker.
Adapters MUST respect their own identifier quoting. An adapter translating
markers MUST preserve the SQL outside the markers and the binding order.
It MUST reject ambiguous syntax it cannot translate faithfully. Vendor
operators, dollar quoting, executable comments, backslash escapes, procedural
bodies and native numbered markers fall outside the portable subset.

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

Adapters MUST bind each value through a driver parameter facility. A
consumer MUST supply the correct database type context, including any
required SQL cast. Adapters MUST NOT concatenate application data into SQL
or silently truncate or round values during binding.

| PHP input | Meaning |
| --- | --- |
| `null` | SQL NULL |
| `bool` | Logical true or false, using a driver-appropriate representation |
| `int` | An integer in PHP's range, without an intermediate float |
| finite `float` | Approximate numeric input, using a locale-independent representation |
| `string` | UTF-8 text without NUL, including an empty string |
| `Binary` | The exact bytes supplied, including NUL and malformed UTF-8 |

Unsupported objects, resources, arrays, invalid text and non-finite floats
MUST be rejected. Exact decimal numbers and integers wider than PHP's range
SHOULD be supplied as strings to a suitable database type. A database can
still coerce a value according to its schema. Libraries MUST define their
own representations for dates, time zones, UUIDs, JSON and domain objects.
No automatic serialization or arbitrary object conversion is permitted.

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

Each invocation of `query()` or `execute()` on a statement MUST have the same
observable binding, return and failure behavior as the corresponding direct
call. Bindings are by value for one execution. A caller MAY use a different
value type on a later execution where the SQL permits it.

An adapter MUST reject reuse while a prior result of the same statement is
open. After exhaustion or close the statement MUST be reusable while the
session remains usable. Closing a statement MUST close its current result,
release its binding resources and prevent further execution. Repeated close
calls MUST be harmless. The adapter MUST release statements at lease end.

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

`columns()` MUST return the ordered labels reported by the driver, including
duplicates, before the first fetch and for an empty result. The labels MUST
remain available after close. Their spelling and case follow the database.

`fetchNumeric()` MUST return a zero-based list in column order. `fetch()`
MUST map those same values to the exact labels. If duplicate labels or PHP
array-key conversion would lose information, `fetch()` MUST throw **before
consuming a row**. The consumer can still call `fetchNumeric()`. Adapters
MUST NOT silently pick the last value or invent new labels.

Both fetch methods and iteration share one cursor. Each successful fetch
advances by one row. Iteration MUST yield the remaining associative rows
in order with consecutive zero-based keys. It MUST NOT rewind or re-execute
the SQL. A missing row returns `null`. A row containing a single SQL NULL
returns a one-element array containing `null`. A fetch failure MUST throw.

Result cells MUST be `null`, `bool`, `int`, `float` or `string`. Preserve SQL
NULL, empty strings and binary bytes. Return binary streams as bytes or
decline that mode. Drivers differ in the PHP types they use for numbers and
booleans. Adapters MUST document those conversions. Consumers MUST validate
and normalize the types their domain requires. An adapter MUST NOT introduce
a lossy numeric cast to make results look uniform.

Reaching end of data MUST release the cursor. Further fetches after normal
exhaustion return `null`. A consumer stopping early MUST close the result,
typically in `finally`. Explicit early close MUST prevent further fetching.
Closing an already released result MUST be harmless. A fetch failure MUST
release the cursor or invalidate the session if cleanup cannot be confirmed.
A forward-only API makes no guarantee about buffering in a driver or server.

## 6. Failures

Failure to open, prepare, bind, execute, fetch or release MUST be observable
to the host. An adapter MUST signal operational failures by throwing. It
MUST NOT convert a failure into an empty result, end of data, a zero count
or successful completion. Invalid parameters and expired handles MUST fail
before database execution. An adapter SHOULD use `InvalidArgumentException`
for invalid input and `LogicException` for invalid object state.

The host keeps its native errors. This document does not assign common
exception classes to database conditions. When translating a thrown driver
error, an adapter MUST preserve the original as a cause. When a driver
returns error information instead, the adapter MUST capture the available
diagnostics before another command can overwrite them. A failure in cleanup
MUST NOT replace the primary failure. An unsafe session MUST be discarded.

Callers MUST NOT infer a failed write, a safe retry or the absence of side
effects solely from a thrown exception, SQLSTATE or loss of a response.
Libraries SHOULD omit credentials, raw bound values and sensitive SQL from
logs and public error messages. Native diagnostic text can contain those
values.

## 7. Optional interfaces

A host MAY inject any of the following services separately. Consumers MUST
declare the capabilities they need. An adapter MUST NOT advertise a service
whose guarantees it cannot provide. There is no required service locator or
downcast to a native connection.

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

A provider is configured by the host for a database, tenant and role. On
successful acquisition `withConnection()` MUST call the supplied closure
once with the borrowed connection, then return its value or propagate its
failure. Acquisition failure MUST prevent the callback from running.

The provider MUST end the lease on every exit, including early returns
and thrown errors. It MUST close outstanding results and statements before
returning a session for reuse. A retained handle MUST NOT become valid again
when the same physical session is leased to a later job. Consumers MUST
consume lazy work such as generators inside the callback. Returning a
generator does not extend a lease.

The host MUST keep its routing and connection bookkeeping consistent with
writes, including writes made through a borrowed driver. Providers MUST
isolate concurrent tasks. A provider MAY refuse concurrent use. Pool size,
timeouts, connection reset procedures and replica lag policies belong to
the host.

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

`tables()` MUST list visible base tables in the documented catalog and
schema, excluding internal tables and views. `columns()` takes a literal
table name, not an expression or wildcard. It MUST return columns in
declared order. An absent or invisible table yields an empty list. A
permission error reported by the server MUST propagate.

`nativeType` is the engine's type description and MAY be empty for an
untyped column. `nullable` is `true` if nullable, `false` if non-nullable
and `null` if indeterminate. `primaryKeyPosition` is one-based in primary
key order, or `null` if the column is outside the key. Primary key order
can differ from column order. The interface defines no schema mutation
language. DDL uses the connection's SQL dialect and local privileges.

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

`sqlState()` MUST inspect the supplied failure or its causes. It MUST return
the associated five-character uppercase SQLSTATE when available, otherwise
`null`. It MUST NOT guess from message text or use the last error on a
potentially reused connection. A code is diagnostic information. It does
not establish a portable retry policy.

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

For supported operations `transactional()` MUST bind the callback to one
write session, invoke it once and complete the unit before returning. A root
operation MUST return its value only after a confirmed commit. If the body
throws, the manager MUST attempt rollback, preserve the original failure and
discard an unsafe session. A commit with an uncertain result MUST surface a
failure. The manager MUST NOT silently retry.

A manager MAY support nested calls. It MUST document whether they join the
outer unit or create a savepoint, or reject nesting before invoking the
callback. Successful nested return is provisional until the root commits.
An implementation MUST state restrictions on DDL, implicit commit and
nontransactional storage. Callers MUST leave transaction control to the
owner. A host can keep using its own transaction API and pass a borrowed
connection to a library without providing this interface.

The separate [transaction completion proposal](transaction-completion.md)
describes lifecycle observers. Neither proposal requires the other.

## 8. Conformance and compatibility

A core implementation MUST provide `ConnectionInterface`, `StatementInterface`,
`ResultInterface` and the `Binary` input defined above, with the behavior
in sections 2–6. A host providing a service from section 7 MUST implement
that section for every configuration it advertises. The PHP signatures and
parameter names are part of the contract. Implementations MAY add methods
that consumers of these interfaces need not know about.

A conformance report MUST identify the driver and engine versions, SQL
subset, parameter handling, type conversions, write counts, cursor and
concurrency limits, role selection, diagnostics and optional interfaces.
It MUST identify unsupported cases. A feature that works on only one
engine MUST NOT be presented as a general SQL guarantee.

The [executable scenarios](../docs/database-tests.md) illustrate observable
behavior. Passing them is evidence for the tested configurations, not
certification. The trial declarations are in [src/Database](../src/Database).
This repository does not publish a `psr/*` package.

## 9. Examples (informative)

### A report

The application supplies the connection. The report reads a bounded result
into a PHP array. A large export can instead consume one row at a time.

```php
use Obscuretone\Database\ConnectionInterface;

function lowStock(ConnectionInterface $db, int $limit): array
{
    $rows = $db->query(
        'SELECT sku, stock FROM inventory WHERE stock < ? ORDER BY sku',
        [$limit]
    );

    return iterator_to_array($rows, false);
}
```

### A conditional update

```php
$changed = $db->execute(
    'UPDATE inventory SET stock = stock - :units WHERE sku = :sku AND stock >= :units',
    ['sku' => 'cable', 'units' => 3]
);
```

With a unique SKU and a positive quantity, the tested adapters report one
for a successful reservation and zero when no row qualified. If a driver
cannot supply the count, a caller that needs confirmation has to reconcile
the operation before trying again.

### Reading a join with duplicate labels

```php
$rows = $db->query('SELECT p.id, a.id FROM posts p JOIN authors a ON a.id = p.author_id');
try {
    while (($pair = $rows->fetchNumeric()) !== null) {
        [$postId, $authorId] = $pair;
    }
} finally {
    $rows->close();
}
```

Unique aliases such as `post_id` and `author_id` also permit named fetches.
The [integration guide](../docs/database-usage.md) covers connection
providers, binary values, generated keys and schema discovery.
