<?php

declare(strict_types=1);

use Rector\CodingStyle\Rector\ClassLike\NewlineBetweenClassLikeStmtsRector;
use Rector\Config\RectorConfig;
use Rector\Php81\Rector\Property\ReadOnlyPropertyRector;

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
        // Doctrine owns the mapped property writes through reflection, outside Rector's analysis.
        ReadOnlyPropertyRector::class => [__DIR__.'/src/Adapter/Persistence/Access/*Record.php'],
        // Fight Common PHPCS groups consecutive properties and constants of the same visibility.
        NewlineBetweenClassLikeStmtsRector::class => [
            __DIR__.'/src/Adapter/Http/OpenApi/AccountWire.php',
            __DIR__.'/src/Adapter/Http/Action/Api/Role/*Action.php',
            __DIR__.'/src/Adapter/Persistence/Access/EmailClaimRecord.php',
            __DIR__.'/src/Adapter/Persistence/Access/PermissionRecord.php',
            __DIR__.'/src/Adapter/Persistence/Access/RefreshDigestRecord.php',
            __DIR__.'/src/Adapter/Persistence/Access/RefreshSessionRecord.php',
            __DIR__.'/src/Adapter/Persistence/Access/RoleRecord.php',
            __DIR__.'/src/Adapter/Persistence/Access/UserRecord.php',
        ],
    ])
    ->withPreparedSets(
        codingStyle: true,
        privatization: true,
        instanceOf: true,
        earlyReturn: true,
    );
