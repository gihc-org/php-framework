<?php
declare(strict_types=1);

namespace Modolus;

/**
 * Executes an ordered sequence of pure stage functions.
 *
 * Each stage is an array: ['fn' => callable, 'label' => string, 'priority' => int]
 * Stage callable signature: fn(Signal $signal, SignalBus $bus): Signal
 *
 * Stages are sorted ascending by priority before execution (lower int runs first).
 * Equal priority preserves declaration order (FIFO).
 *
 * Each stage receives the Signal produced by the previous stage.
 * Stages must NOT mutate the Signal — they return a new Signal via withAttribute().
 *
 * On uncaught exception, the pipeline attaches the error to the Signal as:
 *   'pipeline.error'        => \Throwable instance
 *   'pipeline.failed_stage' => stage label string
 * and stops executing further stages. This allows a downstream render stage to
 * output a structured error page rather than crashing with an unhandled exception.
 */
final class Pipeline
{
    private array $stages;

    /** @param array[] $stages Each: ['fn'=>callable, 'label'=>string, 'priority'=>int] */
    public function __construct(array $stages)
    {
        // Stable sort: ascending priority, preserve order for equal priorities
        $indexed = array_values($stages);
        usort($indexed, fn($a, $b) => ($a['priority'] ?? 50) <=> ($b['priority'] ?? 50));
        $this->stages = $indexed;
    }

    public function run(Signal $signal, SignalBus $bus): Signal
    {
        foreach ($this->stages as $stage) {
            $label = $stage['label'] ?? 'unnamed';
            try {
                $bus->emit('pipeline.stage', ['label' => $label, 'signal' => $signal]);
                $next = ($stage['fn'])($signal, $bus);
                if (!($next instanceof Signal)) {
                    throw new \RuntimeException("Stage '{$label}' must return a Signal instance.");
                }
                $signal = $next;
            } catch (\Throwable $e) {
                $signal = $signal
                    ->withAttribute('pipeline.error', $e)
                    ->withAttribute('pipeline.failed_stage', $label);
                $bus->emit('pipeline.error', ['label' => $label, 'error' => $e, 'signal' => $signal]);
                break;
            }
        }

        return $signal;
    }

    public function stages(): array
    {
        return $this->stages;
    }
}
