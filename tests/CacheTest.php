<?php

declare(strict_types=1);

namespace WyriHaximus\Tests\Composer\GenerativePluginTooling;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use WyriHaximus\Composer\GenerativePluginTooling\Cache;
use WyriHaximus\Composer\GenerativePluginTooling\Helper\ItemSerializer;
use WyriHaximus\Tests\Composer\GenerativePluginTooling\Support\FilesystemFixtures;
use WyriHaximus\Tests\Composer\GenerativePluginTooling\Support\SuppressExpectedErrors;
use WyriHaximus\TestUtilities\TestCase;

use function array_map;
use function dirname;
use function file_put_contents;
use function json_encode;
use function ksort;
use function md5;
use function md5_file;
use function str_replace;
use function strtolower;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;

final class CacheTest extends TestCase
{
    #[Test]
    public function disabledCacheIsInert(): void
    {
        $cache = Cache::disabled();

        self::assertFalse($cache->isEnabled());
        self::assertFalse($cache->fileHashMatches(__FILE__));
        self::assertNull($cache->getClassFilterOutcome(self::class, self::class));
        self::assertFalse($cache->hasFailedReflection(self::class));
        self::assertFalse($cache->installedJsonHashMatches(__FILE__));
        self::assertNull($cache->getClassAbsoluteFilePath(self::class));
        self::assertNull($cache->getCollectedItems('plugin/name', self::class, Collector::class));
        self::assertFalse($cache->hasCollectedItems('plugin/name', self::class, Collector::class));
        self::assertFalse($cache->hasCollectedItemsForClass('plugin/name', self::class, [new Collector()]));

        $cache->fileHash(__FILE__, 'hash');
        $cache->classFilterOutcome(self::class, self::class, true);
        $cache->failedReflection(self::class);
        $cache->classFilePath(self::class, __FILE__);
        $cache->classFilePath(self::class, '');
        $cache->setInstalledJsonHash(__FILE__);
        $cache->collectedItems('plugin/name', self::class, self::class, [ItemSerializer::serialize(new Item('event', self::class, 'method', false, false))]);

        self::assertSame([
            'classFilePaths' => [],
            'classFilterOutcome' => [],
            'collectedItems' => [],
            'failedReflections' => [],
            'fileHashes' => [],
            'installedJsonHash' => '',
        ], $cache->jsonSerialize());
    }

    #[Test]
    public function fromJSONCreatesEnabledCache(): void
    {
        self::assertSame([
            'classFilePaths' => [],
            'classFilterOutcome' => [],
            'collectedItems' => [],
            'failedReflections' => [],
            'fileHashes' => [],
            'installedJsonHash' => '',
        ], Cache::fromJSON([], '')->jsonSerialize());

        $cache = Cache::fromJSON([], '');

        self::assertTrue($cache->isEnabled());
        $cache->fileHash(__FILE__, 'hash');
        self::assertTrue($cache->fileHashMatches(__FILE__));
        self::assertSame([__FILE__ => 'hash'], $cache->jsonSerialize()['fileHashes']);
    }

    #[Test]
    public function fromJSONPreservesPopulatedState(): void
    {
        $cache = Cache::fromJSON([
            'fileHashes' => ['some-file.php' => 'abc123'],
            'collectedItems' => ['plugin/name' => [self::class => [Collector::class => ['item-1', 'item-2']]]],
            'classFilePaths' => [self::class => 'path/to/class.php'],
        ], '');

        self::assertTrue($cache->isEnabled());
        self::assertSame(['some-file.php' => 'abc123'], $cache->jsonSerialize()['fileHashes']);
        self::assertSame(['item-1', 'item-2'], $cache->getCollectedItems('plugin/name', self::class, Collector::class));
        self::assertSame('path' . DIRECTORY_SEPARATOR . 'to' . DIRECTORY_SEPARATOR . 'class.php', $cache->getClassAbsoluteFilePath(self::class));
    }

    #[Test]
    public function disabledCacheIgnoresPopulatedState(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'cache-disabled-state-');
        self::assertNotFalse($file);
        file_put_contents($file, self::installedJson([['name' => 'a/a', 'version' => '1.0.0']], []));

        $hash = md5_file($file);
        self::assertNotFalse($hash);

        $cache = new Cache(
            '',
            [$file => $hash],
            [md5(self::class . '_=_filter') => true],
            [self::class => true],
            ['plugin/name' => [self::class => [Collector::class => ['item']]]],
            [self::class => $file],
            $this->installedJsonHash($file),
            false,
            [],
        );

        self::assertFalse($cache->isEnabled());
        self::assertFalse($cache->installedJsonHashMatches($file));
        self::assertFalse($cache->fileHashMatches($file));
        self::assertNull($cache->getClassFilterOutcome(self::class, 'filter'));
        self::assertFalse($cache->hasFailedReflection(self::class));
        self::assertNull($cache->getClassAbsoluteFilePath(self::class));
        self::assertNull($cache->getCollectedItems('plugin/name', self::class, Collector::class));
        self::assertFalse($cache->hasCollectedItems('plugin/name', self::class, Collector::class));
        self::assertFalse($cache->hasCollectedItemsForClass('plugin/name', self::class, [new Collector()]));
        self::assertFalse($cache->hasCollectedItemsForClass('plugin/name', self::class, []));

        unlink($file);
    }

    #[Test]
    public function disabledCacheHasFailedReflectionIgnoresStoredClasses(): void
    {
        $cache = new Cache('', [], [], [self::class => true], [], [], '', false, []);

        self::assertFalse($cache->hasFailedReflection(self::class));
    }

    #[Test]
    public function fileHashMatchesUsesMemoOverRecomputedHash(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'cache-memo-');
        self::assertNotFalse($file);
        file_put_contents($file, 'contents');

        $root  = dirname($file) . DIRECTORY_SEPARATOR;
        $cache = Cache::fromJSON([], $root);
        $hash  = md5_file($file);
        self::assertNotFalse($hash);
        $cache->fileHash($file, $hash);

        self::assertTrue($cache->fileHashMatches($file));

        $fileHashes = new ReflectionProperty($cache, 'fileHashes');
        $fileHashes->setValue($cache, []);

        self::assertTrue($cache->fileHashMatches($file));

        unlink($file);
    }

    #[Test]
    public function jsonSerializeSortsStringKeysAtAllLevels(): void
    {
        $cache = Cache::fromJSON([], '');
        $cache->fileHash('z-file.php', 'hash-z');
        $cache->fileHash('a-file.php', 'hash-a');
        $cache->classFilterOutcome(Item::class, 'filter-b', true);
        $cache->classFilterOutcome(Collector::class, 'filter-a', false);
        $cache->classFilePath(Item::class, 'z-file.php');
        $cache->classFilePath(Collector::class, 'a-file.php');
        $cache->failedReflection(Item::class);
        $cache->failedReflection(Collector::class);
        $cache->collectedItems('plugin/z', Item::class, Item::class, ['item-b']);
        $cache->collectedItems('plugin/a', Collector::class, Collector::class, ['item-a']);
        $cache->collectedItems('plugin/a', Collector::class, Item::class, ['item-z']);
        $cache->collectedItems('plugin/a', Item::class, Collector::class, ['item-nested']);

        $filterOutcomes = [
            md5(Collector::class . '_=_filter-a') => false,
            md5(Item::class . '_=_filter-b') => true,
        ];
        ksort($filterOutcomes);

        self::assertSame([
            'classFilePaths' => [
                Collector::class => 'a-file.php',
                Item::class => 'z-file.php',
            ],
            'classFilterOutcome' => $filterOutcomes,
            'collectedItems' => [
                'plugin/a' => [
                    Collector::class => [
                        Collector::class => ['item-a'],
                        Item::class => ['item-z'],
                    ],
                    Item::class => [
                        Collector::class => ['item-nested'],
                    ],
                ],
                'plugin/z' => [
                    Item::class => [
                        Item::class => ['item-b'],
                    ],
                ],
            ],
            'failedReflections' => [Item::class, Collector::class],
            'fileHashes' => [
                'a-file.php' => 'hash-a',
                'z-file.php' => 'hash-z',
            ],
            'installedJsonHash' => '',
        ], $cache->jsonSerialize());
    }

    #[Test]
    public function fileHashMatchesUsesRelativePaths(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'cache-test-');
        self::assertNotFalse($file);
        file_put_contents($file, 'contents');

        $root  = dirname($file) . DIRECTORY_SEPARATOR;
        $cache = Cache::fromJSON([], $root);
        $hash  = md5_file($file);
        self::assertNotFalse($hash);
        $cache->fileHash($file, $hash);

        self::assertTrue($cache->fileHashMatches($file));
        self::assertTrue($cache->fileHashMatches($file));

        unlink($file);
    }

    #[Test]
    public function getCollectedItemsReturnsNullWhenDisabledEvenWithData(): void
    {
        $cache = new Cache(
            '',
            [],
            [],
            [],
            ['plugin/name' => [self::class => [Collector::class => ['item']]]],
            [],
            '',
            false,
            [],
        );

        self::assertNull($cache->getCollectedItems('plugin/name', self::class, Collector::class));
    }

    #[Test]
    public function relativePathWithEmptyRootKeepsAbsoluteFileHashKeys(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'cache-empty-root-');
        self::assertNotFalse($file);
        file_put_contents($file, 'contents');

        $cache = Cache::fromJSON([], '');
        $hash  = md5_file($file);
        self::assertNotFalse($hash);
        $cache->fileHash($file, $hash);

        self::assertSame([$file => $hash], $cache->jsonSerialize()['fileHashes']);
        self::assertTrue($cache->fileHashMatches($file));

        unlink($file);
    }

    #[Test]
    public function classFilePathRoundTrips(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'cache-test-');
        self::assertNotFalse($file);

        $root  = dirname($file) . DIRECTORY_SEPARATOR;
        $cache = Cache::fromJSON([], $root);
        $cache->classFilePath(self::class, $file);

        self::assertSame($file, $cache->getClassAbsoluteFilePath(self::class));

        unlink($file);
    }

    #[Test]
    public function classFilePathRoundTripsWithMixedDirectorySeparators(): void
    {
        $root = 'C:\\Users\\example\\AppData\\Local\\Temp/';
        $file = 'C:\\Users\\example\\AppData\\Local\\Temp\\cache-test.tmp';

        $cache = Cache::fromJSON([], $root);
        $cache->classFilePath(self::class, $file);

        self::assertSame(
            str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $file),
            $cache->getClassAbsoluteFilePath(self::class),
        );
    }

    #[Test]
    public function legacyClassFilterOutcomeEntriesAreMigrated(): void
    {
        $serializedFilter = 'O:8:"stdClass":0:{}';
        $filterKeyHash    = md5($serializedFilter);

        $cache = Cache::fromJSON([
            'classFilterOutcome' => [
                md5('WyriHaximus\\Foo_=_' . $serializedFilter) => [
                    'class' => 'WyriHaximus\\Foo',
                    'filterKey' => $serializedFilter,
                    'outcome' => true,
                ],
            ],
        ], '');

        self::assertTrue($cache->getClassFilterOutcome('WyriHaximus\\Foo', $filterKeyHash));
    }

    #[Test]
    public function collectedItemsRoundTrip(): void
    {
        $cache = Cache::fromJSON([], '');
        $item  = new Item('WyriHaximus\\Event', self::class, 'handle', false, false);

        $cache->collectedItems('wyrihaximus/broadcast', self::class, Collector::class, [ItemSerializer::serialize($item)]);

        $cachedItems = $cache->getCollectedItems('wyrihaximus/broadcast', self::class, Collector::class);
        self::assertNotNull($cachedItems);
        self::assertSame([ItemSerializer::serialize($item)], $cachedItems);
        self::assertTrue($cache->hasCollectedItemsForClass('wyrihaximus/broadcast', self::class, [new Collector()]));
        self::assertEquals($item, ItemSerializer::unserialize($cachedItems[0]));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function itemPaths(): iterable
    {
        yield 'a path in the project' => ['/opt/app/', '/opt/app/public/', false];
        yield 'the project itself' => ['/opt/app/', '/opt/app', false];
        yield 'a path in the project with other directory separators' => ['C:\\app\\', 'C:/app/public', false];
        yield 'a path in the project with the directory separators the other way around' => ['C:/app/', 'C:\\app\\public', false];
        yield 'a relative path' => ['/opt/app/', 'public/', true];
        yield 'a path outside the project' => ['/opt/app/', '/usr/share/public/', true];
        yield 'no known project root' => ['', '/opt/app/public/', true];
    }

    #[Test]
    #[DataProvider('itemPaths')]
    public function collectedItemsWithAPathInTheProjectAreNotCached(string $root, string $path, bool $cached): void
    {
        $cache    = Cache::fromJSON([], $root);
        $portable = ItemSerializer::serialize(new Item('event', self::class, 'handle', false, false));
        $items    = [$portable, ItemSerializer::serialize(new Item($path, self::class, 'handle', false, false))];

        $cache->collectedItems('plugin/name', self::class, Collector::class, [$portable]);
        $cache->collectedItems('plugin/name', self::class, Collector::class, $items);

        self::assertSame($cached ? $items : null, $cache->getCollectedItems('plugin/name', self::class, Collector::class));
        self::assertSame($cached, $cache->hasCollectedItems('plugin/name', self::class, Collector::class));
    }

    #[Test]
    public function emptyCollectedItemsAreCached(): void
    {
        $cache = Cache::fromJSON([], '');

        $cache->collectedItems('wyrihaximus/broadcast', 'WyriHaximus\\Foo', Collector::class, []);

        self::assertSame([], $cache->getCollectedItems('wyrihaximus/broadcast', 'WyriHaximus\\Foo', Collector::class));
        self::assertTrue($cache->hasCollectedItems('wyrihaximus/broadcast', 'WyriHaximus\\Foo', Collector::class));
    }

    #[Test]
    public function fromJSONSkipsInvalidClassFilterOutcomeEntries(): void
    {
        $validBoolKey = md5('WyriHaximus\\Bool_=_filter');
        $legacyKey    = md5('WyriHaximus\\Legacy_=_legacy-filter');

        $cache = Cache::fromJSON([
            'classFilterOutcome' => [
                0 => true,
                $validBoolKey => true,
                'invalid-string' => 'nope',
                'invalid-missing-outcome' => ['class' => 'WyriHaximus\\Foo'],
                'invalid-missing-class' => ['outcome' => true],
                'invalid-outcome-type' => [
                    'class' => 'WyriHaximus\\Foo',
                    'outcome' => 'yes',
                ],
                'invalid-class-type' => [
                    'class' => 123,
                    'outcome' => true,
                ],
                $legacyKey => [
                    'class' => 'WyriHaximus\\Legacy',
                    'outcome' => false,
                ],
            ],
            'installedJsonHash' => 123,
        ], '');

        self::assertTrue($cache->getClassFilterOutcome('WyriHaximus\\Bool', 'filter'));

        $serialized = $cache->jsonSerialize();
        self::assertIsArray($serialized['classFilterOutcome']);
        self::assertFalse($serialized['classFilterOutcome'][$legacyKey]);
        self::assertNull($cache->getClassFilterOutcome('WyriHaximus\\Missing', 'filter'));
        self::assertSame('', $serialized['installedJsonHash']);
    }

    #[Test]
    public function installedJsonHashMatchesReturnsFalseForEmptyHash(): void
    {
        $file = $this->getTmpDir() . 'installed.json';
        file_put_contents($file, self::installedJson([['name' => 'a/a', 'version' => '1.0.0']], []));

        self::assertFalse(Cache::fromJSON(['installedJsonHash' => ''], '')->installedJsonHashMatches($file));
    }

    #[Test]
    public function installedJsonHashMatchesReturnsFalseForMissingFile(): void
    {
        $cache = Cache::fromJSON(['installedJsonHash' => 'deadbeef'], '');
        self::assertFalse($cache->installedJsonHashMatches($this->getTmpDir() . 'missing-installed.json'));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function installedJsonChanges(): iterable
    {
        $production = [['name' => 'a/a', 'version' => '1.0.0'], ['name' => 'c/c', 'version' => '1.0.0']];
        $updated    = [['name' => 'a/a', 'version' => '1.0.0'], ['name' => 'c/c', 'version' => '2.0.0']];
        $dev        = self::installedJson($production, [['name' => 'b/b', 'version' => '1.0.0']]);
        $noDev      = self::installedJson($production);

        yield 'the same dev install' => [$dev, $dev, true];
        yield 'the same --no-dev install' => [$noDev, $noDev, true];
        yield 'a --no-dev install using the cache of a dev install' => [$dev, $noDev, true];
        yield 'a dev install using the cache of a --no-dev install' => [$noDev, $dev, false];
        yield 'a dev install without dev packages using the cache of a --no-dev install' => [$noDev, self::installedJson($production, []), false];
        yield 'an updated dev package' => [$dev, self::installedJson($production, [['name' => 'b/b', 'version' => '2.0.0']]), false];
        yield 'an updated production package on a dev install' => [$dev, self::installedJson($updated, [['name' => 'b/b', 'version' => '1.0.0']]), false];
        yield 'an updated production package on a --no-dev install' => [$dev, self::installedJson($updated), false];
        yield 'a dev package that became a production package' => [$dev, self::installedJson([...$production, ['name' => 'b/b', 'version' => '1.0.0']]), false];
        yield 'a dev package with capitals in its name' => [self::installedJson($production, [['name' => 'B/B', 'version' => '1.0.0']]), $noDev, true];

        foreach (['source', 'dist'] as $key) {
            yield 'another ' . $key . ' reference for the same version' => [
                self::installedJson([['name' => 'a/a', 'version' => 'dev-main', $key => ['reference' => 'old']]]),
                self::installedJson([['name' => 'a/a', 'version' => 'dev-main', $key => ['reference' => 'new']]]),
                false,
            ];
        }

        yield 'other metadata for the same code' => [
            self::installedJson([['name' => 'a/a', 'version' => '1.0.0']]),
            self::installedJson([['name' => 'a/a', 'version' => '1.0.0', 'published-time' => '2026-12-15T00:00:00+00:00']]),
            true,
        ];

        yield 'another package with the same version' => [
            self::installedJson([['name' => 'a/a', 'version' => '1.0.0']]),
            self::installedJson([['name' => 'd/d', 'version' => '1.0.0']]),
            false,
        ];

        yield 'without the dev keys it is a dev install' => ['{"packages":[]}', '{"packages":[]}', true];
        yield 'without the dev keys it does not use the cache of a --no-dev install' => [self::installedJson([]), '{"packages":[]}', false];
        yield 'an empty file counts as no packages' => ['', self::installedJson([], []), true];
        yield 'an empty file does not use the cache of an install with packages' => [$dev, '', false];
    }

    #[Test]
    #[DataProvider('installedJsonChanges')]
    public function installedJsonHashMatchesOnTheSamePackages(string $cached, string $installed, bool $matches): void
    {
        $file  = $this->getTmpDir() . 'installed.json';
        $cache = Cache::fromJSON([], '');

        file_put_contents($file, $cached);
        $cache->setInstalledJsonHash($file);
        file_put_contents($file, $installed);

        self::assertSame($matches, $cache->installedJsonHashMatches($file));
    }

    #[Test]
    public function setInstalledJsonHashSkipsMissingFileAndUnreadableHash(): void
    {
        $cache = Cache::fromJSON([], '');
        $cache->setInstalledJsonHash(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cache-missing-installed.json');
        self::assertSame('', $cache->jsonSerialize()['installedJsonHash']);

        $path = FilesystemFixtures::pathThatExistsButCannotBeReadAsFile();

        SuppressExpectedErrors::during(static function () use ($cache, $path): void {
            $cache->setInstalledJsonHash($path);
        });

        self::assertSame('', $cache->jsonSerialize()['installedJsonHash']);
    }

    #[Test]
    public function fileHashMatchesWhenFileMissingOrHashDiffers(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'cache-hash-');
        self::assertNotFalse($file);
        file_put_contents($file, 'contents');

        $root         = dirname($file) . DIRECTORY_SEPARATOR;
        $relativePath = str_replace($root, '', $file);
        $cache        = Cache::fromJSON([
            'fileHashes' => [$relativePath => 'not-the-real-hash'],
        ], $root);

        self::assertFalse($cache->fileHashMatches($file));

        $missing = $file . '-gone';
        self::assertFalse($cache->fileHashMatches($missing));

        $unknown = tempnam(sys_get_temp_dir(), 'cache-unknown-');
        self::assertNotFalse($unknown);
        file_put_contents($unknown, 'other');
        self::assertFalse($cache->fileHashMatches($unknown));

        unlink($file);
        unlink($unknown);
    }

    #[Test]
    public function getClassAbsoluteFilePathReturnsNullWhenMissing(): void
    {
        $cache = Cache::fromJSON([], '/tmp/');

        self::assertNull($cache->getClassAbsoluteFilePath(self::class));

        $cache->classFilePath(self::class, '');
        self::assertSame([], $cache->jsonSerialize()['classFilePaths']);
        self::assertNull($cache->getClassAbsoluteFilePath(self::class));
    }

    #[Test]
    public function collectedItemsMissingCollectorReturnsNullAndFalse(): void
    {
        $cache = Cache::fromJSON([], '');
        $cache->collectedItems('wyrihaximus/broadcast', self::class, Collector::class, ['item']);

        self::assertNull($cache->getCollectedItems('wyrihaximus/broadcast', self::class, Item::class));
        self::assertFalse($cache->hasCollectedItems('wyrihaximus/broadcast', self::class, Item::class));
        self::assertFalse($cache->hasCollectedItemsForClass('wyrihaximus/broadcast', 'Other\\Class', [new Collector()]));
        self::assertTrue($cache->hasCollectedItemsForClass('wyrihaximus/broadcast', self::class, []));
    }

    #[Test]
    public function relativePathOutsideRootKeepsOriginalPath(): void
    {
        $outside = tempnam(sys_get_temp_dir(), 'cache-outside-');
        self::assertNotFalse($outside);
        file_put_contents($outside, 'outside');

        $root  = '/definitely/not/the/root/';
        $cache = Cache::fromJSON([], $root);
        $hash  = md5_file($outside);
        self::assertNotFalse($hash);
        $cache->fileHash($outside, $hash);
        $cache->classFilePath(self::class, $outside);

        self::assertTrue($cache->fileHashMatches($outside));
        self::assertSame([$outside => $hash], $cache->jsonSerialize()['fileHashes']);

        $serialized = $cache->jsonSerialize();
        self::assertIsArray($serialized['classFilePaths']);
        self::assertSame($outside, $serialized['classFilePaths'][self::class]);
        self::assertSame(
            str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $root . $outside),
            $cache->getClassAbsoluteFilePath(self::class),
        );

        unlink($outside);
    }

    #[Test]
    public function failedReflectionRoundTrip(): void
    {
        $cache = Cache::fromJSON([
            'failedReflections' => [self::class],
        ], '');

        self::assertTrue($cache->hasFailedReflection(self::class));
        self::assertSame([self::class], $cache->failedReflectionClasses());

        $cache->failedReflection(Item::class);

        $failedReflections = new ReflectionProperty($cache, 'failedReflections');
        self::assertSame([self::class => true, Item::class => true], $failedReflections->getValue($cache));
        self::assertTrue($cache->hasFailedReflection(Item::class));
    }

    /**
     * @param list<array{name: string, version: string, source?: array{reference: string}, dist?: array{reference: string}, published-time?: string}> $packages
     * @param list<array{name: string, version: string}>|false                                                                                        $devPackages False for a `--no-dev` install
     */
    private static function installedJson(array $packages, array|false $devPackages = false): string
    {
        return json_encode([
            'packages' => [...$packages, ...($devPackages === false ? [] : $devPackages)],
            'dev' => $devPackages !== false,
            'dev-package-names' => array_map(static fn (array $package): string => strtolower($package['name']), $devPackages === false ? [] : $devPackages),
        ], JSON_THROW_ON_ERROR);
    }

    private function installedJsonHash(string $file): string
    {
        $cache = Cache::fromJSON([], '');
        $cache->setInstalledJsonHash($file);
        $hash = $cache->jsonSerialize()['installedJsonHash'];
        self::assertIsString($hash);
        self::assertNotSame('', $hash);

        return $hash;
    }
}
