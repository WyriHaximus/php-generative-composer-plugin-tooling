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
use function implode;
use function in_array;
use function is_array;
use function is_bool;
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
     * @param array<string, string>                                           $fileHashes
     * @param array<string, bool>                                             $classFilterOutcome
     * @param array<class-string, true>                                       $failedReflections
     * @param array<string, array<string, array<string, array<int, string>>>> $collectedItems
     * @param array<class-string, string>                                     $classFilePaths
     * @param array<string, bool>                                             $fileHashMatchMemo
     */
    public function __construct(
        private readonly string $root,
        private array $fileHashes,
        private array $classFilterOutcome,
        private array $failedReflections,
        private array $collectedItems,
        private array $classFilePaths,
        private string $installedJsonHash,
        private readonly bool $enabled,
        private array $fileHashMatchMemo,
    ) {
    }

    /** @param array<mixed> $json */
    public static function fromJSON(array $json, string $root): self
    {
        /** @var array<string, string> $fileHashes */
        $fileHashes = $json['fileHashes'] ?? [];

        /** @var array<string, bool> $classFilterOutcome */
        $classFilterOutcome = [];
        /** @var array<mixed> $rawClassFilterOutcome */
        $rawClassFilterOutcome = $json['classFilterOutcome'] ?? [];
        foreach ($rawClassFilterOutcome as $key => $entry) {
            if (! is_string($key)) {
                continue;
            }

            if (is_bool($entry)) {
                $classFilterOutcome[$key] = $entry;
                continue;
            }

            if (! is_array($entry) || ! is_bool($entry['outcome'] ?? null) || ! is_string($entry['class'] ?? null)) {
                continue;
            }

            if (is_string($entry['filterKey'] ?? null)) {
                $key = self::classFilterOutcomeKey($entry['class'], md5($entry['filterKey']));
            }

            $classFilterOutcome[$key] = $entry['outcome'];
        }

        /** @var list<class-string> $failedReflectionClassNames */
        $failedReflectionClassNames = $json['failedReflections'] ?? [];

        /** @var array<class-string, true> $failedReflections */
        $failedReflections = array_fill_keys($failedReflectionClassNames, true);

        /** @var array<string, array<string, array<string, array<int, string>>>> $collectedItems */
        $collectedItems = $json['collectedItems'] ?? [];

        /** @var array<class-string, string> $classFilePaths */
        $classFilePaths = $json['classFilePaths'] ?? [];

        $installedJsonHash = is_string($json['installedJsonHash'] ?? null) ? $json['installedJsonHash'] : '';

        return new self($root, $fileHashes, $classFilterOutcome, $failedReflections, $collectedItems, $classFilePaths, $installedJsonHash, true, []);
    }

    public static function disabled(): self
    {
        return new self('', [], [], [], [], [], '', false, []);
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

    public function fileHash(string $filePath, string $hash): void
    {
        if (! $this->enabled) {
            return;
        }

        $this->fileHashes[$this->relativePath($filePath)] = $hash;
        $this->fileHashMatchMemo[$filePath]               = true;
    }

    public function fileHashMatches(string $filePath): bool
    {
        if (! $this->enabled || ! file_exists($filePath)) {
            return false;
        }

        if (array_key_exists($filePath, $this->fileHashMatchMemo)) {
            return $this->fileHashMatchMemo[$filePath];
        }

        $relativePath = $this->relativePath($filePath);
        if (! array_key_exists($relativePath, $this->fileHashes)) {
            return $this->fileHashMatchMemo[$filePath] = false;
        }

        return $this->fileHashMatchMemo[$filePath] = $this->fileHashes[$relativePath] === md5_file($filePath);
    }

    public function getClassFilterOutcome(string $class, string $filterKeyHash): bool|null
    {
        return $this->enabled
            ? ($this->classFilterOutcome[self::classFilterOutcomeKey($class, $filterKeyHash)] ?? null)
            : null;
    }

    public function classFilterOutcome(string $class, string $filterKeyHash, bool $outcome): void
    {
        if (! $this->enabled) {
            return;
        }

        $this->classFilterOutcome[self::classFilterOutcomeKey($class, $filterKeyHash)] = $outcome;
    }

    private static function classFilterOutcomeKey(string $class, string $filterKeyHash): string
    {
        return md5(implode('_=_', [$class, $filterKeyHash]));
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

        return array_key_exists($class, $this->failedReflections);
    }

    /** @param class-string $class */
    public function classFilePath(string $class, string $filePath): void
    {
        if (! $this->enabled || $filePath === '') {
            return;
        }

        $this->classFilePaths[$class] = $this->relativePath($filePath);
    }

    /** @param class-string $class */
    public function getClassAbsoluteFilePath(string $class): string|null
    {
        if (! $this->enabled) {
            return null;
        }

        $relativePath = $this->classFilePaths[$class] ?? null;
        if ($relativePath === null) {
            return null;
        }

        return $this->normalizePath($this->root !== '' ? $this->root . $relativePath : $relativePath);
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
            'fileHashes' => $this->fileHashes,
            'classFilterOutcome' => $this->classFilterOutcome,
            'classFilePaths' => $this->classFilePaths,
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
