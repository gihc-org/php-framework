<?php
declare(strict_types=1);

/**
 * Standalone autoloader. Included by both index.php and test.php.
 * Maps:
 *   Modolus\ClassName  →  modolus/ClassName.php
 *   App\Path\Name      →  app/Path/Name.php
 */
(function (): void {
    $root = dirname(__DIR__);

    spl_autoload_register(function (string $class) use ($root): void {
        if (str_starts_with($class, 'Modolus\\')) {
            $rel  = str_replace('\\', '/', substr($class, 8));
            $file = $root . '/modolus/' . $rel . '.php';
            if (file_exists($file)) {
                require_once $file;
            }
            return;
        }
        if (str_starts_with($class, 'App\\')) {
            $rel  = str_replace('\\', '/', substr($class, 4));
            $file = $root . '/app/' . $rel . '.php';
            if (file_exists($file)) {
                require_once $file;
            }
        }
    });
})();
