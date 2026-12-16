<?php declare(strict_types=1);

return Tally\Configuration::create()
    ->withPaths([__DIR__ . '/src'])
    ->withIniEntries([
        'zend.assertions=-1',
        // The opcache and hybrid query cache modes rely on OPcache, as production does
        'opcache.enable_cli=1',
        // Lets OPcache cache query files right after the benchmark writes them
        'opcache.file_update_protection=0',
    ]);
