<?php

declare(strict_types=1);

namespace ThreadSafe\Tests\Unit\Update;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ThreadSafe\Build\SigningKey;
use ThreadSafe\Update\ReleaseKeys;
use ThreadSafe\Update\Signature;

#[RequiresPhpExtension('sodium')]
final class SignatureTest extends TestCase
{
    private const string PASSPHRASE = 'correct horse battery';

    public function testFitsTheKeyInUseAndTheSpare(): void
    {
        $inUse = self::key();
        $spare = self::key();
        $sum = hash('sha256', 'a package');
        foreach ([$inUse, $spare] as $key) {
            $signature = Signature::sign($sum, SigningKey::open($key['file'], self::PASSPHRASE));

            self::assertTrue(Signature::fits($sum, $signature, [$inUse['public'], $spare['public']]));
        }
    }

    public function testDoesNotFitAnotherKeyOrAnotherPackage(): void
    {
        $key = self::key();
        $sum = hash('sha256', 'a package');
        $signature = Signature::sign($sum, SigningKey::open($key['file'], self::PASSPHRASE));

        self::assertFalse(Signature::fits($sum, $signature, [self::key()['public']]));
        self::assertFalse(Signature::fits(hash('sha256', 'another package'), $signature, [$key['public']]));
        self::assertFalse(Signature::fits($sum, $signature, []));
    }

    public function testRefusesWhatIsNoSignatureOrNoKey(): void
    {
        $key = self::key();
        $sum = hash('sha256', 'a package');
        $signature = Signature::sign($sum, SigningKey::open($key['file'], self::PASSPHRASE));

        foreach (['', 'not base64 !', base64_encode('short')] as $broken) {
            self::assertFalse(Signature::fits($sum, $broken, [$key['public']]));
        }
        self::assertFalse(Signature::fits($sum, $signature, ['', 'not base64 !', base64_encode('short')]));
    }

    public function testKeyFileNeedsItsPassphrase(): void
    {
        $key = self::key();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('passphrase');
        SigningKey::open($key['file'], 'another passphrase');
    }

    public function testShortPassphraseIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        SigningKey::generate('too short');
    }

    public function testAnotherFileIsNoKey(): void
    {
        $this->expectException(RuntimeException::class);
        SigningKey::open('{"type": "something else"}', self::PASSPHRASE);
    }

    public function testTheKeysOfTheProgramAreKeys(): void
    {
        $lengths = array_map(static fn (string $key): int => strlen((string) base64_decode($key, true)), ReleaseKeys::PUBLIC_KEYS);
        self::assertSame(array_fill(0, count($lengths), SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES), $lengths);
        self::assertContains(count(ReleaseKeys::PUBLIC_KEYS), [0, 2], 'the key in use and the spare, or none');
    }

    /** @return array{file: string, public: string} */
    private static function key(): array
    {
        return SigningKey::generate(self::PASSPHRASE, SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE);
    }
}
