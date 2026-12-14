<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ConnectionRegistry;

final readonly class FixtureRegistry implements ConnectionRegistry
{
    /** @param array<string, Connection> $connections */
    public function __construct(private array $connections)
    {
    }

    public function getDefaultConnectionName(): string
    {
        return 'inventory';
    }

    public function getConnection(?string $name = null): Connection
    {
        $name ??= $this->getDefaultConnectionName();
        return $this->connections[$name] ?? throw new InvalidArgumentException("Unknown connection $name.");
    }

    public function getConnections(): array
    {
        return $this->connections;
    }

    public function getConnectionNames(): array
    {
        return array_combine(array_keys($this->connections), array_keys($this->connections));
    }
}
