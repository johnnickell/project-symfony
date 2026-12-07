<?php

declare(strict_types=1);

use App\Adapter\Kernel;
use OpenApi\Analysis;
use OpenApi\Annotations\OpenApi;
use OpenApi\Annotations\Operation;
use OpenApi\Context;
use OpenApi\Generator;
use OpenApi\Loggers\DefaultLogger;
use OpenApi\Serializer;

require dirname(__DIR__).'/vendor/autoload.php';

$carriers = dirname(__DIR__).'/vendor/johnnickell/fight-access-control/openapi';
require $carriers.'/bootstrap.php';

$kernel = new Kernel('local', false);
$kernel->boot();
$routes = $kernel->getContainer()->get('router')->getRouteCollection();
$contract = require __DIR__.'/account-openapi-contract.php';
$paths = [];
foreach ($routes as $name => $route) {
    if (!str_starts_with($route->getPath(), '/api/v1/')) {
        continue;
    }
    if (!isset($contract['operations'][$name]) || count($route->getMethods()) !== 1) {
        throw new LogicException('Document exactly one operation for route '.$name);
    }

    $operation = $contract['operations'][$name];
    $method = $route->getMethods()[0];
    $exception = $route->getDefault('_account_no_bearer_method');
    $documentedBearer = isset($operation['security'][0]['AccessBearer']);
    if ($exception !== ($documentedBearer ? null : $method)) {
        throw new LogicException('Bearer admission does not match the account contract for '.$name);
    }
    if ($method !== 'GET') {
        $operation['parameters'][] = [
            'name' => 'Origin',
            'in' => 'header',
            'required' => true,
            'description' => 'Must exactly match this checkout’s configured HTTPS origin.',
            'schema' => ['type' => 'string', 'format' => 'uri']
        ];
    }
    $path = $route->getPath();
    foreach ($route->compile()->getPathVariables() as $parameter) {
        if ($name === 'account_read_roles' && $parameter === 'recordId') {
            // OpenAPI requires one parameter name for all methods at the same path hierarchy.
            $path = str_replace('{recordId}', '{roleId}', $path);
            $parameter = 'roleId';
        }
        $operation['parameters'][] = [
            'name' => $parameter,
            'in' => 'path',
            'required' => true,
            'schema' => $parameter === 'formName'
                ? ['type' => 'string', 'enum' => $contract['forms']]
                : ['type' => 'string', 'format' => 'uuid']
        ];
    }
    if (isset($paths[$path][strtolower($method)])) {
        throw new LogicException('Duplicate method and path in account contract: '.$name);
    }
    $paths[$path][strtolower($method)] = ['operationId' => $name] + $operation;
    unset($contract['operations'][$name]);
}
if ($contract['operations'] !== []) {
    throw new LogicException('Unknown routes in account contract: '.implode(', ', array_keys($contract['operations'])));
}
$kernel->shutdown();
ksort($paths, SORT_STRING);

$logger = new class extends DefaultLogger {
    public function log($level, $message, array $context = []): void
    {
        if (in_array($level, ['warning', 'error', 'critical', 'alert', 'emergency'], true)) {
            throw new RuntimeException((string) $message);
        }
    }
};
// Seed the single scan with the Symfony document. The installed package contributes schemas, never paths.
$context = new Context(['generated' => true, 'logger' => $logger]);
$nested = new Context(['nested' => true], $context);
$local = (new Serializer())->deserialize(json_encode([
    'openapi' => '3.1.0',
    'info' => [
        'title' => 'Symfony Starter local account API',
        'version' => '1.0.0',
        'description' => 'Local only, on the exact same HTTPS origin. When sent, browser Fetch Metadata must '
            .'describe a same-origin request. No production or cross-origin access.'
    ],
    'paths' => $paths,
    'components' => $contract['components']
], JSON_THROW_ON_ERROR), OpenApi::class, $nested);
// The serializer leaves JSON security requirements as objects; the scanner expects maps.
foreach ($local->paths as $item) {
    foreach (['get', 'post', 'put', 'patch', 'delete'] as $method) {
        if ($item->{$method} instanceof Operation) {
            $item->{$method}->security = array_map(static fn (object $security): array => (array) $security, $item->{$method}->security);
        }
    }
}
$document = (new Generator($logger))->setVersion('3.1.0')->setConfig([
    'cleanUnusedComponents.enabled' => true
])->generate([$carriers], new Analysis([$local], $context));
if (!$document instanceof OpenApi) {
    throw new LogicException('Account OpenAPI generation produced no document.');
}

fwrite(STDOUT, $document->toJson(JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT).PHP_EOL);
