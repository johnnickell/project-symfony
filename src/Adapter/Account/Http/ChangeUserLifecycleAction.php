<?php

declare(strict_types=1);

namespace App\Adapter\Account\Http;

use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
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
    #[IsGranted(
        new Expression('is_granted("PERMISSION_TO:" ~ subject)'),
        subject: new Expression('request.attributes.get("_account_permission", "")')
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
