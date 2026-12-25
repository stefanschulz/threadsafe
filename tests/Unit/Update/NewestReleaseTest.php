<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Update;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ThreadSafe\Tests\Support\TempDirectory;
use ThreadSafe\Update\NewestRelease;

/** No test calls GitHub: the answer is given. */
final class NewestReleaseTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testANewerReleaseIsNamed(): void
    {
        $newest = new NewestRelease($this->tempDirectory(), static fn (): string => '{"tag_name": "v1.2.0"}');

        self::assertNull($newest->newer('1.1.0'), 'nothing is known before the question');
        self::assertTrue($newest->ask(1000));
        self::assertSame('1.2.0', $newest->newer('1.1.0'));
        self::assertNull($newest->newer('1.2.0'));
        self::assertNull($newest->newer('1.3.0'));
        self::assertSame('https://github.com/stefanschulz/threadsafe/releases/tag/v1.2.0', NewestRelease::notes('1.2.0'));
    }

    /** @return iterable<string, array{string|false}> */
    public static function uselessAnswers(): iterable
    {
        yield 'no answer' => [false];
        yield 'not JSON' => ['<html>'];
        yield 'no tag' => ['{"message": "Not Found"}'];
        yield 'a tag that is no version' => ['{"tag_name": "nightly"}'];
        yield 'markup in the tag' => ['{"tag_name": "v1.0.0<script>"}'];
    }

    #[DataProvider('uselessAnswers')]
    public function testAUselessAnswerKeepsWhatWasKnown(string|false $answer): void
    {
        $data = $this->tempDirectory();
        (new NewestRelease($data, static fn (): string => '{"tag_name": "v1.2.0"}'))->ask(1000);
        $newest = new NewestRelease($data, static fn (): string|false => $answer);

        self::assertFalse($newest->ask(2000));
        self::assertSame('1.2.0', $newest->newer('1.0.0'));
    }

    public function testItAsksOnceADayAndAfterAFailureOnceAnHour(): void
    {
        $calls = 0;
        /** @var string|false $answer */
        $answer = false;
        $newest = new NewestRelease($this->tempDirectory(), static function () use (&$calls, &$answer): string|false {
            ++$calls;

            return $answer;
        });
        $start = 1_000_000;

        $newest->refresh($start);
        $newest->refresh($start + 3599);
        self::assertSame(1, $calls, 'not again within the hour after a failure');
        $answer = '{"tag_name": "v1.2.0"}';
        $newest->refresh($start + 3600);
        $newest->refresh($start + 3600 + 86399);
        self::assertSame(2, $calls, 'not again within a day after an answer');
        $newest->refresh($start + 3600 + 86400);
        self::assertSame(3, $calls);
    }
}
