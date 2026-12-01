<?php

declare(strict_types=1);

namespace Rogervila\SlimAmphpBridge\Health;

use LogicException;
use Rogervila\SlimAmphpBridge\Config\HealthSettings;
use Rogervila\SlimAmphpBridge\Database\ConnectionRegistry;

/**
 * Chooses the `/healthz` probe from configuration: the pool-backed probe when
 * the database check is on, otherwise a no-op liveness probe so environments
 * without a database still report healthy.
 */
final class DatabaseHealthProbeFactory
{
    /**
     * @throws LogicException when the database check is on but no registry is available
     */
    public static function create(HealthSettings $health, ?ConnectionRegistry $registry): DatabaseHealthProbe
    {
        if (!$health->databaseCheck || $health->probeDatabase === null) {
            return new AlwaysHealthyProbe();
        }

        if ($registry === null) {
            throw new LogicException('The /healthz database check is on but no database connection registry is available.');
        }

        return new PoolHealthProbe($registry, $health->probeTimeout, $health->probeDatabase, $health->cacheTtl);
    }
}
