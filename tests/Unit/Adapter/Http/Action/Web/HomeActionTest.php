<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Action\Web;

use App\Adapter\Http\Action\Web\HomeAction;
use App\Adapter\Http\Action\Web\WorkspaceShellAction;
use App\Adapter\Http\Responder\Web\HomeResponder;
use App\Adapter\Http\Responder\Web\WorkspaceShellResponder;
use App\Adapter\Http\Web\WorkspaceShell;
use Fight\Common\Adapter\Templating\TwigEngine;
use Fight\Common\Application\Templating\Exception\TemplateNotFoundException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * Tests homepage interaction delegation
 */
#[CoversClass(HomeAction::class)]
#[CoversClass(WorkspaceShellAction::class)]
#[CoversClass(WorkspaceShellResponder::class)]
#[UsesClass(HomeResponder::class)]
#[UsesClass(WorkspaceShell::class)]
final class HomeActionTest extends TestCase
{
    /**
     * Tests presentation of the injected application name
     */
    public function testHandlePresentsTheConfiguredName(): void
    {
        $twig = new Environment(new ArrayLoader(['home/index.html.twig' => '<title>{{ applicationName }}</title>']));
        $shell = new WorkspaceShell(new TwigEngine($twig));
        $action = new HomeAction(new HomeResponder($shell), 'Configured <Starter>');
        $fallback = new WorkspaceShellAction(new WorkspaceShellResponder($shell), 'Configured <Starter>');

        $response = $action->handle();

        self::assertSame($response->getContent(), $fallback->handle()->getContent());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/html; charset=UTF-8', $response->headers->get('Content-Type'));
        self::assertSame('<title>Configured &lt;Starter&gt;</title>', $response->getContent());
    }

    /**
     * Tests propagation of presentation failures without a false success response
     */
    public function testHandlePropagatesRenderingFailure(): void
    {
        $templates = new TwigEngine(new Environment(new ArrayLoader([])));
        $action = new HomeAction(new HomeResponder(new WorkspaceShell($templates)), 'Configured Starter');

        $this->expectException(TemplateNotFoundException::class);
        $this->expectExceptionMessage('home/index.html.twig');

        $action->handle();
    }
}
