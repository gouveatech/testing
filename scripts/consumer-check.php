<?php

declare(strict_types=1);

/**
 * Installs the committed HEAD as a consumer would, together with the stable GouveaTech packages the synthetic
 * application uses, and runs the distributed homologation suite from the installed copy (SQLite scenarios; the
 * server scenarios need the database job's services). Usage: php scripts/consumer-check.php
 */

require __DIR__ . '/consumer-common.php';

$root = dirname(__DIR__);
[$work, $app] = installConsumer($root, 'consumer', [
    'gouveatech/authentication' => '^0.1.1',
    'gouveatech/authorization' => '^0.1.0',
    'gouveatech/core' => '^0.1.0',
    'gouveatech/datalayer' => '^0.2.0',
    'gouveatech/events' => '^0.1.0',
    'gouveatech/http' => '^0.1.0',
    'gouveatech/multitenant' => '^0.1.0',
    'gouveatech/persistence' => '^0.2.0',
    'gouveatech/session' => '^0.1.0',
    'gouveatech/validator' => '^0.1.0',
    'nyholm/psr7' => '^1.8.2',
    'psr/event-dispatcher' => '^1.0',
]);

$installed = $app . '/vendor/gouveatech/testing';
assertDistributedFiles($installed);

[$code, $out] = runCommand([
    PHP_BINARY,
    $app . '/vendor/phpunit/phpunit/phpunit',
    '--configuration', $installed . '/examples/synthetic-app/phpunit.xml.dist',
    '--exclude-group', 'mysql',
    '--exclude-group', 'pgsql',
    '--fail-on-skipped',
], $app);
if ($code !== 0) {
    failCheck('the distributed synthetic application failed from the installed package', $out);
}
echo $out;

removeTree($work);
echo "consumer check passed\n";
