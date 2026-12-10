<?php

declare(strict_types=1);

$directories = [__DIR__ . '/../src', __DIR__ . '/../tests'];
$files = [];

foreach ($directories as $directory) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));
    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }
}

sort($files);

foreach ($files as $file) {
    passthru(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file), $exitCode);
    if ($exitCode !== 0) {
        exit($exitCode);
    }
}
