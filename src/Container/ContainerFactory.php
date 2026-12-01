<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Container;

use Closure;
use DI\Container;
use DI\ContainerBuilder;
use LogicException;
use Psr\Container\ContainerInterface;
use Rogervila\SlimAmphpBridge\Config\PlatformSettings;

use function class_exists;
use function DI\value;
use function md5;
use function substr;

/**
 * Builds one PHP-DI container per worker: autowiring on, attributes off and,
 * when {@see PlatformSettings::$compileContainer} is set, compiled into
 * `<cacheDir>/container` so production pays no per-request wiring cost.
 *
 * Definitions are added in the given sequence (later entries override earlier
 * ones). A string item is a definition file path, an array item a definition
 * array. Compiled definitions must be compile-safe: no closures and no object
 * values; use `DI\factory([Class::class, 'method'])`, `DI\autowire()` and
 * `DI\get()` instead ({@see PlatformDefinitions}).
 *
 * The platform settings and every `$runtimeValues` entry are set on the built
 * container as runtime values. They are never compiled, so a container
 * compiled at build time (for example in a Docker image, with placeholder
 * configuration) still uses the configuration of the process that runs it.
 * Use `$runtimeValues` for the application's own settings object and for
 * anything else that is only known at runtime. Closures given there are kept
 * as values, not treated as factories.
 *
 * A compiled container is never rebuilt: clear `<cacheDir>/container` whenever
 * the definitions change (a fresh image build does this naturally). The
 * compiled class name is derived from the cache directory, so containers
 * compiled into different directories can coexist in one process.
 *
 * Requires the optional `php-di/php-di` package.
 */
final class ContainerFactory
{
    /**
     * @param list<string|array<string, mixed>> $definitions   definition file paths or definition arrays
     * @param array<string, mixed>              $runtimeValues entry id => value, set after the build
     *
     * @throws LogicException when php-di/php-di is not installed
     */
    public static function create(
        PlatformSettings $platform,
        array $definitions,
        array $runtimeValues = [],
    ): ContainerInterface {
        if (!class_exists(ContainerBuilder::class)) {
            throw new LogicException('ContainerFactory requires the "php-di/php-di" package (composer require php-di/php-di).');
        }

        $builder = new ContainerBuilder(Container::class);
        $builder->useAutowiring(true);
        $builder->useAttributes(false);

        if ($platform->compileContainer) {
            $builder->enableCompilation(
                $platform->cacheDir . '/container',
                'CompiledContainer_' . substr(md5($platform->cacheDir), 0, 12),
            );
        }

        foreach ($definitions as $definition) {
            $builder->addDefinitions($definition);
        }

        $container = $builder->build();

        $container->set(PlatformSettings::class, $platform);
        foreach ($runtimeValues as $id => $runtimeValue) {
            $container->set($id, $runtimeValue instanceof Closure ? value($runtimeValue) : $runtimeValue);
        }

        return $container;
    }
}
