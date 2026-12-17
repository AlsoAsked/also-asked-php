<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

// shipmonk/composer-dependency-analyser: shadow, unused and misplaced dependencies and ext-* use.
$config = new Configuration();

return $config
    // Guzzle is a requirement, while the SDK also takes a Symfony HttpClientInterface or a PSR-18 client. ext-curl
    // picks Guzzle's handler, and the tests implement Guzzle's ClientInterface, whose async methods return one of its
    // promises.
    ->ignoreErrorsOnPackage('symfony/http-client-contracts', [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnPackage('guzzlehttp/psr7', [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnPackage('guzzlehttp/promises', [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnExtension('ext-curl', [ErrorType::SHADOW_DEPENDENCY])
;
