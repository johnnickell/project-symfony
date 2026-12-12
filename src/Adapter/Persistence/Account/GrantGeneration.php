<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\PathExpression;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/**
 * Class GrantGeneration
 *
 * Orders mapped grant IDs by the existing database sequence, not by UUID or issuance time.
 */
final class GrantGeneration extends FunctionNode
{
    private PathExpression $path;

    /**
     * @inheritDoc
     */
    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);

        $this->path = $parser->StateFieldPathExpression();
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }

    /**
     * @inheritDoc
     */
    public function getSql(SqlWalker $sqlWalker): string
    {
        $alias = $this->path->identificationVariable;
        $metadata = $sqlWalker->getQueryComponent($alias)['metadata'];

        return $sqlWalker->getSQLTableAlias($metadata->getTableName(), $alias).'.generation';
    }
}
