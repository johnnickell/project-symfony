<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Users;

use App\Adapter\Http\Input\RouteId;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Users\ChangeUserLifecycleResponder;
use App\Adapter\Security\Access\AccountIdentity;
use Fight\AccessControl\Domain\AccessControl\User\Command\DisableUser;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Attribute\JsonBody;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use Fight\Common\Application\Messaging\Command\CommandBus;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class DisableUserAction
 *
 * Admits a confirmed disable operation.
 */
final readonly class DisableUserAction
{
    /**
     * Constructs DisableUserAction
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
        'account_user_disable',
        'Disable an eligible user (%permissions%).',
        ChangeUserLifecycleResponder::class,
        AccountWire::BEARER,
        body: ['confirm' => AccountWire::CONFIRMED]
    )]
    #[JsonBody]
    #[Validation(rules: [['field' => 'confirm', 'label' => 'Confirmation', 'rules' => 'required|true']])]
    #[IsGranted('PERMISSION_TO:DISABLE_USERS')]
    #[Route(
        '/api/v1/users/{userId}/disable',
        name: 'account_user_disable',
        methods: [HttpMethod::POST]
    )]
    public function handle(string $userId, #[CurrentUser] AccountIdentity $identity): JsonResponse
    {
        try {
            $actor = $identity->principal;
            $target = UserId::fromString(RouteId::canonical($userId));

            if ($target->equals($actor->getUserId())) {
                throw new StateConflict();
            }

            $this->commandBus->execute(new DisableUser($actor->getUserId(), $target));

            return $this->responder->respond(null);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
