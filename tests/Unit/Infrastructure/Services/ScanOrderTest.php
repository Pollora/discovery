<?php

declare(strict_types=1);

use Pollora\Discovery\Domain\Models\DiscoveryContext;
use Pollora\Discovery\Domain\Models\DiscoveryLocation;
use Pollora\Discovery\Infrastructure\Services\DiscoveryCacheManager;
use Pollora\Discovery\Infrastructure\Services\ReflectionCache;
use Spatie\StructureDiscoverer\Data\DiscoveredStructure;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/pollora-order-'.bin2hex(random_bytes(6));
    mkdir($this->dir, 0o777, true);
    (new ReflectionProperty(DiscoveryCacheManager::class, 'structuresCache'))->setValue(null, []);
});

afterEach(function (): void {
    array_map(unlink(...), glob($this->dir.'/*') ?: []);
    rmdir($this->dir);
});

it('scans a location by file name, whatever order the file system lists it in', function (): void {
    // Created in reverse: a file system that lists by creation or by hash does not give A first.
    foreach (['Foxtrot', 'Delta', 'Charlie', 'Bravo', 'Alpha'] as $name) {
        file_put_contents($this->dir.'/'.$name.'.php', "<?php\nnamespace OrderFixture;\nfinal class {$name} {}\n");
    }
    $structures = (new DiscoveryCacheManager)
        ->getStructuresForLocation(new DiscoveryLocation('OrderFixture\\', $this->dir), new DiscoveryContext(new ReflectionCache));

    expect(array_map(fn (DiscoveredStructure $s): string => $s->getFcqn(), $structures))->toBe([
        'OrderFixture\\Alpha', 'OrderFixture\\Bravo', 'OrderFixture\\Charlie', 'OrderFixture\\Delta', 'OrderFixture\\Foxtrot',
    ]);
});
