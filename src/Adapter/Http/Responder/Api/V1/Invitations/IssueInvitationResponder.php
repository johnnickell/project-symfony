<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Invitations;

use App\Adapter\Http\Account\AccountInvitationIssuer;
use App\Adapter\Http\OpenApi\AccountWire;
use Fight\Common\Adapter\Http\Error\SafeHttpDiagnostics;
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use Fight\Common\Adapter\Http\Error\SafeHttpMetadata;
use Fight\Common\Adapter\Http\Error\SafeHttpPresentation;
use Fight\Common\Application\Error\Exception\RuleViolation;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Class IssueInvitationResponder
 *
 * Presents confirmed or incomplete issuance without claiming delivery
 *
 * @phpstan-import-type IssuanceData from AccountInvitationIssuer
 */
final readonly class IssueInvitationResponder
{
    /**
     * Constructs IssueInvitationResponder
     */
    public function __construct(
        private SafeHttpErrorPolicy $safeHttpErrorPolicy,
        private SafeHttpDiagnostics $safeHttpDiagnostics
    ) {
    }

    /**
     * Returns the packed client's safe envelope, including the inspected facts on a 503
     *
     * @param array{complete: bool, data: IssuanceData}|Throwable $result
     */
    #[OpenApiResponse(
        'account_invitation_issue',
        'InvitationIssuance',
        [...AccountWire::MUTATE, 422, 429, 503],
        status: 201,
        special: [503 => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'required'             => ['status', 'message', 'data'],
                'properties'           => [
                    'status'  => ['type' => 'string', 'enum' => ['error']],
                    'message' => ['type' => 'string'],
                    'data'    => ['$ref' => '#/components/schemas/InvitationIssuance']
                ]
            ]]
    )]
    public function respond(array|Throwable $result): JsonResponse
    {
        $headers = ['Cache-Control' => 'no-store'];
        if ($result instanceof Throwable) {
            $projection = match (true) {
                $result instanceof RuleViolation => new SafeHttpPresentation(
                    data: ['fields' => ['body.confirm_super_admin' => ['Explicit confirmation is required.']]]
                ),
                $this->safeHttpErrorPolicy->status($result) === 401 => new SafeHttpPresentation(
                    metadata: new SafeHttpMetadata(challenge: 'Bearer')
                ),
                default => null
            };
            [$status, $envelope, $failureHeaders] = $this->safeHttpErrorPolicy->present($result, $projection);
            if ($status >= 500) {
                $this->safeHttpDiagnostics->report($result);
            }

            return new JsonResponse($envelope->toArray(), $status, $headers + $failureHeaders);
        }

        if ($result['complete']) {
            return new JsonResponse(['status' => 'success', 'data' => $result['data']], 201, $headers);
        }

        return new JsonResponse([
            'status'  => 'error',
            'message' => 'Invitation completion is unconfirmed. Read invitation status before another operation.',
            'data'    => $result['data']
        ], 503, $headers);
    }
}
