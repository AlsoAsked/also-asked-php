<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;
use PhpCsFixer\Runner\Parallel\ParallelConfigFactory;

// Built-in rules only (plan section 3). The three choices below are the web repo's at a8b5034ae. The examples have
// their own config, examples/.php-cs-fixer.dist.php, which drops native_function_invocation.
$finder = (new Finder())
    ->in([__DIR__.'/src', __DIR__.'/tests', __DIR__.'/tools'])
    ->exclude(['vendor'])
    ->append([__FILE__, __DIR__.'/composer-dependency-analyser.php'])
;

return (new Config())
    ->setRiskyAllowed(true)
    ->setParallelConfig(ParallelConfigFactory::detect())
    ->setUsingCache(false)
    ->setRules([
        '@PER-CS3x0' => true,
        '@PER-CS3x0:risky' => true,
        '@PHP8x3Migration' => true,
        '@PHP8x3Migration:risky' => true,
        '@PhpCsFixer' => true,
        '@PhpCsFixer:risky' => true,
        'yoda_style' => ['always_move_variable' => false, 'equal' => false, 'identical' => false, 'less_and_greater' => false],
        'native_function_invocation' => ['exclude' => [], 'include' => ['@all'], 'scope' => 'all', 'strict' => true],
        'ordered_imports' => ['sort_algorithm' => 'alpha', 'imports_order' => ['const', 'class', 'function']],
        // The SDK counts bytes (body caps, gzip magic, HMAC input), and mb_* would also need ext-mbstring.
        'mb_str_functions' => false,
        'phpdoc_align' => ['align' => 'left'],
    ])
    ->setFinder($finder)
;
