<?php

declare(strict_types=1);

namespace App\Adapter\Http\Input\Account;

use Fight\Common\Application\Attribute\Validation;
use Fight\Common\Application\Validation\RulesParser;
use LogicException;
use ReflectionMethod;

/**
 * Class PublicFormSchemas
 *
 * Projects named Action validation into the browser's supported account form vocabulary
 *
 * @phpstan-type Rule array{type: string, args: list<string>, message: string, depends_on: list<string>}
 * @phpstan-type Field array{client_field: string, rules: list<Rule>}
 * @phpstan-type Forms array<string, array<string, Field>>
 */
final class PublicFormSchemas
{
    private const array FIELDS = [
        'email'                 => 'email',
        'current_password'      => 'currentPassword',
        'password'              => 'password',
        'password_confirmation' => 'passwordConfirmation'
    ];

    /**
     * Collects the forms while building the Symfony container
     *
     * @param iterable $actions
     *
     * @phpstan-param iterable<class-string> $actions
     *
     * @return Forms
     */
    public static function fromActions(iterable $actions): array
    {
        $forms = [];
        foreach ($actions as $action) {
            $method = new ReflectionMethod($action, 'handle');
            $validation = ($method->getAttributes(Validation::class)[0] ?? null)?->newInstance();
            if ($validation === null || $validation->formName() === null) {
                continue;
            }

            $name = $validation->formName();
            if (isset($forms[$name])) {
                throw new LogicException('Duplicate public form name: '.$name);
            }

            $forms[$name] = [];
            foreach (self::publishedRules($validation) as $wire => $rules) {
                $forms[$name][$wire] = ['client_field' => self::FIELDS[$wire], 'rules' => array_values($rules)];
            }
        }

        return $forms;
    }

    /**
     * Maps validation failures only when every rejected field and message can be published
     *
     * @param Validation $validation
     * @param array<string, string[]> $errors
     *
     * @return array<string, list<string>>
     */
    public static function rejectedFields(Validation $validation, array $errors): array
    {
        $published = self::publishedRules($validation);
        $fields = [];
        foreach ($errors as $wire => $messages) {
            foreach ($messages as $message) {
                if (!isset($published[$wire][$message])) {
                    return [];
                }

                $fields['body.'.$wire][] = $published[$wire][$message]['message'];
            }
        }

        return $fields;
    }

    /**
     * Collects browser rules keyed by their corresponding server messages
     *
     * @return array<string, array<string, Rule>>
     */
    private static function publishedRules(Validation $validation): array
    {
        $fields = array_intersect_key(RulesParser::parse($validation->rules()), self::FIELDS);
        $published = [];
        foreach ($fields as $wire => $rules) {
            $name = self::FIELDS[$wire];
            foreach ($rules as $rule) {
                $args = array_values($rule['args']);
                $type = $rule['type'];
                $message = match (true) {
                    $type === 'Required' && $args === [] => 'Enter your '.$name.'.',
                    $type === 'Type' && $args === ['string'] => 'Enter text.',
                    $type === 'MinLength' && count($args) === 1 && ctype_digit($args[0])
                        => $args === ['1'] ? 'Enter your '.$name.'.' : 'Enter at least '.$args[0].' characters.',
                    $type === 'MaxLength' && count($args) === 1 && ctype_digit($args[0])
                        => 'Enter no more than '.$args[0].' characters.',
                    $type === 'Same' && count($args) === 1 && isset($fields[$args[0]]) => 'The passwords must match.',
                    default => null,
                };
                if ($message === null) {
                    continue;
                }

                $published[$wire][$rule['error']] = [
                    'type'       => $type,
                    'args'       => $args,
                    'message'    => $message,
                    'depends_on' => $type === 'Same' ? [self::FIELDS[$args[0]]] : []
                ];
            }
        }

        return $published;
    }
}
