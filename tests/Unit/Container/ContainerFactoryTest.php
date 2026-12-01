<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Unit\Container;

use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Rogervila\SlimAmphpBridge\Config\PlatformSettings;
use Rogervila\SlimAmphpBridge\Container\ContainerFactory;
use Rogervila\SlimAmphpBridge\Container\PlatformDefinitions;
use Rogervila\SlimAmphpBridge\Health\MetricsHandler;
use Rogervila\SlimAmphpBridge\Server\ClusterServerFactory;
use Rogervila\SlimAmphpBridge\Tests\Support\PlatformFixture;
use stdClass;

use function DI\factory;
use function DI\get;

#[CoversClass(ContainerFactory::class)]
final class ContainerFactoryTest extends TestCase
{
    public function testBindsThePlatformSettingsAndRuntimeValues(): void
    {
        $settings = PlatformFixture::settings();
        $closure = static fn (): string => 'kept';
        $container = ContainerFactory::create($settings, [], ['app.name' => 'demo', 'app.callback' => $closure]);

        self::assertSame($settings, $container->get(PlatformSettings::class));
        self::assertSame('demo', $container->get('app.name'));
        self::assertSame($closure, $container->get('app.callback'));
    }

    public function testAddsDefinitionFilesAndArraysInOrder(): void
    {
        $dir = PlatformFixture::tempDir();

        try {
            file_put_contents($dir . '/definitions.php', "<?php\nreturn ['greeting' => 'hello', 'name' => 'file'];\n");
            $container = ContainerFactory::create(PlatformFixture::settings(), [
                $dir . '/definitions.php',
                ['name' => 'array', 'alias' => get('greeting')],
            ]);

            self::assertSame('hello', $container->get('greeting'));
            self::assertSame('array', $container->get('name'));
            self::assertSame('hello', $container->get('alias'));
        } finally {
            PlatformFixture::removeDir($dir);
        }
    }

    public function testRuntimeValuesOverrideDefinitions(): void
    {
        $container = ContainerFactory::create(
            PlatformFixture::settings(),
            [['service' => factory([self::class, 'buildService'])]],
            ['service' => 'runtime'],
        );

        self::assertSame('runtime', $container->get('service'));
    }

    public function testCompiledContainerUsesTheRuntimeValuesNotTheBuildTimeOnes(): void
    {
        $cacheDir = PlatformFixture::tempDir();
        $routes = PlatformFixture::routesFile($cacheDir);

        try {
            // Build time (for example an image build step): placeholder configuration.
            $build = PlatformFixture::settings([
                'APP_CACHE_DIR' => $cacheDir,
                'APP_COMPILE_CONTAINER' => 'true',
                'METRICS_PREFIX' => 'build',
            ]);
            $built = ContainerFactory::create($build, [PlatformDefinitions::definitions($routes)], ['app.name' => 'build']);
            self::assertSame($build, $built->get(PlatformSettings::class));
            $compiled = glob($cacheDir . '/container/CompiledContainer_*.php');
            self::assertNotFalse($compiled);
            self::assertCount(1, $compiled);

            // Runtime: same compiled class, the configuration of the running process.
            $runtime = PlatformFixture::settings([
                'APP_CACHE_DIR' => $cacheDir,
                'APP_COMPILE_CONTAINER' => 'true',
                'METRICS_PREFIX' => 'runtime',
            ]);
            $container = ContainerFactory::create($runtime, [PlatformDefinitions::definitions($routes)], ['app.name' => 'runtime']);

            self::assertSame($runtime, $container->get(PlatformSettings::class));
            self::assertSame('runtime', $container->get('app.name'));
            self::assertInstanceOf(ClusterServerFactory::class, $container->get(ClusterServerFactory::class));

            // A compiled factory entry reads the runtime settings too.
            $metrics = $container->get(MetricsHandler::class);
            self::assertInstanceOf(MetricsHandler::class, $metrics);
            $psr17 = new Psr17Factory();
            $body = (string) $metrics($psr17->createServerRequest('GET', '/metrics'), $psr17->createResponse())->getBody();
            self::assertStringContainsString('runtime_up', $body);
            self::assertStringNotContainsString('build_', $body);

            self::assertSame($compiled, glob($cacheDir . '/container/CompiledContainer_*.php'));
        } finally {
            PlatformFixture::removeDir($cacheDir);
        }
    }

    public static function buildService(): stdClass
    {
        return new stdClass();
    }
}
