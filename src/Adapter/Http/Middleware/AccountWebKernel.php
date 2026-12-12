<?php

declare(strict_types=1);

namespace App\Adapter\Http\Middleware;

use Fight\Common\Adapter\Middleware\Symfony\JsonRequestMiddleware;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Class AccountWebKernel
 *
 * Keeps the starter's JSON middleware outside the account API's private-input boundary
 */
final readonly class AccountWebKernel extends JsonRequestMiddleware
{
    /**
     * Constructs AccountWebKernel
     */
    public function __construct(private HttpKernelInterface $accountKernel)
    {
        parent::__construct($accountKernel);
    }

    /**
     * @inheritDoc
     */
    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
    {
        if (str_starts_with(rawurldecode($request->getPathInfo()), '/api/v1/')) {
            // Account actions check provenance before parsing privately and return redacted failures.
            $response = $this->accountKernel->handle($request, $type, $catch);
            $headers = $response->headers;
            if (
                $headers->get('Content-Type') === 'application/json'
                && $headers->get('Cache-Control') === 'no-store, private'
            ) {
                // Symfony adds private to no-store; the unchanged pack checks the exact wire value.
                $response->headers = new class ($headers->allPreserveCaseWithoutCookies()) extends ResponseHeaderBag {
                    /**
                     * Emits the account client's exact no-store directive
                     */
                    protected function computeCacheControlValue(): string
                    {
                        return 'no-store';
                    }
                };
                foreach ($headers->getCookies() as $cookie) {
                    $response->headers->setCookie($cookie);
                }
            }

            return $response;
        }

        return parent::handle($request, $type, $catch);
    }
}
