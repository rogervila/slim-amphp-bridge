<?php

declare(strict_types=1);

use Rogervila\SlimAmphpBridge\Config\Env;
use Rogervila\SlimAmphpBridge\Config\EnvSettings;
use Rogervila\SlimAmphpBridge\Container\ContainerFactory;
use Rogervila\SlimAmphpBridge\Container\PlatformDefinitions;
use Rogervila\SlimAmphpBridge\Runtime\Runtime;

require __DIR__ . '/../../../vendor/autoload.php';

/*
 * Platform kit entry point. Standalone: `php examples/platform/public/index.php [port]`.
 * Production: `vendor/bin/cluster -w 4 examples/platform/public/index.php`.
 * Every worker builds its own container, application, pools and caches.
 */
(static function (): void {
    $root = dirname(__DIR__);

    // Optional .env for local development; real environment variables always win.
    Runtime::loadDotenv($root);

    $env = Env::fromGlobals()->withDefaults([
        'APP_TIMEZONE' => 'Europe/Berlin',
        'METRICS_PREFIX' => 'demo',
    ]);
    $platform = EnvSettings::platform($env, defaultCacheDir: $root . '/var/cache');

    $container = ContainerFactory::create($platform, [
        PlatformDefinitions::definitions($root . '/routes.php'),
    ]);

    Runtime::serve($container, Runtime::portFromArgv());
})();
