<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\Session;

use App\Adapter\Http\OpenApi\AccountWire;
use App\Adapter\Http\Response\AccountResponse;
use App\Adapter\Http\Response\SessionPageResponse;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\Query\SessionView;
use Fight\Common\Domain\Repository\ResultSet;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class ListUserSessionsResponder
 */
final readonly class ListUserSessionsResponder
{
    /**
     * Constructs ListUserSessionsResponder
     */
    public function __construct(private SessionPageResponse $sessions, private AccountResponse $responses)
    {
    }

    /**
     * Returns the operation result or safe failure
     *
     * @param ResultSet<SessionView>|Throwable $result
     */
    #[OpenApiResponse('account_other_sessions', 'SessionPage', AccountWire::PROTECTED)]
    public function respond(ResultSet|Throwable $result): JsonResponse
    {
        return $result instanceof Throwable ? $this->responses->failure($result) : $this->sessions->respond($result);
    }
}
