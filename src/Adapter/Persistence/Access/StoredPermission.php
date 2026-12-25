<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Access;

use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\Permission\Permission;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionTier;

/**
 * Class StoredPermission
 *
 * Restores persisted managed definitions through the extensible package aggregate.
 */
final class StoredPermission extends Permission
{
    /**
     * Restores the exact managed Permission state
     */
    public static function restoreManaged(
        PermissionId $permissionId,
        PermissionName $permissionName,
        PermissionTier $permissionTier,
        DateTimeImmutable $createdAt,
        DateTimeImmutable $updatedAt
    ): self {
        return new self($permissionId, $permissionName, $permissionTier, true, $createdAt, $updatedAt);
    }
}
