<?php

declare(strict_types=1);

// Tally has a Composer project of its own in vendor-bin/tally: its autoloader knows only Tally.
require_once __DIR__ . '/vendor/autoload.php';

return \Tally\Configuration::create()
    ->withPaths([__DIR__ . '/tests/Bench'])
    // OPcache as in production, JIT off: compiled traces would make the counts depend on what ran before.
    ->withIniEntries(['memory_limit=-1', 'opcache.enable_cli=1', 'opcache.jit=disable'])
    // Tally's defaults, and where the Postgres benchmarks find the server. CI leaves the server at the defaults.
    ->withEnvironmentVariables([
        'PATH', 'HOME', 'TMPDIR', 'LANG', 'LC_ALL', 'PHPRC', 'PHP_INI_SCAN_DIR',
        'DB_POSTGRES_HOST', 'DB_POSTGRES_PORT',
    ]);
