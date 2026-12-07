<?php

declare(strict_types=1);

namespace App\Adapter\Account\Http;

use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\FindInvitationDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\InvitationDeliveryStatusView;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\Query\CredentialDeliveryAbsent;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class ReadInvitationStatusAction
 *
 * Reads persisted delivery status without changing pending work
 */
final readonly class ReadInvitationStatusAction
{
    /**
     * Constructs ReadInvitationStatusAction
     */
    public function __construct(
        private CookieMutationAdmission $transport,
        private ProtectedAccountAccess $access,
        private AccountAuthAttempts $attempts,
        private UserRepository $users,
        private QueryBus $queries,
        private InvitationStatusResponder $responder,
        private SessionResponder $failures
    ) {
    }

    /**
     * Requires independent read authority before returning the stored delivery state or absence
     */
    #[IsGranted('PERMISSION_TO:READ_USERS')]
    public function handle(Request $request, string $userId): JsonResponse
    {
        try {
            $this->transport->assertRead($request);
            $principal = $this->access->requirePermission('READ_USERS');
            $target = UserId::fromString(ProtectedAccountAccess::canonicalId($userId));
            $this->attempts->checkInvitationStatus($principal->getUserId());
            if ($this->users->getById($target) === null) {
                throw new ResourceNotFound();
            }

            /** @var InvitationDeliveryStatusView|CredentialDeliveryAbsent $status */
            $status = $this->queries->fetch(new FindInvitationDeliveryStatus($target));

            return $this->responder->respond($status);
        } catch (Throwable $throwable) {
            return $this->failures->respond($throwable);
        }
    }
}
