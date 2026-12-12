<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Web;

use App\Adapter\Http\Web\WorkspaceShell;
use Symfony\Component\HttpFoundation\Response;

/**
 * Class HomeResponder
 */
final readonly class HomeResponder
{
    /**
     * Constructs HomeResponder
     */
    public function __construct(private WorkspaceShell $shell)
    {
    }

    /**
     * Returns the configured homepage presentation
     */
    public function respond(string $applicationName): Response
    {
        return $this->shell->render($applicationName);
    }
}
