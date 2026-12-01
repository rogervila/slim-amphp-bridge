<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Health;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rogervila\SlimAmphpBridge\Config\HealthSettings;
use Rogervila\SlimAmphpBridge\Database\ConnectionRegistry;
use Rogervila\SlimAmphpBridge\Health\AlwaysHealthyProbe;
use Rogervila\SlimAmphpBridge\Health\DatabaseHealthProbeFactory;
use Rogervila\SlimAmphpBridge\Health\PoolHealthProbe;

#[CoversClass(DatabaseHealthProbeFactory::class)]
#[CoversClass(AlwaysHealthyProbe::class)]
final class DatabaseHealthProbeFactoryTest extends TestCase
{
    public function testCheckOffUsesTheNoOpProbeEvenWithoutARegistry(): void
    {
        $probe = DatabaseHealthProbeFactory::create(new HealthSettings(), null);

        self::assertInstanceOf(AlwaysHealthyProbe::class, $probe);
        $probe->check();
    }

    public function testCheckOffUsesTheNoOpProbeWithARegistry(): void
    {
        self::assertInstanceOf(
            AlwaysHealthyProbe::class,
            DatabaseHealthProbeFactory::create(new HealthSettings(), new ConnectionRegistry([])),
        );
    }

    public function testCheckOnUsesThePoolProbe(): void
    {
        $probe = DatabaseHealthProbeFactory::create(
            new HealthSettings(databaseCheck: true, probeDatabase: 'primary'),
            new ConnectionRegistry([]),
        );

        self::assertInstanceOf(PoolHealthProbe::class, $probe);
    }

    public function testCheckOnWithoutARegistryFails(): void
    {
        $this->expectException(LogicException::class);
        DatabaseHealthProbeFactory::create(new HealthSettings(databaseCheck: true, probeDatabase: 'primary'), null);
    }
}
