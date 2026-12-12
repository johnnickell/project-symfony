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
    /**
     * Constructs HomeAction
     */
    public function __construct(private HomeResponder $responder, private string $applicationName)
    {
    }

    /**
     * Returns the homepage
     */
    #[Route('/', name: 'homepage', methods: ['GET'])]
    public function handle(): Response
    {
        return $this->responder->respond($this->applicationName);
    }
}
