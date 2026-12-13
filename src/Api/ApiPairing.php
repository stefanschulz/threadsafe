<?php

declare(strict_types=1);

namespace ThreadSafe\Api;

use InvalidArgumentException;
use ThreadSafe\Web\AgentPairing;

/**
 * The pairing string of an API client (docs/PHASE19.md 3.1): what a person copies from ThreadSafe to the companion once,
 *
 * ```
 * tsc1:<base64url of {"v":1,"url":"https://host/threadsafe/","client":"threadcare","secret":"<64 hex digits>","fp":"<16 hex digits>"}>
 * ```
 *
 * `url` is the address of the web interface (the calls are below it, under `api/`); the profiles are not in the string, the client asks for
 * them. `fp` is the fingerprint of the secret as in the pairing string of an agent ({@see AgentPairing::fingerprint()}). The string holds the
 * secret, so it is as secret as a password and is shown once.
 *
 * The prefix differs from the agent's `ts1:` so that neither string is taken for the other.
 */
final class ApiPairing
{
    public const string PREFIX = 'tsc1:';

    /**
     * @throws InvalidArgumentException the address is not a web address
     */
    public static function encode(string $url, ApiClient $client): string
    {
        AgentPairing::checkAddress($url);
        $json = json_encode(['v' => 1, 'url' => $url, 'client' => $client->name, 'secret' => $client->secret, 'fp' => AgentPairing::fingerprint($client->secret)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return self::PREFIX . rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }
}
