<?php

declare(strict_types=1);

namespace App\Adapter\Http\Input\Account;

use App\Adapter\Http\Input\AccountForm;
use App\Adapter\Security\Access\AccountAuthAttempts;
use App\Adapter\Security\Access\CookieMutationAdmission;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Validation\Exception\ValidationException;
use Fight\Common\Application\Validation\ValidationService;
use Fight\Common\Domain\Exception\DomainException;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use JsonException;
use SensitiveParameter;
use stdClass;
use Symfony\Component\HttpFoundation\Request;

/**
 * Class AccountAuthInput
 *
 * Admits bounded JSON requests and maps violations to safe account errors.
 */
final readonly class AccountAuthInput
{
    private const int CREDENTIAL_BODY_LIMIT = 32768;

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
    }

    /**
     * Validates the admitted JSON body against the resolved Action's rules
     */
    public function prepare(#[SensitiveParameter] Request $request, Validation $declaration): void
    {
        $form = $declaration->formName();
        $peer = (string) $request->server->get('REMOTE_ADDR');
        if ($form === AccountForm::RULES['names']['change']) {
            $this->transport->assertJsonMutation($request);
            $this->attempts->checkEndpoint(AccountAuthOperation::CHANGE_PASSWORD, $peer);
            $request->request->replace($this->validate(
                $this->decode($request, self::CREDENTIAL_BODY_LIMIT),
                $declaration
            ));

            return;
        }

        $body = match ($form) {
            AccountForm::RULES['names']['activation'], AccountForm::RULES['names']['completion'] => $this->object(
                $request,
                self::CREDENTIAL_BODY_LIMIT
            ),
            AccountForm::RULES['names']['login'], AccountForm::RULES['names']['request'] => $this->object($request),
            default => $this->protectedBody($request),
        };
        if (
            $form === AccountForm::RULES['names']['completion'] && is_string($body->credential ?? null)
            && strlen($body->credential) > AccountForm::RULES['max']['reset']
        ) {
            throw new InvalidInput();
        }

        try {
            $input = $this->validate($body, $declaration);
        } catch (FormValidationFailed $formValidationFailed) {
            // A browser field error cannot mask invalid private email syntax or spelling.
            if (
                $form === AccountForm::RULES['names']['login'] && !isset($formValidationFailed->fields['body.email'])
                && is_string($body->email ?? null)
            ) {
                $this->email($body->email);
            }

            throw $formValidationFailed;
        }

        $activation = $form === AccountForm::RULES['names']['activation'];
        if ($form === AccountForm::RULES['names']['login'] || $form === AccountForm::RULES['names']['request']) {
            /** @var string $email */
            $email = $input['email'];
            $canonical = $this->email($email);
            if ($form === AccountForm::RULES['names']['request']) {
                $this->attempts->checkEndpoint(AccountAuthOperation::RESET_REQUEST, $peer, $canonical);
            } else {
                $this->attempts->checkEndpoint(AccountAuthOperation::LOGIN, $peer);
            }
        } elseif ($activation || $form === AccountForm::RULES['names']['completion']) {
            /** @var string $userId */
            $userId = $input['user_id'];
            UserId::fromString($userId);
            $this->attempts->checkEndpoint(
                $activation ? AccountAuthOperation::ACTIVATE : AccountAuthOperation::RESET_COMPLETE,
                $peer
            );
        }

        $request->request->replace($input);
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
     * Reads a bounded bearer-route mutation without accepting cookie authority
     */
    public function protectedBody(#[SensitiveParameter] Request $request): stdClass
    {
        $this->transport->assertJsonMutation($request, $request->getMethod());

        return $this->decode($request, 4096);
    }

    /**
     * Enforces the operation's declared rules against the original admitted JSON object
     *
     * @return array<string, mixed>
     */
    public function validate(#[SensitiveParameter] stdClass $body, Validation $declaration): array
    {
        $input = get_object_vars($body);
        $rules = $declaration->rules();
        if (array_diff_key($input, array_flip(array_column($rules, 'field'))) !== []) {
            throw new InvalidInput();
        }

        try {
            $this->validation->validate($input, $rules);
        } catch (ValidationException $validationException) {
            $formName = $declaration->formName();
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

        if (strlen($raw) > AccountForm::RULES['max']['email'] || $email->canonical() !== $raw) {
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
