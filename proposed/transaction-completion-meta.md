# Transaction Completion Meta Document

**Optional companion to the [database proposal](database.md)** · [Specification](transaction-completion.md) · [Working example](../docs/completion-example.md) · [Trial results](../docs/completion-traces.md)

This document explains the proposal. The specification contains the requirements.

## 1. Summary

A page editor changes a slug from `draft` to `published`. A search plugin
can capture both URLs during the edit. A cache adapter can flag both slugs
as unsafe to read. Neither knows which transaction will decide the edit.

The proposed host gives each library a short-lived handle. The library
registers one closure and gets the outcome of **its own work** when the
outer transaction ends. The host keeps the connection, decides whether the
transaction succeeded and reports errors through its existing API.

**The open question is whether the type earns its cost.** A closure carrying
the same information worked just as well in our comparison. The useful part
so far is agreement about what the host promises, especially after a
savepoint rollback or a lost commit response.

## 2. Why bother?

The [page editor experiments](../docs/experiments.md) exposed four distinct
ways an apparently reasonable callback can give a library the wrong answer.

| What we observed | Consequence for the proposal |
| --- | --- |
| On PostgreSQL, an optional insert failed. After the handler caught the duplicate, a commit call returned normally and a collector got URLs for a page that stayed unchanged. | Distinguish command success from the server's transaction outcome. [Native command tags](../tests/command-tags.php) |
| Two Illuminate connections shared a transaction manager. Committing B released A's URLs. A rolled back. | The host binds each handle to a particular writer and attempt. [Two-connection control](../tests/hosted-publishing.php) |
| A standalone test reused Drupal's checksum object after rollback. Retrying the tag could leave the old checksum valid. | Give the cache code a cleanup path on every outcome. [Trait test and limits](../docs/experiments.md#a-rollback-can-leave-the-next-cache-invalidation-suppressed) |
| Cutting a PostgreSQL connection on opposite sides of commit produced the same PDO error. Only one edit survived. | Give uncertainty its own outcome. Keep a stable request ID and reconcile on a fresh connection. [Interrupted commits](../tests/unknown.php) |

These findings concern the linked versions and test configurations. They
do not establish demand for a PSR. An application with one transaction
manager and one consumer may already have everything it needs.

## 3. Scope

### 3.1 Goals

- Let a library register on the exact write it observed without taking
  control of the connection.
- Let a host track nesting, retries and task boundaries once for multiple
  libraries. Preserve the outcome of a discarded branch.
- Make a failed registration, a failed transaction and a failed observer
  distinguishable to the code that can respond.

### 3.2 Non-goals

The proposal leaves query construction, result types, statement errors,
isolation, connection acquisition and transaction management with existing
database libraries. It does not coordinate multiple resources, expose a
global current transaction or standardize an async runtime.

There is no durable delivery promise. Write the edit, request receipt and
pending work in the same transaction when losing an action matters. The
[worker example](../example/WakeWorker.php) can reduce latency. Polling the
[outbox](../example/Publishing.php) covers a missed wake-up. A receiver still
needs a safe way to handle repeated delivery.

## 4. Approaches

### 4.1 What a library can do

Capture immutable values before the model loses its original fields. Bind
each cache batch to its own registration so a discarded child cannot clear
its parent's pending keys.

| Outcome | Optional search notification | In-process cache state |
| --- | --- | --- |
| `Committed` | Hand the captured URLs to the collector. | Invalidate the affected entries and release this batch. |
| `RolledBack` | Drop this batch of URLs. | Release this batch. Keep the prior committed values. |
| `Unknown` | Withhold the announcement pending reconciliation. | Mark the keys for revalidation and release this batch. |

On registration failure the caller releases any state it allocated. If an
invalidation fails after commit, the cache needs its own recovery policy.
Replaying the edit could apply it twice.

### 4.2 Why not hand over PDO?

The [earlier PDO proposal](https://github.com/php-fig/fig-standards/pull/1348)
addressed connection access. Its author [identified a factory closure](https://groups.google.com/g/php-fig/c/bqkysNgw9k4)
as a way to handle lazy opening. That remains useful for a library that
actually needs SQL. This proposal cannot supply it.

A second manager can [commit a transaction behind its owner's back](../early-commit.php).
Even a restricted SQL executor can issue transaction commands. A registration
handle has no such operation. This assumes cooperating code. An observer
that captured the raw connection elsewhere can still misuse it.
[Doctrine discussion](https://github.com/doctrine/dbal/issues/7331#issuecomment-4056727777)

### 4.3 What would a named interface buy?

In the [consumer comparison](../tests/consumer-comparison.php), four ways
of wiring the same two consumers ran through eight cases on each of two
ORM paths. The harness supplied outcomes so that the experiment compared
what each API could express.

| Alternative | Tradeoff |
| --- | --- |
| A host-specific commit hook | Sufficient for an optional wake-up. A pending cache batch needs another way to clear on rollback. |
| Commit hook and owner cleanup | Works when the host knows which batch to clear. The consumer still needs a signal to distinguish uncertainty. |
| A closure accepting an observer | Expressed all three outcomes. Removed the same amount of consumer code as the interface. |
| A named interface | Gives hosts and libraries a common type to depend on. It removed no additional transaction tracking in this experiment. |

[Lenient Transaction](https://github.com/interop-phpobjects/lenient-transaction/blob/80bc69b8cd69f9f80591e382456a14beea1a1523/src/Synchronization.php)
already defines an after-completion callback with a status.
[Kumwe](https://github.com/kumwe/transaction/blob/56c8eb14a70bd3f1ed7eaeae7196a07d6627bf03/src/Contract/TransactionManager.php)
pairs a transaction runner with separate commit and rollback hooks and
joined nesting. Those are source comparisons. An adapter to an existing
contract deserves the same trials before adding another dependency.

### 4.4 Why three outcomes and no database exception hierarchy?

A database error describes what the client observed. A library needs to
know what happened to the work. The same SQLSTATE can accompany opposite
results. A rejected [SQLite deferred constraint](https://www.sqlite.org/foreignkeys.html#fk_deferred)
can leave a transaction open. On PostgreSQL, inspecting the
[command tag](https://www.php.net/manual/en/function.pg-result-status.php)
can distinguish a confirmed rollback from a commit even when both commands
completed successfully.

[PSR-6](https://www.php-fig.org/psr/psr-6/#error-handling) and
[PSR-16](https://www.php-fig.org/psr/psr-16/) use small exception interfaces
and define observable results for operations. The useful precedent here is
to specify what a caller can act on. Treating an uncertain write like a
cache miss would make a blind retry look safe. This contract leaves
SQLSTATE, the original exception and retry policy with the host. The
observer sees a value. The caller gets a distinct failure signal when
reconciliation is necessary.

### 4.5 Why wait for the root?

A [PostgreSQL savepoint can survive rollback](https://www.postgresql.org/docs/17/sql-rollback-to.html).
The old handle must expire even when the SQL name still works. Releasing a
child leaves its writes vulnerable to an ancestor rollback. A confirmed
discard, in contrast, remains known even if the root's reply is lost.

Delivering in registration order after root exit makes cleanup predictable
and permits a callback to start independent work. The cost is retaining
discarded callbacks, their captured objects and pending cache state for
the lifetime of the root. A long import can make that expensive. A task
that needs to use the cache again inside the same transaction may need
earlier cleanup. Both are reasons to test this choice with real hosts.

[PSR-14](https://www.php-fig.org/psr/psr-14/#error-handling) propagates a
listener failure and stops subsequent listeners. That would let one broken
collector prevent another library's cleanup. Here the owner isolates and
reports each failure. A host can dispatch a separate event inside an
observer if that event needs PSR-14 semantics.

### 4.6 Integration and compatibility

The host creates the handle at the transaction boundary. Pass it alongside
a domain operation such as a page rename. Keep the existing repository
responsible for the write. A plugin receives the handle and a snapshot of
the affected URLs. It can keep its native path for hosts without this
capability. Use one notification path per write to avoid duplicates.

A framework's generic after-commit hook alone cannot implement the full
contract. An adapter needs reliable access to the writer, all relevant
savepoint transitions and the final result. A host that cannot observe
those transitions should decline support. Ordinary autocommit operations
stay on their existing path.

The enum requires PHP 8.1 or later. This test project targets PHP 8.4.
The experiment uses `Obscuretone\Transaction`. A future FIG release would
need its own compatibility decision and the [FIG naming](https://www.php-fig.org/bylaws/psr-naming-conventions/)
and [licensing](https://www.php-fig.org/bylaws/licensing-policies/) rules.
No FIG package or virtual implementation package is published here.

### 4.7 Trial implementation and open questions

The [test owner](../tests/CompletionTrial.php) takes observations from a
real PDO SQLite or native PostgreSQL session. It runs a fixed workload with
fresh connections, explicit savepoints and PHP fibers. [The runner](../tests/run-completion.php)
records events before comparing them with the [17 scenarios](../docs/completion-traces.md).
This is one implementation with two driver paths. The ORM experiments
exercise consumers and failure modes. They do not implement this contract.

Before recommending a standard, answer three questions.

1. Can an independent host reproduce the applicable cases, including
   connection reuse, task isolation and an interrupted commit, without
   giving a plugin control of the connection?
2. Can two independently maintained consumers remove existing integration
   code? Count the host adapter, error paths and tests added in exchange.
   Compare against the same callbacks supplied as plain closures.
3. Can long transactions afford delayed cleanup? Measure retained memory,
   time to return and cache behavior while a discarded batch is pending.

If an existing contract or a closure provides the same guarantees at the
same or lower cost, keep the examples and comparison suite and stop there.

## 5. People

No PHP-FIG editor or sponsor has been appointed. No working group has
formed for this proposal. The projects cited here are sources and test
subjects. Their inclusion implies no endorsement.

## 6. Votes

No entrance, readiness or acceptance vote has taken place. The
[PHP-FIG workflow](https://www.php-fig.org/bylaws/psr-workflow/) assigns a
number after a successful entrance vote. Formal review later requires at
least four weeks and two independent viable trial implementations.

## 7. Relevant links

- [Experiment guide, pinned versions and reproduction commands](../docs/experiments.md)
- [Specification and PHP declarations](transaction-completion.md#3-php-declarations)
- [PHP-FIG proposal repository](https://github.com/php-fig/fig-standards/tree/master/proposed)
- [PSR-14 meta document](https://www.php-fig.org/psr/psr-14/meta/) and [PSR-18 meta document](https://www.php-fig.org/psr/psr-18/meta/)
