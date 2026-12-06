<?php

declare(strict_types=1);

namespace App\Shared\Queue;

use Closure;

/**
 * The allow-list of job names and their handlers (from config/queue.php).
 * A name that is not registered can be neither queued nor run.
 */
final class JobRegistry
{
    /** @var array<string, JobHandler> */
    private array $resolved = [];

    /**
     * @param array<string, array{handler: string, max_attempts?: int}> $jobs
     * @param Closure(string): mixed $resolve Builds a handler from its service id.
     */
    public function __construct(
        private readonly array $jobs,
        private readonly Closure $resolve,
    ) {
    }

    public function has(string $name): bool
    {
        return isset($this->jobs[$name]);
    }

    /** @throws PermanentFailure for an unknown name */
    public function handler(string $name): JobHandler
    {
        if (isset($this->resolved[$name])) {
            return $this->resolved[$name];
        }
        if (!$this->has($name)) {
            throw new PermanentFailure("Unknown job '{$name}'.");
        }

        $handler = ($this->resolve)($this->jobs[$name]['handler']);
        if (!$handler instanceof JobHandler) {
            throw new PermanentFailure("Handler for '{$name}' is not a JobHandler.");
        }

        return $this->resolved[$name] = $handler;
    }

    public function maxAttempts(string $name, int $default): int
    {
        return max(1, $this->jobs[$name]['max_attempts'] ?? $default);
    }
}
