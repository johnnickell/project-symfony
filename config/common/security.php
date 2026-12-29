<?php

declare(strict_types=1);

use Fight\Common\Adapter\Auth\Security\JwtDecoder;
use Fight\Common\Adapter\Auth\Security\JwtEncoder;
use Fight\Common\Adapter\Auth\Security\PhpPasswordHasher;
use Fight\Common\Adapter\Auth\Security\PhpPasswordValidator;
use Fight\Common\Application\Auth\Security\PasswordHasher;
use Fight\Common\Application\Auth\Security\PasswordValidator;
use Fight\Common\Application\Auth\Security\TokenDecoder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();
    $services->defaults()->autowire()->autoconfigure();

    $signingKey = '%env(trim:file:resolve:ACCOUNT_SIGNING_KEY_FILE)%';
    $services->set(JwtEncoder::class)->args([$signingKey]);
    $services->set(JwtDecoder::class)->args([$signingKey]);
    $services->alias(TokenDecoder::class, JwtDecoder::class);

    $passwordOptions = ['memory_cost' => 19456, 'time_cost' => 2, 'threads' => 1];
    $services->set(PhpPasswordHasher::class)->args([PASSWORD_ARGON2ID, $passwordOptions]);
    $services->set(PhpPasswordValidator::class)->args([PASSWORD_ARGON2ID, $passwordOptions]);
    $services->alias(PasswordHasher::class, PhpPasswordHasher::class);
    $services->alias(PasswordValidator::class, PhpPasswordValidator::class);
};
