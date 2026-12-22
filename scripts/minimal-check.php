<?php

declare(strict_types=1);

/**
 * Proves the optional integrations stay optional: installs the committed HEAD with nothing but its required
 * dependencies (no GouveaTech package, no PSR-7 implementation) and runs a PHPUnit test that uses the parts that
 * need none of them. Usage: php scripts/minimal-check.php
 */

require __DIR__ . '/consumer-common.php';

$root = dirname(__DIR__);
[$work, $app] = installConsumer($root, 'minimal', []);

$installed = $app . '/vendor/gouveatech/testing';
assertDistributedFiles($installed);
foreach (['gouveatech/core', 'gouveatech/http', 'gouveatech/datalayer', 'gouveatech/persistence', 'gouveatech/session', 'gouveatech/authentication', 'gouveatech/authorization', 'gouveatech/multitenant', 'gouveatech/validator', 'gouveatech/events', 'nyholm/psr7'] as $optional) {
    if (is_dir($app . '/vendor/' . $optional)) {
        failCheck('an optional dependency was installed: ' . $optional);
    }
}

$test = <<<'PHP'
<?php

declare(strict_types=1);

use GouveaTech\Testing\Clock\TestClock;
use GouveaTech\Testing\Database\DatabaseGuard;
use GouveaTech\Testing\Database\DatabaseTarget;
use GouveaTech\Testing\Exception\InvalidTestConfigurationException;
use GouveaTech\Testing\Exception\UnsafeDatabaseOperationException;
use GouveaTech\Testing\Http\TestClient;
use GouveaTech\Testing\PHPUnit\TestCase;
use GouveaTech\Testing\Support\JsonPath;
use GouveaTech\Testing\Support\SensitiveData;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class MinimalInstallTest extends TestCase
{
    public function testCorePartsWorkWithoutOptionalPackages(): void
    {
        self::assertFalse(class_exists(\GouveaTech\Core\Application\Application::class));
        self::assertFalse(class_exists(\Nyholm\Psr7\Factory\Psr17Factory::class));

        $order = [];
        $this->cleanup()->defer(static function () use (&$order): void { $order[] = 'cleaned'; });
        $this->clock()->advance(30);
        self::assertSame('2026-01-01T00:00:30+00:00', $this->clock()->now()->format(DATE_ATOM));
        self::assertSame([true, 2], JsonPath::find(['a' => ['b' => 2]], 'a.b'));
        self::assertSame(['sql_error'], SensitiveData::detect('SQLSTATE[HY000]'));

        $target = DatabaseTarget::fromDsn('mysql:host=127.0.0.1;dbname=app_test');
        $guard = new DatabaseGuard(['APP_ENV' => 'test', 'GT_TESTING_DESTRUCTIVE' => '1', 'GT_TESTING_DATABASES' => $target->identity()]);
        self::assertTrue($guard->isAuthorized($target));
        try {
            (new DatabaseGuard(['APP_ENV' => 'test']))->authorize($target, 'reset');
            self::fail('APP_ENV=test alone was accepted.');
        } catch (UnsafeDatabaseOperationException) {
        }

        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new LogicException('never called');
            }
        };
        try {
            new TestClient($handler);
            self::fail('A client was built without PSR-17 factories.');
        } catch (InvalidTestConfigurationException $refused) {
            self::assertStringContainsString('nyholm/psr7', $refused->getMessage());
        }
    }
}
PHP;
mkdir($app . '/tests');
file_put_contents($app . '/tests/MinimalInstallTest.php', $test);
[$code, $out] = runCommand([
    PHP_BINARY,
    $app . '/vendor/phpunit/phpunit/phpunit',
    '--bootstrap', $app . '/vendor/autoload.php',
    '--fail-on-warning',
    '--fail-on-risky',
    $app . '/tests/MinimalInstallTest.php',
], $app);
if ($code !== 0) {
    failCheck('the minimal installation test failed', $out);
}
echo $out;

removeTree($work);
echo "minimal check passed\n";
