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
use Fight\Common\Application\Validation\Data\JsonObjectDecoder;
use Fight\Common\Domain\Exception\DomainException;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use SensitiveParameter;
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
        if ($declaration === null || $event->getAttributes(JsonBody::class) === []) {
            // Invitation correction and session revocation bind their target inside the Action.
            return;
        }

        $form = $declaration->formName();
        $request = $event->getRequest();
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
        try {
            $this->validation->validateControllerArguments($event);
        } catch (PublicFormValidationFailed $publicFormValidationFailed) {
            if ($form === $names['login'] && !isset($publicFormValidationFailed->getErrors()['email'])) {
                // Common only populates the request bag on success. The email passed its declared rules.
                /** @var array{email: string} $input */
                $input = JsonObjectDecoder::decode($body);
                self::email($input['email']);
            }

            throw $publicFormValidationFailed;
        }

        switch ($form) {
            case $names['login']:
                self::email($request->request->getString('email'));
                $this->attempts->checkEndpoint(AccountAuthOperation::LOGIN, $peer);
                break;
            case $names['request']:
                $email = self::email($request->request->getString('email'));
                $this->attempts->checkEndpoint(AccountAuthOperation::RESET_REQUEST, $peer, $email);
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
