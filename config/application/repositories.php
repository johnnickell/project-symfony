<?php

declare(strict_types=1);

use App\Adapter\Persistence\Access\DoctrineUnitOfWork;
use App\Adapter\Persistence\Access\GuardedAccountCommit;
use App\Adapter\Persistence\Repository\Access\DbalAuditEvidenceRepository;
use App\Adapter\Persistence\Repository\Access\DbalBootstrapEvidenceRepository;
use App\Adapter\Persistence\Repository\Access\DoctrineActivationGrantRepository;
use App\Adapter\Persistence\Repository\Access\DoctrinePasswordResetGrantRepository;
use App\Adapter\Persistence\Repository\Access\DoctrinePermissionRepository;
use App\Adapter\Persistence\Repository\Access\DoctrineRefreshSessionRepository;
use App\Adapter\Persistence\Repository\Access\DoctrineRoleRepository;
use App\Adapter\Persistence\Repository\Access\DoctrineUserRepository;
use App\Application\Account\ManagedAccountPolicy;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\Service\PasswordResetRevocationService;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\Audit\AuditEvidenceRepository;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\BootstrapEvidenceRepository;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantRepository;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionRepository;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Application\Repository\TransactionalUnitOfWork;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    $services->defaults()->autowire()->autoconfigure();

    $account = service('doctrine.dbal.application_connection');
    $manager = service('doctrine.orm.default_entity_manager');
    $services->set(DoctrineUnitOfWork::class)->args([$manager]);
    $services->alias(TransactionalUnitOfWork::class, DoctrineUnitOfWork::class);
    $services->set(GuardedAccountCommit::class);

    $services->set(DbalAuditEvidenceRepository::class)->args([$account]);
    $services->alias(AuditEvidenceRepository::class, DbalAuditEvidenceRepository::class);
    $services->set(DoctrineRefreshSessionRepository::class)->args([$account, $manager]);
    $services->alias(RefreshSessionRepository::class, DoctrineRefreshSessionRepository::class);
    $services->set(DoctrinePermissionRepository::class)->args([$account, $manager]);
    $services->alias(PermissionRepository::class, DoctrinePermissionRepository::class);
    $services->set(DoctrineRoleRepository::class)->args([
        $account, service(DoctrinePermissionRepository::class), $manager
    ]);
    $services->alias(RoleRepository::class, DoctrineRoleRepository::class);
    $services->set(DoctrineActivationGrantRepository::class)->args([$manager]);
    $services->alias(ActivationGrantRepository::class, DoctrineActivationGrantRepository::class);
    $services->set(DoctrinePasswordResetGrantRepository::class)->args([$manager]);
    $services->alias(PasswordResetGrantRepository::class, DoctrinePasswordResetGrantRepository::class);
    $services->set(DoctrineUserRepository::class)->args([
        $account,
        service(DoctrineRefreshSessionRepository::class),
        service(RoleRepository::class),
        service(PasswordResetRevocationService::class),
        $manager
    ]);
    $services->alias(UserRepository::class, DoctrineUserRepository::class);

    $services->set(DbalBootstrapEvidenceRepository::class)->args([
        $account,
        inline_service(RoleId::class)->factory([RoleId::class, 'fromString'])
            ->args([ManagedAccountPolicy::ROLE_IDS[Role::SUPER_ADMIN_NAME]])
    ]);
    $services->alias(BootstrapEvidenceRepository::class, DbalBootstrapEvidenceRepository::class);
};
