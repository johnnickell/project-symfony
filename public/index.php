<?php

declare(strict_types=1);

use App\Adapter\Account\Http\AccountWebKernel;
use App\Adapter\Kernel;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context): AccountWebKernel {
    return new AccountWebKernel(new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']));
};
