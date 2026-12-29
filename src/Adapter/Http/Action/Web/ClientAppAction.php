<?php

declare(strict_types=1);

namespace App\Adapter\Http\Action\Web;

use App\Adapter\Http\Responder\Web\ClientAppResponder;
use Fight\Common\Application\HttpFoundation\HttpMethod;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Class ClientAppAction
 */
final readonly class ClientAppAction
{
    private const string RESERVED_ROOTS = 'api|mcp|dist|assets|static|health|healthz|livez|readyz|metrics|status';

    /**
     * Constructs ClientAppAction
     */
    public function __construct(private ClientAppResponder $responder, private string $applicationName)
    {
    }

    /**
     * Returns the client application for the home page and eligible browser deep links
     */
    #[Route('/', name: 'homepage', methods: [HttpMethod::GET])]
    #[Route(
        '/{workspacePath}',
        name: 'account_shell',
        requirements: [
            'workspacePath' => '(?!(?i:'.self::RESERVED_ROOTS.')(?:/|$)|_)'.'[\p{L}\p{N}_~-]+(?:/[\p{L}\p{N}_~-]+)*/?'
        ],
        methods: [HttpMethod::GET],
        priority: -100
    )]
    public function handle(): Response
    {
        return $this->responder->respond($this->applicationName);
    }
}
