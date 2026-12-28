<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Admin;

use ArrayObject;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ThreadSafe\Engine\Budget;
use ThreadSafe\Tests\Support\AdminBrowser;
use ThreadSafe\Tests\Support\BackupFixture;
use ThreadSafe\Tests\Support\TempDirectory;
use ThreadSafe\Web\Sessions;

/** A session that ends while a request of it is still running stays ended. */
final class SessionEndTest extends TestCase
{
    use TempDirectory;

    /** @return array<string, array{string}> */
    public static function endsOfASession(): array
    {
        return ['logged out in another tab' => ['logout'], 'every other session ended' => ['others']];
    }

    #[DataProvider('endsOfASession')]
    public function testASessionThatEndedWhileARequestRanStaysEnded(string $how): void
    {
        $fixture = new BackupFixture($this->tempDirectory() . '/fixture');
        /** @var ArrayObject<int, Closure(): void> $during what happens while the next request runs, once */
        $during = new ArrayObject();
        $browser = new AdminBrowser($fixture->data, '', static function () use ($during): Budget {
            foreach ($during->exchangeArray([]) as $run) {
                $run();
            }

            return new Budget(0.0);
        });
        $browser->now = time();
        $browser->install();
        $browser->login();
        $browser->get('/');
        $start = $browser->post('/profiles/blog/backup');
        $id = substr((string) $start->header('Location'), strlen('/runs/'));
        $cookie = $browser->cookie;
        $during[] = function () use ($how, $browser, $cookie, $fixture): void {
            if ($how === 'logout') {
                $browser->post('/logout');
                $browser->cookie = $cookie;
            } else {
                (new Sessions($fixture->data . '/sessions'))->destroyExcept('');
            }
            self::assertSame(303, $browser->get('/')->status, 'ended while the other request runs');
            $browser->cookie = $cookie;
        };

        $browser->send('POST', "/runs/$id/tick", [], ['x-csrf-token' => $browser->csrf]);

        self::assertCount(0, $during, 'the tick did its work');
        $browser->cookie = $cookie;
        self::assertSame(303, $browser->get('/')->status, 'and it stays ended');
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }
}
