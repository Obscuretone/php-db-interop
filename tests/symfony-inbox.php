<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Illuminate\Container\Container;
use Psr\Log\AbstractLogger;
use Symfony\Bridge\Doctrine\Messenger\DoctrineDbalTransactionMiddleware;
use Symfony\Component\Messenger\Bridge\Doctrine\Inbox\DoctrineInbox;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransportFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\LogicException as MessengerLogicException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\FlowContextMiddleware;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\InboxMiddleware;
use Symfony\Component\Messenger\Stamp\MessageIdStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/DoctrineFixtureRegistry.php';

final readonly class ReserveInventory
{
    public function __construct(public string $orderId, public int $units)
    {
    }
}

final class ReservationRejected extends RuntimeException
{
}

final class FixtureLogger extends AbstractLogger
{
    public int $warnings = 0;

    public function log($level, string|Stringable $message, array $context = []): void
    {
        if ($level === 'warning') {
            $this->warnings++;
        }
    }
}

final class InboxFixture
{
    public readonly DoctrineTransport $transport;
    public readonly FixtureLogger $logger;
    private readonly FixtureRegistry $registry;
    private readonly DoctrineInbox $inbox;
    public bool $rejectReservation = false;

    public function __construct(
        public readonly Connection $inventory,
        public readonly Connection $separate,
        public readonly Connection $observer,
        private readonly Connection $separateObserver,
        bool $prune = false,
    ) {
        $this->registry = new FixtureRegistry([
            'inventory' => $inventory,
            'separate' => $separate,
            'another-session' => $observer,
        ]);
        foreach ([$inventory, $separate] as $db) {
            $db->executeStatement('CREATE TABLE stock (reserved INTEGER NOT NULL)');
            $db->executeStatement('INSERT INTO stock VALUES (0)');
        }
        $this->inbox = new DoctrineInbox($inventory, retention: 60, gcProbability: $prune ? 1.0 : 0.0);
        $this->inbox->setup();
        $this->transport = (new DoctrineTransportFactory($this->registry))->createTransport(
            'doctrine://inventory',
            ['auto_setup' => false, 'redeliver_timeout' => 30],
            new PhpSerializer(),
        );
        $this->transport->setup();
        $this->logger = new FixtureLogger();
    }

    public function bus(
        string $transactionConnection = 'inventory',
        string $handlerConnection = 'inventory',
        bool $generateMessageIds = true,
    ): MessageBus {
        $locator = new Container();
        $locator->instance('orders', $this->inbox);
        $handler = $this->registry->getConnection($handlerConnection);
        $sequence = 0;

        return new MessageBus([
            new FlowContextMiddleware($generateMessageIds, static function () use (&$sequence): string {
                return 'generated-' . ++$sequence;
            }),
            new DoctrineDbalTransactionMiddleware($this->registry, $transactionConnection),
            new InboxMiddleware($locator, logger: $this->logger),
            new HandleMessageMiddleware(new HandlersLocator([
                ReserveInventory::class => [function (ReserveInventory $message) use ($handler): void {
                    $handler->executeStatement('UPDATE stock SET reserved = reserved + ?', [$message->units]);
                    if ($this->rejectReservation) {
                        throw new ReservationRejected('Stock reservation failed after the update.');
                    }
                }],
            ])),
        ]);
    }

    public function send(?string $messageId = 'order-1042:reserve'): void
    {
        $stamps = $messageId === null ? [] : [new MessageIdStamp($messageId)];
        $this->transport->send(new Envelope(new ReserveInventory('order-1042', 3), $stamps));
    }

    public function receive(MessageBus $bus, bool $acknowledge = true): Envelope
    {
        $deliveries = iterator_to_array($this->transport->get(), preserve_keys: false);
        same(1, count($deliveries));
        $delivery = $deliveries[0];
        $result = $bus->dispatch($delivery->with(new ReceivedStamp('orders')));
        if ($acknowledge) {
            $this->transport->ack($delivery);
        }
        return $result;
    }

    public function expireDelivery(): void
    {
        // Move the lease into the past without a wall-clock wait or live worker.
        $updated = $this->inventory->executeStatement(
            "UPDATE messenger_messages SET delivered_at = '2000-01-01 00:00:00' WHERE delivered_at IS NOT NULL",
        );
        same(1, $updated);
    }

    /** @return array{int, int, int, int} Inbox stock, separate stock, receipts, and outstanding deliveries. */
    public function state(): array
    {
        return [
            (int) $this->observer->fetchOne('SELECT reserved FROM stock'),
            (int) $this->separateObserver->fetchOne('SELECT reserved FROM stock'),
            (int) $this->observer->fetchOne('SELECT COUNT(*) FROM messenger_inbox'),
            (int) $this->observer->fetchOne('SELECT COUNT(*) FROM messenger_messages'),
        ];
    }
}

function same(mixed $expected, mixed $actual): void
{
    if ($actual !== $expected) {
        throw new RuntimeException(sprintf('Expected %s, received %s.', json_encode($expected), json_encode($actual)));
    }
}

function failsWith(string $type, Closure $operation): Throwable
{
    try {
        $operation();
    } catch (Throwable $error) {
        if ($error instanceof $type) {
            return $error;
        }
        throw $error;
    }
    throw new RuntimeException("Expected $type.");
}

function scenario(string $name, Closure $work, bool $prune = false): void
{
    $files = [];
    $connections = [];
    try {
        // Separate databases let the miswired handler autocommit independently.
        for ($i = 0; $i < 2; $i++) {
            $file = tempnam(sys_get_temp_dir(), 'phpdb-inbox-');
            if ($file === false) {
                throw new RuntimeException('Could not allocate an inbox fixture database.');
            }
            $files[] = $file;
            $connections[] = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]);
        }
        // Open separate database sessions to observe what actually committed.
        foreach ($files as $file) {
            $connections[] = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $file]);
        }
        [$inventory, $separate, $observer, $separateObserver] = $connections;
        $work(new InboxFixture($inventory, $separate, $observer, $separateObserver, $prune));
    } finally {
        foreach ($connections as $connection) {
            $connection->close();
        }
        foreach ($files as $file) {
            unlink($file);
        }
    }
    printf("PASS  Symfony Inbox  %s\n", $name);
}

scenario('redelivery after commit skips the handler and acknowledges the queue row', static function (InboxFixture $fixture): void {
    $bus = $fixture->bus();
    $fixture->send();
    $first = $fixture->receive($bus, acknowledge: false);
    same([3, 0, 1, 1], $fixture->state());
    $fixture->expireDelivery();
    $retry = $fixture->receive($bus);
    same('order-1042:reserve', $first->last(MessageIdStamp::class)?->getId());
    same('order-1042:reserve', $retry->last(MessageIdStamp::class)?->getId());
    same([3, 0, 1, 0], $fixture->state());
});

scenario('a handler failure rolls stock and receipt back together', static function (InboxFixture $fixture): void {
    $bus = $fixture->bus();
    $fixture->send();
    $fixture->rejectReservation = true;
    $failure = failsWith(HandlerFailedException::class, static fn () => $fixture->receive($bus));
    same(ReservationRejected::class, get_class($failure->getPrevious()));
    same([0, 0, 0, 1], $fixture->state());
    $fixture->rejectReservation = false;
    $fixture->expireDelivery();
    $fixture->receive($bus);
    same([3, 0, 1, 0], $fixture->state());
});

scenario('transaction middleware on the wrong connection rejects dispatch', static function (InboxFixture $fixture): void {
    $bus = $fixture->bus(transactionConnection: 'separate');
    $fixture->send();
    $failure = failsWith(MessengerLogicException::class, static fn () => $fixture->receive($bus));
    same(true, str_contains($failure->getMessage(), 'outside of a database transaction'));
    same([0, 0, 0, 1], $fixture->state());
    same(false, $fixture->separate->isTransactionActive());
});

scenario('two sessions to the same database do not share the inbox transaction', static function (InboxFixture $fixture): void {
    $bus = $fixture->bus(transactionConnection: 'another-session');
    $fixture->send();
    $failure = failsWith(MessengerLogicException::class, static fn () => $fixture->receive($bus));
    same(true, str_contains($failure->getMessage(), 'outside of a database transaction'));
    same([0, 0, 0, 1], $fixture->state());
    same(false, $fixture->observer->isTransactionActive());
});

scenario('a handler writing on a different connection can bypass inbox atomicity', static function (InboxFixture $fixture): void {
    $bus = $fixture->bus(handlerConnection: 'separate');
    $fixture->send();
    $fixture->rejectReservation = true;
    failsWith(HandlerFailedException::class, static fn () => $fixture->receive($bus));
    same([0, 3, 0, 1], $fixture->state());
    $fixture->rejectReservation = false;
    $fixture->expireDelivery();
    $fixture->receive($bus);
    same([0, 6, 1, 0], $fixture->state());
});

scenario('a missing identity passes through the inbox and logs a warning', static function (InboxFixture $fixture): void {
    $bus = $fixture->bus(generateMessageIds: false);
    $fixture->send(messageId: null);
    $fixture->receive($bus, acknowledge: false);
    $fixture->expireDelivery();
    $fixture->receive($bus);
    same([6, 0, 0, 0], $fixture->state());
    same(2, $fixture->logger->warnings);
});

scenario('generating identity on receive gives an unstamped redelivery a new ID', static function (InboxFixture $fixture): void {
    $bus = $fixture->bus(generateMessageIds: true);
    $fixture->send(messageId: null);
    $first = $fixture->receive($bus, acknowledge: false);
    $fixture->expireDelivery();
    $retry = $fixture->receive($bus);
    same('generated-1', $first->last(MessageIdStamp::class)?->getId());
    same('generated-2', $retry->last(MessageIdStamp::class)?->getId());
    same([6, 0, 2, 0], $fixture->state());
    same(0, $fixture->logger->warnings);
});

scenario('different message IDs can represent the same business order', static function (InboxFixture $fixture): void {
    $bus = $fixture->bus();
    $fixture->send(messageId: 'publication-a');
    $fixture->receive($bus);
    $fixture->send(messageId: 'publication-b');
    $fixture->receive($bus);
    same([6, 0, 2, 0], $fixture->state());
});

scenario('the original message runs again after expired receipt cleanup', static function (InboxFixture $fixture): void {
    $bus = $fixture->bus();
    $fixture->send();
    $fixture->receive($bus);
    $fixture->inventory->executeStatement("UPDATE messenger_inbox SET handled_at = '2000-01-01 00:00:00'");
    // Recording a fresh message triggers pruning in this deterministic fixture.
    $fixture->send(messageId: 'trigger-pruning');
    $fixture->receive($bus);
    same([6, 0, 1, 0], $fixture->state());
    $fixture->send();
    $fixture->receive($bus);
    same([9, 0, 2, 0], $fixture->state());
}, prune: true);
