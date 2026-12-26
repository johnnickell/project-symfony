<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Users;

use App\Adapter\Http\Account\UserAdministration;
use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Input\Account\JsonBody;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Users\ChangeUserLifecycleResponder;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\User\Command\DisableUser;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\StateConflict;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class DisableUserAction
 *
 * Admits a confirmed disable operation.
 */
final readonly class DisableUserAction
{
    private const string PERMISSION = 'DISABLE_USERS';

    /**
     * Constructs DisableUserAction
     */
    public function __construct(
        private ProtectedAccountAccess $access,
        private AccountAuthInput $input,
        private UserAdministration $administration,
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
    #[Validation(rules: [['field' => 'confirm', 'label' => 'Confirmation', 'rules' => 'required']])]
    #[IsGranted('PERMISSION_TO:'.self::PERMISSION)]
    #[Route(
        '/api/v1/users/{userId}/disable',
        name: 'account_user_disable',
        methods: ['POST']
    )]
    public function handle(Request $request, string $userId): JsonResponse
    {
        try {
            $actor = $this->access->requirePermission(self::PERMISSION);
            $body = $this->input->validatedMutation($request, 'POST', __METHOD__);
            $target = UserId::fromString(ProtectedAccountAccess::canonicalId($userId));
            if (($body['confirm'] ?? null) !== true || count($body) !== 1) {
                throw new InvalidInput();
            }

            if ($target->equals($actor->getUserId())) {
                throw new StateConflict();
            }

            $this->administration->disable(new DisableUser($actor->getUserId(), $target));

            return $this->responder->respond(null);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
