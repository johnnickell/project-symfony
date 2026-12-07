<?php

declare(strict_types=1);

use Rector\CodingStyle\Rector\ClassLike\NewlineBetweenClassLikeStmtsRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([
        __DIR__.'/src',
        __DIR__.'/tests',
    ])
    ->withPhpSets(php84: true)
    ->withImportNames(removeUnusedImports: true)
    ->withTypeCoverageLevel(8)
    ->withDeadCodeLevel(8)
    ->withCodeQualityLevel(8)
    ->withSkip([
        // Fight Common PHPCS requires consecutive properties of the same visibility to stay together.
        NewlineBetweenClassLikeStmtsRector::class => [
            __DIR__.'/src/Adapter/Account/Persistence/PermissionRecord.php',
            __DIR__.'/src/Adapter/Account/Persistence/RoleRecord.php',
            __DIR__.'/src/Adapter/Account/Persistence/UserRecord.php',
        ],
    ])
    ->withPreparedSets(
        codingStyle: true,
        privatization: true,
        instanceOf: true,
        earlyReturn: true,
    );
