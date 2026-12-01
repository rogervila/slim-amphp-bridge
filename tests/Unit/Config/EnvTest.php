<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Config;

use Rogervila\SlimAmphpBridge\Config\ConfigException;
use Rogervila\SlimAmphpBridge\Config\Env;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Env::class)]
final class EnvTest extends TestCase
{
    public function testReadsStringsIntegersFloatsAndBooleans(): void
    {
        $env = new Env([
            'NAME' => 'acme',
            'PORT' => '9090',
            'RATE' => '1.5',
            'FLAG' => 'yes',
            'EMPTY' => '',
        ]);

        self::assertSame('acme', $env->string('NAME'));
        self::assertSame(9090, $env->int('PORT'));
        self::assertSame(1.5, $env->float('RATE'));
        self::assertTrue($env->bool('FLAG', false));
        self::assertTrue($env->has('NAME'));
        self::assertFalse($env->has('EMPTY'));
        self::assertFalse($env->has('MISSING'));
    }

    public function testFallsBackToDefaults(): void
    {
        $env = new Env([]);

        self::assertSame('fallback', $env->string('X', 'fallback'));
        self::assertSame(7, $env->int('X', 7));
        self::assertFalse($env->bool('X', false));
        self::assertNull($env->stringOrNull('X'));
        self::assertNull($env->intOrNull('X'));
    }

    public function testMissingRequiredStringThrows(): void
    {
        $this->expectException(ConfigException::class);
        (new Env([]))->string('REQUIRED');
    }

    public function testInvalidIntegerThrows(): void
    {
        $this->expectException(ConfigException::class);
        (new Env(['PORT' => 'abc']))->int('PORT');
    }

    public function testInvalidBooleanThrows(): void
    {
        $this->expectException(ConfigException::class);
        (new Env(['FLAG' => 'maybe']))->bool('FLAG', false);
    }

    public function testSecretWrapsValue(): void
    {
        $env = new Env(['PASSWORD' => 's3cr3t']);

        self::assertSame('s3cr3t', $env->secret('PASSWORD')->reveal());
        self::assertNull($env->secretOrNull('MISSING'));
        self::assertSame('fallback', $env->secret('MISSING', 'fallback')->reveal());
        self::assertSame('s3cr3t', $env->secretOrNull('PASSWORD')?->reveal());
    }

    public function testWithDefaultsFillsUnsetAndEmptyVariablesOnly(): void
    {
        $base = new Env(['SET' => 'real', 'EMPTY' => '']);
        $env = $base->withDefaults([
            'SET' => 'ignored',
            'EMPTY' => 'from-default',
            'INT' => 42,
            'FLOAT' => 1.5,
            'YES' => true,
            'NO' => false,
        ]);

        self::assertSame('real', $env->string('SET'));
        self::assertSame('from-default', $env->string('EMPTY'));
        self::assertSame(42, $env->int('INT'));
        self::assertSame(1.5, $env->float('FLOAT'));
        self::assertTrue($env->bool('YES', false));
        self::assertFalse($env->bool('NO', true));
        self::assertTrue($env->has('INT'));
        // A default set via withDefaults() beats the call-site default.
        self::assertSame(42, $env->int('INT', 7));
        // The original instance is unchanged (immutable copy).
        self::assertFalse($base->has('INT'));
        self::assertNull($base->stringOrNull('EMPTY'));
    }

    public function testLaterWithDefaultsOverrideEarlierOnes(): void
    {
        $env = (new Env([]))->withDefaults(['A' => 'one', 'B' => 'kept'])->withDefaults(['A' => 'two']);

        self::assertSame('two', $env->string('A'));
        self::assertSame('kept', $env->string('B'));
    }

    public function testIntOrNull(): void
    {
        $env = new Env(['N' => '-3', 'BAD' => '1.5']);

        self::assertSame(-3, $env->intOrNull('N'));
        self::assertNull($env->intOrNull('MISSING'));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('BAD');
        $env->intOrNull('BAD');
    }

    public function testFloatValidation(): void
    {
        $env = new Env(['F' => '2', 'BAD' => 'abc']);

        self::assertSame(2.0, $env->float('F'));
        self::assertSame(0.5, $env->float('MISSING', 0.5));

        try {
            $env->float('MISSING');
            self::fail('Expected a missing variable error');
        } catch (ConfigException $exception) {
            self::assertStringContainsString('MISSING', $exception->getMessage());
        }

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('BAD');
        $env->float('BAD');
    }

    public function testBooleanSpellings(): void
    {
        $env = new Env(['A' => 'TRUE', 'B' => 'on', 'C' => '1', 'D' => 'Off', 'E' => 'no', 'F' => '0']);

        self::assertTrue($env->bool('A', false));
        self::assertTrue($env->bool('B', false));
        self::assertTrue($env->bool('C', false));
        self::assertFalse($env->bool('D', true));
        self::assertFalse($env->bool('E', true));
        self::assertFalse($env->bool('F', true));
        self::assertTrue($env->bool('MISSING', true));
    }

    public function testListTrimsAndDropsEmptyItems(): void
    {
        $env = new Env(['L' => ' a, b ,,c , ', 'ONE' => 'x']);

        self::assertSame(['a', 'b', 'c'], $env->list('L'));
        self::assertSame(['x'], $env->list('ONE'));
        self::assertSame([], $env->list('MISSING'));
    }

    public function testMapParsesPairsAndSkipsMalformedOnes(): void
    {
        $env = new Env(['M' => 'one=1, two = 2 ,broken,=x,y=,three=a=b']);

        self::assertSame(['one' => '1', 'two' => '2', 'three' => 'a=b'], $env->map('M'));
        self::assertSame([], $env->map('MISSING'));
    }

    public function testFromGlobalsReadsTheProcessEnvironment(): void
    {
        putenv('SLIM_AMPHP_BRIDGE_ENV_TEST=from-process');
        $_ENV['SLIM_AMPHP_BRIDGE_ENV_TEST'] = 'from-dotenv';
        $_ENV['SLIM_AMPHP_BRIDGE_ENV_ONLY'] = 'dotenv-only';

        try {
            $env = Env::fromGlobals();

            self::assertSame('from-process', $env->string('SLIM_AMPHP_BRIDGE_ENV_TEST'));
            self::assertSame('dotenv-only', $env->string('SLIM_AMPHP_BRIDGE_ENV_ONLY'));
        } finally {
            putenv('SLIM_AMPHP_BRIDGE_ENV_TEST');
            unset($_ENV['SLIM_AMPHP_BRIDGE_ENV_TEST'], $_ENV['SLIM_AMPHP_BRIDGE_ENV_ONLY']);
        }
    }
}
