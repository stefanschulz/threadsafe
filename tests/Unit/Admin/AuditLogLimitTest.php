<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use ThreadSafe\Admin\AuditLog;
use ThreadSafe\Tests\Support\TempDirectory;

/** The entries of a kind that can come in any number: written up to a limit per hour, counted beyond it. */
final class AuditLogLimitTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testTheFirstOfAnHourAreWrittenTheRestIsCountedAndTheNextHourSaysHowMany(): void
    {
        $file = $this->tempDirectory() . '/audit.log';
        $now = 1_800_000_000;
        $log = new AuditLog($file, 5 * 1024 * 1024, static function () use (&$now): int {
            return $now;
        });

        for ($i = 0; $i < 12; ++$i) {
            $log->recordLimited('a', 5, 'thing.happened', '-', '', ['n' => $i]);
        }
        $lines = (string) file_get_contents($file);
        self::assertSame(5, substr_count($lines, '"event":"thing.happened"'));
        self::assertSame(1, substr_count($lines, '"event":"audit.limited"'));
        self::assertSame(6, substr_count($lines, "\n"));

        $log->recordLimited('b', 5, 'other.thing');
        self::assertStringContainsString('"event":"other.thing"', (string) file_get_contents($file), 'another kind has its own count');

        $now += 3600;
        $log->recordLimited('a', 5, 'thing.happened', '-', '', ['n' => 12]);
        self::assertStringContainsString('"notWritten":7', (string) file_get_contents($file));
    }
}
