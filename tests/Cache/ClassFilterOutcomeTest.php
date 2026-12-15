<?php

declare(strict_types=1);

namespace WyriHaximus\Tests\Composer\GenerativePluginTooling\Cache;

use PHPUnit\Framework\Attributes\Test;
use WyriHaximus\Composer\GenerativePluginTooling\Cache;
use WyriHaximus\TestUtilities\TestCase;

final class ClassFilterOutcomeTest extends TestCase
{
    #[Test]
    public function storesAndReadsExactKeys(): void
    {
        $cache = Cache::fromJSON([], '');
        $cache->classFilterOutcome('Vendor\\Class', 'filter-hash', true);

        self::assertSame(
            ['Vendor\\Class' => ['filter-hash' => true]],
            $cache->jsonSerialize()['classFilterOutcome'],
        );
        self::assertTrue($cache->getClassFilterOutcome('Vendor\\Class', 'filter-hash'));
        self::assertNull($cache->getClassFilterOutcome('Vendor\\Class', 'other'));
        self::assertNull($cache->getClassFilterOutcome('Other\\Class', 'filter-hash'));
    }

    #[Test]
    public function storesMultipleHashesForSameClass(): void
    {
        $cache = Cache::fromJSON([], '');
        $cache->classFilterOutcome('A\\B', 'hash-one', true);
        $cache->classFilterOutcome('A\\B', 'hash-two', false);

        self::assertSame([
            'A\\B' => [
                'hash-one' => true,
                'hash-two' => false,
            ],
        ], $cache->jsonSerialize()['classFilterOutcome']);
        self::assertTrue($cache->getClassFilterOutcome('A\\B', 'hash-one'));
        self::assertFalse($cache->getClassFilterOutcome('A\\B', 'hash-two'));
    }

    #[Test]
    public function keyDistinguishesClassesWithSameFilterHash(): void
    {
        $cache = Cache::fromJSON([], '');
        $cache->classFilterOutcome('ClassA', 'shared-hash', true);
        $cache->classFilterOutcome('ClassB', 'shared-hash', false);

        self::assertSame([
            'ClassA' => ['shared-hash' => true],
            'ClassB' => ['shared-hash' => false],
        ], $cache->jsonSerialize()['classFilterOutcome']);
        self::assertTrue($cache->getClassFilterOutcome('ClassA', 'shared-hash'));
        self::assertFalse($cache->getClassFilterOutcome('ClassB', 'shared-hash'));
    }

    #[Test]
    public function fromJSONPreseededOutcomesRoundTrip(): void
    {
        $cache = Cache::fromJSON([
            'classFilterOutcome' => ['Preseeded\\Class' => ['preseeded-hash' => false]],
        ], '');

        self::assertFalse($cache->getClassFilterOutcome('Preseeded\\Class', 'preseeded-hash'));
        self::assertNull($cache->getClassFilterOutcome('Preseeded\\Class', 'missing-hash'));
    }

    #[Test]
    public function disabledCacheNeitherStoresNorReads(): void
    {
        $outcomes = ['Vendor\\Class' => ['filter-hash' => true]];
        $cache    = new Cache('', [], $outcomes, [], [], '', false, []);

        self::assertNull($cache->getClassFilterOutcome('Vendor\\Class', 'filter-hash'));

        $cache->classFilterOutcome('Vendor\\Class', 'filter-hash', false);
        self::assertSame($outcomes, $cache->jsonSerialize()['classFilterOutcome']);
        self::assertNull($cache->getClassFilterOutcome('Vendor\\Class', 'filter-hash'));
    }
}
