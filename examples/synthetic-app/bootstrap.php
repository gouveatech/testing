<?php

declare(strict_types=1);

/*
 * Bootstrap for running the synthetic application's tests on their own, from this repository or from an installed
 * copy (vendor/gouveatech/testing/examples/synthetic-app). It loads the project's Composer autoloader and maps the
 * example namespaces, which are not part of the package's production autoload.
 */

$candidates = [
    dirname(__DIR__, 2) . '/vendor/autoload.php', // this repository
    dirname(__DIR__, 4) . '/autoload.php',        // vendor/gouveatech/testing/examples/synthetic-app
];
$loaded = false;
foreach ($candidates as $autoload) {
    if (is_file($autoload)) {
        require_once $autoload;
        $loaded = true;
        break;
    }
}
if (!$loaded) {
    fwrite(STDERR, "Composer's vendor/autoload.php was not found.\n");
    exit(1);
}

spl_autoload_register(static function (string $class): void {
    $map = [
        'GouveaTech\\Testing\\Examples\\SyntheticApp\\Tests\\' => __DIR__ . '/tests/',
        'GouveaTech\\Testing\\Examples\\SyntheticApp\\' => __DIR__ . '/src/',
    ];
    foreach ($map as $prefix => $directory) {
        if (str_starts_with($class, $prefix)) {
            $file = $directory . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require_once $file;
            }

            return;
        }
    }
});
