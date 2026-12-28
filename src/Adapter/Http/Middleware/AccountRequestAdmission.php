<?php

declare(strict_types=1);

namespace App\Adapter\Http\Middleware;

use App\Adapter\Http\Input\Account\AccountAuthOperation;
use App\Adapter\Http\Input\AccountForm;
use App\Adapter\Http\Response\AccountResponse;
use App\Adapter\Security\Access\AccountAuthAttempts;
use App\Adapter\Security\Access\CookieMutationAdmission;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\Common\Adapter\Http\Symfony\EventSubscriber\SymfonyValidationSubscriber;
use Fight\Common\Adapter\Validation\PublicFormValidationFailed;
use Fight\Common\Application\Attribute\JsonBody;
use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Error\Exception\InvalidInput;
use Fight\Common\Application\Validation\Exception\ValidationException;
use Fight\Common\Domain\Exception\DomainException;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use JsonException;
use SensitiveParameter;
use stdClass;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Throwable;

/**
 * Class AccountRequestAdmission
 *
 * Bounds JSON after Symfony authorization and preserves browser admission around Common validation
 */
final readonly class AccountRequestAdmission
{
    /**
     * Constructs AccountRequestAdmission
     */
    public function __construct(
        private CookieMutationAdmission $transport,
        private AccountAuthAttempts $attempts,
        private Clock $clock,
        private SymfonyValidationSubscriber $validation,
        private AccountResponse $responses
    ) {
    }

    /**
     * Applies host admission after Symfony 8.1 controller attributes run at priority -10000
     */
    #[AsEventListener(event: KernelEvents::CONTROLLER_ARGUMENTS, priority: -10001)]
    public function admit(ControllerArgumentsEvent $event): void
    {
        try {
            $this->prepare($event);
        } catch (Throwable $throwable) {
            $event->setController(fn (): JsonResponse => $this->responses->failure($throwable));
            $event->setArguments([]);
        }
    }

    /**
     * Checks the resolved Action's input before dispatch
     */
    public function prepare(ControllerArgumentsEvent $event): void
    {
        $declaration = $event->getAttributes(Validation::class)[0] ?? null;
        $form = $declaration?->formName();
        $request = $event->getRequest();
        if ($form === null && $event->getAttributes(JsonBody::class) === []) {
            // Invitation correction and session revocation bind their target inside the Action.
            return;
        }

        $peer = (string) $request->server->get('REMOTE_ADDR');
        $names = AccountForm::RULES['names'];
        if ($form === $names['change']) {
            $this->transport->assertJsonMutation($request, 'POST');
            $this->attempts->checkEndpoint(AccountAuthOperation::CHANGE_PASSWORD, $peer);
            $limit = 32768;
        } elseif (
            $form !== null || $request->attributes->get('_account_no_bearer_method') === $request->getRealMethod()
        ) {
            $this->transport->assertMutation($request, $this->clock->now()->getTimestamp());
            $limit = $form === $names['activation'] || $form === $names['completion'] ? 32768 : 2048;
        } else {
            $this->transport->assertJsonMutation($request);
            $limit = 4096;
        }

        $body = $this->transport->boundedBody($request, $limit);
        if ($form === null) {
            $this->validation->validateControllerArguments($event);

            return;
        }

        // Until the nested-value feedback decision, keep the existing parser for named forms only.
        // Common validates that field map and projects public errors without reading exported files.
        $input = self::browserForm($body, $declaration);
        if (
            $form === $names['completion'] && is_string($input['credential'] ?? null)
            && strlen($input['credential']) > AccountForm::RULES['max']['reset']
        ) {
            throw new InvalidInput();
        }

        $request->request->replace($input);
        try {
            $this->validation->validateControllerArguments($event);
        } catch (PublicFormValidationFailed $failure) {
            // Public password feedback must not mask invalid private email spelling.
            if (
                $form === $names['login'] && !isset($failure->getErrors()['email'])
                && is_string($input['email'] ?? null)
            ) {
                self::email($input['email']);
            }

            throw $failure;
        } catch (ValidationException) {
            throw new InvalidInput();
        }

        switch ($form) {
            case $names['login']:
            case $names['request']:
                $email = self::email($request->request->getString('email'));
                if ($form === $names['request']) {
                    $this->attempts->checkEndpoint(AccountAuthOperation::RESET_REQUEST, $peer, $email);
                } else {
                    $this->attempts->checkEndpoint(AccountAuthOperation::LOGIN, $peer);
                }

                break;
            case $names['activation']:
                $this->attempts->checkEndpoint(AccountAuthOperation::ACTIVATE, $peer);
                break;
            case $names['completion']:
                $this->attempts->checkEndpoint(AccountAuthOperation::RESET_COMPLETE, $peer);
                break;
        }
    }

    /**
     * Decodes the existing named-form JSON object, including wrong-type values that reach field rules
     *
     * @return array<string, mixed>
     */
    private static function browserForm(#[SensitiveParameter] string $body, Validation $declaration): array
    {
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

        $input = get_object_vars($json);
        if (array_diff_key($input, array_flip(array_column($declaration->rules(), 'field'))) !== []) {
            throw new InvalidInput();
        }

        /** @var array<string, mixed> $input */
        return $input;
    }

    /**
     * Requires one canonical email spelling
     */
    private static function email(#[SensitiveParameter] string $raw): EmailAddress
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
}
