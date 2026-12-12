<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Responder\Web;

use App\Adapter\Http\Responder\Web\HomeResponder;
use App\Adapter\Http\Web\WorkspaceShell;
use Fight\Common\Adapter\Templating\TwigEngine;
use Fight\Common\Application\Templating\Exception\TemplatingException;
use Fight\Common\Application\Templating\TemplateEngine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * Tests homepage response ownership
 */
#[CoversClass(HomeResponder::class)]
#[CoversClass(WorkspaceShell::class)]
final class HomeResponderTest extends TestCase
{
    /**
     * Tests rendered HTML with explicit successful status and headers
     */
    public function testRespondRendersSafePresentationContext(): void
    {
        $twig = new Environment(new ArrayLoader([
            'home/index.html.twig' => '<title>{{ applicationName }}</title><h1>Fixed greeting</h1>'
        ]));
        $responder = new HomeResponder(new WorkspaceShell(new TwigEngine($twig)));

        $response = $responder->respond('Configured <Starter> & "Friends"');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/html; charset=UTF-8', $response->headers->get('Content-Type'));
        self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertStringContainsString(
            "script-src 'self';",
            (string) $response->headers->get('Content-Security-Policy')
        );
        self::assertSame(
            '<title>Configured &lt;Starter&gt; &amp; &quot;Friends&quot;</title><h1>Fixed greeting</h1>',
            $response->getContent()
        );
    }

    /**
     * Tests unchanged propagation of renderer failures
     */
    public function testRespondDoesNotHideRenderingFailure(): void
    {
        $failure = new TemplatingException('Homepage template unavailable');
        $templates = $this->createStub(TemplateEngine::class);
        $templates->method('render')->willThrowException($failure);
        $responder = new HomeResponder(new WorkspaceShell($templates));

        $this->expectExceptionObject($failure);

        $responder->respond('Configured Starter');
    }
}
