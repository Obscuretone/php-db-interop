<?php

declare(strict_types=1);

use Lab\CompletionTrial;
use Lab\Store;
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

require __DIR__ . '/../src/Outcome.php';
require __DIR__ . '/../src/TransactionCompletionInterface.php';
require __DIR__ . '/../tests/Store.php';
require __DIR__ . '/../tests/CompletionTrial.php';

// The host owns the transaction. Use a separate reader to check what survived.
Store::run(null, static function (Store $store): void {
    $reader = $store->connect();
    $reader->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY)');
    $indexed = [];
    $index = static function (int $id) use (&$indexed): void {
        $indexed[] = $id;
    };

    $errors = [];
    $tx = new CompletionTrial($store, static function (Throwable $error) use (&$errors): void {
        $errors[] = $error;
    });
    $insert = static function (int $id) use ($tx, $index): void {
        $tx->insert($id);
        $scope = $tx->scope();
        $scope->onCompletion(static function (Outcome $result) use ($id): void {
            printf("Post %d    %s\n", $id, $result->name);
        });
        indexAfterCommit($scope, $id, $index);
    };

    $insert(1);
    $tx->savepoint();
    $insert(2);
    $tx->rollbackTo();
    $tx->release();
    $tx->commit();

    if ($errors) {
        throw $errors[0];
    }
    $saved = $reader->query('SELECT id FROM posts ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    if ($indexed !== $saved || $saved !== [1]) {
        throw new RuntimeException('Expected only post 1 to be saved and indexed.');
    }
    echo 'Indexed   ', json_encode($indexed, JSON_THROW_ON_ERROR), PHP_EOL;
});
