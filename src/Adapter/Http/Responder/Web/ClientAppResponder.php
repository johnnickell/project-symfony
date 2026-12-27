<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Web;

use Fight\Common\Application\Templating\TemplateEngine;
use Symfony\Component\HttpFoundation\Response;

/**
 * Class ClientAppResponder
 */
final readonly class ClientAppResponder
{
    /**
     * Constructs ClientAppResponder
     */
    public function __construct(private TemplateEngine $templates)
    {
    }

    /**
     * Renders the React application for the homepage and deep links
     */
    public function respond(string $applicationName): Response
    {
        return new Response(
            $this->templates->render('home/index.html.twig', ['applicationName' => $applicationName]),
            Response::HTTP_OK,
            [
                'Content-Type'            => 'text/html; charset=UTF-8',
                'Content-Security-Policy' => implode('; ', [
                    "default-src 'none'",
                    "script-src 'self'",
                    "style-src 'self'",
                    "img-src 'self' data:",
                    "connect-src 'self'",
                    "base-uri 'none'",
                    "form-action 'self'",
                    "frame-ancestors 'none'"
                ]),
                'Referrer-Policy'         => 'no-referrer',
                'X-Content-Type-Options'  => 'nosniff'
            ]
        );
    }
}
