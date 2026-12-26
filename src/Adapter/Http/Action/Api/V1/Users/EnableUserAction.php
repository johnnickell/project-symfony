<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Users;

use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Input\Account\JsonBody;
use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Users\ChangeUserLifecycleResponder;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\User\Command\EnableUser;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandBus;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class EnableUserAction
 *
 * Admits a confirmed enable operation.
 */
final readonly class EnableUserAction
{
    private const string PERMISSION = 'ENABLE_USERS';

    /**
     * Constructs EnableUserAction
     */
    public function __construct(
        private ProtectedAccountAccess $access,
        private AccountAuthInput $input,
        private CommandBus $commands,
        private ChangeUserLifecycleResponder $responder
    ) {
    }

    /**
     * Dispatches only the route's lifecycle operation for the confirmed User
     */
    #[OpenApiOperation(
        'account_user_enable',
        'Enable an eligible user (%permissions%).',
        ChangeUserLifecycleResponder::class,
        AccountWire::BEARER,
        body: ['confirm' => AccountWire::CONFIRMED]
    )]
    #[JsonBody]
    #[Validation(rules: [['field' => 'confirm', 'label' => 'Confirmation', 'rules' => 'required']])]
    #[IsGranted('PERMISSION_TO:'.self::PERMISSION)]
    #[Route(
        '/api/v1/users/{userId}/enable',
        name: 'account_user_enable',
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

            $this->commands->execute(new EnableUser($actor->getUserId(), $target));

            return $this->responder->respond(null);
        } catch (Throwable $throwable) {
            return $this->responder->respond($throwable);
        }
    }
}
