<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Web;

use App\Adapter\Http\Responder\Web\WorkspaceShellResponder;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Class WorkspaceShellAction
 */
final readonly class WorkspaceShellAction
{
    private const string RESERVED_ROOTS = 'api|mcp|dist|assets|static|health|healthz|livez|readyz|metrics|status';

    /**
     * Constructs WorkspaceShellAction
     */
    public function __construct(private WorkspaceShellResponder $responder, private string $applicationName)
    {
    }

    /**
     * Returns an eligible browser deep link
     */
    #[Route(
        '/{workspacePath}',
        name: 'account_shell',
        requirements: [
            'workspacePath' => '(?!(?i:'.self::RESERVED_ROOTS.')(?:/|$)|_)'.'[\p{L}\p{N}_~-]+(?:/[\p{L}\p{N}_~-]+)*/?'
        ],
        methods: ['GET'],
        priority: -100
    )]
    public function handle(): Response
    {
        return $this->responder->respond($this->applicationName);
    }
}
