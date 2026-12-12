<?php

declare(strict_types=1);

namespace App\Adapter\Http\Input\Account;

use App\Adapter\Http\Security\Account\AccountAuthAttempts;
use App\Adapter\Http\Security\Account\CookieMutationAdmission;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Validation\Exception\ValidationException;
use Fight\Common\Application\Validation\ValidationService;
use Fight\Common\Domain\Exception\DomainException;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use JsonException;
use LogicException;
use ReflectionMethod;
use SensitiveParameter;
use stdClass;
use Symfony\Component\HttpFoundation\Request;
use WeakMap;

/**
 * Class AccountAuthInput
 *
 * Validates bounded browser authentication inputs before charging admission
 */
final readonly class AccountAuthInput
{
    public const array LIMITS = [
        'email'                 => 254,
        'existing_password'     => 128,
        'activation_credential' => 512,
        'reset_credential'      => 4096
    ];

    private const int CREDENTIAL_BODY_LIMIT = 32768;

    /** @var WeakMap<Request, array{current: string, password: string}> */
    private WeakMap $passwordChanges;

    /**
     * Constructs AccountAuthInput
     */
    public function __construct(
        private CookieMutationAdmission $transport,
        private AccountAuthAttempts $attempts,
        private Clock $clock,
        private ValidationService $validation = new ValidationService()
    ) {
        $this->passwordChanges = new WeakMap();
    }

    /**
     * Checks the canonical email, existing password and explicit remember choice
     *
     * @return array{email: string, password: string, remember: bool}
     */
    public function login(#[SensitiveParameter] Request $request): array
    {
        $input = $this->object($request);
        if (
            count(get_object_vars($input)) !== 3 || !is_string($input->email ?? null)
            || strlen($input->email) > self::LIMITS['email']
            || !is_string($input->password ?? null) || $input->password === ''
            || mb_strlen($input->password, 'UTF-8') > self::LIMITS['existing_password']
            || !is_bool($input->remember ?? null)
        ) {
            throw new InvalidInput();
        }

        $email = $this->email($input->email);
        $this->attempts->checkEndpoint(AccountAuthOperation::LOGIN, (string) $request->server->get('REMOTE_ADDR'));

        return ['email' => $email->canonical(), 'password' => $input->password, 'remember' => $input->remember];
    }

    /**
     * Rejects alternate credentials and request fields on refresh and logout
     */
    public function emptyMutation(Request $request, AccountAuthOperation $operation): void
    {
        if (get_object_vars($this->object($request)) !== []) {
            throw new InvalidInput();
        }

        $this->attempts->checkEndpoint($operation, (string) $request->server->get('REMOTE_ADDR'));
    }

    /**
     * Validates a reset request by canonical email without asking whether it exists
     */
    public function resetRequest(#[SensitiveParameter] Request $request): EmailAddress
    {
        $input = $this->object($request);
        $raw = $input->email ?? null;
        if (count(get_object_vars($input)) !== 1 || !is_string($raw) || strlen($raw) > self::LIMITS['email']) {
            throw new InvalidInput();
        }

        $email = $this->email($raw);
        $this->attempts->checkEndpoint(
            AccountAuthOperation::RESET_REQUEST,
            (string) $request->server->get('REMOTE_ADDR'),
            $email
        );

        return $email;
    }

    /**
     * Maps an invitation or reset possession proof and a confirmed replacement
     *
     * @return array{user: UserId, credential: string, password: string}
     */
    public function redeem(#[SensitiveParameter] Request $request, bool $activation): array
    {
        $input = $this->object($request, self::CREDENTIAL_BODY_LIMIT);
        $credential = $input->credential ?? null;
        $user = $input->user_id ?? null;
        if (
            count(get_object_vars($input)) !== 4 || !is_string($credential) || $credential === ''
            || ($activation && mb_strlen($credential, 'UTF-8') > self::LIMITS['activation_credential'])
            || (!$activation && strlen($credential) > self::LIMITS['reset_credential'])
            || !is_string($user) || strlen($user) !== 36
        ) {
            throw new InvalidInput();
        }

        $password = $this->confirmedPassword($input);
        try {
            $id = UserId::fromString($user);
        } catch (DomainException) {
            throw new InvalidInput();
        }

        $this->attempts->checkEndpoint(
            $activation ? AccountAuthOperation::ACTIVATE : AccountAuthOperation::RESET_COMPLETE,
            (string) $request->server->get('REMOTE_ADDR')
        );

        return ['user' => $id, 'credential' => $credential, 'password' => $password];
    }

    /**
     * Validates a password change once per Request so the Action can reuse the admitted input
     *
     * @return array{current: string, password: string}
     */
    public function changePassword(#[SensitiveParameter] Request $request): array
    {
        if (isset($this->passwordChanges[$request])) {
            return $this->passwordChanges[$request];
        }

        $this->transport->assertJsonMutation($request);
        $this->attempts->checkEndpoint(
            AccountAuthOperation::CHANGE_PASSWORD,
            (string) $request->server->get('REMOTE_ADDR')
        );
        $input = $this->decode($request, self::CREDENTIAL_BODY_LIMIT);
        $current = $input->current_password ?? null;
        if (
            count(get_object_vars($input)) !== 3 || !is_string($current) || $current === ''
            || mb_strlen($current, 'UTF-8') > self::LIMITS['existing_password']
        ) {
            throw new InvalidInput();
        }

        $passwords = ['current' => $current, 'password' => $this->confirmedPassword($input)];
        $this->passwordChanges[$request] = $passwords;

        return $passwords;
    }

    /**
     * Reads a bounded bearer-route mutation without accepting cookie authority
     */
    public function protectedMutation(#[SensitiveParameter] Request $request, string $method): stdClass
    {
        $this->transport->assertJsonMutation($request, $method);

        return $this->decode($request, 4096);
    }

    /**
     * Reads and validates a bearer-route mutation when no admission check separates those steps
     *
     * @return array<string, mixed>
     */
    public function validatedMutation(#[SensitiveParameter] Request $request, string $method, string $operation): array
    {
        return $this->validateJsonBody($this->protectedMutation($request, $method), $operation);
    }

    /**
     * Enforces the operation's declared rules against the original admitted JSON object
     *
     * @return array<string, mixed>
     */
    public function validateJsonBody(#[SensitiveParameter] stdClass $body, string $operation): array
    {
        $input = get_object_vars($body);
        $entry = ReflectionMethod::createFromMethodName($operation);
        $rules = $entry->getAttributes(Validation::class)[0] ?? null;
        if ($rules === null || $entry->getAttributes(JsonBody::class) === []) {
            throw new LogicException('Declare raw JSON validation on '.$operation.'.');
        }

        // Numeric JSON property names become integer array keys; neither input contract accepts them.
        foreach (array_keys($input) as $field) {
            if (!is_string($field)) {
                throw new InvalidInput();
            }
        }

        try {
            $this->validation->validate($input, $rules->newInstance()->rules());
        } catch (ValidationException) {
            throw new InvalidInput();
        }

        return $input;
    }

    /**
     * Validates shape and exact confirmation before passing on the original password
     */
    private function confirmedPassword(#[SensitiveParameter] stdClass $input): string
    {
        $password = $input->password ?? null;
        if (!is_string($password) || ($input->password_confirmation ?? null) !== $password) {
            throw new InvalidInput();
        }

        $length = mb_strlen($password, 'UTF-8');
        if ($length < NewPasswordPolicy::RULES['min'] || $length > NewPasswordPolicy::RULES['max']) {
            throw new InvalidInput();
        }

        return $password;
    }

    /**
     * Requires one canonical email spelling
     */
    private function email(#[SensitiveParameter] string $raw): EmailAddress
    {
        try {
            $email = EmailAddress::fromString($raw);
        } catch (DomainException) {
            throw new InvalidInput();
        }

        if ($email->canonical() !== $raw) {
            throw new InvalidInput();
        }

        return $email;
    }

    /**
     * Reads a JSON object only after the cookie proof is verified
     */
    private function object(#[SensitiveParameter] Request $request, int $limit = 2048): stdClass
    {
        $this->transport->assertMutation($request, $this->clock->now()->getTimestamp());

        return $this->decode($request, $limit);
    }

    /**
     * Decodes one bounded object with unique property names
     */
    private function decode(#[SensitiveParameter] Request $request, int $limit): stdClass
    {
        $body = stream_get_contents($request->getContent(true), $limit + 1);
        if ($body === false || strlen($body) > $limit) {
            throw new InvalidInput();
        }

        try {
            $json = json_decode($body, false, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidInput();
        }

        // PHP's decoder keeps the last value of duplicate keys, including escaped equivalents.
        $stringToken = <<<'REGEX'
            ~"(?:[^"\\]++|\\.)*+"(\s*:)?~s
            REGEX;
        if (
            !$json instanceof stdClass || preg_match_all($stringToken, $body, $tokens) === false
            || count(array_filter($tokens[1])) !== count(get_object_vars($json))
        ) {
            throw new InvalidInput();
        }

        return $json;
    }
}
