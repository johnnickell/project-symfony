<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Web;

use App\Adapter\Http\Web\WorkspaceShell;
use Symfony\Component\HttpFoundation\Response;

/**
 * Class WorkspaceShellResponder
 */
final readonly class WorkspaceShellResponder
{
    /**
     * Constructs WorkspaceShellResponder
     */
    public function __construct(private WorkspaceShell $shell)
    {
    }

    /**
     * Returns the shell for an eligible deep link
     */
    public function respond(string $applicationName): Response
    {
        return $this->shell->render($applicationName);
    }
}
