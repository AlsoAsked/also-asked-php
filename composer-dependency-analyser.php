<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

// shipmonk/composer-dependency-analyser: shadow, unused and misplaced dependencies and ext-* use.
$config = new Configuration();

return $config
    // Guzzle is a requirement, while the SDK also takes a Symfony HttpClientInterface or a PSR-18 client and probes
    // for Symfony and Nyholm when it builds one. ext-curl picks Guzzle's handler and ext-zlib turns on gzip.
    ->ignoreErrorsOnPackage('symfony/http-client-contracts', [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnPackage('guzzlehttp/psr7', [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnExtension('ext-curl', [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnExtension('ext-zlib', [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnPackages(['nyholm/psr7', 'symfony/http-client'], [ErrorType::DEV_DEPENDENCY_IN_PROD])
;
