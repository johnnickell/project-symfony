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
        // Fight Common PHPCS groups consecutive properties and constants of the same visibility.
        NewlineBetweenClassLikeStmtsRector::class => [
            __DIR__.'/src/Adapter/Http/OpenApi/AccountWire.php',
            __DIR__.'/src/Adapter/Persistence/Account/EmailClaimRecord.php',
            __DIR__.'/src/Adapter/Persistence/Account/GrantRecord.php',
            __DIR__.'/src/Adapter/Persistence/Account/PasswordResetGrantRecord.php',
            __DIR__.'/src/Adapter/Persistence/Account/PermissionRecord.php',
            __DIR__.'/src/Adapter/Persistence/Account/RefreshDigestRecord.php',
            __DIR__.'/src/Adapter/Persistence/Account/RefreshSessionRecord.php',
            __DIR__.'/src/Adapter/Persistence/Account/RoleRecord.php',
            __DIR__.'/src/Adapter/Persistence/Account/UserRecord.php',
        ],
    ])
    ->withPreparedSets(
        codingStyle: true,
        privatization: true,
        instanceOf: true,
        earlyReturn: true,
    );
