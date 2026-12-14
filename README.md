# When PHP says commit and PostgreSQL rolls back

A page moves from `/pages/draft` to `/pages/published`. The search index needs both URLs. The cache needs to forget the page and both slugs.

We saved the edit through Doctrine ORM and Eloquent. In both, we could make the index collector receive both URLs for a page that **never changed**. We could also make it miss a page that **did change**.

At handoff, the local collector read the page through a second connection. After each transaction, the test checked the page again. Nothing went to a search engine.

| What happened on PostgreSQL | What PHP saw | Page after the transaction | URLs collected |
| --- | --- | --- | --- |
| The handler caught a duplicate key and kept going | Commit returned normally | draft | Both |
| The handler isolated the duplicate in a savepoint | Commit returned normally | published | Both |
| The connection broke before the server received `COMMIT` | Commit threw | draft | None |
| The connection broke after the server committed | Commit threw | published | None |

**Write the edit and its pending actions together.** Store the request ID, page change, cache tags and URLs on the same connection in the same transaction. A worker reads committed actions from the outbox. If the client misses the reply, it can submit the same request ID again.

**Proposed PHP standard** · [Transaction Completion](proposed/transaction-completion.md) · [Rationale and alternatives](proposed/transaction-completion-meta.md) · [17 test cases](docs/completion-traces.md)

The independent PSR pre-draft asks what a host can safely tell a plugin about the edit. It has no assigned number and has not been submitted to PHP-FIG.

## Run the example

The small example needs PHP 8.4 with PDO SQLite. It creates a temporary file, opens two connections and removes the file afterward.

```sh
git clone https://github.com/Obscuretone/php-db-interop.git
cd php-db-interop
php demo.php
```

```text
Before commit         /pages/draft  revision 1  pending 0
After rollback        /pages/draft  revision 1  pending 0
After commit          /pages/published  revision 2  pending 2
After retry           /pages/published  revision 2  pending 2
cache/edit-42         page:1, slug:draft, slug:published
index/edit-42         /pages/draft, /pages/published
After delivery        /pages/published  revision 2  pending 0
```

[Run through the example](demo.php) · [Read the implementation](example/Publishing.php) · [See the three tables](example/schema.sql)

## Why the duplicate matters

A page edit and an optional insert share a transaction. The insert violates a unique constraint. Catching the PHP exception lets the handler continue. On PostgreSQL, the transaction is still aborted. The next statement fails with `25P02`. Ending that transaction with `COMMIT` produces a `ROLLBACK` command tag.

In the [native driver test](tests/command-tags.php), both tags came back with `PGSQL_COMMAND_OK`. In the [PDO test](tests/postgres-transaction.php), `commit()` returned `true` even when the edit disappeared. SQLite kept the earlier write after the same duplicate. An SQLite-only test can miss this.

When a specific duplicate is normal, say which one in SQL. The example [claims a request ID](example/Publishing.php) with this statement.

```sql
INSERT INTO edits (request_id, page_id, base_revision, new_slug)
VALUES (?, ?, ?, ?)
ON CONFLICT (request_id) DO NOTHING
```

If it inserts nothing, compare the stored page, revision and slug with the request. A match is a replay. Different input under the same key is an error. A collision on the page's unique slug still fails the edit.

If the operation spans several statements, put it inside a savepoint. Let the transaction owner roll back to it **before** catching the expected error. In DBAL 4, a nested `transactional()` does that. If the failure should cancel the whole edit, let it propagate.

[PostgreSQL savepoints](https://www.postgresql.org/docs/17/tutorial-transactions.html) · [DBAL nesting](https://www.doctrine-project.org/projects/doctrine-dbal/en/4.4/reference/transactions.html#transaction-nesting) · [PostgreSQL conflict targets](https://www.postgresql.org/docs/17/sql-insert.html) · [SQLite UPSERT](https://sqlite.org/lang_upsert.html)

## Making the edit safe to retry

1. The caller generates a request ID once and keeps it across retries. The application opens a transaction and claims the ID.
2. Read the original slug. Update the page only if its revision still matches. If another editor got there first, roll back the whole attempt, including the claim.
3. Insert one outbox row for cache invalidation and one for indexing. Capture the old URL while it is still available. Commit all three tables together.
4. A worker on a separate connection delivers each row and acknowledges it **after** the destination accepts it. If one fails, the other can still finish.

The library only needs an operation that appends a row. Here is the part that sits inside an application-owned transaction after the edit.

```php
use function Publishing\recordEffects;

recordEffects($pageId, $oldSlug, $newSlug,
    static function (string $destination, string $payload) use ($insert, $requestId): void {
        $insert('outbox', [
            'request_id' => $requestId,
            'destination' => $destination,
            'payload' => $payload,
        ]);
    }
);
```

The application binds `$insert` to the writer that made the edit. The [Doctrine and Eloquent examples](tests/hosted-publishing.php) do that through each framework's own connection. The outbox replaces the direct indexing hook on this path. Enabling both paths would send twice.

### What if the commit reply never arrives?

The [connection-loss test](tests/unknown.php) cuts a temporary PostgreSQL socket on either side of commit. PDO threw `HY000` in both runs. The test waits for the original session to end and checks the primary through another connection.

| Before replay | Same request ID submitted again | Final result |
| --- | --- | --- |
| No edit survived | Applies the edit | One edit, two pending actions |
| The edit survived | Recognizes the receipt | One edit, two pending actions |

Discard the failed connection. A missing row while the first commit is still in flight proves little. Let the unique request key arbitrate the replay on a fresh connection. Never retry a non-idempotent operation on the strength of an exception code alone.

The [concurrent retry test](tests/concurrent-retry.php) holds the first edit open. A second PHP process is already waiting on the first writer while a third connection still sees zero receipts. If the first writer commits, the retry finds the receipt. If it rolls back, the retry applies the edit. A second editor using a different key against the old revision gets a conflict.

### What the worker guarantees

Delivery can repeat. If a worker exits after a destination acts but before acknowledgment, the next poll will find the row again. The example uses stable event IDs such as `cache/edit-42` and `index/edit-42`. Make the action safe to repeat or have the receiver store the ID atomically with its own change.

This is a single-worker example. Cache invalidation is asynchronous, so stale reads are possible until delivery. Production use needs a retry and retention policy, tenant-scoped keys, and a claiming strategy for multiple workers. A post-commit callback can wake a worker sooner. Polling the table still works if that callback never runs.

## Two more ways a callback can go wrong

- **The wrong connection commits.** With two named connections sharing Illuminate's transaction manager, committing B released A's URLs. A then rolled back. In the [outbox control](tests/hosted-publishing.php), only A could make its pending actions visible.
- **The retry skips a cache tag.** A [standalone Drupal trait test](tests/drupal-tags.php) reused the checksum object after rollback. The next edit committed, but the old cache entry still passed validation. Resetting the object between attempts restored invalidation. The [test setup](docs/experiments.md) explains when this applies.

## Reproduce the failures

With Composer and PHP 8.4, run the SQLite suite. It includes real ORM saves, two connections, savepoint rollback, cache cleanup, checkout retries and Symfony Messenger redelivery.

```sh
composer install
composer test
```

For the PostgreSQL cases, install the PHP `pgsql` and `pdo_pgsql` extensions and PostgreSQL server binaries. Run as a regular user on macOS or Linux. The launcher starts its own disposable cluster on a private Unix socket with TCP disabled and removes it on exit.

```sh
/bin/sh tests/run-postgres-fixture.sh "$(pg_config --bindir)"
```

A passing check can reproduce a failure. For example, [the indexing test](tests/indexing.php) expects a URL batch for an edit that rolled back on PostgreSQL. [The outbox control](tests/hosted-publishing.php) expects zero deliveries for that same rollback. A dependency upgrade that changes the result should make us revisit the observation.

[Versions, individual commands and the Drupal cache check](docs/experiments.md)

## What would a database PSR cover?

The [Transaction Completion specification](proposed/transaction-completion.md) proposes one method. A host gives a plugin a handle for the exact work it observed. Giving it a raw connection would let it [commit behind the owner's back](early-commit.php).

```php
use Obscuretone\Transaction\Outcome;

$scope->onCompletion(static function (Outcome $result) use ($wake): void {
    if ($result === Outcome::Committed) {
        $wake();
    }
});
```

The [worker wake-up](example/WakeWorker.php) is optional. A cache adapter can use the same method to release its pending tags on `RolledBack` or mark them for revalidation on `Unknown`. If the host rolls back a savepoint and then loses the outer commit reply, the discarded work still gets `RolledBack`.

Run `php tests/run-completion.php` for the 13 SQLite cases. The PostgreSQL launcher above also tests the server's rollback tag and three interrupted commits. [All 17 cases](docs/completion-traces.md) matched with one experimental owner on PostgreSQL.

Does the interface save work? In the [consumer comparison](tests/consumer-comparison.php), a closure carrying the outcome did just as well. The [meta document](proposed/transaction-completion-meta.md) explains the alternatives and what independent implementations would need to demonstrate.
