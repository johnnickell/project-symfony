<?php

declare(strict_types=1);

namespace App\Adapter\Security\Access;

use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use InvalidArgumentException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Request;

/**
 * Class CookieMutationAdmission
 *
 * Admits same-origin JSON posts with a proof tied to the host's CSRF nonce cookie.
 */
final readonly class CookieMutationAdmission
{
    private const int LIFETIME = 900;

    /**
     * Constructs CookieMutationAdmission
     */
    public function __construct(private string $origin, #[SensitiveParameter] private string $key)
    {
        if (
            preg_match('/\Ahttps:\/\/[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?::[1-9][0-9]{0,4})?\z/', $origin) !== 1
            || parse_url($origin) === false
            || str_ends_with($origin, ':443')
            || strlen($key) < 32
        ) {
            throw new InvalidArgumentException('Account admission requires an exact HTTPS origin and a private key.');
        }
    }

    /**
     * Validates same-origin proof requests without treating their cookies as credentials
     */
    public function bootstrapNonce(Request $request): ?string
    {
        $this->assertDirectOrigin($request);
        $origin = $request->headers->all('Origin');
        $site = $request->headers->all('Sec-Fetch-Site');
        if (
            $request->getRealMethod() !== 'GET' || ($origin !== [] && $origin !== [$this->origin])
            || ($site !== [] && $site !== ['same-origin']) || $request->headers->has('Access-Control-Request-Method')
        ) {
            throw new PermissionDenied();
        }

        if (
            str_contains($request->getRequestUri(), '?') || $request->headers->has('Content-Type')
            || fread($request->getContent(true), 1) !== ''
        ) {
            throw new InvalidInput();
        }

        $headers = $request->headers->all('Cookie');
        $raw = $headers[0] ?? '';
        $name = preg_quote(AccountCookies::NONCE, '/');
        if (count($headers) > 1 || strlen($raw) > 4096) {
            throw new InvalidInput();
        }

        $found = preg_match_all(
            '/(?:\A|;)[ \t]*'.$name.'(?:[ \t]*=([^;]*))?(?=;|\z)/',
            $raw,
            $nonces,
            PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL
        );
        if ($found > 1 || ($found === 1 && $nonces[0][1] === null)) {
            throw new InvalidInput();
        }

        $nonce = $nonces[0][1] ?? '';

        return self::validNonce($nonce) ? $nonce : null;
    }

    /**
     * Checks the transport of a protected, bodyless account read
     */
    public function assertRead(Request $request, bool $allowQuery = false): void
    {
        $this->assertDirectOrigin($request);
        $this->assertFetchMetadata($request);
        $origin = $request->headers->all('Origin');
        if (
            $request->getRealMethod() !== 'GET' || ($origin !== [] && $origin !== [$this->origin])
            || $request->headers->has('Access-Control-Request-Method')
        ) {
            throw new PermissionDenied();
        }

        if (
            (!$allowQuery && str_contains($request->getRequestUri(), '?')) || $request->headers->has('Content-Type')
            || fread($request->getContent(true), 1) !== ''
        ) {
            throw new InvalidInput();
        }
    }

    /**
     * Issues a short-lived proof for a validated nonce from the CSRF bootstrap flow
     *
     * @return array{proof: string, expires_at: int}
     */
    public function issueProof(#[SensitiveParameter] string $nonce, int $issuedAt): array
    {
        if (!self::validNonce($nonce) || $issuedAt < 0 || $issuedAt > 9_999_999_999 - self::LIFETIME) {
            throw new InvalidArgumentException('Account CSRF requires a valid nonce and clock.');
        }

        $expires = $issuedAt + self::LIFETIME;

        return ['proof' => $expires.'.'.$this->sign($nonce, (string) $expires), 'expires_at' => $expires];
    }

    /**
     * Rejects untrusted cookie-authenticated transport before reading credentials or running an action
     */
    public function assertMutation(Request $request, int $now): void
    {
        $this->assertJsonMutation($request, 'POST');
        if ($request->headers->has('Authorization')) {
            throw new PermissionDenied();
        }

        $cookies = $request->headers->all('Cookie');
        $proof = $request->headers->all('X-CSRF-Proof');
        if (count($cookies) !== 1 || strlen($cookies[0]) > 4096 || count($proof) !== 1) {
            throw new PermissionDenied();
        }

        $name = preg_quote(AccountCookies::NONCE, '/');
        if (
            preg_match_all('/(?:\A|;)[ \t]*'.$name.'(?:[ \t]*=([^;]*))?(?=;|\z)/', $cookies[0], $nonces) !== 1
            || !self::validNonce($nonces[1][0])
            || preg_match('/\A([1-9][0-9]{0,9})\.([0-9a-f]{64})\z/', $proof[0], $parts) !== 1
            || (int) $parts[1] <= $now
            || (int) $parts[1] > $now + self::LIFETIME
            || !hash_equals($this->sign($nonces[1][0], $parts[1]), $parts[2])
        ) {
            throw new PermissionDenied();
        }
    }

    /**
     * Checks the origin of a JSON mutation without requiring a cookie proof
     */
    public function assertJsonMutation(Request $request, ?string $method = null): void
    {
        $this->assertMutationOrigin($request, $method ?? $request->getMethod());
        $type = $request->headers->all('Content-Type');
        if (
            count($type) !== 1 || preg_match('/\Aapplication\/json(?:[ \t]*;[ \t]*charset=utf-8)?\z/i', $type[0]) !== 1
        ) {
            throw new PermissionDenied();
        }
    }

    /**
     * Reads a bounded body after the caller has checked the transport
     */
    public function boundedBody(#[SensitiveParameter] Request $request, int $limit): string
    {
        $body = stream_get_contents($request->getContent(true), $limit + 1);
        if ($body === false || strlen($body) > $limit) {
            throw new InvalidInput();
        }

        return $body;
    }

    /**
     * Checks an exact-origin POST with no request body
     */
    public function assertEmptyPost(Request $request): void
    {
        $this->assertMutationOrigin($request, 'POST');
        if ($request->headers->has('Content-Type') || fread($request->getContent(true), 1) !== '') {
            throw new InvalidInput();
        }
    }

    /**
     * Checks the fixed-width hexadecimal nonce format
     */
    private static function validNonce(#[SensitiveParameter] string $nonce): bool
    {
        return preg_match('/\A[0-9a-f]{64}\z/', $nonce) === 1;
    }

    /**
     * Verifies direct browser mutation provenance before reading input
     */
    private function assertMutationOrigin(Request $request, string $method): void
    {
        $this->assertDirectOrigin($request);
        $this->assertFetchMetadata($request);
        if (
            $request->getRealMethod() !== $method || $request->headers->all('Origin') !== [$this->origin]
            || str_contains($request->getRequestUri(), '?') || $request->headers->has('Content-Encoding')
            || $request->headers->has('Access-Control-Request-Method')
        ) {
            throw new PermissionDenied();
        }
    }

    /**
     * Rejects forwarded security context and enforces the configured HTTPS authority
     */
    private function assertDirectOrigin(Request $request): void
    {
        foreach (array_keys($request->headers->all()) as $header) {
            $untrusted = '/\A(?:forwarded|x-forwarded-.*|x-original-.*|x-http-method.*|x-method-override)\z/i';
            if (preg_match($untrusted, $header) === 1) {
                throw new PermissionDenied();
            }
        }

        if (
            $request->headers->all('Host') !== [substr($this->origin, strlen('https://'))]
            || $request->getSchemeAndHttpHost() !== $this->origin
        ) {
            throw new PermissionDenied();
        }
    }

    /**
     * Checks optional browser provenance headers without treating a missing header as proof
     */
    private function assertFetchMetadata(Request $request): void
    {
        $allowed = [
            'Sec-Fetch-Site' => ['same-origin'],
            'Sec-Fetch-Mode' => ['cors', 'same-origin'],
            'Sec-Fetch-Dest' => ['empty']
        ];
        foreach ($allowed as $name => $values) {
            $headers = $request->headers->all($name);
            if ($headers !== [] && (count($headers) !== 1 || !in_array($headers[0], $values, true))) {
                throw new PermissionDenied();
            }
        }

        if ($request->headers->has('Sec-Fetch-User')) {
            throw new PermissionDenied();
        }
    }

    /**
     * Creates a signature over distinct nonce, origin and expiry fields
     */
    private function sign(#[SensitiveParameter] string $nonce, string $expires): string
    {
        return hash_hmac('sha256', 'account-csrf-v1|'.$this->origin.'|'.$nonce.'|'.$expires, $this->key);
    }
}
