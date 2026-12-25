<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Update;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ThreadSafe\Update\Fetch;
use ThreadSafe\Update\UpdateException;

/** No test calls GitHub: the answers are given. */
final class FetchTest extends TestCase
{
    public function testTheAddressesAreMadeFromTheVersionAndARedirectIsFollowed(): void
    {
        $asked = [];
        $fetch = new Fetch(static function (string $url) use (&$asked): array {
            $asked[] = $url;

            return str_contains($url, 'github.com')
                ? ['status' => 302, 'location' => 'https://objects.example/' . basename($url), 'body' => '']
                : ['status' => 200, 'location' => null, 'body' => basename($url)];
        });

        self::assertSame(['package' => 'threadsafe-1.2.0.zip', 'signature' => 'threadsafe-1.2.0.zip.sig'], $fetch->release('1.2.0'));
        self::assertSame('https://github.com/stefanschulz/threadsafe/releases/download/v1.2.0/threadsafe-1.2.0.zip.sig', $asked[0]);
    }

    /** @return iterable<string, array{int, ?string, string}> */
    public static function badAnswers(): iterable
    {
        yield 'not found' => [404, null, 'Not Found'];
        yield 'nothing' => [0, null, ''];
        yield 'empty' => [200, null, ''];
        yield 'away from https' => [302, 'http://objects.example/x', ''];
        yield 'relative' => [302, '/elsewhere', ''];
        yield 'round and round' => [302, 'https://objects.example/x', ''];
    }

    #[DataProvider('badAnswers')]
    public function testABadAnswerGivesNothing(int $status, ?string $location, string $body): void
    {
        $fetch = new Fetch(static fn (): array => ['status' => $status, 'location' => $location, 'body' => $body]);

        $this->expectException(UpdateException::class);
        $fetch->release('1.2.0');
    }

    public function testWhatIsNoVersionIsNotAskedFor(): void
    {
        $this->expectException(UpdateException::class);
        (new Fetch(static fn (): array => self::fail('asked')))->release('1.2.0/../..');
    }
}
