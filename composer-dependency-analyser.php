<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

return new Configuration()
    // The yiisoft/config files are production code: they wire the middleware, the webhook route and the commands.
    ->addPathToScan(__DIR__ . '/config', isDev: false)
    // ServicesFactory::isInMemory() names yiisoft/cache's in-memory caches as strings, without loading the package.
    ->ignoreErrorsOnPackage('yiisoft/cache', [ErrorType::DEV_DEPENDENCY_IN_PROD]);
