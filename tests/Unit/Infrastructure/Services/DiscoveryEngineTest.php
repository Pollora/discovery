<?php

declare(strict_types=1);

use Pollora\Discovery\Domain\Contracts\DiscoveryCacheManagerInterface;
use Pollora\Discovery\Domain\Contracts\DiscoveryEngineInterface;
use Pollora\Discovery\Domain\Contracts\DiscoveryInterface;
use Pollora\Discovery\Domain\Contracts\DiscoveryLocationInterface;
use Pollora\Discovery\Domain\Contracts\DiscoveryRegistrarInterface;
use Pollora\Discovery\Domain\Contracts\InstanceResolverInterface;
use Pollora\Discovery\Domain\Contracts\ReflectionCacheInterface;
use Pollora\Discovery\Domain\Exceptions\DiscoveryException;
use Pollora\Discovery\Domain\Exceptions\DiscoveryNotFoundException;
use Pollora\Discovery\Domain\Exceptions\InvalidDiscoveryException;
use Pollora\Discovery\Domain\Models\DiscoveryLocation;
use Pollora\Discovery\Domain\Services\IsDiscovery;
use Pollora\Discovery\Infrastructure\Services\DiscoveryEngine;
use Spatie\StructureDiscoverer\Data\DiscoveredClass;
use Spatie\StructureDiscoverer\Data\DiscoveredEnum;
use Spatie\StructureDiscoverer\Data\DiscoveredStructure;

function createEngine(?DiscoveryCacheManagerInterface $cacheManager = null): DiscoveryEngine
{
    return new DiscoveryEngine(
        cacheManager: $cacheManager ?? Mockery::mock(DiscoveryCacheManagerInterface::class)
    );
}

function createLocationMock(string $path): DiscoveryLocationInterface
{
    $location = Mockery::mock(DiscoveryLocationInterface::class);
    $location->shouldReceive('getPath')->andReturn($path);
    $location->shouldReceive('getKey')->andReturn('key_'.md5($path));
    $location->shouldReceive('isVendor')->andReturn(false);

    return $location;
}

#[Attribute(Attribute::TARGET_CLASS)]
final class EngineTestMarker {}

describe('DiscoveryEngine', function (): void {
    describe('addLocation', function (): void {
        it('adds a location', function (): void {
            $engine = createEngine();
            $location = createLocationMock('/tmp/test-path-'.uniqid());

            $result = $engine->addLocation($location);

            expect($result)->toBe($engine);
            expect($engine->getLocations())->toHaveCount(1);
        });

        it('deduplicates locations with same path', function (): void {
            $engine = createEngine();
            $path = '/tmp/dedup-path-'.uniqid();
            $location1 = createLocationMock($path);
            $location2 = createLocationMock($path);

            $engine->addLocation($location1);
            $engine->addLocation($location2);

            expect($engine->getLocations())->toHaveCount(1);
        });

        it('adds locations with different paths', function (): void {
            $engine = createEngine();

            $engine->addLocation(createLocationMock('/tmp/path-a-'.uniqid()));
            $engine->addLocation(createLocationMock('/tmp/path-b-'.uniqid()));

            expect($engine->getLocations())->toHaveCount(2);
        });
    });

    describe('addLocations', function (): void {
        it('adds multiple locations at once', function (): void {
            $engine = createEngine();

            $engine->addLocations([
                createLocationMock('/tmp/loc-1-'.uniqid()),
                createLocationMock('/tmp/loc-2-'.uniqid()),
            ]);

            expect($engine->getLocations())->toHaveCount(2);
        });
    });

    describe('addDiscovery', function (): void {
        it('adds a discovery instance', function (): void {
            $engine = createEngine();
            $discovery = Mockery::mock(DiscoveryInterface::class);

            $engine->addDiscovery('test', $discovery);

            expect($engine->getDiscoveries())->toHaveCount(1);
            expect($engine->getDiscoveries()->has('test'))->toBeTrue();
        });

        it('throws on duplicate identifier', function (): void {
            $engine = createEngine();
            $discovery = Mockery::mock(DiscoveryInterface::class);

            $engine->addDiscovery('dup', $discovery);

            expect(fn (): DiscoveryEngine => $engine->addDiscovery('dup', $discovery))
                ->toThrow(InvalidDiscoveryException::class);
        });
    });

    describe('addDiscoveries', function (): void {
        it('adds multiple discoveries at once', function (): void {
            $engine = createEngine();

            $engine->addDiscoveries([
                'first' => Mockery::mock(DiscoveryInterface::class),
                'second' => Mockery::mock(DiscoveryInterface::class),
            ]);

            expect($engine->getDiscoveries())->toHaveCount(2);
        });
    });

    describe('getDiscovery', function (): void {
        it('returns discovery by identifier', function (): void {
            $engine = createEngine();
            $discovery = Mockery::mock(DiscoveryInterface::class);

            $engine->addDiscovery('my-discovery', $discovery);

            expect($engine->getDiscovery('my-discovery'))->toBe($discovery);
        });

        it('throws when discovery not found', function (): void {
            $engine = createEngine();

            expect(fn (): DiscoveryInterface => $engine->getDiscovery('nonexistent'))
                ->toThrow(DiscoveryNotFoundException::class);
        });
    });

    describe('clearLocations', function (): void {
        it('removes all locations', function (): void {
            $engine = createEngine();
            $engine->addLocation(createLocationMock('/tmp/clear-'.uniqid()));

            expect($engine->getLocations())->toHaveCount(1);

            $engine->clearLocations();

            expect($engine->getLocations())->toHaveCount(0);
        });

        it('returns the engine for chaining', function (): void {
            $engine = createEngine();

            expect($engine->clearLocations())->toBe($engine);
        });
    });

    describe('clearCache', function (): void {
        it('delegates to cache manager', function (): void {
            $cacheManager = Mockery::mock(DiscoveryCacheManagerInterface::class);
            $cacheManager->shouldReceive('clearCache')->once();

            $engine = createEngine($cacheManager);
            $engine->clearCache();
        });
    });

    describe('getPerformanceStats', function (): void {
        it('returns stats array with expected keys', function (): void {
            $cacheManager = Mockery::mock(DiscoveryCacheManagerInterface::class);
            $cacheManager->shouldReceive('getStaticCacheSize')->andReturn(0);

            $engine = createEngine($cacheManager);
            $stats = $engine->getPerformanceStats();

            expect($stats)->toHaveKeys(['context', 'instance_pool', 'static_cache_size']);
            expect($stats['static_cache_size'])->toBe(0);
        });
    });

    describe('__clone', function (): void {
        it('creates independent copies of collections', function (): void {
            $engine = createEngine();
            $engine->addLocation(createLocationMock('/tmp/clone-'.uniqid()));

            $clone = clone $engine;
            $clone->addLocation(createLocationMock('/tmp/clone-extra-'.uniqid()));

            expect($engine->getLocations())->toHaveCount(1);
            expect($clone->getLocations())->toHaveCount(2);
        });
    });
});

describe('DiscoveryEngine apply', function (): void {
    /**
     * A discovery that records the items each apply() receives.
     */
    function recordingDiscovery(bool $failing = false): DiscoveryInterface
    {
        return new class($failing) implements DiscoveryInterface
        {
            use IsDiscovery;

            /** @var list<list<mixed>> */
            public array $applied = [];

            public function __construct(private readonly bool $failing) {}

            public function discover(DiscoveryLocationInterface $location, DiscoveredStructure $structure, ?ReflectionCacheInterface $reflectionCache = null): void {}

            public function apply(): void
            {
                $this->applied[] = $this->getItems()->all();

                if ($this->failing) {
                    throw new RuntimeException('apply failed');
                }
            }
        };
    }

    it('applies each item once, however many times it is asked to apply', function (): void {
        $engine = createEngine();
        $discovery = recordingDiscovery();
        $engine->addDiscovery('recording', $discovery);
        $app = new DiscoveryLocation('App\\', '/app');
        $theme = new DiscoveryLocation('Theme\\', '/theme');

        $discovery->getItems()->add($app, 'app-item');
        $engine->apply();
        $engine->apply();
        $discovery->getItems()->add($theme, 'theme-item');
        $engine->apply();

        expect($discovery->applied)->toBe([['app-item'], ['theme-item']]);
    });

    it('keeps every item readable after applying', function (): void {
        $engine = createEngine();
        $discovery = recordingDiscovery();
        $engine->addDiscovery('recording', $discovery);
        $location = new DiscoveryLocation('App\\', '/app');

        $discovery->getItems()->add($location, 'first');
        $engine->apply();
        $discovery->getItems()->add($location, 'second');
        $engine->apply();

        expect($discovery->getItems()->all())->toBe(['first', 'second']);
    });

    it('applies once for the engine and its clones, which share the discovery', function (): void {
        $engine = createEngine();
        $discovery = recordingDiscovery();
        $engine->addDiscovery('recording', $discovery);
        $discovery->getItems()->add(new DiscoveryLocation('App\\', '/app'), 'item');

        $engine->apply();
        (clone $engine)->apply();

        expect($discovery->applied)->toBe([['item']]);
    });

    it('does not call apply() when nothing new was discovered', function (): void {
        $engine = createEngine();
        $discovery = recordingDiscovery();
        $engine->addDiscovery('recording', $discovery);

        $engine->apply();

        expect($discovery->applied)->toBe([]);
    });

    it('does not retry items whose apply failed, and restores the full list', function (): void {
        $engine = createEngine();
        $discovery = recordingDiscovery(failing: true);
        $engine->addDiscovery('recording', $discovery);
        $discovery->getItems()->add(new DiscoveryLocation('App\\', '/app'), 'item');

        expect(fn (): DiscoveryEngine => $engine->apply())->toThrow(DiscoveryException::class);

        $engine->apply();

        expect($discovery->applied)->toBe([['item']])
            ->and($discovery->getItems()->all())->toBe(['item']);
    });
});

#[EngineTestMarker]
enum EngineTestAttributedEnum: string
{
    case Value = 'value';
}

enum EngineTestPlainEnum: string
{
    case Value = 'value';
}

final class EngineTestClass {}

abstract class EngineTestAbstractClass {}

describe('DiscoveryEngine structures', function (): void {
    it('hands discoveries concrete classes and enums carrying attributes', function (): void {
        $structures = array_map(
            fn (string $name): DiscoveredStructure => enum_exists($name)
                ? DiscoveredEnum::fromReflection(new ReflectionEnum($name))
                : DiscoveredClass::fromReflection(new ReflectionClass($name)),
            [EngineTestAttributedEnum::class, EngineTestPlainEnum::class, EngineTestClass::class, EngineTestAbstractClass::class]
        );
        $cacheManager = Mockery::mock(DiscoveryCacheManagerInterface::class);
        $cacheManager->shouldReceive('getStructuresForLocation')->andReturn($structures);
        $engine = createEngine($cacheManager);
        $seen = [];
        $discovery = new class($seen) implements DiscoveryInterface
        {
            use IsDiscovery;

            public function __construct(private array &$seen) {}

            public function discover(DiscoveryLocationInterface $location, DiscoveredStructure $structure, ?ReflectionCacheInterface $reflectionCache = null): void
            {
                $this->seen[] = $structure->name;
            }

            public function apply(): void {}
        };
        $engine->addDiscovery('seen', $discovery);
        $engine->addLocation(new DiscoveryLocation('Tests\\', __DIR__));

        $engine->discover();

        expect($seen)->toBe(['EngineTestAttributedEnum', 'EngineTestClass']);
    });
});

final class EngineTestNamedDiscovery implements DiscoveryInterface
{
    use IsDiscovery;

    public function discover(DiscoveryLocationInterface $location, DiscoveredStructure $structure, ?ReflectionCacheInterface $reflectionCache = null): void {}

    public function apply(): void {}
}

describe('DiscoveryEngine without Laravel', function (): void {
    it('builds a discovery given by class name through its resolver', function (): void {
        $built = new EngineTestNamedDiscovery;
        $resolver = Mockery::mock(InstanceResolverInterface::class);
        $resolver->shouldReceive('make')->once()->with(EngineTestNamedDiscovery::class)->andReturn($built);
        $engine = new DiscoveryEngine(resolver: $resolver, cacheManager: Mockery::mock(DiscoveryCacheManagerInterface::class));

        $engine->addDiscovery('named', EngineTestNamedDiscovery::class);

        expect($engine->getDiscovery('named'))->toBe($built);
    });

    it('builds a discovery given by class name by reflection when it has no resolver', function (): void {
        $engine = new DiscoveryEngine(cacheManager: Mockery::mock(DiscoveryCacheManagerInterface::class));

        $engine->addDiscovery('named', EngineTestNamedDiscovery::class);

        expect($engine->getDiscovery('named'))->toBeInstanceOf(EngineTestNamedDiscovery::class);
    });

    it("asks its registrar for the environment's discoveries before discovering", function (): void {
        $cacheManager = Mockery::mock(DiscoveryCacheManagerInterface::class);
        $cacheManager->shouldReceive('getStructuresForLocation')->andReturn([]);
        $registrar = Mockery::mock(DiscoveryRegistrarInterface::class);
        $registrar->shouldReceive('registerInto')->once()
            ->andReturnUsing(function (DiscoveryEngineInterface $engine): array {
                $engine->addDiscovery('registered', new EngineTestNamedDiscovery);

                return ['registered'];
            });
        $engine = new DiscoveryEngine(cacheManager: $cacheManager, registrar: $registrar);
        $engine->addLocation(new DiscoveryLocation('Tests\\', __DIR__));

        $engine->discover();

        expect($engine->getDiscoveries()->keys()->all())->toBe(['registered']);
    });

    it('runs only the discoveries added to it when it has no registrar', function (): void {
        $cacheManager = Mockery::mock(DiscoveryCacheManagerInterface::class);
        $cacheManager->shouldReceive('getStructuresForLocation')->andReturn([]);
        $engine = new DiscoveryEngine(cacheManager: $cacheManager);
        $engine->addDiscovery('explicit', new EngineTestNamedDiscovery);
        $engine->addLocation(new DiscoveryLocation('Tests\\', __DIR__));

        $engine->discover();

        expect($engine->getDiscoveries()->keys()->all())->toBe(['explicit']);
    });
});
