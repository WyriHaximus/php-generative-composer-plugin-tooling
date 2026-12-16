<?php

declare(strict_types=1);

namespace WyriHaximus\Composer\GenerativePluginTooling;

use Composer\Composer;
use Composer\Config;
use Composer\InstalledVersions;
use Composer\IO\IOInterface;
use Composer\Package\Loader\ArrayLoader;
use Composer\Package\Loader\JsonLoader;
use Composer\Package\PackageInterface;
use Composer\Package\RootPackageInterface;
use FilesystemIterator;
use GlobIterator;
use ReflectionClass as NativeReflectionClass;
use Roave\BetterReflection\Reflection\ReflectionClass;
use Roave\BetterReflection\Reflector\DefaultReflector;
use Roave\BetterReflection\Reflector\Exception\IdentifierNotFound;
use Roave\BetterReflection\SourceLocator\Type\Composer\Factory\MakeLocatorForComposerJsonAndInstalledJson;
use Roave\BetterReflection\SourceLocator\Type\Composer\Psr\Exception\InvalidPrefixMapping;
use RuntimeException;
use SplFileInfo;
use WyriHaximus\Composer\GenerativePluginTooling\Cache\Store;
use WyriHaximus\Composer\GenerativePluginTooling\Composer\ASTLocatorStore;
use WyriHaximus\Composer\GenerativePluginTooling\Helper\ItemSerializer;
use WyriHaximus\Lister;

use function array_filter;
use function array_key_exists;
use function array_map;
use function array_pop;
use function array_values;
use function assert;
use function chr;
use function class_exists;
use function count;
use function dirname;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function interface_exists;
use function is_array;
use function is_dir;
use function is_file;
use function is_string;
use function json_decode;
use function json_encode;
use function md5;
use function microtime;
use function mkdir;
use function preg_match;
use function round;
use function rtrim;
use function serialize;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;

use const DIRECTORY_SEPARATOR;

/** @api */
final class GenerativePluginExecutioner
{
    public static function execute(Composer $composer, IOInterface $io, GenerativePlugin $plugin): void
    {
        $start     = microtime(true);
        $vendorDir = self::getVendorDir($composer);

        $io->write('<info>' . $plugin::name() . ':</info> ' . $plugin::log(LogStages::Init));

        $packageFilters = $classFilters = [];
        foreach ($plugin->filters() as $filter) {
            if ($filter instanceof PackageFilter) {
                $packageFilters[] = $filter;
            }

            if (! ($filter instanceof ClassFilter)) {
                continue;
            }

            $classFilters[] = $filter;
        }

        $classFilterKeyHashes = array_map(
            static fn (ClassFilter $classFilter): string => md5(serialize($classFilter)),
            $classFilters,
        );
        $collectors           = array_values([...$plugin->collectors()]);

        $unfilteredPackages = [
            ...self::autoloadablePackages(
                $composer->getPackage(),
                ...self::loadVendorDirPackages($vendorDir),
            ),
        ];

        $packages = [];
        foreach ($unfilteredPackages as $package) {
            foreach ($packageFilters as $packageFilter) {
                if (! $packageFilter($package)) {
                    continue;
                }

                $packages[] = $package;
            }
        }

        unset($unfilteredPackages);

        $items = [];
        foreach (self::listClassNamesInPackages($vendorDir, ...$packages) as $path => $className) {
            $cachedItems = self::tryResolveFromCache($plugin, $className, $classFilterKeyHashes, $collectors);
            if ($cachedItems === false) {
                continue;
            }

            if ($cachedItems !== null) {
                $items = [...$items, ...$cachedItems];
                continue;
            }

            $inVendor = str_starts_with($path, self::normalizePath($vendorDir) . DIRECTORY_SEPARATOR);
            $class    = self::reflectClass($plugin, $io, $vendorDir, $className, $inVendor);
            if (! $class instanceof ReflectionClass) {
                continue;
            }

            foreach ($classFilters as $index => $classFilter) {
                if (! self::classFilterOutcome($class, $classFilter, $classFilterKeyHashes[$index])) {
                    continue 2;
                }
            }

            $cachedItems = self::collectCachedItems($plugin, $class->getName(), $collectors);
            if ($cachedItems !== null) {
                $items = [...$items, ...$cachedItems];
                continue;
            }

            foreach ($collectors as $collector) {
                $collected = [...$collector->collect($class)];
                self::storeCollectedItems($plugin, $class, $collector, ...$collected);
                $items = [...$items, ...$collected];
            }
        }

        $io->write('<info>' . $plugin::name() . ':</info> ' . sprintf($plugin::log(LogStages::Collected), count($items)));

        $plugin->compile(self::locateRootPackageInstallPath($plugin, $composer->getConfig(), $composer->getPackage()), ...$items);

        $io->write('<info>' . $plugin::name() . ':</info> ' . sprintf($plugin::log(LogStages::Completion), round(microtime(true) - $start, 2)));
    }

    /**
     * Find the location where to put the generate PHP class in.
     */
    private static function locateRootPackageInstallPath(
        GenerativePlugin $plugin,
        Config $composerConfig,
        RootPackageInterface $rootPackage,
    ): string {
        $vendorDir = $composerConfig->get('vendor-dir');
        if (! file_exists($vendorDir)) {
            throw new RuntimeException('vendor-dir most be a string');
        }

        // You're on your own
        if ($rootPackage->getName() === $plugin::name()) {
            return dirname($vendorDir);
        }

        return $vendorDir . '/' . $plugin::name();
    }

    /** @return iterable<string, PackageInterface> */
    private static function autoloadablePackages(PackageInterface ...$packages): iterable
    {
        foreach ($packages as $package) {
            // Skip composer/composer to avoid loading Composer's internal classes
            // from vendor, which would conflict with Composer's PHAR classes
            if ($package->getName() === 'composer/composer') {
                continue;
            }

            if (count($package->getAutoload()) === 0) {
                continue;
            }

            if (! array_key_exists('classmap', $package->getAutoload()) && ! array_key_exists('psr-4', $package->getAutoload())) {
                continue;
            }

            yield $package->getName() => $package;
        }
    }

    /**
     * @param non-empty-string $vendorDir
     *
     * @return iterable<non-empty-string, class-string> Keyed by the autoload path they're found in
     */
    private static function listClassNamesInPackages(string $vendorDir, PackageInterface ...$packages): iterable
    {
        foreach ($packages as $package) {
            foreach (self::autoloadPaths($vendorDir, $package) as $path) {
                /** @var class-string $class */
                foreach (self::listClassesInPaths($path) as $class) {
                    if (str_contains($class, chr(0))) {
                        continue;
                    }

                    yield $path => $class;
                }
            }
        }
    }

    /**
     * @param non-empty-string $vendorDir
     *
     * @return iterable<non-empty-string>
     */
    private static function autoloadPaths(string $vendorDir, PackageInterface $package): iterable
    {
        $autoload = $package->getAutoload();

        if (array_key_exists('psr-4', $autoload)) {
            foreach ($autoload['psr-4'] as $path) {
                if (! is_string($path)) {
                    continue;
                }

                if ($package instanceof RootPackageInterface) {
                    yield self::normalizePath(dirname($vendorDir) . DIRECTORY_SEPARATOR . $path);

                    continue;
                }

                $fileName = self::packagePath($vendorDir, $package, $path);
                if ($fileName === '' || ! file_exists($fileName)) {
                    continue;
                }

                yield $fileName;
            }
        }

        if (! array_key_exists('classmap', $autoload)) {
            return;
        }

        /** @var non-empty-string $path */ // phpcs:disable
        foreach ($autoload['classmap'] as $path) {
            if ($package instanceof RootPackageInterface) {
                $normalizedPath = self::normalizePath($path);
                $pathPrefix     = dirname($vendorDir) . DIRECTORY_SEPARATOR;
                if (str_starts_with($normalizedPath, $pathPrefix)) {
                    $pathPrefix = '';
                }

                yield self::normalizePath($pathPrefix . $normalizedPath);
            }

            $fileName = self::packagePath($vendorDir, $package, $path);
            if ($fileName !== '' && file_exists($fileName)) {
                yield $fileName;
            }
        }
    }

    private static function packagePath(string $vendorDir, PackageInterface $package, string $path): string
    {
        return self::normalizePath(
            $vendorDir
            . DIRECTORY_SEPARATOR
            . $package->getName()
            . DIRECTORY_SEPARATOR
            . $path,
        );
    }

    /** @return non-empty-string */
    private static function normalizePath(string $path): string
    {
        /** @var non-empty-string $normalized */
        $normalized = rtrim(str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $path), '/\\');

        return $normalized;
    }

    /**
     * @param non-empty-string $vendorDir
     * @param class-string     $class
     */
    private static function reflectClass(GenerativePlugin $plugin, IOInterface $io, string $vendorDir, string $class, bool $inVendor): ReflectionClass|null
    {
        if (FailedReflectionsStore::has($class)) {
            return null;
        }

        if (Store::cache()->hasFailedReflection($class)) {
            FailedReflectionsStore::add($class);

            return null;
        }

        if (ReflectionsStore::has($class)) {
            return ReflectionsStore::get($class);
        }

        $reflector = self::createClassReflector($vendorDir);
        try {
            $reflection = $reflector->reflectClass($class);
            /**
             * Unit tests will fail if this line isn't here, getMethods will also do the trick
             * Assuming any actual class properties reading will trigger it to be loaded
             * Which will unit tests cause to succeed and not complain about
             * WyriHaximus\Broadcast\Generated\AbstractListenerProvider not being found
             */
            $reflection->getInterfaces();
            ReflectionsStore::add($class, $reflection);
            Store::cache()->classFiles($class, self::classFiles($reflector, $reflection, $inVendor));

            return $reflection;
        } catch (IdentifierNotFound $identifierNotFound) {
            FailedReflectionsStore::add($class);

            // Finding out that a class is missing is slow, so only do that again when it can have been added since. Vendor only
            // changes together with installed.json, and PHP and Composer don't change at all.
            $missing = $identifierNotFound->getIdentifier()->getName();
            $files   = $missing !== $class && self::isPartOfPHPOrComposer($missing) ? self::classFiles($reflector, $reflector->reflectClass($class), $inVendor) : [];
            Store::cache()->classFiles($class, $files);
            if ($inVendor || $files !== []) {
                Store::cache()->failedReflection($class);
            }

            $io->write(sprintf(
                '<error>' . $plugin::name() . ':</error> ' . $plugin::log(LogStages::Error),
                sprintf(
                    'Cannot reflect "<fg=cyan>%s</>": <fg=yellow>%s</>',
                    $class,
                    $identifierNotFound->getMessage(),
                ),
            ));

            return null;
        }
    }

    /**
     * @param non-empty-string $path
     *
     * @return iterable<string>
     */
    private static function listClassesInPaths(string $path): iterable
    {
        if (is_dir($path)) {
            yield from Lister::classesInDirectories($path);
        }

        if (! is_file($path)) {
            return;
        }

        yield from Lister::classesInFiles($path);
    }

    /**
     * @param non-empty-string $vendorDir
     *
     * @return iterable<PackageInterface>
     */
    private static function loadVendorDirPackages(string $vendorDir): iterable
    {
        $loader = new JsonLoader(new ArrayLoader());

        foreach (new GlobIterator($vendorDir . '/*/*/composer.json', FilesystemIterator::KEY_AS_FILENAME | FilesystemIterator::SKIP_DOTS) as $node) {
            assert($node instanceof SplFileInfo);
            $realPath = $node->getRealPath();
            if (! is_string($realPath) || ! is_file($realPath)) {
                continue;
            }

            $composerJson = file_get_contents($realPath);
            if ($composerJson === false) { // @codeCoverageIgnore
                continue; // @codeCoverageIgnore
            }

            $json = json_decode($composerJson, true);
            if (! is_array($json)) {
                continue;
            }

            if (! array_key_exists('name', $json)) {
                continue;
            }

            if (! is_string($json['name'])) {
                continue;
            }

            $json['version'] = InstalledVersions::getVersion($json['name']);

            $jsonString = json_encode($json);

            if (! is_string($jsonString)) {
                continue;
            }

            yield $loader->load($jsonString);
        }
    }

    /** @param non-empty-string $vendorDir */
    private static function createClassReflector(string $vendorDir): DefaultReflector
    {
        if (ClassReflectorStore::has($vendorDir)) {
            return ClassReflectorStore::get($vendorDir);
        }

        while (true) {
            try {
                return self::buildClassReflector($vendorDir);
            } catch (InvalidPrefixMapping $invalidPrefixMapping) {
                $path = self::missingAutoloadDirectoryFromException($invalidPrefixMapping);

                if (is_file($path)) {
                    throw $invalidPrefixMapping;
                }

                if (! is_dir($path)) {
                    mkdir($path, recursive: true);
                }
            }
        }
    }

    /** @param non-empty-string $vendorDir */
    private static function buildClassReflector(string $vendorDir): DefaultReflector
    {
        $installedJsonPath = $vendorDir . '/composer/installed.json';
        $originalContent   = null;

        if (is_file($installedJsonPath)) {
            $originalContent = file_get_contents($installedJsonPath);
            assert(is_string($originalContent));

            $decoded = json_decode($originalContent, true);
            if (! is_array($decoded)) {
                $decoded = ['packages' => [], 'dev' => true, 'dev-package-names' => []];
                file_put_contents($installedJsonPath, json_encode($decoded, JSON_THROW_ON_ERROR));
            } elseif (array_key_exists('packages', $decoded) && is_array($decoded['packages'])) {
                $filtered = array_values(array_filter(
                    $decoded['packages'],
                    static fn (mixed $package): bool => (is_array($package) ? ($package['name'] ?? '') : '') !== 'composer/composer',
                ));

                if ($filtered !== $decoded['packages']) {
                    $decoded['packages'] = $filtered;
                    file_put_contents($installedJsonPath, json_encode($decoded, JSON_THROW_ON_ERROR));
                }
            }
        }

        try {
            $reflector = new DefaultReflector(
                new MakeLocatorForComposerJsonAndInstalledJson()(dirname($vendorDir), ASTLocatorStore::ASTLocator()),
            );
        } finally {
            if ($originalContent !== null) {
                file_put_contents($installedJsonPath, $originalContent);
            }
        }

        ClassReflectorStore::add($vendorDir, $reflector);

        return $reflector;
    }

    /** @return non-empty-string */
    private static function missingAutoloadDirectoryFromException(InvalidPrefixMapping $invalidPrefixMapping): string
    {
        if (preg_match('/ for prefix "(.*)" is not a directory$/', $invalidPrefixMapping->getMessage(), $matches) !== 1) {
            throw $invalidPrefixMapping;
        }

        /** @var non-empty-string $path */
        $path = $matches[1];

        return $path;
    }

    /** @return non-empty-string */
    private static function getVendorDir(Composer $composer): string
    {
        $vendorDir = $composer->getConfig()->get('vendor-dir');
        if ($vendorDir === '' || ! file_exists($vendorDir)) {
            throw new RuntimeException('vendor-dir most be a string');
        }

        return $vendorDir;
    }

    /**
     * @param class-string        $className
     * @param list<string>        $classFilterKeyHashes
     * @param list<ItemCollector> $collectors
     *
     * @return array<Item>|false|null
     */
    private static function tryResolveFromCache(
        GenerativePlugin $plugin,
        string $className,
        array $classFilterKeyHashes,
        array $collectors,
    ): array|false|null {
        if (FailedReflectionsStore::has($className) || Store::cache()->hasFailedReflection($className)) {
            if (Store::cache()->hasFailedReflection($className)) {
                FailedReflectionsStore::add($className);
            }

            return false;
        }

        if (! Store::cache()->classFilesMatch($className)) {
            return null;
        }

        foreach ($classFilterKeyHashes as $filterKeyHash) {
            $outcome = Store::cache()->getClassFilterOutcome($className, $filterKeyHash);
            if ($outcome === null) {
                return null;
            }

            if (! $outcome) {
                return false;
            }
        }

        return self::collectCachedItems($plugin, $className, $collectors);
    }

    /**
     * @param class-string        $className
     * @param list<ItemCollector> $collectors
     *
     * @return array<Item>|null
     */
    private static function collectCachedItems(GenerativePlugin $plugin, string $className, array $collectors): array|null
    {
        if ($collectors === []) {
            return [];
        }

        if (! Store::cache()->hasCollectedItemsForClass($plugin::name(), $className, $collectors)) {
            return null;
        }

        $items = [];
        foreach ($collectors as $collector) {
            $cachedItems = Store::cache()->getCollectedItems($plugin::name(), $className, $collector::class);
            if ($cachedItems === null) {
                return null;
            }

            foreach ($cachedItems as $serializedItem) {
                $items[] = ItemSerializer::unserialize($serializedItem);
            }
        }

        return $items;
    }

    private static function classFilterOutcome(ReflectionClass $class, ClassFilter $classFilter, string $filterKeyHash): bool
    {
        $cachedOutcome = Store::cache()->getClassFilterOutcome($class->getName(), $filterKeyHash);
        if ($cachedOutcome !== null) {
            return $cachedOutcome;
        }

        $classFilterOutcome = $classFilter($class);
        Store::cache()->classFilterOutcome($class->getName(), $filterKeyHash, $classFilterOutcome);

        return $classFilterOutcome;
    }

    private static function storeCollectedItems(
        GenerativePlugin $plugin,
        ReflectionClass $class,
        ItemCollector $collector,
        Item ...$collected,
    ): void {
        $serializedItems = [];
        foreach ($collected as $item) {
            $serializedItems[] = ItemSerializer::serialize($item);
        }

        Store::cache()->collectedItems($plugin::name(), $class->getName(), $collector::class, $serializedItems);
    }

    /**
     * The files with the class itself, its parents, interfaces, and traits. Hashes what got reflected and not what is on
     * disk by now, because generative plugins change files while composer runs.
     *
     * @return array<string, string> Empty when one of those can't be used, and can be fixed in the project at any time
     */
    private static function classFiles(DefaultReflector $reflector, ReflectionClass $class, bool $inVendor): array
    {
        if (! Store::isEnabled()) {
            return [];
        }

        $files = $seen = [];
        $queue = [$class];
        while ($queue !== []) {
            $current = array_pop($queue);
            /** @phpstan-ignore method.internalClass */
            $files[(string) $current->getFileName()] = md5($current->getLocatedSource()->getSource());
            try {
                foreach ([$current->getParentClassName(), ...$current->getTraitClassNames(), ...$current->getInterfaceClassNames()] as $name) {
                    if ($name === null || array_key_exists($name, $seen) || self::isPartOfPHPOrComposer($name)) {
                        continue;
                    }

                    $seen[$name] = true;
                    $queue[]     = $reflector->reflectClass($name);
                }
            } catch (RuntimeException) { // Missing, unreadable, or not valid PHP
                if (! $inVendor) {
                    return [];
                }
            }
        }

        return $files;
    }

    /** These can't be added to a project. PHP's classes have no file, and autoloadablePackages() skips composer/composer. */
    private static function isPartOfPHPOrComposer(string $class): bool
    {
        return str_starts_with($class, 'Composer\\')
            || ((class_exists($class, false) || interface_exists($class, false)) && new NativeReflectionClass($class)->isInternal());
    }
}
