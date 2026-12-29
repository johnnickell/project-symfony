<?php

declare(strict_types=1);

use App\Adapter\Http\Responder\Api\V1\Validations\ReadValidationResponder;
use App\Adapter\Kernel;
use Fight\Common\Adapter\Validation\ValidationExporter;

require dirname(__DIR__).'/vendor/autoload.php';

try {
    $kernel = new Kernel('local', false);
    $kernel->boot();
    $actions = [];
    foreach ($kernel->getContainer()->get('router')->getRouteCollection() as $route) {
        $controller = $route->getDefault('_controller');
        if (is_string($controller) && str_starts_with($controller, 'App\\Adapter\\Http\\Action\\Api\\V1\\')) {
            [$action] = explode('::', $controller, 2);
            $actions[$action] = $action;
        }
    }

    $directory = dirname(__DIR__).'/'.ReadValidationResponder::DIRECTORY;
    $mode = $argv[1] ?? 'export';

    if ($mode === 'verify') {
        $directory = dirname(__DIR__).'/var/cache/form-validation-build/validations';
        ValidationExporter::export($actions, $directory);
        ValidationExporter::check($actions, $directory);
    } else {
        match ($mode) {
            'export' => ValidationExporter::export($actions, $directory),
            'check'  => ValidationExporter::check($actions, $directory),
            default  => throw new RuntimeException('Usage: php scripts/form-validations.php [export|check|verify]'),
        };
    }
} catch (RuntimeException $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(1);
}
