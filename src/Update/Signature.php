<?php

declare(strict_types=1);

namespace ThreadSafe\Update;

/**
 * The signature of a release package (docs/PHASE20.md 3.1): Ed25519 over a short text that names the SHA-256 of the ZIP, in base64. The
 * first line of the text keeps a signature from meaning anything else.
 */
final class Signature
{
    /** Whether this PHP can check a signature. */
    public static function available(): bool
    {
        return function_exists('sodium_crypto_sign_verify_detached');
    }

    /** What is signed. */
    public static function message(string $sha256): string
    {
        return "ThreadSafe release\n$sha256\n";
    }

    /**
     * The content of the `.sig` file for a package with this checksum.
     *
     * @param non-empty-string $secretKey an Ed25519 secret key
     */
    public static function sign(string $sha256, string $secretKey): string
    {
        return base64_encode(sodium_crypto_sign_detached(self::message($sha256), $secretKey)) . "\n";
    }

    /**
     * Whether the signature is that of one of the keys for this checksum. Anything that is not a signature or not a key does not fit.
     *
     * @param list<string> $publicKeys in base64
     */
    public static function fits(string $sha256, string $signature, array $publicKeys): bool
    {
        $raw = base64_decode(trim($signature), true);
        if (!self::available() || $raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }
        foreach ($publicKeys as $publicKey) {
            $key = base64_decode($publicKey, true);
            if ($key !== false && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                && sodium_crypto_sign_verify_detached($raw, self::message($sha256), $key)) {
                return true;
            }
        }

        return false;
    }
}
