<?php

declare(strict_types=1);

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Bundle\WebProfilerBundle\WebProfilerBundle;

return [
    DoctrineBundle::class => ['all' => true],
    DoctrineMigrationsBundle::class => ['local' => true],
    FrameworkBundle::class => ['all' => true],
    SecurityBundle::class => ['local' => true],
    TwigBundle::class => ['all' => true],
    WebProfilerBundle::class => ['dev' => true],
];
