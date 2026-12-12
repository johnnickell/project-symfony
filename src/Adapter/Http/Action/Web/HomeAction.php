<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Web;

use App\Adapter\Http\Responder\Web\HomeResponder;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Class HomeAction
 */
final readonly class HomeAction
{
    private const string RESERVED_ROOTS = 'api|mcp|dist|assets|static|health|healthz|livez|readyz|metrics|status';

    /**
     * Constructs HomeAction
     */
    public function __construct(private HomeResponder $responder, private string $applicationName)
    {
    }

    /**
     * Handles a browser request without accepting an overridden HTTP method
     */
    #[Route(
        '/',
        name: 'homepage',
        methods: ['GET'],
        condition: 'request.getMethod() === request.getRealMethod()'
    )]
    #[Route(
        '/{workspacePath}',
        name: 'account_shell',
        requirements: [
            'workspacePath' => '(?!(?i:'.self::RESERVED_ROOTS.')(?:/|$)|_)'.'[\p{L}\p{N}_~-]+(?:/[\p{L}\p{N}_~-]+)*/?'
        ],
        methods: ['GET'],
        condition: 'request.getMethod() === request.getRealMethod()',
        priority: -100
    )]
    public function handle(): Response
    {
        return $this->responder->respond($this->applicationName);
    }
}
