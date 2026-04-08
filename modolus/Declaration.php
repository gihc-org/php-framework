<?php
declare(strict_types=1);

namespace Modolus;

/**
 * Fluent builder for a module's registration declaration.
 *
 * A module's module.php file creates a Declaration, registers routes,
 * tag handlers, and event listeners, then returns it. The Kernel feeds
 * it to the Registry. No state persists between requests — the Declaration
 * is rebuilt fresh every request from the require'd module.php files.
 *
 * Route shape accepted by route():
 *   pattern   string   path pattern, e.g. '/', '/blog/{slug}', '/api/*'
 *   methods   array    HTTP methods, default ['GET']
 *   subdomain string   exact subdomain or '' for any, default ''
 *   bonus     int      explicit score bonus 0-31, default 0
 *
 * Tag handler signature: fn(TagNode $node, TagScope $scope, TagRenderer $renderer): string
 *
 * Event listener signature: fn(array $payload): mixed
 *   returning false halts propagation; returning anything else is collected.
 */
final class Declaration
{
    private string $moduleId;
    private array  $routes       = [];
    private array  $tags         = [];
    private array  $listeners    = [];
    private array  $stages       = [];

    public function __construct(string $moduleId)
    {
        $this->moduleId = $moduleId;
    }

    public function moduleId(): string
    {
        return $this->moduleId;
    }

    /**
     * Register a route.
     * The signal emitted on match will be: "route.{moduleId}.{signalSuffix}"
     * If signalSuffix is omitted it defaults to the sanitised pattern.
     */
    public function route(
        string $pattern,
        array  $methods   = ['GET'],
        string $subdomain = '',
        string $signal    = '',
        int    $bonus     = 0
    ): self {
        if ($signal === '') {
            $signal = 'route.' . $this->moduleId . '.' . trim(str_replace(['/', '{', '}'], ['_', '', ''], $pattern), '_');
            if ($signal === 'route.' . $this->moduleId . '.') {
                $signal = 'route.' . $this->moduleId . '.index';
            }
        }
        $this->routes[] = [
            'pattern'   => $pattern,
            'methods'   => array_map('strtoupper', $methods),
            'subdomain' => $subdomain,
            'module'    => $this->moduleId,
            'signal'    => $signal,
            'bonus'     => $bonus,
        ];
        return $this;
    }

    /**
     * Register a tag handler callable for tag key 'ns:local'.
     * Handler: fn(TagNode $node, TagScope $scope, TagRenderer $renderer): string
     */
    public function tag(string $key, callable $handler): self
    {
        $this->tags[$key] = $handler;
        return $this;
    }

    /**
     * Register an event listener.
     * Lower priority = runs first (default 50).
     */
    public function on(string $event, callable $listener, int $priority = 50): self
    {
        $this->listeners[] = ['event' => $event, 'fn' => $listener, 'priority' => $priority];
        return $this;
    }

    /**
     * Add a pipeline stage for this module.
     * Stages are collected by the Kernel and injected into the Pipeline when
     * this module's route is matched.
     * Stage fn: fn(Signal $signal, SignalBus $bus): Signal
     */
    public function stage(string $label, callable $fn, int $priority = 50): self
    {
        $this->stages[] = ['label' => $label, 'fn' => $fn, 'priority' => $priority];
        return $this;
    }

    public function getRoutes(): array    { return $this->routes;    }
    public function getTags(): array      { return $this->tags;      }
    public function getListeners(): array { return $this->listeners; }
    public function getStages(): array    { return $this->stages;    }
}
