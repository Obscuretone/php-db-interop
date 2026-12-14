<?php

declare(strict_types=1);

namespace Lab;

use Closure;
use LogicException;
use Obscuretone\Transaction\Outcome;
use Obscuretone\Transaction\TransactionCompletionInterface;
use PDO;
use RuntimeException;
use Throwable;

/** Record what the host did. No access to the expected observations. */
final class CompletionLog
{
    private array $steps = [];
    private array $pending = [];
    private array $reported = [];

    public function __construct(private readonly PDO $reader)
    {
        $reader->exec('DELETE FROM posts');
    }

    public function step(): void
    {
        $this->steps[] = $this->pending;
        $this->pending = [];
    }

    public function observations(): array
    {
        if ($this->pending) {
            $this->step();
        }
        return $this->steps;
    }

    public function rows(): void
    {
        $ids = $this->reader->query('SELECT id FROM posts ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        $this->event('rows ' . json_encode($ids, JSON_THROW_ON_ERROR));
    }

    public function event(string $message): void
    {
        $this->pending[] = $message;
    }

    public function observer(string $label, ?Closure $then = null): Closure
    {
        return function (Outcome $result) use ($label, $then): void {
            $this->event("$label $result->name");
            if ($then !== null) {
                $then();
            }
        };
    }

    public function register(TransactionCompletionInterface $scope, string $label, ?Closure $observer = null): void
    {
        try {
            $scope->onCompletion($observer ?? $this->observer($label));
            $this->event("$label accepted");
        } catch (LogicException) {
            $this->event("$label rejected");
        }
    }

    public function report(Throwable $error): void
    {
        $this->reported[] = $error;
        throw new RuntimeException('Reporter failed too.');
    }

    public function checkReport(Throwable $expected): void
    {
        same([$expected], $this->reported);
        $this->reported = [];
        $this->event('reported ' . $expected->getMessage());
    }

    public function checkErrors(): void
    {
        if ($this->reported) {
            throw $this->reported[0];
        }
    }
}
