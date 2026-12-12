<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api;

use App\Adapter\Http\OpenApi\AccountWire;
use DateTimeZone;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\SessionView;
use Fight\Common\Domain\Repository\ResultSet;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Class AccountSessionListResponder
 *
 * Presents a credential-free page of sessions
 */
final class AccountSessionListResponder
{
    /**
     * Returns only the shared page and session fields
     *
     * @phpstan-param ResultSet<SessionView> $sessions
     */
    #[OpenApiResponse('account_own_sessions', 'SessionPage', AccountWire::PROTECTED)]
    #[OpenApiResponse('account_other_sessions', 'SessionPage', AccountWire::PROTECTED)]
    public function respond(ResultSet $sessions): JsonResponse
    {
        $records = [];
        $utc = new DateTimeZone('UTC');
        foreach ($sessions->records() as $session) {
            $records[] = [
                'session_id'          => $session->getSessionId()->toString(),
                'browser_family'      => 'Unknown',
                'device_class'        => 'unknown',
                'created_at'          => $session->getCreatedAt()->setTimezone($utc)->format(DATE_ATOM),
                'last_activity_at'    => $session->getLastActivityAt()->setTimezone($utc)->format(DATE_ATOM),
                'idle_expires_at'     => $session->getIdleExpiresAt()->setTimezone($utc)->format(DATE_ATOM),
                'absolute_expires_at' => $session->getAbsoluteExpiresAt()->setTimezone($utc)->format(DATE_ATOM),
                'remembered'          => $session->isRemembered(),
                'current'             => $session->isCurrent()
            ];
        }

        return new JsonResponse(['status' => 'success', 'data' => [
            'page'          => $sessions->page(),
            'per_page'      => $sessions->perPage(),
            'total_pages'   => $sessions->totalPages(),
            'total_records' => $sessions->totalRecords(),
            'records'       => $records
        ]], headers: ['Cache-Control' => 'no-store']);
    }
}
