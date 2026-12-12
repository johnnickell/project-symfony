<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\User;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\User\CurrentPrincipalResponder;
use App\Adapter\Http\Response\AccountResponse;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use Closure;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\Exception\PrincipalResolutionException;
use Fight\AccessControl\Domain\AccessControl\User\Query\GetUserById;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Messaging\Query\QueryBus;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

/**
 * Class CurrentPrincipalAction
 *
 * Reads the signed-in user's safe identity through the configured query bus
 */
final readonly class CurrentPrincipalAction
{
    /**
     * Constructs CurrentPrincipalAction
     *
     * @phpstan-param Closure(): AuthenticatedUserPrincipal $principals
     */
    public function __construct(
        private CookieMutationAdmission $transport,
        private Closure $principals,
        private QueryBus $queries,
        private CurrentPrincipalResponder $responder,
        private AccountResponse $failures
    ) {
    }

    /**
     * Reads the current principal without requiring a dashboard permission
     */
    #[OpenApiOperation(
        'account_me',
        'Read the live human identity and current authority.',
        CurrentPrincipalResponder::class,
        AccountWire::BEARER
    )]
    #[Route('/api/v1/me', name: 'account_me', methods: ['GET'])]
    public function handle(Request $request): JsonResponse
    {
        try {
            $this->transport->assertRead($request);
            $principal = ($this->principals)();
            $identity = $this->queries->fetch(new GetUserById($principal->getUserId()));
            if (
                !$identity instanceof UserView || !$identity->getUserId()->equals($principal->getUserId())
                || $identity->getState() !== UserState::ACTIVE
            ) {
                throw new AuthenticationRequired();
            }

            return $this->responder->respond($identity, $principal);
        } catch (PrincipalResolutionException | ResourceNotFound) {
            return $this->failures->failure(new AuthenticationRequired());
        } catch (Throwable $failure) {
            return $this->failures->failure($failure);
        }
    }
}
