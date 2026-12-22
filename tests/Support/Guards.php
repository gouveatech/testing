<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Tests\Support;

use GouveaTech\Testing\Database\DatabaseGuard;

/** Guards authorized for exactly the given synthetic targets. */
final class Guards
{
    public static function allowing(string ...$identities): DatabaseGuard
    {
        return new DatabaseGuard([
            'APP_ENV' => 'test',
            'GT_TESTING_DESTRUCTIVE' => '1',
            'GT_TESTING_DATABASES' => implode(',', $identities),
        ]);
    }

    public static function tempSqlitePath(string $prefix = 'gt_testing_unit_test_'): string
    {
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(6)) . '.sqlite';
    }
}
