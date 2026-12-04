<?php

declare(strict_types=1);

namespace App\Adapter\Account\Http;

use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\InvitationDeliveryStatusView;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\Query\CredentialDeliveryAbsent;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Class InvitationStatusResponder
 *
 * Presents only released safe delivery state
 */
final class InvitationStatusResponder
{
    /**
     * Returns the stored status or explicit absence without inferring receipt
     */
    public function respond(InvitationDeliveryStatusView|CredentialDeliveryAbsent $status): JsonResponse
    {
        return new JsonResponse([
            'status' => 'success',
            'data'   => $status instanceof InvitationDeliveryStatusView ? $status->toArray() : null
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
