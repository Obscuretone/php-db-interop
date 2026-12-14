# Transaction completion and delivery

[Database Access for PHP](../../README.md) · [Database test results](../database-tests.md)

These experiments ask when a library can act on a write. They are separate
from the [database access specification](../../proposed/database.md).
Its optional transaction manager runs work. The observer studied here
reports what happened to that work after the transaction ends.

| Question | Start here |
| --- | --- |
| How can an edit survive a lost reply without sending duplicate jobs? | [Page edit and transactional outbox](page-edit.md) |
| What can a host promise an observer? | [Experimental contract](transaction-completion.md) and [design rationale](transaction-completion-meta.md) |
| How do results differ by driver and framework? | [Reproduction guide](experiments.md) and [17 trace cases](completion-traces.md) |

## Two inserts, one rollback

An application saves two posts, rolls back the second insert to a savepoint, then commits. A plugin that only hears about the outer commit cannot tell which post to index.

The application passes the plugin a [transaction scope](../../src/TransactionCompletionInterface.php) for each insert.

```php
use Obscuretone\Transaction\Outcome;
use Obscuretone\Transaction\TransactionCompletionInterface;

function indexAfterCommit(
    TransactionCompletionInterface $scope,
    int $postId,
    Closure $index
): void {
    $scope->onCompletion(static function (Outcome $result) use ($postId, $index): void {
        if ($result === Outcome::Committed) {
            $index($postId);
        }
    });
}
```

Both callbacks run when the outer transaction ends. Post 1 gets `Committed` and post 2 gets `RolledBack`. If the commit reply is lost, post 1 gets `Unknown`. Post 2 still gets `RolledBack` because its rollback was confirmed.

## Quick start

From the repository root, run the [example](../../example/completion.php) with PHP 8.4 and PDO SQLite. It uses a temporary database and needs no Composer dependencies.

```sh
php example/completion.php
```

```text
Post 1    Committed
Post 2    RolledBack
Indexed   [1]
```

## Reliable delivery

A process can exit after commit and before the callback runs. If indexing must survive a crash, save the pending job in the same transaction as the post. A worker can poll for it. The callback can [wake the worker](../../example/WakeWorker.php) sooner.

Run `php demo.php` to see how the [transactional outbox](page-edit.md) handles a lost commit reply without duplicating jobs.

## Tests

Run `php tests/run-completion.php` for the 13 SQLite cases. The [PostgreSQL suite](experiments.md#test-the-evidence-for-commit) adds four cases that exercise lost connections and server rollback responses.

For the [framework tests](experiments.md), including the [comparison with a plain closure](experiments.md#what-an-interface-would-have-to-earn), run `composer install` followed by `composer test`.
