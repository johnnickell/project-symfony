<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Api\V1\Invitations;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Responder\Api\V1\Invitations\ReadInvitationStatusResponder;
use App\Adapter\Http\Response\AccountResponse;
use App\Adapter\Http\Security\Account\AccountAuthAttempts;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use App\Adapter\Http\Security\Account\ProtectedAccountAccess;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\FindInvitationDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\InvitationDeliveryStatusView;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\Query\CredentialDeliveryAbsent;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Messaging\Query\QueryBus;
use ProjectTooling\OpenApi\OpenApiOperation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Class ReadInvitationStatusAction
 *
 * Reads persisted delivery status without changing pending work
 */
final readonly class ReadInvitationStatusAction
{
    private const string PERMISSION = 'READ_USERS';

    /**
     * Constructs ReadInvitationStatusAction
     */
    public function __construct(
        private CookieMutationAdmission $transport,
        private ProtectedAccountAccess $access,
        private AccountAuthAttempts $attempts,
        private UserRepository $users,
        private QueryBus $queries,
        private ReadInvitationStatusResponder $responder,
        private AccountResponse $failures
    ) {
    }

    /**
     * Requires independent read authority before returning the stored delivery state or absence
     */
    #[OpenApiOperation(
        'account_invitation_status',
        'Read current invitation delivery status (%permissions%), not receipt.',
        ReadInvitationStatusResponder::class,
        AccountWire::BEARER
    )]
    #[IsGranted('PERMISSION_TO:'.self::PERMISSION)]
    #[Route('/api/v1/invitations/{userId}', name: 'account_invitation_status', methods: ['GET'])]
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
            if ($status instanceof InvitationDeliveryStatusView && $status->isBootstrap()) {
                throw new ResourceNotFound();
            }

            return $this->responder->respond($status);
        } catch (Throwable $throwable) {
            return $this->failures->failure($throwable);
        }
    }
}
