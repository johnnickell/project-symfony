<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Me;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Me\GetCurrentUserResponder;
use App\Adapter\Http\Response\AccountResponse;
use App\Adapter\Security\Access\AccountIdentity;
use Fight\AccessControl\Domain\AccessControl\User\Query\GetUserById;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use Fight\Common\Application\Messaging\Query\QueryBus;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Throwable;

/**
 * Class GetCurrentUserAction
 *
 * Reads the signed-in user's safe identity through the configured query bus
 */
final readonly class GetCurrentUserAction
{
    /**
     * Constructs GetCurrentUserAction
     */
    public function __construct(
        private QueryBus $queryBus,
        private GetCurrentUserResponder $responder,
        private AccountResponse $failures
    ) {
    }

    /**
     * Reads the current principal without requiring a dashboard permission
     */
    #[OpenApiOperation(
        'account_me',
        'Read the live human identity and current authority.',
        GetCurrentUserResponder::class,
        AccountWire::BEARER
    )]
    #[Route('/api/v1/me', name: 'account_me', methods: [HttpMethod::GET])]
    public function handle(#[CurrentUser] AccountIdentity $user): JsonResponse
    {
        try {
            $principal = $user->principal;
            $identity = $this->queryBus->fetch(new GetUserById($principal->getUserId()));
            if (
                !$identity instanceof UserView || !$identity->getUserId()->equals($principal->getUserId())
                || $identity->getState() !== UserState::ACTIVE
            ) {
                throw new AuthenticationRequired();
            }

            return $this->responder->respond($identity, $principal);
        } catch (ResourceNotFound) {
            return $this->failures->failure(new AuthenticationRequired());
        } catch (Throwable $failure) {
            return $this->failures->failure($failure);
        }
    }
}
