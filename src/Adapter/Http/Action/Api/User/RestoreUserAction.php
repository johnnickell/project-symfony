<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\User;

use App\Adapter\Http\Account\UserAdministration;
use App\Adapter\Http\Account\UserLifecycleOperation;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Input\Account\JsonBody;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\User\RestoreUserResponder;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Attribute\Validation;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class RestoreUserAction
 *
 * Admits a confirmed restore operation.
 */
final readonly class RestoreUserAction
{
    private const string PERMISSION = UserLifecycleOperation::PERMISSIONS['restore'];

    /**
     * Constructs RestoreUserAction
     */
    public function __construct(
        private ProtectedAccountAccess $access,
        private AccountAuthInput $input,
        private UserAdministration $administration,
        private RestoreUserResponder $responder
    ) {
    }

    /**
     * Dispatches only the route's lifecycle operation for the confirmed User
     */
    #[OpenApiOperation(
        'account_user_restore',
        'Restore an eligible user (%permissions%).',
        RestoreUserResponder::class,
        AccountWire::BEARER,
        body: [
            'confirm'           => AccountWire::CONFIRMED,
            'restoration_state' => ['type' => 'string', 'enum' => ['active', 'pending_activation']]
        ]
    )]
    #[JsonBody]
    #[Validation(rules: [['field' => 'confirm', 'label' => 'Confirmation', 'rules' => 'required']])]
    #[IsGranted('PERMISSION_TO:'.self::PERMISSION)]
    #[Route(
        '/api/v1/users/{userId}/restore',
        name: 'account_user_restore',
        methods: ['POST']
    )]
    public function handle(Request $request, string $userId): JsonResponse
    {
        try {
            $intent = UserLifecycleOperation::RESTORE;
            $actor = $this->access->requirePermission(self::PERMISSION);
            $body = $this->input->validatedMutation($request, 'POST', __METHOD__);
            $target = UserId::fromString(ProtectedAccountAccess::canonicalId($userId));
            $command = $intent->command($actor->getUserId(), $target, $body);
            $this->administration->changeLifecycle($actor, $intent, $target, $command);

            return $this->responder->respond(null);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
