<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Action\Web;

use App\Adapter\Http\Action\Web\ClientAppAction;
use App\Adapter\Http\Responder\Web\ClientAppResponder;
use Fight\Common\Adapter\Templating\TwigEngine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * Tests client application presentation
 */
#[CoversClass(ClientAppAction::class)]
#[UsesClass(ClientAppResponder::class)]
final class ClientAppActionTest extends TestCase
{
    /**
     * Tests presentation of the injected application name
     */
    public function testHandlePresentsTheConfiguredName(): void
    {
        $twig = new Environment(new ArrayLoader(['home/index.html.twig' => '<title>{{ applicationName }}</title>']));
        $responder = new ClientAppResponder(new TwigEngine($twig));
        $action = new ClientAppAction($responder, 'Configured <Starter>');

        $response = $action->handle();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/html; charset=UTF-8', $response->headers->get('Content-Type'));
        self::assertSame('<title>Configured &lt;Starter&gt;</title>', $response->getContent());
    }
}
