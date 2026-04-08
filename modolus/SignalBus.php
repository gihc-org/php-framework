<?php
declare(strict_types=1);

namespace Modolus;

/**
 * Per-request event bus. Fresh instance every request — no static state.
 *
 * EXECUTION ORDER (deterministic):
 *   Listeners sorted ascending by priority integer (lower = runs first).
 *   Within the same priority, registration order is preserved (FIFO).
 *
 * DEFERRED QUEUE (simulated async):
 *   Callables registered with defer() run after the pipeline completes
 *   and after HTTP headers are set, but before final output is flushed.
 *   This simulates post-response background work within PHP's sync model.
 *
 * PROPAGATION HALT:
 *   A listener returning boolean false stops all subsequent listeners
 *   for that emission (same semantics as DOM stopImmediatePropagation).
 */
final class SignalBus
{
    /** @var array<string, array<array{callable, int, int}>> */
    private array $listeners  = [];
    private array $deferred   = [];
    private array $log        = [];
    private int   $sequence   = 0;

    /**
     * Register a listener. Lower priority = runs first.
     * Sequence number preserves FIFO for equal-priority listeners.
     */
    public function on(string $event, callable $listener, int $priority = 50): void
    {
        $this->listeners[$event][] = [$listener, $priority, $this->sequence++];
    }

    /**
     * Emit an event synchronously.
     * Returns array of all non-null results from listeners.
     * Stops on false return.
     */
    public function emit(string $event, array $payload = []): array
    {
        $results   = [];
        $listeners = $this->sortedListeners($event);

        foreach ($listeners as [$fn, $priority]) {
            $result = $fn($payload);
            if ($result !== null) {
                $results[] = $result;
            }
            if ($result === false) {
                break; // halt propagation
            }
        }

        $this->log[] = [
            'event'      => $event,
            'payload'    => $payload,
            'results'    => $results,
            'emitted_at' => microtime(true),
        ];

        return $results;
    }

    /**
     * Register a callable to execute after the pipeline completes.
     * Use for logging, cache invalidation, or "fire and forget" side-effects.
     */
    public function defer(callable $fn): void
    {
        $this->deferred[] = $fn;
    }

    /**
     * Execute all deferred callables in registration order.
     * Called by Kernel after pipeline and before final output.
     */
    public function flush(): void
    {
        $queue          = $this->deferred;
        $this->deferred = [];
        foreach ($queue as $fn) {
            $fn();
        }
    }

    /** Full event log — useful for testing and debug. */
    public function log(): array
    {
        return $this->log;
    }

    private function sortedListeners(string $event): array
    {
        $all = $this->listeners[$event] ?? [];
        // Sort ascending by priority, then ascending by sequence (FIFO)
        usort($all, fn($a, $b) => $a[1] <=> $b[1] ?: $a[2] <=> $b[2]);
        return $all;
    }
}
