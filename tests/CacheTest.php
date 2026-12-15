<?php

declare(strict_types=1);

namespace WyriHaximus\Tests\Composer\GenerativePluginTooling;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use RuntimeException;
use WyriHaximus\Composer\GenerativePluginTooling\Cache;
use WyriHaximus\Composer\GenerativePluginTooling\Helper\ItemSerializer;
use WyriHaximus\Tests\Composer\GenerativePluginTooling\Support\FilesystemFixtures;
use WyriHaximus\Tests\Composer\GenerativePluginTooling\Support\SuppressExpectedErrors;
use WyriHaximus\TestUtilities\TestCase;

use function array_map;
use function file_put_contents;
use function json_encode;
use function md5;
use function md5_file;
use function restore_error_handler;
use function set_error_handler;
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
        self::assertFalse($cache->classFilesMatch(self::class));
        self::assertNull($cache->getClassFilterOutcome(self::class, self::class));
        self::assertFalse($cache->hasFailedReflection(self::class));
        self::assertFalse($cache->installedJsonHashMatches(__FILE__));
        self::assertNull($cache->getCollectedItems('plugin/name', self::class, Collector::class));
        self::assertFalse($cache->hasCollectedItems('plugin/name', self::class, Collector::class));
        self::assertFalse($cache->hasCollectedItemsForClass('plugin/name', self::class, [new Collector()]));

        $cache->classFiles(self::class, [__FILE__ => 'hash']);
        $cache->classFilterOutcome(self::class, self::class, true);
        $cache->failedReflection(self::class);
        $cache->setInstalledJsonHash(__FILE__);
        $cache->collectedItems('plugin/name', self::class, self::class, [ItemSerializer::serialize(new Item('event', self::class, 'method', false, false))]);

        self::assertSame([
            'classFiles' => [],
            'classFilterOutcome' => [],
            'collectedItems' => [],
            'failedReflections' => [],
            'installedJsonHash' => '',
        ], $cache->jsonSerialize());
    }

    #[Test]
    public function fromJSONCreatesEnabledCache(): void
    {
        $cache = Cache::fromJSON(['installedJsonHash' => 123], '');

        self::assertTrue($cache->isEnabled());
        self::assertSame([
            'classFiles' => [],
            'classFilterOutcome' => [],
            'collectedItems' => [],
            'failedReflections' => [],
            'installedJsonHash' => '',
        ], $cache->jsonSerialize());
    }

    #[Test]
    public function fromJSONPreservesPopulatedState(): void
    {
        $json = [
            'classFiles' => [self::class => ['path/to/class.php' => 'abc123']],
            'classFilterOutcome' => [self::class => ['filter' => true]],
            'collectedItems' => ['plugin/name' => [self::class => [Collector::class => ['item-1', 'item-2']]]],
            'failedReflections' => [Item::class],
            'installedJsonHash' => 'hash',
        ];

        self::assertSame($json, Cache::fromJSON($json, '')->jsonSerialize());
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
            [self::class => [$file => $hash]],
            [self::class => ['filter' => true]],
            [self::class => true],
            ['plugin/name' => [self::class => [Collector::class => ['item']]]],
            $this->installedJsonHash($file),
            false,
            [],
        );

        self::assertFalse($cache->isEnabled());
        self::assertFalse($cache->installedJsonHashMatches($file));
        self::assertFalse($cache->classFilesMatch(self::class));
        self::assertNull($cache->getClassFilterOutcome(self::class, 'filter'));
        self::assertFalse($cache->hasFailedReflection(self::class));
        self::assertNull($cache->getCollectedItems('plugin/name', self::class, Collector::class));
        self::assertFalse($cache->hasCollectedItems('plugin/name', self::class, Collector::class));
        self::assertFalse($cache->hasCollectedItemsForClass('plugin/name', self::class, [new Collector()]));
        self::assertFalse($cache->hasCollectedItemsForClass('plugin/name', self::class, []));

        unlink($file);
    }

    #[Test]
    public function disabledCacheHasFailedReflectionIgnoresStoredClasses(): void
    {
        $cache = new Cache('', [], [], [self::class => true], [], '', false, []);

        self::assertFalse($cache->hasFailedReflection(self::class));
    }

    #[Test]
    public function classFilesMatchUntilAFileChanges(): void
    {
        $root  = $this->getTmpDir();
        $files = [$root . 'b.php' => md5('b'), $root . 'a.php' => md5('a')];
        file_put_contents($root . 'a.php', 'a');
        file_put_contents($root . 'b.php', 'b');

        $cache = Cache::fromJSON([], $root);
        self::assertFalse($cache->classFilesMatch(self::class));
        $cache->classFiles(self::class, $files);
        self::assertTrue($cache->classFilesMatch(self::class));

        $json = $cache->jsonSerialize();
        self::assertSame([self::class => ['a.php' => md5('a'), 'b.php' => md5('b')]], $json['classFiles']);
        self::assertTrue(Cache::fromJSON($json, $root)->classFilesMatch(self::class));

        file_put_contents($root . 'b.php', 'changed');
        self::assertFalse(Cache::fromJSON($json, $root)->classFilesMatch(self::class));

        unlink($root . 'b.php');
        self::assertFalse(Cache::fromJSON($json, $root)->classFilesMatch(self::class));
    }

    #[Test]
    public function classFilesDoNotMatchWhenAFileIsUnreadable(): void
    {
        $file  = FilesystemFixtures::pathThatExistsButCannotBeReadAsFile();
        $cache = Cache::fromJSON(['classFiles' => [self::class => [$file => md5('a')]]], '');

        set_error_handler(static function (int $level, string $message): never {
            throw new RuntimeException($message);
        });
        try {
            self::assertFalse($cache->classFilesMatch(self::class));
        } finally {
            restore_error_handler();
        }
    }

    #[Test]
    public function classFilesAreOnlyReadOnce(): void
    {
        $root = $this->getTmpDir();
        file_put_contents($root . 'a.php', 'a');
        $cache = Cache::fromJSON(['classFiles' => [self::class => ['a.php' => md5('a')]]], $root);

        self::assertTrue($cache->classFilesMatch(self::class));
        $cache->classFiles(Item::class, [$root . 'b.php' => md5('b')]);
        file_put_contents($root . 'a.php', 'changed');
        self::assertTrue($cache->classFilesMatch(self::class));
    }

    #[Test]
    public function classFilesMatchUsesTheContentsThatWereReflected(): void
    {
        $root = $this->getTmpDir();
        file_put_contents($root . 'a.php', 'a');
        $cache = Cache::fromJSON(['classFiles' => [self::class => ['a.php' => md5('a')]]], $root);
        self::assertTrue($cache->classFilesMatch(self::class));

        $cache->classFiles(self::class, [$root . 'a.php' => md5('changed')]);

        self::assertTrue($cache->classFilesMatch(self::class));
    }

    /** @return iterable<string, array{array<string, string>, array<string, string>, bool}> */
    public static function classFileChanges(): iterable
    {
        yield 'the same files' => [['a.php' => 'a', 'b.php' => 'b'], ['b.php' => 'b', 'a.php' => 'a'], true];
        yield 'other contents' => [['a.php' => 'a'], ['a.php' => 'changed'], false];
        yield 'another file' => [['a.php' => 'a'], ['b.php' => 'a'], false];
        yield 'an extra file' => [['a.php' => 'a'], ['a.php' => 'a', 'b.php' => 'b'], false];
        yield 'unknown files' => [['a.php' => 'a'], [], false];
        yield 'files that stay unknown' => [[], [], false];
    }

    /**
     * @param array<string, string> $before
     * @param array<string, string> $after
     */
    #[Test]
    #[DataProvider('classFileChanges')]
    public function classFilesForgetsTheResultsFromOtherContents(array $before, array $after, bool $kept): void
    {
        $cache = Cache::fromJSON([], '');
        foreach ([self::class, Item::class] as $class) {
            $cache->classFiles($class, $before);
            $cache->classFilterOutcome($class, 'filter', true);
            $cache->collectedItems('plugin/a', $class, Collector::class, ['item']);
            $cache->collectedItems('plugin/b', $class, Collector::class, ['item']);
        }

        $cache->classFiles(self::class, $after);

        self::assertSame($kept ? true : null, $cache->getClassFilterOutcome(self::class, 'filter'));
        self::assertSame($kept, $cache->hasCollectedItems('plugin/a', self::class, Collector::class));
        self::assertSame($kept, $cache->hasCollectedItems('plugin/b', self::class, Collector::class));
        self::assertTrue($cache->getClassFilterOutcome(Item::class, 'filter'));
        self::assertTrue($cache->hasCollectedItems('plugin/a', Item::class, Collector::class));
        self::assertTrue($cache->hasCollectedItems('plugin/b', Item::class, Collector::class));
    }

    #[Test]
    public function jsonSerializeSortsStringKeysAtAllLevels(): void
    {
        $cache = Cache::fromJSON([], '');
        $cache->classFiles(Item::class, ['z-file.php' => 'hash-z', 'a-file.php' => 'hash-a']);
        $cache->classFiles(Collector::class, ['a-file.php' => 'hash-a']);
        $cache->classFilterOutcome(Item::class, 'filter-b', true);
        $cache->classFilterOutcome(Collector::class, 'filter-a', false);
        $cache->failedReflection(Item::class);
        $cache->failedReflection(Collector::class);
        $cache->collectedItems('plugin/z', Item::class, Item::class, ['item-b']);
        $cache->collectedItems('plugin/a', Collector::class, Collector::class, ['item-a']);
        $cache->collectedItems('plugin/a', Collector::class, Item::class, ['item-z']);
        $cache->collectedItems('plugin/a', Item::class, Collector::class, ['item-nested']);

        self::assertSame([
            'classFiles' => [
                Collector::class => ['a-file.php' => 'hash-a'],
                Item::class => ['a-file.php' => 'hash-a', 'z-file.php' => 'hash-z'],
            ],
            'classFilterOutcome' => [
                Collector::class => ['filter-a' => false],
                Item::class => ['filter-b' => true],
            ],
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
            'installedJsonHash' => '',
        ], $cache->jsonSerialize());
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
            '',
            false,
            [],
        );

        self::assertNull($cache->getCollectedItems('plugin/name', self::class, Collector::class));
    }

    #[Test]
    public function classFilesUsesRelativePathsWithMixedDirectorySeparators(): void
    {
        $cache = Cache::fromJSON([], 'C:\\Users\\example\\AppData/');
        $cache->classFiles(self::class, ['C:\\Users\\example\\AppData\\src/Foo.php' => 'hash']);

        self::assertSame([self::class => ['src' . DIRECTORY_SEPARATOR . 'Foo.php' => 'hash']], $cache->jsonSerialize()['classFiles']);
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
    public function classFilesOutsideTheProjectKeepTheirPath(): void
    {
        $cache = Cache::fromJSON([], '/definitely/not/the/root/');
        $cache->classFiles(self::class, [__FILE__ => 'hash']);

        self::assertSame([self::class => [__FILE__ => 'hash']], $cache->jsonSerialize()['classFiles']);
    }

    #[Test]
    public function hasFailedReflectionUntilAFileChanges(): void
    {
        $root = $this->getTmpDir();
        file_put_contents($root . 'a.php', 'a');
        $cache = Cache::fromJSON([], $root);
        $cache->classFiles(self::class, [$root . 'a.php' => md5('a')]);
        $cache->failedReflection(self::class);
        $cache->classFiles(Item::class, []);
        $cache->failedReflection(Item::class);
        $json = $cache->jsonSerialize();

        $cache = Cache::fromJSON($json, $root);
        self::assertTrue($cache->hasFailedReflection(self::class));

        file_put_contents($root . 'a.php', 'changed');
        $cache = Cache::fromJSON($json, $root);
        self::assertFalse($cache->hasFailedReflection(self::class));
        self::assertTrue($cache->hasFailedReflection(Item::class), 'unknown files only depend on installed.json');

        $cache->classFiles(self::class, [$root . 'a.php' => md5('changed')]);
        self::assertSame([Item::class], $cache->failedReflectionClasses());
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
