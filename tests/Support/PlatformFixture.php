<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Tests\Support;

use Rogervila\SlimAmphpBridge\Config\DatabaseSettings;
use Rogervila\SlimAmphpBridge\Config\Env;
use Rogervila\SlimAmphpBridge\Config\EnvSettings;
use Rogervila\SlimAmphpBridge\Config\PlatformSettings;

/**
 * Platform settings, temporary directories and routes files for tests.
 */
final class PlatformFixture
{
    /**
     * Test settings (no databases unless given): host 127.0.0.1, one worker,
     * `acme` metrics prefix, Europe/Berlin time zone.
     *
     * @param array<string, string>           $env       overrides
     * @param array<string, DatabaseSettings> $databases
     */
    public static function settings(array $env = [], array $databases = []): PlatformSettings
    {
        return EnvSettings::platform(databases: $databases, env: new Env($env + [
            'APP_ENV' => 'test',
            'APP_HOST' => '127.0.0.1',
            'APP_WORKERS' => '1',
            'APP_TIMEZONE' => 'Europe/Berlin',
            'APP_CACHE_DIR' => sys_get_temp_dir() . '/slim-amphp-bridge-unused',
            'APP_COMPILE_CONTAINER' => 'false',
            'METRICS_PREFIX' => 'acme',
        ]));
    }

    public static function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/slim-amphp-bridge-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o777, true);

        return $dir;
    }

    public static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = scandir($dir);
        foreach ($entries === false ? [] : $entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;
            is_dir($path) ? self::removeDir($path) : unlink($path);
        }

        rmdir($dir);
    }

    /**
     * A routes file registering the health routes and `GET /hello/{name}`
     * (JSON).
     */
    public static function routesFile(string $dir): string
    {
        $file = $dir . '/routes.php';
        file_put_contents($file, <<<'PHP'
            <?php

            declare(strict_types=1);

            use Psr\Http\Message\ResponseInterface;
            use Psr\Http\Message\ServerRequestInterface;
            use Rogervila\SlimAmphpBridge\Health\HealthRoutes;
            use Rogervila\SlimAmphpBridge\Http\ResponseAs;
            use Slim\App;

            return static function (App $app): void {
                HealthRoutes::register($app);
                $app->get('/hello/{name}', function (ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface {
                    return ResponseAs::json($response, ['hello' => $args['name']]);
                });
            };
            PHP);

        return $file;
    }
}
