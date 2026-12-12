<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Type;

use Closure;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\StringType;

/**
 * Class GrantValueType
 *
 * Restores package values from columns in the existing grant tables. Grant writes bind storage scalars.
 */
final class GrantValueType extends StringType
{
    /**
     * Constructs GrantValueType
     *
     * @phpstan-param Closure(string): object $restore
     */
    public function __construct(private readonly Closure $restore)
    {
    }

    /**
     * @inheritDoc
     */
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?object
    {
        return $value === null ? null : ($this->restore)((string) $value);
    }
}
