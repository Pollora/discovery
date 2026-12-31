<?php

declare(strict_types=1);

namespace Pollora\Discovery\Domain\Contracts;

use Pollora\Discovery\Domain\Models\DiscoveryContext;
use Spatie\StructureDiscoverer\Cache\DiscoverCacheDriver;

/**
 * Port of the cache that sits between discovery and the disk.
 *
 * It hands back the structures found in a location, from this process's
 * memory, from the persistent cache or from a scan, and says which of the
 * three answered. Depend on this contract rather than on the implementation,
 * which is final: a test double implements it.
 */
interface DiscoveryCacheManagerInterface
{
    /**
     * Get the structures of a location, from the cheapest source that has them.
     *
     * @param  DiscoveryLocationInterface  $location  The discovery location
     * @param  DiscoveryContext  $context  Context for recording cache stats
     * @return array<mixed> The discovered structures
     */
    public function getStructuresForLocation(DiscoveryLocationInterface $location, DiscoveryContext $context): array;

    /**
     * Where each location's structures came from in this process, and what it cost.
     *
     * @return list<array{path: string, source: 'memory'|'cache'|'disk', milliseconds: float, structures: int}>
     */
    public function scans(): array;

    /**
     * Clear the persistent cache for the given locations.
     *
     * @param  iterable<DiscoveryLocationInterface>  $locations
     */
    public function clearCache(iterable $locations): void;

    /**
     * Classes on disk that the cached entry for a location does not list.
     *
     * Null when the location has no cached entry, or the cache is off, since
     * then discovery reads the disk.
     *
     * @return list<string>|null
     */
    public function classesMissingFromCache(DiscoveryLocationInterface $location): ?array;

    /**
     * Whether discovery reads through a persistent cache (it does not in debug mode).
     */
    public function isCacheEnabled(): bool;

    /**
     * The persistent cache driver, if there is one.
     */
    public function getCacheDriver(): ?DiscoverCacheDriver;

    /**
     * The number of entries held in this process's memory.
     */
    public function getStaticCacheSize(): int;
}
