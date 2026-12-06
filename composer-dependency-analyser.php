<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

// shipmonk/composer-dependency-analyser (plan section 3): shadow, unused and misplaced dependencies and ext-* use.
$config = new Configuration();

return $config
    // The SDK takes a Symfony HttpClientInterface as well as a PSR-18 client, and probes for Guzzle, Symfony and
    // Nyholm when it builds one, so none of them is a requirement (composer.json suggests them).
    ->ignoreErrorsOnPackage('symfony/http-client-contracts', [ErrorType::SHADOW_DEPENDENCY])
    // Signature-only stub: the transport that builds PSR-7 requests doesn't exist yet. Remove this once it does, so
    // the analyser proves both requirements are used.
    ->ignoreErrorsOnPackages(['psr/http-factory', 'psr/http-message'], [ErrorType::UNUSED_DEPENDENCY])
;
