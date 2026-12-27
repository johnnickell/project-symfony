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
        'email'      => 254,
        'password'   => 128,
        'activation' => 512,
        'reset'      => 4096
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
        private ValidationService $validation = new ValidationService(),
        private PublicFormSchemas $forms = new PublicFormSchemas()
    ) {
        $this->passwordChanges = new WeakMap();
    }

    /**
     * Checks the canonical email, existing password and explicit remember choice
     *
     * @return array{email: string, password: string, remember: bool}
     */
    public function login(#[SensitiveParameter] Request $request, string $operation): array
    {
        $body = $this->object($request);
        try {
            /** @var array{email: string, password: string, remember: bool} $input */
            $input = $this->validateJsonBody($body, $operation);
            $this->email($input['email']);
        } catch (FormValidationFailed $formValidationFailed) {
            // A field error must not mask invalid server-only email syntax or spelling.
            if (!isset($formValidationFailed->fields['body.email']) && is_string($body->email ?? null)) {
                $this->email($body->email);
            }

            throw $formValidationFailed;
        }

        $this->attempts->checkEndpoint(AccountAuthOperation::LOGIN, (string) $request->server->get('REMOTE_ADDR'));

        return $input;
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
    public function resetRequest(#[SensitiveParameter] Request $request, string $operation): EmailAddress
    {
        /** @var array{email: string} $input */
        $input = $this->validateJsonBody($this->object($request), $operation);
        $email = $this->email($input['email']);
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
    public function redeem(#[SensitiveParameter] Request $request, string $operation, bool $activation): array
    {
        $body = $this->object($request, self::CREDENTIAL_BODY_LIMIT);
        if (!$activation && is_string($body->credential ?? null) && strlen($body->credential) > self::LIMITS['reset']) {
            throw new InvalidInput();
        }

        /** @var array{user_id: string, credential: string, password: string} $input */
        $input = $this->validateJsonBody($body, $operation);
        $id = UserId::fromString($input['user_id']);
        $this->attempts->checkEndpoint(
            $activation ? AccountAuthOperation::ACTIVATE : AccountAuthOperation::RESET_COMPLETE,
            (string) $request->server->get('REMOTE_ADDR')
        );

        return ['user' => $id, 'credential' => $input['credential'], 'password' => $input['password']];
    }

    /**
     * Validates a password change once per Request so the Action can reuse the admitted input
     *
     * @return array{current: string, password: string}
     */
    public function changePassword(#[SensitiveParameter] Request $request, string $operation): array
    {
        if (isset($this->passwordChanges[$request])) {
            return $this->passwordChanges[$request];
        }

        $this->transport->assertJsonMutation($request);
        $this->attempts->checkEndpoint(
            AccountAuthOperation::CHANGE_PASSWORD,
            (string) $request->server->get('REMOTE_ADDR')
        );
        /** @var array{current_password: string, password: string} $input */
        $input = $this->validateJsonBody($this->decode($request, self::CREDENTIAL_BODY_LIMIT), $operation);
        $passwords = ['current' => $input['current_password'], 'password' => $input['password']];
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
        $attribute = $entry->getAttributes(Validation::class)[0] ?? null;
        if ($attribute === null) {
            throw new LogicException('Declare JSON validation on '.$operation.'.');
        }

        $validation = $attribute->newInstance();
        $rules = $validation->rules();
        if (array_diff_key($input, array_flip(array_column($rules, 'field'))) !== []) {
            throw new InvalidInput();
        }

        try {
            $this->validation->validate($input, $rules);
        } catch (ValidationException $validationException) {
            $formName = $validation->formName();
            if ($formName !== null) {
                $fields = $this->forms->rejectedFields($formName, $validationException->getErrors());
                if ($fields !== []) {
                    throw new FormValidationFailed($fields);
                }
            }

            throw new InvalidInput();
        }

        return $input;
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

        if (strlen($raw) > self::LIMITS['email'] || $email->canonical() !== $raw) {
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
