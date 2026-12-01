<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Config;

use DateTimeZone;

/**
 * The typed, immutable platform configuration, built once at boot (usually with
 * {@see EnvSettings}). Nothing below this object reads the environment.
 * Applications that need more settings compose this object into their own
 * settings class and bind both in the container.
 */
final readonly class PlatformSettings
{
    public const ENV_PRODUCTION = 'production';
    public const ENV_DEVELOPMENT = 'development';
    public const ENV_TESTING = 'test';

    /** @var list<string> */
    public const ENVIRONMENTS = [self::ENV_PRODUCTION, self::ENV_DEVELOPMENT, self::ENV_TESTING];

    /**
     * @param string                          $environment      one of {@see ENVIRONMENTS}
     * @param bool                            $debug            Slim error details in error responses
     * @param string                          $cacheDir         compiled container and other build artefacts
     * @param bool                            $compileContainer compile the PHP-DI container into `cacheDir`
     * @param array<string, DatabaseSettings> $databases        keyed by logical name
     */
    public function __construct(
        public string $environment,
        public bool $debug,
        public string $cacheDir,
        public bool $compileContainer,
        public DateTimeZone $timezone,
        public ServerSettings $server,
        public HttpClientSettings $httpClient,
        public CacheSettings $cache,
        public LoggingSettings $logging,
        public HealthSettings $health,
        public array $databases = [],
    ) {
        if (!in_array($environment, self::ENVIRONMENTS, true)) {
            throw new \InvalidArgumentException(
                "Unknown environment {$environment}; expected one of " . implode('|', self::ENVIRONMENTS),
            );
        }

        if ($health->databaseCheck && !isset($databases[(string) $health->probeDatabase])) {
            throw ConfigException::unknownDatabase((string) $health->probeDatabase);
        }
    }

    public function isProduction(): bool
    {
        return $this->environment === self::ENV_PRODUCTION;
    }

    public function isTesting(): bool
    {
        return $this->environment === self::ENV_TESTING;
    }

    public function database(string $name): DatabaseSettings
    {
        return $this->databases[$name] ?? throw ConfigException::unknownDatabase($name);
    }

    /**
     * @return array<string, DatabaseSettings>
     */
    public function databases(): array
    {
        return $this->databases;
    }
}
