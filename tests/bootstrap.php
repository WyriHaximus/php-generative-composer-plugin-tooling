<?php

declare(strict_types=1);

/**
 * Loads everything in `src` before any test runs. BetterReflection resets the stream wrapper Infection uses to load
 * mutated files, so mutants in classes loaded after that would never run and show up as escaped at random.
 */
require_once __DIR__ . '/../vendor/autoload.php';

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../src', FilesystemIterator::SKIP_DOTS)) as $file) {
    if (! ($file instanceof SplFileInfo)) {
        continue;
    }

    require_once (string) $file->getRealPath();
}
