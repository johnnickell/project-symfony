<?php

declare(strict_types=1);

namespace App\Tests\Fixture\Account;

use App\Adapter\Http\Responder\Api\V1\Validations\ReadValidationResponder;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Supplies private schema files to the real HTTP reader without a prepared runtime
 */
trait PublicFormSchemaFixture
{
    /**
     * Supplies only the fields and messages exercised by the HTTP Unit tests
     */
    private function validationResponder(): ReadValidationResponder
    {
        $email = [
            'client_field' => 'email',
            'rules'        => [['type' => 'Required', 'args' => [], 'message' => 'Enter your email.', 'depends_on' => []]]
        ];
        $minLength = [
            'type'       => 'MinLength',
            'args'       => ['8'],
            'message'    => 'Enter at least 8 characters.',
            'depends_on' => []
        ];
        $passwords = [
            'password'              => ['client_field' => 'password', 'rules' => [$minLength]],
            'password_confirmation' => ['client_field' => 'passwordConfirmation', 'rules' => [
                $minLength,
                [
                    'type'       => 'Same',
                    'args'       => ['password'],
                    'message'    => 'The passwords must match.',
                    'depends_on' => ['password']
                ]
            ]]
        ];
        $existingPassword = [
            [
                'type'       => 'MaxLength',
                'args'       => ['128'],
                'message'    => 'Enter no more than 128 characters.',
                'depends_on' => []
            ],
            ['type' => 'Required', 'args' => [], 'message' => 'Enter your password.', 'depends_on' => []]
        ];
        $forms = [
            'login'                     => [
                'email'    => $email,
                'password' => ['client_field' => 'password', 'rules' => $existingPassword]
            ],
            'invitation_activation'     => $passwords,
            'password_reset_request'    => ['email' => $email],
            'password_reset_completion' => $passwords,
            'password_change'           =>
                ['current_password' => ['client_field' => 'currentPassword', 'rules' => [$existingPassword[0]]]]
                + $passwords
        ];
        $files = [];
        $directory = '/fixture/validations';
        foreach ($forms as $name => $fields) {
            $files[$directory.'/'.$name.'.validations.json'] = json_encode([
                'schema_version' => 1,
                'form_name'      => $name,
                'revision'       => str_repeat('a', 64),
                'fields'         => $fields
            ], JSON_THROW_ON_ERROR);
        }

        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('exists')->willReturnCallback(static fn (string $path): bool => isset($files[$path]));
        $filesystem->method('readFile')->willReturnCallback(static fn (string $path): string => $files[$path]);

        return new ReadValidationResponder($directory, $filesystem);
    }
}
