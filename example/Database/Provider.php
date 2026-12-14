<?php

declare(strict_types=1);

namespace DatabaseExample;

use Closure;
use Doctrine\DBAL\Connection as Dbal;
use LogicException;
use Obscuretone\Database\ConnectionProviderInterface;
use PDO;
use PgSql\Connection as Pg;
use Throwable;
use WeakMap;

final readonly class Provider implements ConnectionProviderInterface
{
    /**
     * The host supplies a dedicated or already managed writer for one callback.
     * @param Closure(): (PDO|Dbal|Pg) $open
     * @param null|Closure(PDO|Dbal|Pg, ?Throwable): void $release
     */
    public function __construct(private Closure $open, private ?Closure $release = null)
    {
    }

    public function withConnection(Closure $work): mixed
    {
        // Reject a second wrapper around a handle still in use by another
        // callback. Pools must also prevent aliases to the same physical session.
        static $leased;
        $leased ??= new WeakMap();
        $driver = ($this->open)();
        if (isset($leased[$driver])) {
            throw new LogicException('This driver already has an active lease.');
        }
        $leased[$driver] = true;
        $session = $failure = null;
        try {
            $session = new Connection($driver);
            $value = $work($session);
        } catch (Throwable $error) {
            $failure = $error;
        }
        try {
            $session?->end();
        } catch (Throwable $error) {
            $failure ??= $error;
        }
        if ($this->release !== null) {
            try {
                ($this->release)($driver, $failure);
            } catch (Throwable $error) {
                $failure ??= $error;
            }
        }
        unset($leased[$driver]);
        if ($failure !== null) {
            throw $failure;
        }
        return $value;
    }
}
