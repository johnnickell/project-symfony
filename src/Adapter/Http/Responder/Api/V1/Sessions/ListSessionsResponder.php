<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Sessions;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Response\AccountResponse;
use DateTimeZone;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\SessionView;
use Fight\Common\Domain\Repository\ResultSet;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class ListSessionsResponder
 */
final readonly class ListSessionsResponder
{
    /**
     * Constructs ListSessionsResponder
     */
    public function __construct(private AccountResponse $responses)
    {
    }

    /**
     * Returns the operation result or safe failure
     *
     * @param ResultSet<SessionView>|Throwable $sessions
     */
    #[OpenApiResponse('account_own_sessions', 'SessionPage', AccountWire::PROTECTED)]
    #[OpenApiResponse('account_other_sessions', 'SessionPage', AccountWire::PROTECTED)]
    public function respond(ResultSet|Throwable $sessions): JsonResponse
    {
        if ($sessions instanceof Throwable) {
            return $this->responses->failure($sessions);
        }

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
