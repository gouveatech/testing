<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Examples\SyntheticApp\Tests;

use GouveaTech\DataLayer\ConnectionConfig;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;

/**
 * Reads a real server's connection from GT_TESTING_<DRIVER>_DSN/_USER/_PASSWORD. Without a DSN the test is skipped
 * with a visible reason, unless GT_TESTING_REQUIRE_<DRIVER>=1 (as in CI), where a missing server fails instead.
 */
final class ServerDatabase
{
    public static function config(string $driver, TestCase $test): ConnectionConfig
    {
        $prefix = 'GT_TESTING_' . strtoupper($driver);
        $dsn = (string) getenv($prefix . '_DSN');
        if ($dsn === '') {
            if (getenv('GT_TESTING_REQUIRE_' . strtoupper($driver)) === '1') {
                Assert::fail($prefix . '_DSN is required but not set.');
            }
            $test->markTestSkipped($prefix . '_DSN is not set; this scenario needs a real ' . $driver . ' server.');
        }
        $user = getenv($prefix . '_USER');
        $password = getenv($prefix . '_PASSWORD');

        return new ConnectionConfig($dsn, is_string($user) && $user !== '' ? $user : null, is_string($password) && $password !== '' ? $password : null);
    }
}
