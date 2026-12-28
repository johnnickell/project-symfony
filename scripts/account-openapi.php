<?php

declare(strict_types=1);

use ProjectTooling\OpenApi\OpenApiOperation;
use ProjectTooling\OpenApi\OpenApiResponse;
use App\Adapter\Http\Responder\Api\V1\Validations\ReadValidationResponder;
use App\Adapter\Kernel;
use Fight\Common\Application\Attribute\Validation;
use OpenApi\Analysis;
use OpenApi\Annotations\OpenApi;
use OpenApi\Annotations\Operation;
use OpenApi\Context;
use OpenApi\Generator;
use OpenApi\Loggers\DefaultLogger;
use OpenApi\Serializer;
use Symfony\Component\Security\Http\Attribute\IsGranted;

require dirname(__DIR__).'/vendor/autoload.php';
// The wire declarations are read only by this private exporter, never by request handling.
require __DIR__.'/OpenApi/OpenApiOperation.php';
require __DIR__.'/OpenApi/OpenApiResponse.php';

$carriers = dirname(__DIR__).'/vendor/johnnickell/fight-access-control/openapi';
require $carriers.'/bootstrap.php';

$kernel = new Kernel('local', false);
$kernel->boot();
$container = $kernel->getContainer();
$routes = $container->get('router')->getRouteCollection();
$suffix = '.validations.json';
$schemas = glob(dirname(__DIR__).'/'.ReadValidationResponder::DIRECTORY.'/*'.$suffix);
if ($schemas === false || $schemas === []) {
    throw new RuntimeException('Export the private browser form schemas before exporting OpenAPI.');
}
$formNames = array_map(
    static fn (string $file): string => basename($file, $suffix),
    $schemas
);
$contract = require __DIR__.'/account-openapi-contract.php';
$readMetadata = static function (string $controller, string $attribute): array {
    $method = ReflectionMethod::createFromMethodName($controller);
    $routes = [];
    foreach ($method->getAttributes($attribute) as $declaration) {
        $metadata = $declaration->newInstance();
        if (isset($routes[$metadata->route])) {
            throw new LogicException('Duplicate OpenAPI declaration: '.$metadata->route.' at '.$controller);
        }
        $routes[$metadata->route] = $metadata;
    }

    return $routes;
};
$paths = [];
$actions = $responders = [];
foreach ($routes as $name => $route) {
    if (!str_starts_with($route->getPath(), '/api/v1/')) {
        continue;
    }
    $controller = $route->getDefault('_controller');
    $actions[$controller] ??= $readMetadata($controller, OpenApiOperation::class);
    $declaration = $actions[$controller][$name] ?? null;
    if ($declaration === null || count($route->getMethods()) !== 1) {
        throw new LogicException('Document exactly one operation for route '.$name);
    }
    $responder = $declaration->responder.'::respond';
    $responders[$responder] ??= $readMetadata($responder, OpenApiResponse::class);
    $response = $responders[$responder][$name] ?? throw new LogicException('Document responses for route '.$name);
    unset($actions[$controller][$name], $responders[$responder][$name]);

    $operation = ($contract['describe'])($declaration, $response);
    $controllerMethod = ReflectionMethod::createFromMethodName($controller);
    $validation = $controllerMethod->getAttributes(Validation::class)[0] ?? null;
    if ($validation?->newInstance()->formName() !== null) {
        $operation['responses'][400]['description'] .= '. Browser-safe rule failures return '
            .'data.fields keyed by body.<field>, with approved field messages.';
    }
    if (str_contains($operation['summary'], '%permissions%')) {
        $permissions = [];
        foreach ($controllerMethod->getAttributes(IsGranted::class) as $attribute) {
            $permission = $attribute->newInstance()->attribute;
            if (is_string($permission) && str_starts_with($permission, 'PERMISSION_TO:')) {
                $permissions[] = substr($permission, strlen('PERMISSION_TO:'));
            }
        }
        if ($permissions === []) {
            throw new LogicException('Missing Symfony permission declaration at '.$controller);
        }
        $operation['summary'] = str_replace('%permissions%', implode(' and ', $permissions), $operation['summary']);
    }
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
}
foreach ($actions + $responders as $owner => $unmatched) {
    if ($unmatched !== []) {
        throw new LogicException('Unknown routes at '.$owner.': '.implode(', ', array_keys($unmatched)));
    }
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
