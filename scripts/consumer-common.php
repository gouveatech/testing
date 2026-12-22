<?php

declare(strict_types=1);

/*
 * Shared helpers of consumer-check.php and minimal-check.php: archive the committed HEAD with `git archive` (what
 * GitHub serves as the dist ZIP of a tag, honouring export-ignore) and install it in a temporary Composer project
 * with no path or VCS repository, so only the distributed files and stable Packagist releases are used.
 */

/**
 * @param list<string> $command
 * @param array<string, string>|null $environment
 * @return array{int, string}
 */
function runCommand(array $command, string $cwd, ?array $environment = null): array
{
    // Files instead of pipes: reading one pipe to the end while the child fills the other one deadlocks (Composer
    // writes a lot to stderr).
    $stdout = (string) tempnam(sys_get_temp_dir(), 'gt-out-');
    $stderr = (string) tempnam(sys_get_temp_dir(), 'gt-err-');
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']], $pipes, $cwd, $environment);
    if (!is_resource($process)) {
        fwrite(STDERR, 'Could not start: ' . $command[0] . "\n");
        exit(2);
    }
    fclose($pipes[0]);
    $code = proc_close($process);
    $out = (string) file_get_contents($stdout) . (string) file_get_contents($stderr);
    @unlink($stdout);
    @unlink($stderr);

    return [$code, $out];
}

function failCheck(string $message, string $output = ''): never
{
    fwrite(STDERR, $message . "\n" . $output . "\n");
    exit(1);
}

function composerBinary(): string
{
    $names = PHP_OS_FAMILY === 'Windows' ? ['composer.bat', 'composer.cmd', 'composer.exe'] : ['composer'];
    foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
        foreach ($names as $name) {
            $candidate = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $name;
            if ($directory !== '' && is_file($candidate)) {
                return $candidate;
            }
        }
    }
    failCheck('Composer was not found on PATH.');
}

function removeTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);

        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            removeTree($path . DIRECTORY_SEPARATOR . $entry);
        }
    }
    @rmdir($path);
}

/**
 * Archive HEAD and install it in a fresh project requiring `$extra` besides the package itself.
 *
 * @param array<string, string> $extra
 * @return array{string, string} the work directory and the consumer project directory
 */
function installConsumer(string $root, string $label, array $extra): array
{
    $work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-testing-' . $label . '-' . bin2hex(random_bytes(4));
    if (!mkdir($work . DIRECTORY_SEPARATOR . 'app', 0700, true)) {
        failCheck('Could not create the consumer directory.');
    }
    $zip = $work . DIRECTORY_SEPARATOR . 'testing.zip';
    [$code, $out] = runCommand(['git', 'archive', '--format=zip', '--prefix=testing/', '--output=' . $zip, 'HEAD'], $root);
    if ($code !== 0 || !is_file($zip)) {
        failCheck('git archive failed (commit first: uncommitted changes are not archived)', $out);
    }

    $metadata = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($metadata) || !is_string($metadata['name'] ?? null)) {
        failCheck('composer.json is not a package definition');
    }
    $consumer = [
        'name' => 'consumer/testing-' . $label,
        'repositories' => [
            ['type' => 'package', 'package' => [
                'name' => $metadata['name'],
                'version' => '0.1.0',
                'dist' => ['type' => 'zip', 'url' => $zip],
                'require' => $metadata['require'],
                'autoload' => $metadata['autoload'],
                'bin' => $metadata['bin'] ?? [],
            ]],
        ],
        'require' => [$metadata['name'] => '0.1.0'] + $extra,
        'minimum-stability' => 'stable',
        'prefer-stable' => true,
        'config' => ['allow-plugins' => false],
    ];
    file_put_contents($work . '/app/composer.json', json_encode($consumer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    [$code, $out] = runCommand([composerBinary(), 'install', '--no-interaction', '--no-progress', '--prefer-dist'], $work . '/app');
    if ($code !== 0) {
        failCheck('consumer install failed', $out);
    }

    return [$work, $work . '/app'];
}

function assertDistributedFiles(string $installed): void
{
    foreach (['src/Http/TestClient.php', 'src/Database/DatabaseGuard.php', 'src/PHPUnit/TestCase.php', 'README.md', 'CHANGELOG.md', 'LICENSE', 'SECURITY.md', 'docs/ARCHITECTURE.md', 'docs/THREAT-MODEL.md', 'docs/ai/README.md', 'examples/synthetic-app/phpunit.xml.dist'] as $expected) {
        if (!is_file($installed . '/' . $expected)) {
            failCheck('missing from the distributed package: ' . $expected);
        }
    }
    foreach (['tests', 'scripts', '.github', 'composer.lock', 'phpunit.xml.dist', 'phpstan.neon.dist', 'docs/mission', 'vendor', '.phpunit.cache', '.gt-agentes'] as $unexpected) {
        if (file_exists($installed . '/' . $unexpected)) {
            failCheck('must not be distributed: ' . $unexpected);
        }
    }
}
