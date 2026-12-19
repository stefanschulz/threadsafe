<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Cli;

use PHPUnit\Framework\TestCase;
use ThreadSafe\Api\ApiClientStore;
use ThreadSafe\Cli\ApiCommand;
use ThreadSafe\Cli\Application;
use ThreadSafe\Cli\BufferedOutput;
use ThreadSafe\Tests\Support\TempDirectory;

/**
 * `threadsafe api client`: the programs that may ask for a backup.
 */
final class ApiCommandTest extends TestCase
{
    use TempDirectory;

    private string $data;

    protected function setUp(): void
    {
        $this->data = $this->tempDirectory() . '/data';
        mkdir($this->data . '/profiles', 0700, true);
        // Only the existence of the profile matters to the command.
        file_put_contents($this->data . '/profiles/shop.json', '{}');
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string, string}
     */
    private function cli(array $arguments): array
    {
        $output = new BufferedOutput();
        $code = (new Application([new ApiCommand($this->data)]))->run(['threadsafe', 'api', ...$arguments], $output);

        return [$code, $output->stdout(), $output->stderr()];
    }

    private function secret(): string
    {
        return (string) (new ApiClientStore($this->data . '/api-clients.json'))->find('threadcare')?->secret;
    }

    public function testAClientIsMadeListedAndRemoved(): void
    {
        [$code, $out] = $this->cli(['client', 'add', 'threadcare', '--profile=shop', '--url=https://backup.example/ts']);
        self::assertSame(0, $code);
        self::assertMatchesRegularExpression('/^tsc1:[A-Za-z0-9_-]+$/m', $out);
        if (preg_match('/tsc1:(\S+)/', $out, $match) !== 1) {
            self::fail('no pairing string');
        }
        self::assertStringContainsString('"url":"https://backup.example/ts/"', (string) base64_decode(strtr($match[1], '-_', '+/')));
        self::assertStringNotContainsString('not https', $out);

        foreach ([['client', 'list'], ['client', 'list', '--json']] as $arguments) {
            [$code, $out] = $this->cli($arguments);
            self::assertSame(0, $code);
            self::assertStringContainsString('threadcare', $out);
            self::assertStringNotContainsString($this->secret(), $out);
            self::assertStringNotContainsString('tsc1:', $out);
        }
        $audit = (string) file_get_contents($this->data . '/audit.log');
        self::assertStringContainsString('api.client.added', $audit);
        self::assertStringNotContainsString($this->secret(), $audit);

        self::assertSame(0, $this->cli(['client', 'remove', 'threadcare'])[0]);
        self::assertStringContainsString('no client', $this->cli(['client', 'list'])[1]);
        self::assertSame(2, $this->cli(['client', 'remove', 'threadcare'])[0]);
        self::assertStringContainsString('api.client.removed', (string) file_get_contents($this->data . '/audit.log'));
    }

    public function testTheProfilesOfAClientAreChanged(): void
    {
        file_put_contents($this->data . '/profiles/blog.json', '{}');
        $this->cli(['client', 'add', 'threadcare', '--profile=shop', '--url=https://backup.example/']);
        $secret = $this->secret();

        [$code, $out] = $this->cli(['client', 'set', 'threadcare', '--profile=shop', '--profile=blog']);
        self::assertSame(0, $code);
        self::assertStringContainsString('shop, blog', $out);
        self::assertStringNotContainsString('tsc1:', $out);
        self::assertSame($secret, $this->secret());
        self::assertSame(['shop', 'blog'], (new ApiClientStore($this->data . '/api-clients.json'))->find('threadcare')?->profiles);
        self::assertStringContainsString('api.client.changed', (string) file_get_contents($this->data . '/audit.log'));

        self::assertSame(2, $this->cli(['client', 'set', 'threadcare', '--profile=wiki'])[0]);
        self::assertSame(2, $this->cli(['client', 'set', 'nobody', '--profile=shop'])[0]);
        self::assertSame(1, $this->cli(['client', 'set', 'threadcare'])[0]);
        self::assertSame(1, $this->cli(['client', 'set', 'threadcare', '--profile=shop', '--url=https://backup.example/'])[0]);
        self::assertSame(['shop', 'blog'], (new ApiClientStore($this->data . '/api-clients.json'))->find('threadcare')?->profiles);
    }

    public function testAnUnknownProfileMakesNoClient(): void
    {
        [$code, , $err] = $this->cli(['client', 'add', 'threadcare', '--profile=shop', '--profile=wiki', '--url=https://backup.example/']);

        self::assertSame(2, $code);
        self::assertStringContainsString('wiki', $err);
        self::assertFileDoesNotExist($this->data . '/api-clients.json');
    }

    public function testWhatIsMissingOrWrongIsAUsageError(): void
    {
        foreach ([
            [],
            ['client'],
            ['client', 'add'],
            ['client', 'add', 'threadcare', '--url=https://backup.example/'],
            ['client', 'add', 'threadcare', '--profile=shop'],
            ['client', 'add', 'threadcare', '--profile=shop', '--url=backup.example'],
            ['client', 'add', 'threadcare', '--profile=shop', '--url=https://backup.example/?a=1'],
            ['client', 'list', 'more'],
            ['client', 'remove', 'threadcare', '--profile=shop'],
        ] as $arguments) {
            self::assertSame(1, $this->cli($arguments)[0], implode(' ', $arguments));
        }
    }
}
