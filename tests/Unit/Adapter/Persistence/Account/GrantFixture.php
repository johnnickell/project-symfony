<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence\Account;

use ReflectionClass;
use ReflectionProperty;

/**
 * Class GrantFixture
 *
 * Builds fabricated immutable operands that package transitions would never create.
 */
final class GrantFixture
{
    /**
     * Builds a fixture with explicitly overridden package property values
     *
     * @phpstan-template T of object
     * @phpstan-param T $source
     * @phpstan-param array<string, mixed> $overrides
     * @phpstan-return T
     */
    public static function alter(object $source, array $overrides): object
    {
        $class = new ReflectionClass($source);
        $copy = $class->newInstanceWithoutConstructor();
        for ($declaring = $class; $declaring !== false; $declaring = $declaring->getParentClass()) {
            foreach ($declaring->getProperties(ReflectionProperty::IS_PRIVATE) as $property) {
                if (!$property->isStatic() && $property->getDeclaringClass()->getName() === $declaring->getName()) {
                    $name = $property->getName();
                    $property->setValue($copy, $overrides[$name] ?? $property->getValue($source));
                }
            }
        }

        return $copy;
    }
}
