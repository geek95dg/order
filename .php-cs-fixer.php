<?php

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

$finder = Finder::create()
    ->in(__DIR__)
    // lib/: third-party code bundled as is (the PDF engine, lib/mpdf/README.md).
    ->exclude('lib')
    ->name('*.php')
    ->ignoreVCSIgnored(true);

$config = new Config();

$rules = [
    '@PER-CS' => true, // Latest PER rules.
];

return $config
    ->setRules($rules)
    ->setFinder($finder)
    ->setCacheFile(__DIR__ . '/var/php-cs-fixer/.php-cs-fixer.cache')
;
