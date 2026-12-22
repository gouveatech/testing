<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$directories = ['src', 'tests', 'examples', 'scripts'];
/** @var list<string> $files */
$files = [];

foreach ($directories as $directory) {
    $path = $root . DIRECTORY_SEPARATOR . $directory;
    if (!is_dir($path)) {
        continue;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
    );
    foreach ($iterator as $file) {
        if ($file instanceof SplFileInfo && $file->isFile() && strtolower($file->getExtension()) === 'php') {
            $files[] = $file->getPathname();
        }
    }
}

sort($files, SORT_STRING);
$failures = [];
foreach ($files as $file) {
    $command = escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file);
    exec($command . ' 2>&1', $output, $status);
    if ($status !== 0) {
        $failures[$file] = implode(PHP_EOL, $output);
    }
    $output = [];
}

if ($failures !== []) {
    foreach ($failures as $file => $message) {
        fwrite(STDERR, $file . PHP_EOL . $message . PHP_EOL);
    }
    exit(1);
}

printf("Linted %d PHP files.%s", count($files), PHP_EOL);
