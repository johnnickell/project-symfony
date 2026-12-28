<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Account;

use App\Adapter\Http\Action\Api\V1\Auth\ActivateInvitationAction;
use App\Adapter\Http\Action\Api\V1\Auth\LoginAction;
use App\Adapter\Http\Action\Api\V1\Auth\Password\ChangePasswordAction;
use App\Adapter\Http\Action\Api\V1\Auth\PasswordReset\CompletePasswordResetAction;
use App\Adapter\Http\Action\Api\V1\Auth\PasswordReset\RequestPasswordResetAction;
use App\Adapter\Http\Action\Api\V1\Auth\RefreshAction;
use App\Adapter\Http\Action\Api\V1\Invitations\IssueInvitationAction;
use App\Adapter\Http\Action\Api\V1\Users\Sessions\RevokeUserSessionAction;
use App\Adapter\Http\Input\Account\AccountAuthOperation;
use App\Adapter\Http\Middleware\AccountRequestAdmission;
use App\Adapter\Http\Response\AccountResponse;
use App\Adapter\Persistence\Access\DbalAccountAuthAttempts;
use App\Adapter\Security\Access\AccountAuthAttempts;
use App\Adapter\Security\Access\AccountCookies;
use App\Adapter\Security\Access\CookieMutationAdmission;
use App\Tests\Fixture\Account\AccountActionFixture;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\Common\Adapter\Http\Error\SafeHttpDiagnostics;
use Fight\Common\Adapter\Http\Error\SafeHttpErrorPolicy;
use Fight\Common\Adapter\Validation\PublicFormValidationFailed;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Error\Exception\PermissionDenied;
use Fight\Common\Application\Error\Exception\RateLimitExceeded;
use Fight\Common\Application\Validation\Exception\ValidationException;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;

/**
 * Tests the early browser transport and bounded admission contracts
 */
#[CoversClass(AccountAuthAttempts::class)]
#[CoversClass(AccountRequestAdmission::class)]
#[CoversClass(AccountAuthOperation::class)]
#[CoversClass(CookieMutationAdmission::class)]
#[CoversClass(DbalAccountAuthAttempts::class)]
final class AccountRequestAdmissionTest extends TestCase
{
    private const string ORIGIN = 'https://symfony.example.test';

    private const int NOW = 1_800_000_000;

    /**
     * Leaves administrative session revocation's ordered body handling inside the Action
     */
    public function testLeavesAdministrativeSessionInputToTheAction(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('executeStatement');
        $admission = new CookieMutationAdmission(self::ORIGIN, str_repeat('s', 64));
        $request = Request::create('/api/v1/users/user/sessions/session', 'DELETE', content: '{');
        $event = $this->event($request, RevokeUserSessionAction::class);
        $controller = $event->getController();

        $this->input($db, $admission)->admit($event);

        self::assertSame($controller, $event->getController());
        self::assertSame([], $request->request->all());
    }

    /**
     * Rejects unexpected numeric keys in a declared JSON body
     */
    public function testValidatedMutationRejectsNumericKeys(): void
    {
        $admission = new CookieMutationAdmission(self::ORIGIN, str_repeat('s', 64));
        $input = $this->input($this->createStub(Connection::class), $admission);
        $request = $this->request($admission, '{"mode":"ordinary","0":"unexpected"}');
        $this->expectException(InvalidInput::class);
        $input->prepare($this->event($request, IssueInvitationAction::class));
    }

    /**
     * Rejects malformed or overbroad login bodies before recording attempts
     */
    #[DataProvider('invalidLoginBodies')]
    public function testRejectsInvalidLoginBody(string $body, bool $fieldFeedback = false): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('executeStatement');
        $admission = new CookieMutationAdmission(self::ORIGIN, str_repeat('k', 32));
        try {
            $event = $this->event($this->request($admission, $body), LoginAction::class);
            $this->input($db, $admission)->prepare($event);
            self::fail('Invalid login was accepted.');
        } catch (InvalidInput | ValidationException $failure) {
            self::assertSame($fieldFeedback, $failure instanceof PublicFormValidationFailed);
        }
    }

    /**
     * Returns generic feedback when a login field contains a nested value
     */
    public function testRejectsNestedLoginValueWithoutFieldFeedback(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('executeStatement');
        $admission = new CookieMutationAdmission(self::ORIGIN, str_repeat('k', 32));
        $request = $this->request($admission, '{"email":"a@example.test","password":["text"],"remember":false}');
        $event = $this->event($request, LoginAction::class);

        $this->input($db, $admission)->admit($event);

        $response = ($event->getController())();
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('{"status":"fail","data":{"message":"Invalid input."}}', $response->getContent());
    }

    /**
     * Supplies malformed JSON, wrong shapes, noncanonical email and unexpected credentials
     *
     * @return iterable<string, array{string, 1?: bool}>
     */
    public static function invalidLoginBodies(): iterable
    {
        yield 'too many bytes' => [str_repeat(' ', 2049)];
        yield 'malformed' => ['{'];
        yield 'not an object' => ['[]'];
        yield 'duplicate escaped key' => [
            '{"email":"a@example.test","password":"first","p\\u0061ssword":"last","remember":false}'
        ];
        yield 'extra credentials' => ['{"email":"a@example.test","password":"test","remember":false,"token":"extra"}'];
        yield 'invalid address' => ['{"email":"broken-address","password":"test","remember":false}'];
        yield 'not canonical' => ['{"email":"A@example.test","password":"test","remember":false}'];
        yield 'wrong remember type' => ['{"email":"a@example.test","password":"test","remember":0}'];
        $longPassword = str_repeat('ü', 129);
        yield 'visible password length failure' => [
            '{"email":"a@example.test","password":"'.$longPassword.'","remember":false}',
            true
        ];
        yield 'password error cannot mask noncanonical email' => [
            '{"email":"A@example.test","password":"","remember":false}'
        ];
    }

    /**
     * Rejects ambiguous, mistargeted and overlong credential forms
     */
    #[DataProvider('invalidCredentialFields')]
    public function testRejectsInvalidCredentials(string $operation, string $body, bool $fieldFeedback = false): void
    {
        $db = $this->createStub(Connection::class);
        $db->method('transactional')->willReturnCallback(static fn (callable $work): mixed => $work($db));
        $db->method('fetchOne')->willReturn('[]');
        $transport = new CookieMutationAdmission(self::ORIGIN, str_repeat('k', 32));
        $input = $this->input($db, $transport);
        $request = $this->request($transport, $body);
        try {
            $action = match ($operation) {
                'request' => RequestPasswordResetAction::class,
                'change' => ChangePasswordAction::class,
                'activate' => ActivateInvitationAction::class,
                default => CompletePasswordResetAction::class,
            };
            $input->prepare($this->event($request, $action));
            self::fail('Invalid credential form was accepted.');
        } catch (InvalidInput | ValidationException $failure) {
            self::assertSame($fieldFeedback, $failure instanceof PublicFormValidationFailed);
        }
    }

    /**
     * Supplies invalid schemas without using real credentials
     *
     * @return iterable<array{string, string, 2?: bool}>
     */
    public static function invalidCredentialFields(): iterable
    {
        $fields = [
            'user_id'               => '01234567-0123-4123-8123-0123456789ab',
            'credential'            => 'synthetic',
            'password'              => 'NewPass1!',
            'password_confirmation' => 'NewPass1!'
        ];
        yield ['request', '{"email":"x@example.test","remember":true}'];
        $mismatch = ['password' => 'Mismatch1!'] + $fields;
        yield ['reset', json_encode(['credential' => str_repeat('ä', 2049)] + $mismatch, JSON_THROW_ON_ERROR)];
        yield ['activate', json_encode(['credential' => str_repeat('ä', 513)] + $fields, JSON_THROW_ON_ERROR)];
        yield ['activate', json_encode(['user_id' => str_repeat('x', 36)] + $mismatch, JSON_THROW_ON_ERROR)];
        yield ['reset', json_encode($mismatch, JSON_THROW_ON_ERROR), true];
        $short = ['password' => 'Short1!', 'password_confirmation' => 'Short1!'] + $fields;
        yield ['reset', json_encode($short, JSON_THROW_ON_ERROR), true];
        $change = ['current_password' => 'test', 'target' => 'extra'] + array_slice($fields, 2);
        yield ['change', json_encode($change, JSON_THROW_ON_ERROR)];
    }

    /**
     * Rejects the wrong origin, alternate authority or invalid proof before input parsing
     */
    #[DataProvider('untrustedHeaders')]
    public function testRejectsInvalidTransport(string $name, string $value): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('executeStatement');
        $admission = new CookieMutationAdmission(self::ORIGIN, str_repeat('k', 32));
        $request = $this->request($admission, '{');
        $request->headers->set($name, $value);
        $this->expectException(PermissionDenied::class);

        $this->input($db, $admission)->prepare($this->event($request, LoginAction::class));
    }

    /**
     * Lists browser inputs that cannot establish trust
     *
     * @return iterable<string, array{string, string}>
     */
    public static function untrustedHeaders(): iterable
    {
        yield 'foreign origin' => ['Origin', 'https://other.example.test'];
        yield 'fetch metadata' => ['Sec-Fetch-Mode', 'navigate'];
        yield 'forwarded scheme' => ['X-Forwarded-Proto', 'https'];
        yield 'bearer alternative' => ['Authorization', 'Bearer test'];
        yield 'expired proof' => ['X-CSRF-Proof', '1799999999.'.str_repeat('0', 64)];
        yield 'duplicate nonce' => ['Cookie', AccountCookies::NONCE.'=a; '.AccountCookies::NONCE.'=b'];
    }

    /**
     * Rejects a refresh credential in JSON before admission or lifecycle work
     */
    public function testRejectsBodyAuthorityOnCookieEndpoints(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('executeStatement');
        $admission = new CookieMutationAdmission(self::ORIGIN, str_repeat('k', 32));
        $this->expectException(InvalidInput::class);

        $request = $this->request($admission, '{"refresh":"test"}');
        $this->input($db, $admission)->prepare($this->event($request, RefreshAction::class));
    }

    /**
     * Uses independent HMAC-scoped admission buckets for login network and endpoint
     */
    public function testAdmitsCanonicalBoundedLogin(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('transactional')->willReturnCallback(static fn (callable $work): mixed => $work($db));
        $db->method('fetchOne')->willReturn('[1799999099,1799999100,1799999101]');
        $keys = [];
        $db->expects($this->exactly(2))->method('update')->willReturnCallback(static function (
            string $table,
            array $data,
            array $where
        ) use (&$keys): int {
            self::assertSame('authentication_attempt_buckets', $table);
            self::assertSame('[1799999101,1800000000]', $data['attempts']);
            self::assertSame(self::NOW + 900, $data['expires_at']);
            $keys[] = $where['bucket'];

            return 1;
        });
        $admission = new CookieMutationAdmission(self::ORIGIN, str_repeat('k', 32));
        $password = ' '.str_repeat('ü', 126).' ';
        $body = ['email' => 'test@example.test', 'password' => $password, 'remember' => false];
        $request = $this->request($admission, json_encode($body, JSON_THROW_ON_ERROR));
        $this->input($db, $admission)->prepare($this->event($request, LoginAction::class));
        self::assertSame($body, $request->request->all());
        $key = str_repeat('a', 64);
        $expected = [
            hash_hmac('sha256', 'endpoint:login', $key),
            hash_hmac('sha256', 'network:login:'.inet_pton('192.0.2.1'), $key)
        ];
        sort($expected, SORT_STRING);
        self::assertSame($expected, $keys);
    }

    /**
     * Charges the private canonical-email bucket on the first allowed attempt
     */
    public function testAllowsAndChargesCanonicalEmail(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('transactional')->willReturnCallback(static fn (callable $work): mixed => $work($db));
        $db->method('fetchOne')->willReturn('[]');
        $key = str_repeat('a', 64);
        $db->expects($this->once())->method('update')->with(
            'authentication_attempt_buckets',
            ['attempts' => '[1800000000]', 'expires_at' => 1_800_000_900],
            ['bucket' => hash_hmac('sha256', 'email:test@example.test', $key)]
        );
        $attempts = new AccountAuthAttempts(new DbalAccountAuthAttempts($db, $this->clock()), $key);

        self::assertTrue($attempts->allows(EmailAddress::fromString('Test@example.test')));
    }

    /**
     * Keeps canonical-email exhaustion private and leaves the admitted history unchanged
     */
    public function testDoesNotAllowSixthEmailAttempt(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('transactional')->willReturnCallback(static fn (callable $work): mixed => $work($db));
        $db->method('fetchOne')->willReturn('[1799999101,1799999102,1799999103,1799999104,1799999105]');
        $db->expects($this->never())->method('update');
        $attempts = new AccountAuthAttempts(new DbalAccountAuthAttempts($db, $this->clock()), str_repeat('a', 64));

        self::assertFalse($attempts->allows(EmailAddress::fromString('test@example.test')));
    }

    /**
     * Refuses an endpoint with no valid server-supplied peer
     */
    public function testRefusesInvalidPeer(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('executeStatement');
        $attempts = new AccountAuthAttempts(new DbalAccountAuthAttempts($db, $this->clock()), str_repeat('a', 64));
        $this->expectException(RateLimitExceeded::class);

        $attempts->checkEndpoint(AccountAuthOperation::REFRESH, '');
    }

    /**
     * Does not configure email pseudonymization with an invalid key
     */
    public function testRejectsMisconfiguredKey(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $attempts = new DbalAccountAuthAttempts($this->createStub(Connection::class), $this->clock());
        new AccountAuthAttempts($attempts, 'invalid');
    }

    /**
     * Makes the selected Action declaration available when no controller has been resolved.
     *
     * @phpstan-param class-string $action
     */
    private function event(Request $request, string $action): ControllerArgumentsEvent
    {
        $controller = new ReflectionClass($action)->newInstanceWithoutConstructor();

        return AccountActionFixture::event([$controller, 'handle'], $request);
    }

    /**
     * Builds the real request gate around the supplied admission storage port
     */
    private function input(Connection $connection, CookieMutationAdmission $admission): AccountRequestAdmission
    {
        $clock = $this->clock();
        $attempts = new AccountAuthAttempts(new DbalAccountAuthAttempts($connection, $clock), str_repeat('a', 64));

        return AccountActionFixture::admission($admission, $attempts, $clock, new AccountResponse(
            new AccountCookies(),
            $clock,
            new SafeHttpErrorPolicy(),
            $this->createStub(SafeHttpDiagnostics::class)
        ));
    }

    /**
     * Provides the clock for CSRF and rolling limits
     */
    private function clock(): Clock
    {
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('@'.self::NOW));

        return $clock;
    }

    /**
     * Makes an admitted synthetic HTTPS-shaped authentication request
     */
    private function request(CookieMutationAdmission $admission, string $body): Request
    {
        $nonce = str_repeat('a', 64);

        return Request::create(self::ORIGIN.'/api/v1/auth/login', 'POST', server: [
            'CONTENT_TYPE'      => 'application/json',
            'HTTP_ORIGIN'       => self::ORIGIN,
            'HTTP_COOKIE'       => AccountCookies::NONCE.'='.$nonce,
            'HTTP_X_CSRF_PROOF' => $admission->issueProof($nonce, self::NOW)['proof'],
            'REMOTE_ADDR'       => '192.0.2.1'
        ], content: $body);
    }
}
