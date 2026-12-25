<?php

declare(strict_types=1);

namespace ThreadSafe\Build;

use RuntimeException;

/**
 * The file of a private key that signs releases (docs/PHASE20.md 3.1): an Ed25519 secret key, encrypted with a passphrase (Argon2id and
 * XSalsa20-Poly1305). It stays with the maintainer, outside the repository.
 */
final class SigningKey
{
    public const int SHORTEST_PASSPHRASE = 12;

    /**
     * A new key pair.
     *
     * @return array{file: string, public: string} the content of the key file, and the public key in base64
     */
    public static function generate(string $passphrase, int $opsLimit = SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE, int $memLimit = SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE): array
    {
        if (strlen($passphrase) < self::SHORTEST_PASSPHRASE) {
            throw new RuntimeException('The passphrase must have at least ' . self::SHORTEST_PASSPHRASE . ' characters.');
        }
        $pair = sodium_crypto_sign_keypair();
        $public = base64_encode(sodium_crypto_sign_publickey($pair));
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = sodium_crypto_secretbox(sodium_crypto_sign_secretkey($pair), $nonce, self::derive($passphrase, $salt, $opsLimit, $memLimit));
        $file = json_encode([
            'type' => 'threadsafe-signing-key',
            'public' => $public,
            'opslimit' => $opsLimit,
            'memlimit' => $memLimit,
            'salt' => base64_encode($salt),
            'nonce' => base64_encode($nonce),
            'secret' => base64_encode($box),
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";

        return ['file' => $file, 'public' => $public];
    }

    /**
     * The secret key of a key file.
     *
     * @return non-empty-string
     */
    public static function open(string $file, string $passphrase): string
    {
        $data = json_decode($file, true);
        if (!is_array($data) || ($data['type'] ?? null) !== 'threadsafe-signing-key' || !is_int($data['opslimit'] ?? null) || !is_int($data['memlimit'] ?? null)) {
            throw new RuntimeException('This is not a signing key file.');
        }
        [$salt, $nonce, $box] = array_map(
            static fn (string $name): string => is_string($data[$name] ?? null) ? (string) base64_decode($data[$name], true) : '',
            ['salt', 'nonce', 'secret'],
        );
        if (strlen($salt) !== SODIUM_CRYPTO_PWHASH_SALTBYTES || strlen($nonce) !== SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new RuntimeException('The signing key file is damaged.');
        }
        $secret = sodium_crypto_secretbox_open($box, $nonce, self::derive($passphrase, $salt, $data['opslimit'], $data['memlimit']));
        if ($secret === false || $secret === '') {
            throw new RuntimeException('The passphrase does not open the signing key.');
        }

        return $secret;
    }

    /** @return non-empty-string */
    private static function derive(string $passphrase, string $salt, int $opsLimit, int $memLimit): string
    {
        $key = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $passphrase, $salt, $opsLimit, $memLimit, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);

        return $key !== '' ? $key : throw new RuntimeException('Cannot derive a key from the passphrase.');
    }
}
