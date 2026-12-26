<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api\V1\Validations;

use App\Adapter\Http\Input\Account\AccountAuthInput;
use App\Adapter\Http\Input\Account\NewPasswordPolicy;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use ProjectTooling\OpenApi\OpenApiResponse;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Class ReadValidationResponder
 *
 * Publishes only the account form rules the packed client can safely evaluate
 */
final class ReadValidationResponder
{
    /**
     * Returns content-versioned shape rules, not account state or the full API specification
     */
    #[OpenApiResponse('account_form_schema', 'Form', [400, 403, 404, 500])]
    public function respond(string $formName): JsonResponse
    {
        $fields = match ($formName) {
            'login' => [
                'email'    => $this->email(),
                'password' => $this->field('password', 1, AccountAuthInput::LIMITS['existing_password'])
            ],
            'password_reset_request' => ['email' => $this->email()],
            // Link credentials are supplied by the package service, not by the browser form.
            'invitation_activation', 'password_reset_completion' => $this->replacement(),
            'password_change' => [
                'current_password' => $this->field('currentPassword', 1, AccountAuthInput::LIMITS['existing_password']),
                ...$this->replacement()
            ],
            default => throw new ResourceNotFound(),
        };
        $schema = ['schema_version' => 1, 'form_name' => $formName, 'fields' => $fields];
        $schema['revision'] = hash('sha256', json_encode($schema, JSON_THROW_ON_ERROR));

        return new JsonResponse(['status' => 'success', 'data' => $schema], headers: ['Cache-Control' => 'no-store']);
    }

    /**
     * Projects only the supported email shape rules
     *
     * @return array<string, mixed>
     */
    private function email(): array
    {
        return $this->field('email', 1, AccountAuthInput::LIMITS['email']);
    }

    /**
     * Projects the shared replacement and exact confirmation rules
     *
     * @return array<string, array<string, mixed>>
     */
    private function replacement(): array
    {
        ['min' => $min, 'max' => $max] = NewPasswordPolicy::RULES;
        $password = $this->field('password', $min, $max);
        $confirmation = $this->field('passwordConfirmation', $min, $max);
        $confirmation['rules'][] = [
            'type'       => 'Same',
            'args'       => ['password'],
            'message'    => 'The passwords must match.',
            'depends_on' => ['password']
        ];

        return ['password' => $password, 'password_confirmation' => $confirmation];
    }

    /**
     * Maps a required bounded text field to the public rule vocabulary
     *
     * @return array{client_field: string, rules: list<array{
     *     type: string, args: list<string>, message: string, depends_on: list<string>
     * }>}
     */
    private function field(string $name, int $min, int $max): array
    {
        return ['client_field' => $name, 'rules' => [
            ['type' => 'Required', 'args' => [], 'message' => 'Enter your '.$name.'.', 'depends_on' => []],
            ['type' => 'Type', 'args' => ['string'], 'message' => 'Enter text.', 'depends_on' => []],
            [
                'type'       => 'MinLength',
                'args'       => [(string) $min],
                'message'    => $min === 1 ? 'Enter your '.$name.'.' : 'Enter at least '.$min.' characters.',
                'depends_on' => []
            ],
            [
                'type'       => 'MaxLength',
                'args'       => [(string) $max],
                'message'    => 'Enter no more than '.$max.' characters.',
                'depends_on' => []
            ]
        ]];
    }
}
