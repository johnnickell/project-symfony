<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api;

use App\Adapter\Http\Account\UserAdministration;
use App\Adapter\Http\Account\UserLifecycleOperation;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\SessionResponder;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class ChangeUserLifecycleAction
 *
 * Admits a confirmed disable, enable, or restore operation.
 */
final readonly class ChangeUserLifecycleAction
{
    /**
     * Constructs ChangeUserLifecycleAction
     */
    public function __construct(
        private ProtectedAccountAccess $access,
        private AccountAuthInput $input,
        private UserAdministration $administration,
        private SessionResponder $responder
    ) {
    }

    /**
     * Dispatches only the route's lifecycle operation for the confirmed User
     */
    #[OpenApiOperation(
        'account_user_disable',
        'Disable an eligible user (DISABLE_USERS).',
        SessionResponder::class,
        AccountWire::BEARER,
        body: ['confirm' => AccountWire::CONFIRMED]
    )]
    #[OpenApiOperation(
        'account_user_enable',
        'Enable an eligible user (ENABLE_USERS).',
        SessionResponder::class,
        AccountWire::BEARER,
        body: ['confirm' => AccountWire::CONFIRMED]
    )]
    #[OpenApiOperation(
        'account_user_restore',
        'Restore an eligible user (RESTORE_USERS).',
        SessionResponder::class,
        AccountWire::BEARER,
        body: [
            'confirm'           => AccountWire::CONFIRMED,
            'restoration_state' => ['type' => 'string', 'enum' => ['active', 'pending_activation']]
        ]
    )]
    #[IsGranted(
        new Expression('is_granted("PERMISSION_TO:" ~ subject)'),
        subject: new Expression('request.attributes.get("_account_permission", "")')
    )]
    #[Route(
        '/api/v1/users/{userId}/disable',
        name: 'account_user_disable',
        defaults: [
            'operation'           => 'disable',
            '_account_permission' => UserLifecycleOperation::PERMISSIONS['disable']
        ],
        methods: ['POST']
    )]
    #[Route(
        '/api/v1/users/{userId}/enable',
        name: 'account_user_enable',
        defaults: [
            'operation'           => 'enable',
            '_account_permission' => UserLifecycleOperation::PERMISSIONS['enable']
        ],
        methods: ['POST']
    )]
    #[Route(
        '/api/v1/users/{userId}/restore',
        name: 'account_user_restore',
        defaults: [
            'operation'           => 'restore',
            '_account_permission' => UserLifecycleOperation::PERMISSIONS['restore']
        ],
        methods: ['POST']
    )]
    public function handle(Request $request, string $userId, string $operation): JsonResponse
    {
        try {
            $intent = UserLifecycleOperation::from($operation);
            $actor = $this->access->requirePermission($intent->permission());
            $body = get_object_vars($this->input->protectedMutation($request, 'POST'));
            $target = UserId::fromString(ProtectedAccountAccess::canonicalId($userId));
            $command = $intent->command($actor->getUserId(), $target, $body);
            $this->administration->changeLifecycle($actor, $intent, $target, $command);

            return $this->responder->respond(null);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
