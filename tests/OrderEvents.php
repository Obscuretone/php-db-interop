<?php

declare(strict_types=1);

interface Outbox
{
    public function append(OrderPlaced $event): void;
}

final readonly class OrderPlaced
{
    public function __construct(
        public string $eventId,
        public string $orderId,
        public int $totalCents,
    ) {
    }
}

function publishOrderPlaced(Outbox|Closure $outbox, OrderPlaced $event): void
{
    if ($outbox instanceof Outbox) {
        $outbox->append($event);
    } else {
        $outbox($event);
    }
}
