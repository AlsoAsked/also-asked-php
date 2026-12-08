<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

// shipmonk/composer-dependency-analyser (plan section 3): shadow, unused and misplaced dependencies and ext-* use.
$config = new Configuration();

return $config
    // The SDK takes a Symfony HttpClientInterface as well as a PSR-18 client, and probes for Guzzle, Symfony and
    // Nyholm when it builds one, so none of them is a requirement (composer.json suggests them). The same goes for
    // ext-curl, which picks Guzzle's handler, and ext-zlib, which turns on gzip.
    ->ignoreErrorsOnPackage('symfony/http-client-contracts', [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnPackage('guzzlehttp/psr7', [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnExtension('ext-curl', [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnExtension('ext-zlib', [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnPackages(['guzzlehttp/guzzle', 'nyholm/psr7', 'symfony/http-client'], [ErrorType::DEV_DEPENDENCY_IN_PROD])
;
