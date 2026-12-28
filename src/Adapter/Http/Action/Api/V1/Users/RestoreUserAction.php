<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Users;

use App\Adapter\Http\Input\RouteId;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Users\ChangeUserLifecycleResponder;
use App\Adapter\Security\Access\AccountIdentity;
use Fight\AccessControl\Domain\AccessControl\User\Command\RestoreUser;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Application\Attribute\JsonBody;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use Fight\Common\Application\Messaging\Command\CommandBus;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class RestoreUserAction
 *
 * Admits a confirmed restore operation.
 */
final readonly class RestoreUserAction
{
    /**
     * Constructs RestoreUserAction
     */
    public function __construct(
        private CommandBus $commandBus,
        private ChangeUserLifecycleResponder $responder
    ) {
    }

    /**
     * Dispatches only the route's lifecycle operation for the confirmed User
     */
    #[OpenApiOperation(
        'account_user_restore',
        'Restore an eligible user (%permissions%).',
        ChangeUserLifecycleResponder::class,
        AccountWire::BEARER,
        body: [
            'confirm'           => AccountWire::CONFIRMED,
            'restoration_state' => ['type' => 'string', 'enum' => ['active', 'pending_activation']]
        ]
    )]
    #[JsonBody]
    #[Validation(rules: [
        ['field' => 'confirm', 'label' => 'Confirmation', 'rules' => 'required|true'],
        [
            'field' => 'restoration_state',
            'label' => 'Restoration state',
            'rules' => 'required|type[string]|in_list[active,pending_activation]'
        ]
    ])]
    #[IsGranted('PERMISSION_TO:RESTORE_USERS')]
    #[Route(
        '/api/v1/users/{userId}/restore',
        name: 'account_user_restore',
        methods: [HttpMethod::POST]
    )]
    public function handle(Request $request, string $userId, #[CurrentUser] AccountIdentity $identity): JsonResponse
    {
        try {
            $actor = $identity->principal;
            $body = $request->request->all();
            $target = UserId::fromString(RouteId::canonical($userId));

            $state = $body['restoration_state'] === 'active' ? UserState::ACTIVE : UserState::PENDING_ACTIVATION;
            $this->commandBus->execute(new RestoreUser($actor->getUserId(), $target, $state));

            return $this->responder->respond(null);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
