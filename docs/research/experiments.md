# Transaction and delivery experiments

[Research overview](README.md) · [Database tests](../database-tests.md) · [Page edit and outbox](page-edit.md) · [Completion proposal](transaction-completion.md) · [Callback comparison cases](completion-traces.md)

## What ran

The reference run used PHP 8.4.1, SQLite 3.53.2 and PostgreSQL 17.9. [composer.lock](../../composer.lock) pins the packages. Keep development dependencies installed for the framework tests. The earlier transaction and delivery fixtures account for 178 default checks, 73 checks in the PostgreSQL launcher and six in the optional Drupal trait fixture. The launcher also runs SQLite controls. The [database suite](../database-tests.md) and [completion traces](completion-traces.md) are counted separately.

| Component | Version and source |
| --- | --- |
| Doctrine | [DBAL 4.4.5](https://github.com/doctrine/dbal/blob/4.4.5/src/Connection.php#L955-L994) and [ORM 3.8.0](https://github.com/doctrine/orm/tree/3.8.0) |
| Illuminate | [Database 13.46.0](https://github.com/laravel/framework/blob/v13.46.0/src/Illuminate/Database/DatabaseTransactionsManager.php#L214-L245) |
| IndexNowKit | [Core 0.13.1](https://github.com/indexnowkit/php-core/blob/58fc9fe44d503d982f188793ee2b2a41f51e64ca/src/Transaction/TransactionStaging.php), [Doctrine 0.9.0](https://github.com/indexnowkit/php-doctrine/blob/c3eb9e7df437aa2af6857d26bd3c83b8f8ad06fa/src/IndexNowListener.php#L171-L194), [Laravel 0.15.0](https://github.com/indexnowkit/php-laravel/blob/a4de881d94f8dd750ee10b18e7742886ff00c9f8/src/Eloquent/IndexNowObserver.php#L169-L195) |
| Other framework cases | [CakePHP Database 5.4.5](https://github.com/cakephp/database/blob/5.4.5/Connection.php), [Symfony Messenger 8.2.1](https://github.com/symfony/messenger/tree/v8.2.1), [Doctrine Messenger 8.2.0](https://github.com/symfony/doctrine-messenger/tree/v8.2.0) |

These are observations from the pinned configurations. They do not describe every version or an upstream project's position.

## Follow a page rename

Run these from the repository root after `composer install`.

| Command | What to watch |
| --- | --- |
| `php tests/indexing.php` | The actual IndexNowKit integrations receive a Doctrine flush or an Eloquent updated event. A local router generates the URLs. At handoff, a second session reads the page. |
| `php tests/hosted-publishing.php` | Repeat the ORM saves with direct notification disabled. Write the two pending actions through the ORM's own connection and poll them independently. |
| `php tests/publishing.php` | Check request replay, conflicting input, a stale edit, a duplicate slug, savepoints and a destination that acts but fails to acknowledge. |
| `php tests/consumer-comparison.php` | Run four callback variants against eight cases on two hosts. Inspect the pending tag and revalidation counts. |
| `php tests/proposal.php` | Check that the three PHP blocks in the specification match the executable files. Run the worker wake-up, a deferred constraint failure and a rollback where both the observer and the error reporter throw. |
| `php tests/run-completion.php` | Compare observed SQLite events with the proposed completion rules. The PostgreSQL launcher also runs all four database-specific cases. |

[The ORM wiring](../../tests/OrmWriters.php) uses an entity manager with an actual [DBAL middleware](https://github.com/indexnowkit/php-doctrine/blob/c3eb9e7df437aa2af6857d26bd3c83b8f8ad06fa/src/Middleware/IndexNowConnection.php) and an Eloquent model with its event dispatcher. Only the URL generation and final collection are local test collaborators. Neither calls a search service. The durable path records a fixed edit for comparison. The full request and revision checks live in [the PDO example](../../example/Publishing.php).

### When connection B publishes connection A's change

1. Begin a transaction on A. Begin another on B using the same Illuminate transaction manager.
2. Save a page on A. Its Eloquent observer registers through A's `afterCommit()`.
3. Commit B, then roll back A. The collector has already received the URLs. The reader still sees the original slug.

The pinned manager [adds a callback to the last applicable transaction](https://github.com/laravel/framework/blob/v13.46.0/src/Illuminate/Database/DatabaseTransactionsManager.php#L214-L245). In a separate control, each connection has a manager and the collector remains empty. With no manager, the pinned IndexNowKit observer falls back to immediate handoff. These controls explain the timing. Replacing transaction managers in an existing Laravel application could affect other listeners. The outbox control works with the shared manager intact.

### A rollback can leave the next cache invalidation suppressed

This optional check uses the unchanged [Drupal checksum trait](https://github.com/drupal/drupal/blob/8c95ef9764b82ed3d8a22d73d26aef168c8972b1/core/lib/Drupal/Core/Cache/CacheTagsChecksumTrait.php#L43-L107). It takes a local file and verifies the pinned SHA-256 before loading it. The trait is outside this repository.

```sh
trait_file=$(mktemp)
curl --fail --silent --show-error --location \
  https://raw.githubusercontent.com/drupal/drupal/8c95ef9764b82ed3d8a22d73d26aef168c8972b1/core/lib/Drupal/Core/Cache/CacheTagsChecksumTrait.php \
  --output "$trait_file"
php tests/drupal-tags.php "$trait_file"
rm -f -- "$trait_file"
```

[The fixture](../../tests/drupal-tags.php) supplies the root transaction callback, tag merge helper, constant and SQLite count storage. It uses the real trait's invalidation, checksum and validation methods. It does not bootstrap Drupal. The actual [Drupal transaction manager](https://github.com/drupal/drupal/blob/8c95ef9764b82ed3d8a22d73d26aef168c8972b1/core/lib/Drupal/Core/Database/Transaction/TransactionManagerBase.php#L656-L667) controls when callbacks run in a site.

Start with an entry tagged `page:1`. Invalidate it during an edit that rolls back. Retry the same tag on the same checksum object, without recalculating the checksum in between.

| Control | Final page | Invalidation count | Old checksum accepted by a fresh reader |
| --- | --- | ---: | --- |
| Ordinary commit | published | 1 | No |
| Rollback, then retry on the same object | published | 0 | Yes |
| Reset the object after rollback, then retry | published | 1 | No |
| Recalculate after rollback, then retry | published | 1 | No |
| Synthetic registration failure, then retry | published | 0 | Yes |
| Discard a savepoint, then commit the root | draft | 1 | No |

The trait empties delayed tags at root completion. The per-request set of already invalidated tags can still contain `page:1`. The retry then skips it. In the two successful controls we clear that state after the failed attempt has ended. This matters when the same object spans attempts. A request that constructs a fresh object has a different lifetime.

## Test the evidence for commit

```sh
/bin/sh tests/run-postgres-fixture.sh /path/to/postgresql/bin
```

Use the directory containing both `initdb` and `pg_ctl`. PHP CLI needs `pdo_pgsql`, `pgsql`, `pdo_sqlite`, Unix sockets and `proc_open`. The launcher requires a non-root user, writable temporary storage and shared memory. It creates a private disposable cluster, disables TCP and cleans up on exit. It does not use an application DSN. It also runs the page and indexing tests on PostgreSQL.

- [Native command tags](../../tests/command-tags.php) compare three server replies. The command status is identical. The tags read `COMMIT`, `ROLLBACK`, `COMMIT`. See [pg_result_status](https://www.php.net/manual/en/function.pg-result-status.php) and [PostgreSQL's COMMIT handling](https://github.com/postgres/postgres/blob/REL_17_9/src/backend/tcop/utility.c#L595-L614).
- [Interrupted replies](../../tests/unknown.php) use a [single-use local link](../../tests/commit-link.php). The test arms it only after all work statements have returned. One case closes the sockets before forwarding the next command. Another forwards it and discards the server's response. Neither sends an expected outcome to the driver. The reader waits for the original backend to exit. The URL collectors received no batch in either case. A durable request survived in the committed case.
- [Messenger acknowledgment](../../tests/postgres-transaction.php) dispatches a real envelope, then acknowledges it when dispatch returns. A caught duplicate **in the application handler** can leave the queue row acknowledged and both the order and inbox receipt absent on PostgreSQL. A savepoint around that statement preserves both. The inbox already isolates its own duplicate check.
- The same script checks PostgreSQL [NOTIFY](https://www.postgresql.org/docs/17/sql-notify.html). Delivery waits for commit. A late listener cannot replay an earlier notification.
- [Concurrent retry](../../tests/concurrent-retry.php) starts another PHP process while the original writer holds a transaction open. It checks [pg_blocking_pids()](https://www.postgresql.org/docs/17/functions-info.html) to establish overlap. Under [PostgreSQL Read Committed](https://www.postgresql.org/docs/17/transaction-iso.html), a replay waits for the request key. A different payload under that key fails when the winner commits. Two different keys racing on one page still need the conditional revision update. Other isolation levels can require a fresh transaction after serialization failure.

## What an interface would have to earn

[The comparison](../../tests/consumer-comparison.php) uses a real SQLite transaction on each host. It supplies a scope result to isolate the API decision. Unknown outcomes in this particular test are inputs. The wire failure above is an independent test.

| Interface offered to the consumer | Rollback | Uncertain completion | Cost that remains |
| --- | --- | --- | --- |
| Commit only | Pending tags remain | No revalidation flag | A second cleanup path |
| Commit plus owner cleanup | Pending tags cleared | No revalidation flag | Owner needs access to the cache batch |
| Registration closure with outcome | Pending tags cleared | Tags marked for revalidation | Owner determines scope and outcome |
| Named interface with the same outcome | Pending tags cleared | Tags marked for revalidation | Same work, plus the interface type |

The closure and named interface use the same callback queue. That is intentional. The named type removed zero connection lookups, savepoint decisions or failure branches in this comparison. Both can move timing decisions out of each library **if** the owner can supply them. Neither removes them from the system. The comparison also covers a rejected registration, a throwing collector, a discarded child, a released child whose parent aborts, and a retry on the same consumer.

[Lenient Transaction](https://github.com/interop-phpobjects/lenient-transaction/blob/80bc69b8cd69f9f80591e382456a14beea1a1523/src/Synchronization.php) already offers completion with a status. [Kumwe](https://github.com/kumwe/transaction/blob/56c8eb14a70bd3f1ed7eaeae7196a07d6627bf03/src/Contract/TransactionManager.php) exposes a transaction manager with joined nesting and separate commit and rollback hooks. These are source comparisons. We have not tested those implementations. No interoperability package is required by the example.

The [17 trace cases](completion-traces.md) test the [proposed contract](transaction-completion.md) separately. A single experimental owner matched 13 on SQLite and all 17 on PostgreSQL. These matches are in addition to the counts above. The ORM comparison supplies its outcomes. The experimental owner determines them from the database. Neither ORM claims conformance here.

## Earlier regressions

| File | Observation |
| --- | --- |
| [Early commit](../../early-commit.php) | A limited writer accepting arbitrary SQL can still commit the caller's transaction. |
| [Checkout](../../tests/checkout.php) | PDO and DBAL must keep the order and its event on the same write session. SQLite may keep a failed deferred commit open. |
| [Framework callbacks](../../tests/commit-hooks.php) | The CakePHP fixture retains a discarded child's callback. A throwing hook can prevent later hooks from running. |
| [Host-owned registration](../../tests/owned-transaction.php) | An owner can expire a savepoint handle, isolate two connections and keep callback failures separate. |
| [Process exit and replay](../../tests/delivery-retry.php) | A receiver needs the original event identity and a receipt stored with the effect. A fresh delivery ID defeats deduplication. |
| [Messenger inbox](../../tests/symfony-inbox.php) | A receipt on one connection cannot cover a handler writing on another. See [Symfony's inbox documentation](https://symfony.com/doc/current/messenger.html#skipping-redelivered-messages-with-a-transactional-inbox). |
