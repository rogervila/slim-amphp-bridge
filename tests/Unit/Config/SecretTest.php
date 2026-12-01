<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Config;

use Rogervila\SlimAmphpBridge\Config\Secret;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Secret::class)]
final class SecretTest extends TestCase
{
    public function testRevealReturnsTheValue(): void
    {
        self::assertSame('p@ss', (new Secret('p@ss'))->reveal());
    }

    public function testStringCoercionIsRedacted(): void
    {
        self::assertStringNotContainsString('p@ss', (string) new Secret('p@ss'));
    }

    public function testJsonEncodingIsRedacted(): void
    {
        $json = json_encode(['password' => new Secret('p@ss')], JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString('p@ss', $json);
    }

    public function testDebugInfoIsRedacted(): void
    {
        $dump = print_r(new Secret('p@ss'), true);

        self::assertStringNotContainsString('p@ss', $dump);
    }

    public function testVarExportIsRedacted(): void
    {
        self::assertStringNotContainsString('p@ss', var_export(new Secret('p@ss'), true));
    }

    public function testArrayCastExposesNoValue(): void
    {
        $cast = (array) new Secret('p@ss');

        self::assertNotContains('p@ss', $cast);
        self::assertStringNotContainsString('p@ss', print_r($cast, true));
        self::assertStringNotContainsString('p@ss', var_export($cast, true));
        ob_start();
        var_dump($cast);
        self::assertStringNotContainsString('p@ss', (string) ob_get_clean());
    }

    public function testSerializeIsRedacted(): void
    {
        $serialized = serialize(new Secret('p@ss'));

        self::assertStringNotContainsString('p@ss', $serialized);
    }

    public function testUnserializeIsRefused(): void
    {
        $serialized = serialize(new Secret('p@ss'));

        $this->expectException(\LogicException::class);
        unserialize($serialized);
    }

    public function testSecretsInsideOtherStructuresStayRedacted(): void
    {
        $config = ['db' => ['password' => new Secret('p@ss')]];

        self::assertStringNotContainsString('p@ss', print_r($config, true));
        self::assertStringNotContainsString('p@ss', var_export($config, true));
        self::assertStringNotContainsString('p@ss', serialize($config));
    }
}
