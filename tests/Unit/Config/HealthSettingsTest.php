<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Config;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rogervila\SlimAmphpBridge\Config\HealthSettings;

#[CoversClass(HealthSettings::class)]
final class HealthSettingsTest extends TestCase
{
    public function testDefaults(): void
    {
        $health = new HealthSettings();

        self::assertFalse($health->databaseCheck);
        self::assertNull($health->probeDatabase);
        self::assertSame(2.0, $health->probeTimeout);
        self::assertTrue($health->metricsEnabled);
        self::assertSame('app', $health->metricsPrefix);
        self::assertSame(1.0, $health->cacheTtl);
    }

    public function testRejectsANegativeCacheTtl(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HealthSettings(cacheTtl: -0.1);
    }

    public function testAcceptsAValidConfiguration(): void
    {
        $health = new HealthSettings(true, 'main', 0.25, false, 'acme:svc_1');

        self::assertSame('main', $health->probeDatabase);
        self::assertSame('acme:svc_1', $health->metricsPrefix);
    }

    public function testDatabaseCheckRequiresAProbeDatabase(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HealthSettings(databaseCheck: true);
    }

    public function testDatabaseCheckRejectsAnEmptyProbeDatabase(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HealthSettings(databaseCheck: true, probeDatabase: '');
    }

    public function testRejectsANonPositiveTimeout(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HealthSettings(probeTimeout: 0.0);
    }

    public function testRejectsAnInvalidMetricsPrefix(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('my-app');
        new HealthSettings(metricsPrefix: 'my-app');
    }
}
