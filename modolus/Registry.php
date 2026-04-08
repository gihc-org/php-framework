<?php
declare(strict_types=1);

namespace Modolus;

/**
 * Collects all module Declarations and provides flat access to their components.
 *
 * The Registry is rebuilt fresh each request — no static state, no caching.
 * It is the single assembly point: routes, tag handlers, and event listeners
 * from all modules are merged here before the request is processed.
 *
 * Tag handler conflicts (two modules register the same 'ns:local' key):
 *   Last registered wins. Modules are loaded in filesystem glob order (alphabetical).
 *   To override a tag, ensure your module's directory sorts later alphabetically,
 *   or add a higher bonus value on your route declaration (which has no effect on tags —
 *   for tag precedence, registration order is the only mechanism by design).
 */
final class Registry
{
    /** @var Declaration[] */
    private array $declarations = [];

    public function register(Declaration $decl): void
    {
        $this->declarations[] = $decl;
    }

    /** @return array[] All route arrays from all modules. */
    public function allRoutes(): array
    {
        $routes = [];
        foreach ($this->declarations as $decl) {
            foreach ($decl->getRoutes() as $route) {
                $routes[] = $route;
            }
        }
        return $routes;
    }

    /**
     * Returns merged tag handlers: last-registered wins per key.
     * @return array<string, callable>
     */
    public function mergedTagHandlers(): array
    {
        $handlers = [];
        foreach ($this->declarations as $decl) {
            foreach ($decl->getTags() as $key => $handler) {
                $handlers[$key] = $handler;
            }
        }
        return $handlers;
    }

    /**
     * Registers all event listeners from all declarations onto the given bus.
     * This is called once during bootstrap, after all modules are loaded.
     */
    public function bindListeners(SignalBus $bus): void
    {
        foreach ($this->declarations as $decl) {
            foreach ($decl->getListeners() as $entry) {
                $bus->on($entry['event'], $entry['fn'], $entry['priority']);
            }
        }
    }

    /**
     * Returns pipeline stages for a given module id.
     * @return array[]
     */
    public function stagesFor(string $moduleId): array
    {
        foreach ($this->declarations as $decl) {
            if ($decl->moduleId() === $moduleId) {
                return $decl->getStages();
            }
        }
        return [];
    }

    /** @return Declaration[] */
    public function all(): array
    {
        return $this->declarations;
    }
}
