<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use Doctrine\ORM\Query\AST\Functions\LowerFunction;
use Doctrine\ORM\Query\SqlWalker;

/**
 * Class CanonicalEmail
 *
 * Matches the package's ASCII-lowercase email comparison against a VARBINARY column.
 */
final class CanonicalEmail extends LowerFunction
{
    /**
     * @inheritDoc
     */
    public function getSql(SqlWalker $sqlWalker): string
    {
        return 'CAST(LOWER(CONVERT('.$this->stringPrimary->dispatch($sqlWalker).' USING ascii)) AS BINARY)';
    }
}
