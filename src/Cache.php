<?php

declare(strict_types=1);

namespace WyriHaximus\Composer\GenerativePluginTooling;

use JsonSerializable;

use function array_fill_keys;
use function array_flip;
use function array_intersect_key;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function base64_decode;
use function file_exists;
use function file_get_contents;
use function in_array;
use function is_array;
use function is_file;
use function is_readable;
use function is_string;
use function json_decode;
use function ksort;
use function md5;
use function md5_file;
use function rtrim;
use function serialize;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

use const DIRECTORY_SEPARATOR;

final class Cache implements JsonSerializable
{
    /**
     * @param array<class-string, array<string, string>>                      $classFiles
     * @param array<string, array<string, bool>>                              $classFilterOutcome
     * @param array<class-string, true>                                       $failedReflections
     * @param array<string, array<string, array<string, array<int, string>>>> $collectedItems
     * @param array<string, string|false>                                     $currentFileHashes
     */
    public function __construct(
        private readonly string $root,
        private array $classFiles,
        private array $classFilterOutcome,
        private array $failedReflections,
        private array $collectedItems,
        private string $installedJsonHash,
        private readonly bool $enabled,
        private array $currentFileHashes,
    ) {
    }

    /** @param array<mixed> $json */
    public static function fromJSON(array $json, string $root): self
    {
        /** @var array<class-string, array<string, string>> $classFiles */
        $classFiles = $json['classFiles'] ?? [];

        /** @var array<string, array<string, bool>> $classFilterOutcome */
        $classFilterOutcome = $json['classFilterOutcome'] ?? [];

        /** @var list<class-string> $failedReflectionClassNames */
        $failedReflectionClassNames = $json['failedReflections'] ?? [];

        /** @var array<class-string, true> $failedReflections */
        $failedReflections = array_fill_keys($failedReflectionClassNames, true);

        /** @var array<string, array<string, array<string, array<int, string>>>> $collectedItems */
        $collectedItems = $json['collectedItems'] ?? [];

        $installedJsonHash = is_string($json['installedJsonHash'] ?? null) ? $json['installedJsonHash'] : '';

        return new self($root, $classFiles, $classFilterOutcome, $failedReflections, $collectedItems, $installedJsonHash, true, []);
    }

    public static function disabled(): self
    {
        return new self('', [], [], [], [], '', false, []);
    }

    /** @phpstan-ignore shipmonk.deadMethod */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function installedJsonHashMatches(string $installedJsonPath): bool
    {
        if (! $this->enabled) {
            return false;
        }

        $hash = $this->hashInstalledJson($installedJsonPath);

        return $hash !== '' && str_starts_with($this->installedJsonHash, $hash);
    }

    public function setInstalledJsonHash(string $installedJsonPath): void
    {
        if (! $this->enabled) {
            return;
        }

        $this->installedJsonHash = $this->hashInstalledJson($installedJsonPath);
    }

    /**
     * The hash of the production packages followed by the one of the dev packages, without the latter on `--no-dev`. That
     * makes the hash of a `--no-dev` install the start of the hash of a dev install with the same production packages.
     *
     * Only uses what identifies the code of a package, Composer doesn't update the rest of an already installed package.
     */
    private function hashInstalledJson(string $installedJsonPath): string
    {
        $contents = file_exists($installedJsonPath) ? file_get_contents($installedJsonPath) : false;
        if ($contents === false) {
            return '';
        }

        /** @var array{packages?: list<array{name: string}>, dev?: bool, dev-package-names?: list<string>}|null $installed */
        $installed  = json_decode($contents, true);
        $production = $dev = [];
        foreach ($installed['packages'] ?? [] as $package) {
            $identity = array_intersect_key($package, array_flip(['name', 'version', 'source', 'dist']));
            if (in_array(strtolower($package['name']), $installed['dev-package-names'] ?? [], true)) {
                $dev[] = $identity;
            } else {
                $production[] = $identity;
            }
        }

        return md5(serialize($production)) . ($installed['dev'] ?? true ? md5(serialize($dev)) : '');
    }

    /**
     * Remembers which files the results for a class come from, and forgets the results that came from other contents. No
     * files means they're unknown, the results are only good for this run then.
     *
     * @param class-string          $class
     * @param array<string, string> $files Path to the hash of the contents that were used
     */
    public function classFiles(string $class, array $files): void
    {
        if (! $this->enabled) {
            return;
        }

        $relativeFiles = [];
        foreach ($files as $filePath => $hash) {
            $relativeFiles[$this->relativePath($filePath)] = $hash;
        }

        ksort($relativeFiles);
        $this->currentFileHashes = [...$this->currentFileHashes, ...$relativeFiles];
        if ($relativeFiles !== [] && $relativeFiles === ($this->classFiles[$class] ?? [])) {
            return;
        }

        $this->classFiles[$class] = $relativeFiles;
        unset($this->classFilterOutcome[$class], $this->failedReflections[$class]);
        foreach (array_keys($this->collectedItems) as $plugin) {
            unset($this->collectedItems[$plugin][$class]);
        }
    }

    /** @param class-string $class */
    public function classFilesMatch(string $class): bool
    {
        if (! $this->enabled) {
            return false;
        }

        $files = $this->classFiles[$class] ?? [];
        foreach ($files as $relativePath => $hash) {
            $filePath                                 = $this->normalizePath($this->root . $relativePath);
            $this->currentFileHashes[$relativePath] ??= is_file($filePath) && is_readable($filePath) ? md5_file($filePath) : false;
            if ($this->currentFileHashes[$relativePath] !== $hash) {
                return false;
            }
        }

        return $files !== [];
    }

    public function getClassFilterOutcome(string $class, string $filterKeyHash): bool|null
    {
        return $this->enabled ? ($this->classFilterOutcome[$class][$filterKeyHash] ?? null) : null;
    }

    public function classFilterOutcome(string $class, string $filterKeyHash, bool $outcome): void
    {
        if (! $this->enabled) {
            return;
        }

        $this->classFilterOutcome[$class][$filterKeyHash] = $outcome;
    }

    /** @param class-string $class */
    public function failedReflection(string $class): void
    {
        if (! $this->enabled) {
            return;
        }

        $this->failedReflections[$class] = true;
    }

    /** @param class-string $class */
    public function hasFailedReflection(string $class): bool
    {
        if (! $this->enabled) {
            return false;
        }

        return array_key_exists($class, $this->failedReflections) && (($this->classFiles[$class] ?? []) === [] || $this->classFilesMatch($class));
    }

    /**
     * Items holding a path inside the project aren't cached, that path is different on every machine using this cache.
     *
     * @param array<int, string> $items
     * @param class-string       $collector
     */
    public function collectedItems(string $plugin, string $class, string $collector, array $items): void
    {
        if (! $this->enabled) {
            return;
        }

        unset($this->collectedItems[$plugin][$class][$collector]);

        $root = rtrim($this->normalizePath($this->root), DIRECTORY_SEPARATOR);
        foreach ($items as $item) {
            if ($root !== '' && str_contains($this->normalizePath((string) base64_decode($item, true)), $root)) {
                return;
            }
        }

        $this->collectedItems[$plugin][$class][$collector] = $items;
    }

    /**
     * @param class-string $collector
     *
     * @return array<int, string>|null
     */
    public function getCollectedItems(string $plugin, string $class, string $collector): array|null
    {
        if (! $this->enabled) {
            return null;
        }

        return $this->collectedItems[$plugin][$class][$collector] ?? null;
    }

    /** @param class-string $collector */
    public function hasCollectedItems(string $plugin, string $class, string $collector): bool
    {
        if (! $this->enabled) {
            return false;
        }

        return array_key_exists($collector, $this->collectedItems[$plugin][$class] ?? []);
    }

    /** @param iterable<ItemCollector> $collectors */
    public function hasCollectedItemsForClass(string $plugin, string $class, iterable $collectors): bool
    {
        if (! $this->enabled) {
            return false;
        }

        foreach ($collectors as $collector) {
            if (! $this->hasCollectedItems($plugin, $class, $collector::class)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<class-string> */
    public function failedReflectionClasses(): array
    {
        /** @var list<class-string> $classes */
        $classes = array_keys($this->failedReflections);

        return $classes;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        /** @var array<string, mixed> $sorted */
        $sorted = self::ksortStringKeys([
            'installedJsonHash' => $this->installedJsonHash,
            'classFiles' => $this->classFiles,
            'classFilterOutcome' => $this->classFilterOutcome,
            'failedReflections' => $this->failedReflectionClasses(),
            'collectedItems' => $this->collectedItems,
        ]);

        return $sorted;
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    private static function ksortStringKeys(array $data): array
    {
        foreach ($data as $key => $value) {
            if (! is_array($value)) {
                continue;
            }

            $data[$key] = self::ksortStringKeys($value);
        }

        if ($data !== [] && ! array_is_list($data)) {
            ksort($data);
        }

        return $data;
    }

    private function relativePath(string $filePath): string
    {
        $root           = $this->normalizePath($this->root);
        $normalizedPath = $this->normalizePath($filePath);

        if ($root === '' || ! str_starts_with($normalizedPath, $root)) {
            return $filePath;
        }

        return substr($normalizedPath, strlen($root));
    }

    private function normalizePath(string $path): string
    {
        return str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $path);
    }
}
