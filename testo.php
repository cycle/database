<?php

declare(strict_types=1);

use Cycle\Testing\Config;
use Testo\Application\Config\FinderConfig;
use Testo\Application\Config\Plugin\SuitePlugins;
use Testo\Application\Config\SuiteConfig;
use Testo\Assert\AssertPlugin;
use Testo\Inline\InlineTestPlugin;

return Config::forPackage('cycle/database', root: __DIR__)
    ->unit('tests/Unit')
    ->suite(new SuiteConfig(
        name: 'Inline',
        location: new FinderConfig(include: [__DIR__ . '/src']),
        plugins: SuitePlugins::only(new AssertPlugin(), new InlineTestPlugin()),
    ))
    // MariaDB runs the MySQL driver, so it takes the MySQL folder too.
    ->feature('tests/Feature', folders: ['mariadb' => 'MySQL'])
    ->regression('tests/Regression')
    ->build();
