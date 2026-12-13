<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Api;

use PHPUnit\Framework\TestCase;
use ThreadSafe\Api\ApiClient;
use ThreadSafe\Api\ApiClientStore;
use ThreadSafe\Api\ApiException;
use ThreadSafe\Api\ApiPairing;
use ThreadSafe\Tests\Support\TempDirectory;
use ThreadSafe\Web\AgentPairing;

final class ApiClientStoreTest extends TestCase
{
    use TempDirectory;

    private string $file;

    protected function setUp(): void
    {
        $this->file = $this->tempDirectory() . '/data/api-clients.json';
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testAClientIsKeptWithItsSecretAndProfiles(): void
    {
        $store = new ApiClientStore($this->file);
        self::assertSame([], $store->all());

        $client = $store->add('threadcare', ['shop', 'blog', 'shop'], '2026-12-13T10:00:00Z');
        $other = $store->add('another', ['shop'], '2026-12-13T11:00:00Z');

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $client->secret);
        self::assertNotSame($client->secret, $other->secret);
        self::assertSame(['shop', 'blog'], $client->profiles);
        self::assertTrue($client->mayAccess('blog'));
        self::assertFalse($client->mayAccess('wiki'));
        $read = new ApiClientStore($this->file);
        self::assertEquals($client, $read->find('threadcare'));
        self::assertSame(['another', 'threadcare'], array_map(static fn (ApiClient $c): string => $c->name, $read->all()));
    }

    public function testARemovedClientIsGone(): void
    {
        $store = new ApiClientStore($this->file);
        $store->add('threadcare', ['shop'], '');

        self::assertTrue($store->remove('threadcare'));
        self::assertFalse($store->remove('threadcare'));
        self::assertNull($store->find('threadcare'));
    }

    public function testANameIsTakenOnceAndMustBeValid(): void
    {
        $store = new ApiClientStore($this->file);
        $first = $store->add('threadcare', ['shop'], '');

        foreach (['threadcare' => ['shop'], 'Bad Name' => ['shop'], 'empty' => []] as $name => $profiles) {
            try {
                $store->add($name, $profiles, '');
                self::fail("\"$name\" was accepted");
            } catch (ApiException) {
            }
        }
        self::assertSame($first->secret, $store->find('threadcare')?->secret);
        self::assertCount(1, $store->all());
    }

    public function testADamagedFileIsReportedAndNotOverwritten(): void
    {
        mkdir(dirname($this->file), 0700, true);
        file_put_contents($this->file, '{"clients": [{"name": "x"}]}');
        $store = new ApiClientStore($this->file);

        try {
            $store->add('threadcare', ['shop'], '');
            self::fail('the damaged file was accepted');
        } catch (ApiException) {
        }
        self::assertSame('{"clients": [{"name": "x"}]}', file_get_contents($this->file));
    }

    public function testThePairingStringHoldsTheAddressTheNameAndTheSecret(): void
    {
        $client = (new ApiClientStore($this->file))->add('threadcare', ['shop'], '');

        $text = ApiPairing::encode('https://backup.example/', $client);

        self::assertStringStartsWith('tsc1:', $text);
        $data = json_decode((string) base64_decode(strtr(substr($text, 5), '-_', '+/')), true);
        self::assertSame(['v' => 1, 'url' => 'https://backup.example/', 'client' => 'threadcare', 'secret' => $client->secret, 'fp' => AgentPairing::fingerprint($client->secret)], $data);
    }
}
