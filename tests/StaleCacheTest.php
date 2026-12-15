<?php

declare(strict_types=1);

namespace WyriHaximus\Tests\Composer\GenerativePluginTooling;

use Composer\Composer;
use Composer\Config;
use Composer\Package\RootPackage;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use WyriHaximus\Composer\GenerativePluginTooling\Cache\CacheFilePath;
use WyriHaximus\Composer\GenerativePluginTooling\Cache\Store;
use WyriHaximus\Composer\GenerativePluginTooling\ClassReflectorStore;
use WyriHaximus\Composer\GenerativePluginTooling\FailedReflectionsStore;
use WyriHaximus\Composer\GenerativePluginTooling\Filter\Class\IsInstantiable;
use WyriHaximus\Composer\GenerativePluginTooling\Filter\Package\ComposerJsonHasItemWithSpecificValue;
use WyriHaximus\Composer\GenerativePluginTooling\GenerativePluginExecutioner;
use WyriHaximus\Composer\GenerativePluginTooling\Item as ItemContract;
use WyriHaximus\Composer\GenerativePluginTooling\ReflectionsStore;
use WyriHaximus\TestUtilities\TestCase;

use function array_keys;
use function array_map;
use function array_values;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function is_dir;
use function json_decode;
use function json_encode;
use function mkdir;
use function str_replace;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;

final class StaleCacheTest extends TestCase
{
    private const string VENDOR_PACKAGE = 'wyrihaximus/makefiles';

    /** @return iterable<string, array{array<string, string>, array<string, string|null>, list<string>}> */
    public static function changes(): iterable
    {
        $before = 'final class Worker { public function before(int $i): void {} }';
        $after  = 'final class Worker { public function after(int $i): void {} }';

        yield 'a changed method' => [['Worker' => $before], ['Worker' => $after], ['after']];
        yield 'an added method' => [['Worker' => $before], ['Worker' => 'final class Worker { public function before(int $i): void {} public function after(int $i): void {} }'], ['before', 'after']];
        yield 'a class that no longer passes the filters' => [['Worker' => $before], ['Worker' => 'abstract class Worker { public function before(int $i): void {} }'], []];
        yield 'a class that passes the filters from now on' => [['Worker' => 'abstract class Worker { public function before(int $i): void {} }'], ['Worker' => $before], ['before']];
        yield 'a class that could not be reflected before' => [['Worker' => 'final class Worker implements Missing { public function before(int $i): void {} }'], ['Worker' => $before], ['before']];
        yield 'a class that no longer extends a class from PHP' => [['Worker' => 'final class Worker extends \RuntimeException { public function before(int $i): void {} }'], ['Worker' => $before], ['before']];
        yield 'a parent that no longer extends a class from PHP' => [
            ['Worker' => 'final class Worker extends Base {}', 'Base' => 'abstract class Base extends \RuntimeException { public function before(int $i): void {} }'],
            ['Base' => 'abstract class Base { public function before(int $i): void {} }'],
            ['before'],
        ];

        yield 'a missing interface that got added' => [['Worker' => 'final class Worker implements Contract { public function before(int $i): void {} }'], ['Contract' => 'interface Contract {}'], ['before']];
        yield 'a changed parent' => [
            ['Worker' => 'final class Worker extends Base {}', 'Base' => 'abstract class Base { public function before(int $i): void {} }'],
            ['Base' => 'abstract class Base { public function after(int $i): void {} }'],
            ['after'],
        ];

        yield 'a changed parent of the parent' => [
            ['Worker' => 'final class Worker extends Base {}', 'Base' => 'abstract class Base extends Root {}', 'Root' => 'abstract class Root { public function before(int $i): void {} }'],
            ['Root' => 'abstract class Root { public function after(int $i): void {} }'],
            ['after'],
        ];

        yield 'a changed trait' => [
            ['Worker' => 'final class Worker { use Shared; }', 'Shared' => 'trait Shared { public function before(int $i): void {} }'],
            ['Shared' => 'trait Shared { public function after(int $i): void {} }'],
            ['after'],
        ];

        yield 'a changed trait of a trait of the parent' => [
            ['Worker' => 'final class Worker extends Base {}', 'Base' => 'abstract class Base { use Shared; }', 'Shared' => 'trait Shared { use Nested; }', 'Nested' => 'trait Nested { public function before(int $i): void {} }'],
            ['Nested' => 'trait Nested { public function after(int $i): void {} }'],
            ['after'],
        ];

        yield 'a removed interface' => [
            ['Worker' => 'final class Worker implements Contract { public function before(int $i): void {} }', 'Contract' => 'interface Contract {}'],
            ['Contract' => null],
            [],
        ];

        yield 'a missing trait of a trait that got added' => [
            ['Worker' => 'abstract class Worker { use Shared; }', 'Shared' => 'trait Shared { use Nested; }'],
            ['Worker' => 'final class Worker { use Shared; }', 'Nested' => 'trait Nested { public function after(int $i): void {} }'],
            ['after'],
        ];

        yield 'an enum with a missing trait of a trait' => [
            ['Worker' => 'enum Worker { use Shared; }', 'Shared' => 'trait Shared { use Nested; }'],
            ['Worker' => 'final class Worker { use Shared; }', 'Nested' => 'trait Nested { public function after(int $i): void {} }'],
            ['after'],
        ];

        yield 'a class using an interface from PHP with a missing trait of the parent' => [
            ['Worker' => 'final class Worker extends Base implements \Countable {}', 'Base' => 'abstract class Base { use Shared; }'],
            ['Worker' => 'final class Worker extends Base {}', 'Shared' => 'trait Shared { public function after(int $i): void {} }'],
            ['after'],
        ];

        yield 'a missing trait that got added' => [
            ['Worker' => 'abstract class Worker { use Shared; }'],
            ['Worker' => 'final class Worker { use Shared; }', 'Shared' => 'trait Shared { public function after(int $i): void {} }'],
            ['after'],
        ];
    }

    /**
     * @param array<string, string>      $before
     * @param array<string, string|null> $after
     * @param list<string>               $expected
     */
    #[Test]
    #[DataProvider('changes')]
    public function picksUpChanges(array $before, array $after, array $expected): void
    {
        $this->writeClasses($before);
        $this->composerRun();
        $this->writeClasses($after);

        self::assertSame([$expected, $expected], $this->composerRun(), 'first run after the change');
        self::assertSame([$expected, $expected], $this->composerRun(), 'second run after the change');
    }

    #[Test]
    public function picksUpAFileChangedByAPluginDuringTheRun(): void
    {
        $this->writeClasses(['Worker' => 'final class Worker { public function before(int $i): void {} }']);
        $this->composerRun(function (): void {
            $this->writeClasses(['Worker' => 'final class Worker { public function after(int $i): void {} }']);
        });

        self::assertSame([['after'], ['after']], $this->composerRun());
    }

    /** Listeners for example run in this order */
    #[Test]
    public function keepsTheOrderWhenAClassChanges(): void
    {
        $this->writeClasses([
            'One' => 'final class One { public function one(int $i): void {} }',
            'Two' => 'final class Two { public function two(int $i): void {} }',
        ]);
        $order = $this->composerRun();
        self::assertEqualsCanonicalizing(['one', 'two'], $order[0]);

        $this->writeClasses(['One' => 'final class One { public function one(int $changed): void {} }']);
        self::assertSame($order, $this->composerRun());

        $this->writeClasses(['Two' => 'final class Two { public function two(int $changed): void {} }']);
        self::assertSame($order, $this->composerRun());
    }

    #[Test]
    public function doesNotFailOnBrokenFilesOfOtherPackages(): void
    {
        $this->writeClasses([
            'Fine' => 'final class Fine { public function fine(int $i): void {} }',
            'Worker' => 'abstract class Worker { use Shared; }',
            'Shared' => 'trait Shared { use \Broken; }',
        ]);
        mkdir($this->getTmpDir() . 'stubs');
        file_put_contents($this->getTmpDir() . 'stubs/Broken.php', '<?php trait Broken {');

        self::assertSame([['fine'], ['fine']], $this->composerRun());
        self::assertSame([['fine'], ['fine']], $this->composerRun());
    }

    /** Otherwise the class counts as unchanged when only the trait gets added */
    #[Test]
    public function doesNotRememberTheFilesOfAClassWithAMissingTrait(): void
    {
        $this->writeClasses(['Worker' => 'abstract class Worker { use Shared; }', 'Shared' => 'trait Shared { use Nested; }']);
        $this->composerRun();

        self::assertSame([], $this->cacheJson()['classFiles']['StaleCache\Worker']);
    }

    /** Changes the cache file, so the results can only come from there */
    #[Test]
    public function usesTheCacheWhenNothingChanged(): void
    {
        $this->writeClasses([
            'Worker' => 'final class Worker extends Base implements Contract { use Shared; public function before(int $i): void {} }',
            'Base' => 'abstract class Base {}',
            'Contract' => 'interface Contract {}',
            'Shared' => 'trait Shared {}',
        ]);
        self::assertSame([['before'], ['before']], $this->composerRun());

        $cache = $this->cacheJson();
        self::assertSame($this->paths('src/Base.php', 'src/Contract.php', 'src/Shared.php', 'src/Worker.php'), array_keys($cache['classFiles']['StaleCache\Worker']));
        $cache['collectedItems'][SecondPlugin::name()]['StaleCache\Worker'][Collector::class] = [];
        file_put_contents($this->cacheFile(), json_encode($cache, JSON_THROW_ON_ERROR));

        self::assertSame([['before'], []], $this->composerRun());
    }

    /** Their stubs come from a dev package, so they're not there on --no-dev */
    #[Test]
    public function doesNotDependOnStubsForInterfacesFromPHP(): void
    {
        $this->writeClasses(['Worker' => 'final class Worker implements \JsonSerializable { public function before(int $i): void {} public function jsonSerialize(): array {} }']);
        $stub = $this->getTmpDir() . 'stubs/JsonSerializable.php';
        mkdir(dirname($stub));
        file_put_contents($stub, '<?php interface JsonSerializable {}');

        self::assertSame([['before'], ['before']], $this->composerRun());
        file_put_contents($stub, '<?php');
        self::assertSame([['before'], ['before']], $this->composerRun());
    }

    /** Looking for a missing class is slow, so only do that again when it could have been added */
    #[Test]
    public function remembersFailedReflectionsThatCannotBeFixedInTheProject(): void
    {
        $this->writeClasses([
            'MissingInterface' => 'final class MissingInterface implements Missing {}',
            'SomeException' => 'final class SomeException extends \RuntimeException {}',
            'SomeEnum' => 'enum SomeEnum {}',
            'SomePlugin' => 'final class SomePlugin implements \Composer\Plugin\PluginInterface {}',
        ]);
        $package = $this->getTmpDir() . 'vendor/' . self::VENDOR_PACKAGE . '/';
        mkdir($package . 'src', recursive: true);
        file_put_contents($package . 'composer.json', '{"name":"' . self::VENDOR_PACKAGE . '","autoload":{"psr-4":{"StaleVendor\\\\":"src"}},"extra":{"stale":true}}');
        file_put_contents($package . 'src/Broken.php', '<?php namespace StaleVendor; final class Broken implements Missing {}');
        file_put_contents($package . 'src/BrokenEnum.php', '<?php namespace StaleVendor; enum BrokenEnum { use Shared; }');
        file_put_contents($package . 'src/Shared.php', '<?php namespace StaleVendor; trait Shared { use Missing; }');

        $remembered = ['StaleCache\SomeEnum', 'StaleCache\SomeException', 'StaleCache\SomePlugin', 'StaleVendor\Broken', 'StaleVendor\BrokenEnum', 'StaleVendor\Shared'];

        self::assertSame([[], []], $this->composerRun());
        self::assertEqualsCanonicalizing($remembered, $this->cacheJson()['failedReflections']);
        self::assertSame([[], []], $this->composerRun());
        self::assertEqualsCanonicalizing($remembered, $this->cacheJson()['failedReflections']);
    }

    #[Before]
    public function createProject(): void
    {
        $root = $this->getTmpDir();
        mkdir($root . 'src');
        mkdir($root . 'vendor/composer', recursive: true);
        file_put_contents($root . 'composer.json', '{"name":"stale/cache","autoload":{"psr-4":{"StaleCache\\\\":"src"},"classmap":["stubs"]}}');
        file_put_contents($root . 'vendor/composer/installed.json', '{"packages":[],"dev":true,"dev-package-names":[]}');
    }

    /** Every composer run is a new process, so nothing in memory survives */
    #[Before]
    #[After]
    public function resetStores(): void
    {
        Store::reset();
        ClassReflectorStore::reset();
        FailedReflectionsStore::reset();
        ReflectionsStore::reset();
    }

    /** @param array<string, string|null> $classes Null removes the class */
    private function writeClasses(array $classes): void
    {
        foreach ($classes as $name => $code) {
            $file = $this->getTmpDir() . 'src/' . $name . '.php';
            if ($code === null) {
                unlink($file);
                continue;
            }

            file_put_contents($file, '<?php namespace StaleCache; ' . $code);
        }
    }

    /**
     * @param callable(): void ...$afterFirstPlugin
     *
     * @return list<list<string>> The methods each of the two plugins found
     */
    private function composerRun(callable ...$afterFirstPlugin): array
    {
        $this->resetStores();
        if (! is_dir($this->getTmpDir() . 'stubs')) {
            mkdir($this->getTmpDir() . 'stubs');
        }

        $config = new Config();
        $config->merge(['config' => ['vendor-dir' => $this->getTmpDir() . 'vendor']]);
        $package = new RootPackage('stale/cache', 'dev-main', 'dev-main');
        $package->setAutoload(['psr-4' => ['StaleCache\\' => 'src']]);
        $package->setExtra(['stale' => true]);
        $composer = new Composer();
        $composer->setConfig($config);
        $composer->setPackage($package);
        $io         = new TestIo();
        $filters    = [new ComposerJsonHasItemWithSpecificValue('stale', true), new IsInstantiable()];
        $collectors = [new Collector()];

        Store::setUp(new CacheFilePath($this->getTmpDir(), 'var/cache.json'), $this->getTmpDir() . 'vendor');
        $first = new ConfigurablePlugin($filters, $collectors);
        GenerativePluginExecutioner::execute($composer, $io, $first);
        foreach ($afterFirstPlugin as $callback) {
            $callback();
        }

        $second = new SecondPlugin($filters, $collectors);
        GenerativePluginExecutioner::execute($composer, $io, $second);
        self::assertTrue(Store::store($io));

        return [$this->methods(...$first->compiledItems()), $this->methods(...$second->compiledItems())];
    }

    /** @return list<string> */
    private function methods(ItemContract ...$items): array
    {
        return array_map(static function (ItemContract $item): string {
            self::assertInstanceOf(Item::class, $item);

            return $item->method;
        }, array_values($items));
    }

    /** @return list<string> */
    private function paths(string ...$paths): array
    {
        return str_replace('/', DIRECTORY_SEPARATOR, array_values($paths));
    }

    private function cacheFile(): string
    {
        return $this->getTmpDir() . 'var/cache.json';
    }

    /** @return array{classFiles: array<string, array<string, string>>, collectedItems: array<string, array<string, array<string, list<string>>>>, failedReflections: list<string>} */
    private function cacheJson(): array
    {
        /** @phpstan-ignore return.type */
        return json_decode((string) file_get_contents($this->cacheFile()), true, flags: JSON_THROW_ON_ERROR);
    }
}
