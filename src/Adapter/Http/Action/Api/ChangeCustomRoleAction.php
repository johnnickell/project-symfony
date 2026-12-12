<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api;

use App\Adapter\Http\Account\AccountAdministrationCommit;
use App\Adapter\Http\Account\RoleMutation;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\AccountCatalogResponder;
use App\Adapter\Http\Responder\Api\SessionResponder;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Role\Command\CreateCustomRole;
use Fight\AccessControl\Domain\AccessControl\Role\Command\GrantPermissionToCustomRole;
use Fight\AccessControl\Domain\AccessControl\Role\Command\RemoveCustomRole;
use Fight\AccessControl\Domain\AccessControl\Role\Command\RenameCustomRole;
use Fight\AccessControl\Domain\AccessControl\Role\Command\RevokePermissionFromCustomRole;
use Fight\AccessControl\Domain\AccessControl\Role\Exception\CustomRoleException;
use Fight\AccessControl\Domain\AccessControl\Role\Exception\RoleConflictException;
use Fight\AccessControl\Domain\AccessControl\Role\Exception\RoleNameException;
use Fight\AccessControl\Domain\AccessControl\Role\Exception\RoleRevisionException;
use Fight\AccessControl\Domain\AccessControl\Role\Query\GetRoleById;
use Fight\AccessControl\Domain\AccessControl\Role\Query\RoleView;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\Role\RoleRevision;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PreconditionFailed;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Error\Exception\RuleViolation;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Query\QueryBus;
use LogicException;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class ChangeCustomRoleAction
 *
 * Admits one mutation without trusting browser authority, membership or managed state.
 */
final readonly class ChangeCustomRoleAction
{
    /**
     * Constructs ChangeCustomRoleAction
     */
    public function __construct(
        private ProtectedAccountAccess $access,
        private AccountAuthInput $input,
        private AccountAdministrationCommit $commit,
        private QueryBus $queries,
        private AccountCatalogResponder $catalog,
        private SessionResponder $responder
    ) {
    }

    /**
     * Maps closed JSON to one package command; its handler owns target eligibility and audit
     */
    #[OpenApiOperation(
        'account_role_create',
        'Create a custom role (CREATE_ROLES).',
        AccountCatalogResponder::class,
        AccountWire::BEARER,
        body: [
            'name' => [
                'allOf'     => [['$ref' => '#/components/schemas/Fight.AccessControl.RoleName']],
                'minLength' => 6,
                'maxLength' => 255
            ]
        ]
    )]
    #[OpenApiOperation(
        'account_role_rename',
        'Rename a custom role at its displayed revision (UPDATE_ROLES).',
        AccountCatalogResponder::class,
        AccountWire::BEARER,
        body: [
            'name'              => [
                'allOf'     => [['$ref' => '#/components/schemas/Fight.AccessControl.RoleName']],
                'minLength' => 6,
                'maxLength' => 255
            ],
            'expected_revision' => ['$ref' => '#/components/schemas/Fight.AccessControl.RoleRevision']
        ]
    )]
    #[OpenApiOperation(
        'account_role_remove',
        'Remove an unassigned custom role at its displayed revision (DELETE_ROLES).',
        SessionResponder::class,
        AccountWire::BEARER,
        body: [
            'expected_revision' => ['$ref' => '#/components/schemas/Fight.AccessControl.RoleRevision'],
            'confirm'           => AccountWire::CONFIRMED
        ]
    )]
    #[OpenApiOperation(
        'account_role_grant',
        'Grant one eligible permission (MANAGE_ROLE_PERMISSIONS).',
        SessionResponder::class,
        AccountWire::BEARER,
        body: ['confirm' => AccountWire::CONFIRMED]
    )]
    #[OpenApiOperation(
        'account_role_revoke',
        'Revoke one eligible permission (MANAGE_ROLE_PERMISSIONS).',
        SessionResponder::class,
        AccountWire::BEARER,
        body: ['confirm' => AccountWire::CONFIRMED]
    )]
    #[IsGranted(
        new Expression('is_granted("PERMISSION_TO:" ~ subject)'),
        subject: new Expression('request.attributes.get("_account_permission", "")')
    )]
    #[Route(
        '/api/v1/roles',
        name: 'account_role_create',
        defaults: [
            'operation'           => 'create',
            '_account_permission' => RoleMutation::ADMISSION['create']['permission']
        ],
        methods: [RoleMutation::ADMISSION['create']['method']],
        priority: -10
    )]
    #[Route(
        '/api/v1/roles/{roleId}',
        name: 'account_role_rename',
        defaults: [
            'operation'           => 'rename',
            '_account_permission' => RoleMutation::ADMISSION['rename']['permission']
        ],
        methods: [RoleMutation::ADMISSION['rename']['method']],
        priority: -10
    )]
    #[Route(
        '/api/v1/roles/{roleId}',
        name: 'account_role_remove',
        defaults: [
            'operation'           => 'remove',
            '_account_permission' => RoleMutation::ADMISSION['remove']['permission']
        ],
        methods: [RoleMutation::ADMISSION['remove']['method']],
        priority: -10
    )]
    #[Route(
        '/api/v1/roles/{roleId}/permissions/{permissionId}',
        name: 'account_role_grant',
        defaults: [
            'operation'           => 'grant',
            '_account_permission' => RoleMutation::ADMISSION['grant']['permission']
        ],
        methods: [RoleMutation::ADMISSION['grant']['method']],
        priority: -10
    )]
    #[Route(
        '/api/v1/roles/{roleId}/permissions/{permissionId}',
        name: 'account_role_revoke',
        defaults: [
            'operation'           => 'revoke',
            '_account_permission' => RoleMutation::ADMISSION['revoke']['permission']
        ],
        methods: [RoleMutation::ADMISSION['revoke']['method']],
        priority: -10
    )]
    public function handle(
        Request $request,
        string $operation,
        ?string $roleId,
        ?string $permissionId
    ): JsonResponse {
        try {
            $intent = RoleMutation::from($operation);
            $permission = $intent->permission();
            $actor = $this->access->requirePermission($permission);
            $body = get_object_vars($this->input->protectedMutation($request, $intent->method()));
            $fields = array_flip($intent->fields());
            if (
                count($body) !== count($fields) || array_diff_key($body, $fields) !== []
                || (isset($fields['confirm']) && ($body['confirm'] ?? null) !== true)
            ) {
                throw new InvalidInput();
            }

            $id = $intent === RoleMutation::CREATE ? RoleId::generate() : RoleId::fromString(
                ProtectedAccountAccess::canonicalId($roleId ?? '')
            );
            $actorId = $actor->getUserId();
            $command = match ($intent) {
                RoleMutation::CREATE => new CreateCustomRole($actorId, $id, self::name($body['name'])),
                RoleMutation::RENAME => new RenameCustomRole(
                    $actorId,
                    $id,
                    self::name($body['name']),
                    RoleRevision::fromString($body['expected_revision'])
                ),
                RoleMutation::REMOVE => new RemoveCustomRole(
                    $actorId,
                    $id,
                    RoleRevision::fromString($body['expected_revision'])
                ),
                RoleMutation::GRANT => new GrantPermissionToCustomRole(
                    $actorId,
                    $id,
                    PermissionId::fromString(ProtectedAccountAccess::canonicalId($permissionId ?? ''))
                ),
                RoleMutation::REVOKE => new RevokePermissionFromCustomRole(
                    $actorId,
                    $id,
                    PermissionId::fromString(ProtectedAccountAccess::canonicalId($permissionId ?? ''))
                )
            };
            $this->commit->execute($actor, $permission, $command);

            return match ($intent) {
                RoleMutation::CREATE => $this->catalog->respond($id),
                RoleMutation::RENAME => $this->renamed($id),
                default              => $this->responder->respond(null)
            };
        } catch (RoleNameException | RoleRevisionException) {
            return $this->responder->respond(new InvalidInput());
        } catch (CustomRoleException | RuleViolation) {
            return $this->responder->respond(new StateConflict());
        } catch (PreconditionFailed $failure) {
            // A displayed revision is in the JSON body, not If-Match. Both Role conflicts use HTTP 409.
            return $this->responder->respond(
                $failure->getPrevious() instanceof RoleConflictException ? new StateConflict() : $failure
            );
        } catch (Throwable $failure) {
            return $this->responder->respond($failure);
        }
    }

    /**
     * Bounds input before calling the package-owned canonical name parser
     */
    private static function name(mixed $value): RoleName
    {
        if (!is_string($value) || strlen($value) > 255) {
            throw new InvalidInput();
        }

        return RoleName::fromString($value);
    }

    /**
     * Returns the current safe Role, or a reconciliation failure if the committed outcome cannot be read
     */
    private function renamed(RoleId $id): JsonResponse
    {
        try {
            /** @var RoleView $current */
            $current = $this->queries->fetch(new GetRoleById($id));
        } catch (ResourceNotFound $resourceNotFound) {
            throw new LogicException('The Role mutation outcome requires reconciliation.', previous: $resourceNotFound);
        }

        if (!$current->getRoleId()->equals($id)) {
            throw new LogicException('The Role query returned an unrelated identity.');
        }

        return $this->catalog->respond($current);
    }
}
