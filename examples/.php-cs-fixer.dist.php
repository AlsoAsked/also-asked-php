<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

// The SDK's rules without native_function_invocation (triage C6), so the examples and the README snippets copied from
// them call functions as an application does: response() and env(), not \response() and \env().
$sdk = require __DIR__.'/../.php-cs-fixer.dist.php';
if (!$sdk instanceof Config) {
    throw new LogicException('../.php-cs-fixer.dist.php returns no php-cs-fixer Config');
}

$finder = (new Finder())
    ->in(__DIR__)
    ->exclude(['vendor', 'webhooks/laravel/bootstrap/cache'])
    ->append([__FILE__])
;

return $sdk
    ->setRules([...$sdk->getRules(), 'native_function_invocation' => false, 'psr_autoloading' => false])
    ->setFinder($finder)
;
