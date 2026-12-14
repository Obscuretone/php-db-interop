# Transaction Completion

**Independent PSR pre-draft.** This proposal has no assigned number. It has
not been submitted to or approved by PHP-FIG.

[Database proposal](database.md) · [Meta document](transaction-completion-meta.md) · [PHP declarations](../src) · [Test cases](../docs/completion-traces.md)

This optional companion can be implemented separately from the database access interfaces.

A library can register an observer for the outcome of work in one database
transaction. The application keeps control of the transaction. A library can
learn that its work rolled back even when the enclosing transaction committed.

## 1. Goal

Let a host tell a library when to release temporary state, when it can act on
a confirmed commit and when it needs to reconcile an uncertain result. The
same library code should work with different transaction owners.

This specification covers in-process notification. It defines no connection
provider, query API, transaction runner, exception hierarchy or durable queue.
It makes no guarantee about external delivery, replication or work on another
session.

Sections 2 through 8 are normative. Uppercase MUST, MUST NOT, SHOULD, SHOULD
NOT and MAY have their BCP 14 meanings under [RFC 2119](https://www.rfc-editor.org/rfc/rfc2119)
and [RFC 8174](https://www.rfc-editor.org/rfc/rfc8174). Section 9 is illustrative.

## 2. Definitions

- The **owner** is the host component responsible for opening, tracking and
  ending the outermost transaction on one database write session.
- An **attempt** is one execution of that transaction, from successful begin
  until the owner ends it or abandons the session. A retry is a new attempt.
- A **task** is the execution context the owner authorizes to use the attempt.
  A host with concurrent requests, jobs, coroutines or fibers distinguishes
  them even when they run on the same thread.
- A **scope** is the root attempt or one generation of a nested savepoint.
  A **handle** is the registration object for that scope.
- An **observer** is a closure accepted by the handle. Its **outcome** describes
  the fate of work in the scope where it registered. It says nothing about
  whether a particular statement affected a row or a later write replaced it.

## 3. PHP declarations

The following types define the contract for this pre-draft. The namespace
belongs to this experiment. No package in the `psr` vendor namespace is required.

[Outcome.php](../src/Outcome.php)

```php
<?php

declare(strict_types=1);

namespace Obscuretone\Transaction;

enum Outcome
{
    case Committed;
    case RolledBack;
    case Unknown;
}
```

[TransactionCompletionInterface.php](../src/TransactionCompletionInterface.php)

```php
<?php

declare(strict_types=1);

namespace Obscuretone\Transaction;

interface TransactionCompletionInterface
{
    /**
     * Register once for the outcome of the work in this scope.
     *
     * @param \Closure(Outcome): void $observer
     * @throws \Throwable If the registration is rejected.
     */
    public function onCompletion(\Closure $observer): void;
}
```

A consumer MUST supply a closure that accepts one `Outcome`. The owner MUST
ignore its return value. A consumer MUST NOT rely on methods outside this
interface to determine the result or control the transaction.

## 4. Registration

1. The owner MUST bind the handle to one owner, write session, attempt, task
   and scope generation. It MUST provide the handle for the work in question.
   It MUST NOT select a session by whichever transaction began most recently.
2. Only the active, innermost scope on that session accepts registrations.
   The owner MUST reject use from a different task and use of a suspended,
   closing, released, discarded or expired handle. It MUST NOT silently attach
   a handle to a retry, a reconnected session or a new tenant.
3. `onCompletion()` MUST return normally to accept exactly one registration
   or throw to reject it. A rejected call MUST leave no registration behind.
   The owner MUST NOT invoke the observer during registration. Registering
   the same closure twice creates two registrations.
4. Outside an owned attempt the host MUST withhold the handle or reject
   registration. It MUST NOT invoke the observer as a fallback. A consumer
   MUST NOT treat rejection as evidence of commit. It is responsible for
   releasing any state allocated before a rejected call.

## 5. Nesting

A host MAY support only root transactions. Where a nested call joins a scope
without an independent rollback boundary, it shares that scope and outcome.
The host MUST distinguish joining from entering a savepoint. It MUST decline
an independent scope it cannot track.

For hosts that support savepoints, the following rules apply.

| Operation | Required behavior |
| --- | --- |
| Enter | The owner MUST suspend the parent handle and issue a fresh child handle. |
| Release | It MUST expire the child handle and resume the parent. Unresolved child registrations follow the parent, retaining their original order. Release alone MUST NOT trigger delivery. |
| Confirm rollback to a savepoint | It MUST mark registrations from the discarded generation and all its descendants `RolledBack`, including released descendants. Their handles MUST expire. Delivery waits for the root. |
| Continue at the same SQL savepoint | It MUST issue a fresh generation. Reusing a name or depth MUST NOT revive an old handle. If the savepoint is removed, the parent resumes instead. |
| Lose track of a boundary | It MUST stop accepting registrations and further application work on that attempt, seek a verified abort where safe, and resolve remaining work under section 6. |

A confirmed discard is final. It MUST survive a later loss of the root's
commit reply.

## 6. Determining the outcome

For each registration without a confirmed discard, the owner MUST use the
strongest evidence it has for the same attempt at the end of the transaction.

| Outcome | Evidence required |
| --- | --- |
| `Committed` | The owner has positive confirmation of commit under the database's configured guarantees and the scope survived every enclosing boundary. |
| `RolledBack` | The owner has confirmed that the scope was discarded or that the enclosing transaction aborted. This includes a server reply identifying rollback in response to a commit request. |
| `Unknown` | The owner cannot establish either result. This includes an ambiguous loss of the commit response. |

An ORM flush, a normal framework return, a zero nesting count, an idle
session, or an exception code alone MUST NOT be used as proof. A rejected
commit can leave a transaction active. The owner MUST settle it or abandon
the session before delivery. A session with uncertain state MUST NOT be
returned for reuse.

A commit request that ends in confirmed rollback MUST surface failure to the
caller. If the root outcome is uncertain, the host MUST signal uncertainty
to the caller through a documented failure path, even with no observers.
It MUST NOT acknowledge success or automatically replay the work on that
evidence. The caller MAY reconcile using an independent application protocol.

The host retains its own error types. It MUST preserve an application or
driver failure as the primary error or as a cause available to the caller.
A known rollback alone does not establish that replay is safe.

## 7. Delivery

1. Before invoking any observer, the owner MUST close registration, expire
   every handle, detach the attempt from the active context and freeze all
   outcomes. It MUST NOT carry observers into another attempt.
2. While execution continues, it MUST invoke each accepted registration
   exactly once with its outcome, in registration order across the attempt.
   It MUST finish delivery before returning control to the caller, propagating
   failure or beginning a retry. An asynchronous host MUST wait for this phase.
3. A synchronous nested operation started by an observer MAY use a new,
   independent attempt. Its delivery MUST NOT change the original outcomes
   or order. There is no ordering guarantee between independent attempts.
4. The owner MUST isolate each observer's `Throwable`, report it separately
   and continue to the next observer. A failure in reporting MUST also be
   isolated. The host MUST NOT let either failure change the transaction
   result, mask the original error or trigger a transaction retry.

A process can die after commit and before any callback runs. Consumers that
need eventual delivery MUST arrange durability separately.

## 8. Conformance

A host claiming support MUST implement sections 3–7 for every configuration
it advertises. It MUST document its session and task boundaries, supported
nesting operations, evidence for commit and rollback, uncertainty signal,
session disposal and observer error reporting. It MUST establish both
ordinary commit and ordinary rollback. Reporting `Unknown` unconditionally
does not satisfy this contract.

A host MUST decline unsupported configurations before accepting observers
when it knows in advance that it cannot track the promised boundaries.
Unexpected loss of evidence after acceptance is governed by sections 5–7.
The [comparison cases](../docs/completion-traces.md) illustrate these
requirements. They are neither exhaustive nor a certification process.

## 9. Example (informative)

An editor saves a page. A plugin wants to [wake a worker](../example/WakeWorker.php)
after an outbox row becomes visible. The worker also polls, so missing a
wake-up is harmless.

```php
<?php

declare(strict_types=1);

namespace Publishing;

use Closure;
use Obscuretone\Transaction\Outcome;
use Obscuretone\Transaction\TransactionCompletionInterface;

function wakeAfterCommit(TransactionCompletionInterface $scope, Closure $wake): void
{
    $scope->onCompletion(static function (Outcome $result) use ($wake): void {
        if ($result === Outcome::Committed) {
            $wake();
        }
    });
}
```

Suppose A registers at the root, B in a discarded child, C in a released
sibling and D back at the root. No observer runs at either child boundary.

| What the owner learns | A | B | C | D |
| --- | --- | --- | --- | --- |
| Root commit confirmed | Committed | RolledBack | Committed | Committed |
| Root rollback confirmed | RolledBack | RolledBack | RolledBack | RolledBack |
| Root commit reply lost | Unknown | RolledBack | Unknown | Unknown |

The [page editor](../demo.php) stores both pending actions inside the
transaction. The [meta document](transaction-completion-meta.md) explains
why the observer alone cannot guarantee delivery.
