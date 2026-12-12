<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Http\Action\Web;

use App\Adapter\Http\Action\Web\HomeProfilerPanelAction;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests the panel selection passed to the dev profiler
 */
#[CoversClass(HomeProfilerPanelAction::class)]
final class HomeProfilerPanelActionTest extends TestCase
{
    /**
     * Tests panel selection without a Request / Response collector
     *
     * @param array<string, string> $query
     */
    #[DataProvider('panels')]
    public function testSelectsProfilerPanel(array $query, string $expectedPanel): void
    {
        $request = Request::create('/_profiler/abc123', parameters: $query);
        $response = new Response();
        $action = new HomeProfilerPanelAction(static function (
            Request $request,
            string $token
        ) use (
            $expectedPanel,
            $response
        ): Response {
            self::assertSame($expectedPanel, $request->query->get('panel'));
            self::assertSame('abc123', $token);

            return $response;
        });

        self::assertSame($response, $action->handle($request, 'abc123'));
    }

    /**
     * Supplies default and explicit panel requests
     *
     * @return iterable<array{array<string, string>, string}>
     */
    public static function panels(): iterable
    {
        yield 'default performance' => [[], 'time'];
        yield 'explicit unavailable panel is not substituted' => [['panel' => 'request'], 'request'];
    }
}
