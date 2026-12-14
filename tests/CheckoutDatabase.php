<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;

final class OutboxScope implements Outbox
{
    public function __construct(private ?Closure $insert)
    {
    }

    public function append(OrderPlaced $event): void
    {
        $insert = $this->insert ?? throw new ExpiredOutbox('The checkout transaction has ended.');
        $insert($event);
    }

    public function close(): void
    {
        $this->insert = null;
    }
}

final class ExpiredOutbox extends LogicException
{
}

final class CheckoutDatabase
{
    public function __construct(private PDO|Connection $connection)
    {
    }

    public function execute(string $sql, array $parameters = []): void
    {
        if ($this->connection instanceof Connection) {
            $this->connection->executeStatement($sql, $parameters);
        } else {
            $this->connection->prepare($sql)->execute($parameters);
        }
    }

    public function placeOrder(OrderPlaced $event): void
    {
        $this->execute(
            'INSERT INTO orders (id, total_cents) VALUES (?, ?)',
            [$event->orderId, $event->totalCents],
        );
    }

    public function checkout(string $mode, Closure $work): void
    {
        $this->transactional(function () use ($mode, $work): void {
            $scope = new OutboxScope(function (OrderPlaced $event): void {
                $this->execute(
                    'INSERT INTO outbox (event_id, order_id, event_type, payload) VALUES (?, ?, ?, ?)',
                    [
                        $event->eventId,
                        $event->orderId,
                        'order.placed',
                        json_encode([
                            'order_id' => $event->orderId,
                            'total_cents' => $event->totalCents,
                        ], JSON_THROW_ON_ERROR),
                    ],
                );
            });

            try {
                $work($mode === 'interface' ? $scope : $scope->append(...));
            } finally {
                $scope->close();
            }
        });
    }

    private function transactional(Closure $work): void
    {
        if ($this->connection instanceof Connection) {
            $this->connection->transactional($work);
            return;
        }

        // PDO SQLite uses explicit savepoints when the application already owns a transaction.
        $nested = $this->connection->inTransaction();
        if ($nested) {
            $this->execute('SAVEPOINT checkout');
        } else {
            $this->connection->beginTransaction();
        }

        try {
            $work();
            if ($nested) {
                $this->execute('RELEASE SAVEPOINT checkout');
            } else {
                $this->connection->commit();
            }
        } catch (Throwable $error) {
            if ($nested) {
                $this->execute('ROLLBACK TO SAVEPOINT checkout');
                $this->execute('RELEASE SAVEPOINT checkout');
            } elseif ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $error;
        }
    }
}
