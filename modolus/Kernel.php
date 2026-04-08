<?php
declare(strict_types=1);

namespace Modolus;

/**
 * Bootstrap and orchestration. The single point of assembly for a request.
 *
 * LIFECYCLE (per request):
 *   1. Autoloader registered (maps Modolus\ and App\ namespaces to filesystem)
 *   2. All module.php files loaded → Declarations registered in Registry
 *   3. Fresh SignalBus created; all module listeners bound to it
 *   4. Signal resolved against registered routes via Resolver
 *   5. 404 returned if no match
 *   6. Winning module's stages retrieved from Registry → Pipeline built
 *   7. 'pipeline.before' emitted on Bus
 *   8. Pipeline runs: stages transform Signal, may emit Bus events, open DB, etc.
 *   9. 'pipeline.after' emitted with final Signal
 *  10. Bus deferred queue flushed (simulated async callbacks)
 *  11. If Signal has 'template' attribute: Lexer → Parser → Renderer → output
 *  12. If Signal has 'raw_output' attribute: output directly
 *  13. HTTP status set from 'http.status' attribute (default 200)
 *
 * No state is held between requests. Every object is created fresh.
 */
final class Kernel
{
    private string $appRoot;
    private string $frameworkRoot;

    public function __construct(string $projectRoot)
    {
        $this->frameworkRoot = $projectRoot . '/modolus';
        $this->appRoot       = $projectRoot . '/app';
        $this->registerAutoloader($projectRoot);
    }

    public function handle(Signal $signal): void
    {
        // 1. Load modules, build registry
        $registry = new Registry();
        foreach (glob($this->appRoot . '/modules/*/module.php') as $file) {
            $decl = require $file;
            if ($decl instanceof Declaration) {
                $registry->register($decl);
            }
        }

        // 2. Fresh bus, bind all listeners
        $bus = new SignalBus();
        $registry->bindListeners($bus);

        // 3. Resolve route
        $resolver = new Resolver();
        foreach ($registry->allRoutes() as $route) {
            $resolver->register($route);
        }
        $match = $resolver->resolve($signal);

        if ($match === null) {
            http_response_code(404);
            header('Content-Type: text/html; charset=utf-8');
            echo $this->notFoundPage($signal->path);
            return;
        }

        // 4. Attach route info to signal
        $signal = $signal
            ->withAttribute('route.params', $match['params'])
            ->withAttribute('route.module', $match['route']['module'])
            ->withAttribute('route.signal', $match['route']['signal']);

        // 5. Build and run pipeline
        $stages   = $registry->stagesFor($match['route']['module']);
        $pipeline = new Pipeline($stages);

        $bus->emit('pipeline.before', ['signal' => $signal, 'match' => $match]);
        $signal = $pipeline->run($signal, $bus);
        $bus->emit('pipeline.after', ['signal' => $signal]);

        // 6. Flush deferred callables
        $bus->flush();

        // 7. Render and respond
        $status = (int) $signal->getAttribute('http.status', 200);
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');

        $error = $signal->getAttribute('pipeline.error');
        if ($error instanceof \Throwable) {
            echo $this->errorPage($error);
            return;
        }

        $templateFile = $signal->getAttribute('template');
        if ($templateFile && file_exists($templateFile)) {
            $raw      = file_get_contents($templateFile);
            $tokens   = (new TagLexer())->tokenise($raw);
            $ast      = (new TagParser())->parse($tokens);
            $scope    = new TagScope($signal->getAttribute('scope', []));
            $handlers = $registry->mergedTagHandlers();
            $renderer = new TagRenderer();
            foreach ($handlers as $key => $fn) {
                $renderer->registerTag($key, $fn);
            }
            echo $renderer->render($ast, $scope);
            return;
        }

        $rawOutput = $signal->getAttribute('raw_output');
        if ($rawOutput !== null) {
            echo $rawOutput;
        }
    }

    private function registerAutoloader(string $root): void
    {
        spl_autoload_register(function (string $class) use ($root): void {
            if (str_starts_with($class, 'Modolus\\')) {
                $rel  = str_replace('\\', '/', substr($class, 8));
                $file = $root . '/modolus/' . $rel . '.php';
                if (file_exists($file)) require_once $file;
                return;
            }
            if (str_starts_with($class, 'App\\')) {
                $rel  = str_replace('\\', '/', substr($class, 4));
                $file = $root . '/app/' . $rel . '.php';
                if (file_exists($file)) require_once $file;
            }
        });
    }

    private function notFoundPage(string $path): string
    {
        $p = htmlspecialchars($path, ENT_QUOTES);
        return "<!DOCTYPE html><html><head><title>404</title></head><body>"
             . "<h1>404 — Not Found</h1><p>No route matched: <code>{$p}</code></p>"
             . "</body></html>";
    }

    private function errorPage(\Throwable $e): string
    {
        $msg   = htmlspecialchars($e->getMessage(), ENT_QUOTES);
        $trace = htmlspecialchars($e->getTraceAsString(), ENT_QUOTES);
        return "<!DOCTYPE html><html><head><title>Error</title></head><body>"
             . "<h1>Pipeline Error</h1><pre>{$msg}\n\n{$trace}</pre>"
             . "</body></html>";
    }
}
