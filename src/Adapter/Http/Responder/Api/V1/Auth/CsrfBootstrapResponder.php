<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Auth;

use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Class CsrfBootstrapResponder
 *
 * Presents only non-cacheable proof data or a safe request failure
 */
final class CsrfBootstrapResponder
{
    /**
     * Returns the shared wire shape, never the nonce in JSON
     *
     * @phpstan-param array{proof: string, expires_at: int}|InvalidInput|PermissionDenied $result
     */
    #[OpenApiResponse('account_csrf', 'Csrf', [400, 403, 500], setsCookies: true)]
    public function respond(array|InvalidInput|PermissionDenied $result, ?Cookie $nonce = null): JsonResponse
    {
        $headers = ['Cache-Control' => 'no-store'];
        if ($result instanceof InvalidInput || $result instanceof PermissionDenied) {
            $forbidden = $result instanceof PermissionDenied;

            return new JsonResponse([
                'status' => 'fail',
                'data'   => ['message' => $forbidden ? 'Permission denied.' : 'Invalid input.']
            ], $forbidden ? 403 : 400, $headers);
        }

        $response = new JsonResponse(['status' => 'success', 'data' => $result], 200, $headers);
        if ($nonce !== null) {
            $response->headers->setCookie($nonce);
        }

        return $response;
    }
}
