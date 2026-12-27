<?php

declare(strict_types=1);

namespace App\Tests\Integration\Adapter\Security\Access;

use App\Tests\Fixture\BootedTestKernel;
use Fight\AccessControl\Application\AccessControl\User\PasswordManagement;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Tests the configured password management service
 */
#[CoversNothing]
final class PasswordManagementWiringTest extends TestCase
{
    use BootedTestKernel;

    /**
     * Constructs password management from Symfony's compiled container
     */
    public function testPasswordManagementCanBeResolved(): void
    {
        [$kernel, $container] = $this->bootTestKernel();

        try {
            self::assertInstanceOf(PasswordManagement::class, $container->get(PasswordManagement::class));
        } finally {
            $kernel->shutdown();
        }
    }
}
