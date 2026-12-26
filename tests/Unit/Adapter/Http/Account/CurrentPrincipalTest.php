<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Account;

use App\Adapter\Http\Action\Api\V1\Auth\ActivateInvitationAction;
use App\Adapter\Http\Action\Api\V1\Auth\LoginAction;
use App\Adapter\Http\Action\Api\V1\Auth\Password\ChangePasswordAction;
use App\Adapter\Http\Action\Api\V1\Auth\PasswordReset\CompletePasswordResetAction;
use App\Adapter\Http\Action\Api\V1\Auth\PasswordReset\RequestPasswordResetAction;
use App\Adapter\Http\Action\Api\V1\Me\GetCurrentUserAction;
use App\Adapter\Http\Action\Api\V1\Validations\ReadValidationAction;
use App\Adapter\Http\Input\Account\PublicFormSchemas;
use App\Adapter\Http\Responder\Api\V1\Me\GetCurrentUserResponder;
use App\Adapter\Http\Responder\Api\V1\Validations\ReadValidationResponder;
use App\Adapter\Http\Response\AccountResponse;
use App\Adapter\Http\Security\Account\AccountAccessJwt;
use App\Adapter\Http\Security\Account\AccountCookies;
use App\Adapter\Http\Security\Account\BearerAuthenticationContext;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use DateTimeImmutable;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\Authorization\AuthenticatedUserPrincipal;
use Fight\AccessControl\Domain\AccessControl\Authorization\Exception\PrincipalResolutionException;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalPermission;
use Fight\AccessControl\Domain\AccessControl\Authorization\PrincipalRole;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionId;
use Fight\AccessControl\Domain\AccessControl\Permission\PermissionName;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\User\PasswordHash;
use Fight\AccessControl\Domain\AccessControl\User\Query\GetUserById;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Adapter\Auth\Security\JwtDecoder;
use Fight\Common\Adapter\Auth\Security\JwtEncoder;
use Fight\Common\Adapter\Http\Error\SafeHttpDiagnostics;
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\AuthenticationRequired;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Proves current-principal admission and safe form reads against public response contracts
 */
#[CoversClass(BearerAuthenticationContext::class)]
#[CoversClass(AccountAccessJwt::class)]
#[CoversClass(CookieMutationAdmission::class)]
#[CoversClass(GetCurrentUserAction::class)]
#[CoversClass(GetCurrentUserResponder::class)]
#[CoversClass(ReadValidationAction::class)]
#[CoversClass(ReadValidationResponder::class)]
#[CoversClass(PublicFormSchemas::class)]
#[CoversClass(AccountResponse::class)]
final class CurrentPrincipalTest extends TestCase
{
    private const string ORIGIN = 'https://symfony.example.test';

    private const int NOW = 1_800_000_000;

    /**
     * Reads safe identity with current authority and never queries for an inadmissible principal
     */
    public function testUsesCurrentAuthorityForEachRead(): void
    {
        $user = self::user(new DateTimeImmutable('@'.self::NOW));
        $session = RefreshSessionId::generate();
        $permission = new PrincipalPermission(PermissionId::generate(), PermissionName::fromString('VIEW_DASHBOARD'));
        $role = new PrincipalRole(RoleId::generate(), RoleName::fromString('ROLE_USER'));
        $version = $user->getAuthenticationVersion();
        $responses = [
            new AuthenticatedUserPrincipal($user->getId(), $session, $version, [$role], [$permission]),
            new AuthenticatedUserPrincipal($user->getId(), $session, $version, [], [])
        ];
        $queries = $this->createMock(QueryBus::class);
        $queries->expects($this->exactly(2))->method('fetch')->with(self::callback(
            static fn ($query): bool => $query instanceof GetUserById && $query->getUserId()->equals($user->getId())
        ))->willReturn(UserView::fromUser($user));
        $action = new GetCurrentUserAction(
            new CookieMutationAdmission(self::ORIGIN, str_repeat('k', 32)),
            static function () use (&$responses): AuthenticatedUserPrincipal {
                return array_shift($responses) ?? throw new PrincipalResolutionException('Terminal session.');
            },
            $queries,
            new GetCurrentUserResponder(),
            $this->failures()
        );
        $request = Request::create(self::ORIGIN.'/api/v1/me');
        $response = $action->handle($request);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            'user_id'     => $user->getId()->toString(),
            'email'       => 'me@example.test',
            'roles'       => ['ROLE_USER'],
            'permissions' => ['VIEW_DASHBOARD']
        ], json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data']);
        $changed = $action->handle($request);
        $current = json_decode((string) $changed->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertSame(200, $changed->getStatusCode());
        self::assertSame([], $current['permissions']);
        $revoked = $action->handle($request);
        self::assertSame(401, $revoked->getStatusCode());
        self::assertSame([], $revoked->headers->getCookies());
    }

    /**
     * Matches one access credential to verified, transport-neutral request claims
     */
    public function testProvidesVerifiedContextForCurrentRequest(): void
    {
        $at = new DateTimeImmutable('@'.self::NOW);
        $user = UserId::generate();
        $session = RefreshSessionId::generate();
        $key = str_repeat('a', 64);
        $encoder = new AccountAccessJwt(new JwtEncoder($key), self::ORIGIN);
        $token = $encoder->encode([
            'iat'          => self::NOW,
            'sub'          => $user->toString(),
            'sid'          => $session->toString(),
            'auth_version' => 2,
            'type'         => 'access'
        ], $at->modify('+15 minutes'));
        $request = Request::create(self::ORIGIN.'/api/v1/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        $requests = new RequestStack();
        $requests->push($request);

        $context = new BearerAuthenticationContext(new JwtDecoder($key), $this->clock(), $requests, self::ORIGIN);
        $claims = $context->getAuthenticationContext();
        self::assertTrue($user->equals($claims->getUserId()));
        self::assertTrue($session->equals($claims->getRefreshSessionId()));
        self::assertSame(2, $claims->getAuthenticationVersion());
        $requests->pop();
        $this->expectException(AuthenticationRequired::class);
        $context->getAuthenticationContext();
    }

    /**
     * Rejects unsigned, wrongly timed and incomplete claims before principal lookup
     */
    #[DataProvider('invalidTokenCases')]
    public function testRejectsInvalidCredentials(string $case): void
    {
        $at = new DateTimeImmutable('@'.self::NOW);
        $request = Request::create(self::ORIGIN.'/api/v1/me');
        $key = str_repeat('a', 64);
        $claims = [
            'iat'          => self::NOW - ($case === 'expired' ? 900 : 0),
            'sub'          => $case === 'identity' ? 'not-a-user-id' : UserId::generate()->toString(),
            'sid'          => RefreshSessionId::generate()->toString(),
            'auth_version' => $case === 'version' ? '1' : 1,
            'type'         => 'access'
        ];
        $expiry = $case === 'expired' ? $at : $at->modify('+15 minutes');
        $encoder = new JwtEncoder($case === 'key' ? str_repeat('b', 64) : $key);
        $token = $encoder->encode($claims + [
            'iss' => $case === 'issuer' ? 'https://other.example.test' : self::ORIGIN,
            'aud' => $case === 'audience' ? 'another-api' : 'symfony-account-api',
            'jti' => $case === 'id' ? '' : str_repeat('c', 32),
            'nbf' => $case === 'not-before' ? self::NOW + 1 : $claims['iat']
        ], $expiry);
        $headers = $case === 'duplicate' ? ['Bearer a.b.c', 'Bearer a.b.c'] : ['Bearer '.$token];
        $request->headers->set('Authorization', $headers);
        $requests = new RequestStack();
        $requests->push($request);
        $this->expectException(AuthenticationRequired::class);

        $decoder = new BearerAuthenticationContext(new JwtDecoder($key), $this->clock(), $requests, self::ORIGIN);
        $decoder->getAuthenticationContext();
    }

    /**
     * Identifies distinct malformed credential or claim boundaries
     *
     * @return iterable<string, array{string}>
     */
    public static function invalidTokenCases(): iterable
    {
        $cases = ['duplicate', 'expired', 'version', 'identity', 'key', 'issuer', 'audience', 'id', 'not-before'];
        foreach ($cases as $case) {
            yield $case => [$case];
        }
    }

    /**
     * Does not present identity when the safe query cannot establish the same current user
     */
    #[DataProvider('missingSafeIdentity')]
    public function testRefusesMissingSafeQuery(bool $notFound): void
    {
        $principal = new AuthenticatedUserPrincipal(UserId::generate(), RefreshSessionId::generate(), 2, [], []);
        $queries = $this->createStub(QueryBus::class);
        if ($notFound) {
            $queries->method('fetch')->willThrowException(new ResourceNotFound());
        }

        $request = Request::create(self::ORIGIN.'/api/v1/me');
        $action = new GetCurrentUserAction(
            new CookieMutationAdmission(self::ORIGIN, str_repeat('k', 32)),
            static fn (): AuthenticatedUserPrincipal => $principal,
            $queries,
            new GetCurrentUserResponder(),
            $this->failures()
        );
        self::assertSame(401, $action->handle($request)->getStatusCode());
    }

    /**
     * Covers a disappeared identity and an invalid query result without an authority claim
     *
     * @return iterable<array{bool}>
     */
    public static function missingSafeIdentity(): iterable
    {
        yield [true];
        yield [false];
    }

    /**
     * Serves a bounded form contract without accepting extra request data
     */
    public function testOnlyPublishesSafeVersionedLoginRules(): void
    {
        $action = new ReadValidationAction(
            new CookieMutationAdmission(self::ORIGIN, str_repeat('k', 32)),
            new ReadValidationResponder($this->publicForms()),
            $this->failures()
        );
        $url = self::ORIGIN.'/api/v1/validations/login';
        $valid = $action->handle(Request::create($url), 'login');
        self::assertSame(200, $valid->getStatusCode());
        $data = json_decode((string) $valid->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertSame('login', $data['form_name']);
        self::assertSame(1, $data['schema_version']);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $data['revision']);
        self::assertSame(['email', 'password'], array_keys($data['fields']));
        self::assertSame(['128'], $data['fields']['password']['rules'][3]['args']);
        self::assertSame(400, $action->handle(Request::create($url.'?extra=1'), 'login')->getStatusCode());
        $foreign = Request::create($url, server: ['HTTP_ORIGIN' => 'https://other.example.test']);
        self::assertSame(403, $action->handle($foreign, 'login')->getStatusCode());
    }

    /**
     * Exposes only the applicable public password fields and exact confirmation dependency
     *
     * @phpstan-param list<string> $fields
     */
    #[DataProvider('publicCredentialForms')]
    public function testPublishesCredentialFormShape(string $form, array $fields): void
    {
        $action = new ReadValidationAction(
            new CookieMutationAdmission(self::ORIGIN, str_repeat('k', 32)),
            new ReadValidationResponder($this->publicForms()),
            $this->failures()
        );
        $request = Request::create(self::ORIGIN.'/api/v1/validations/'.$form);
        $response = $action->handle($request, $form);
        self::assertSame($fields === [] ? 404 : 200, $response->getStatusCode());
        if ($fields === []) {
            return;
        }

        $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
        self::assertSame($form, $data['form_name']);
        self::assertSame($fields, array_keys($data['fields']));
        if (isset($data['fields']['password_confirmation'])) {
            $confirmation = $data['fields']['password_confirmation'];
            self::assertSame('passwordConfirmation', $confirmation['client_field']);
            self::assertSame(['password'], $confirmation['rules'][4]['depends_on']);
            self::assertSame(['password'], $confirmation['rules'][4]['args']);
        }
    }

    /**
     * Maps the public credential form names to expected field names
     *
     * @return iterable<array{string, list<string>}>
     */
    public static function publicCredentialForms(): iterable
    {
        yield ['password_reset_request', ['email']];
        // Link-based forms only bind the entered passwords; the service supplies the proof separately.
        yield ['invitation_activation', ['password', 'password_confirmation']];
        yield ['password_reset_completion', ['password', 'password_confirmation']];
        yield ['password_change', ['current_password', 'password', 'password_confirmation']];
        yield ['private', []];
    }

    /**
     * Creates a synthetic active account for safe identity projection
     */
    private static function user(DateTimeImmutable $at): User
    {
        $user = User::invite(UserId::generate(), EmailAddress::fromString('me@example.test'), $at);
        $hash = PasswordHash::fromString('$2y$10$G5nBtFYwPecKJZV1/bvJI.xS5MN8F/8Dz2mvZRz5VKPc2S.LxLl5.');
        $user->activate($hash, $at);

        return $user;
    }

    /**
     * Provides stable admission time
     */
    private function clock(): Clock
    {
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('@'.self::NOW));

        return $clock;
    }

    /**
     * Uses the account wire failure profile without sharing request authority
     */
    private function failures(): AccountResponse
    {
        return new AccountResponse(
            new AccountCookies(),
            $this->clock(),
            new SafeHttpErrorPolicy(true),
            $this->createStub(SafeHttpDiagnostics::class)
        );
    }

    /**
     * Rejects publication of two declarations under one form name
     */
    public function testRejectsDuplicateFormName(): void
    {
        $this->expectException(LogicException::class);
        PublicFormSchemas::fromActions([LoginAction::class, LoginAction::class]);
    }

    /**
     * Keeps an unsupported server rule private even when its field is public
     */
    public function testKeepsServerOnlyFieldRulesPrivate(): void
    {
        $validation = new Validation(formName: 'login', rules: [
            ['field' => 'email', 'label' => 'Email', 'rules' => 'required|email']
        ]);
        self::assertSame([], PublicFormSchemas::rejectedFields($validation, [
            'email' => ['Email must be a valid email address']
        ]));
    }

    /**
     * Projects the same named declarations the container discovers
     *
     * @return array<string, array<string, array{client_field: string, rules: list<array{
     *     type: string, args: list<string>, message: string, depends_on: list<string>
     * }>}>>
     */
    private function publicForms(): array
    {
        return PublicFormSchemas::fromActions([
            ActivateInvitationAction::class,
            ChangePasswordAction::class,
            CompletePasswordResetAction::class,
            LoginAction::class,
            ReadValidationAction::class,
            RequestPasswordResetAction::class
        ]);
    }
}
