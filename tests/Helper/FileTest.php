<?php

declare(strict_types=1);

namespace WyriHaximus\Tests\Composer\GenerativePluginTooling\Helper;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use WyriHaximus\Composer\GenerativePluginTooling\Helper\File;
use WyriHaximus\TestUtilities\TestCase;

use function file_get_contents;
use function fileperms;

use const DIRECTORY_SEPARATOR;

final class FileTest extends TestCase
{
    /** @return iterable<string, array{list<int>, int}> */
    public static function modes(): iterable
    {
        yield 'the default' => [[], 0o764];
        yield 'a given mode' => [[0o600], 0o600];
    }

    /** @param list<int> $mode */
    #[Test]
    #[DataProvider('modes')]
    public function writeSetsTheMode(array $mode, int $expectedMode): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('Windows only knows read-only');
        }

        $file = $this->getTmpDir() . 'file.txt';

        File::write($file, 'contents', ...$mode);

        self::assertSame('contents', file_get_contents($file));
        self::assertSame($expectedMode, fileperms($file) & 0o777);
    }
}
