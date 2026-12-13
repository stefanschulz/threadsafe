<?php

declare(strict_types=1);

namespace ThreadSafe\Api;

/**
 * A client of the API (docs/PHASE19.md 3.1): a program that may ask for a backup of the profiles it was given, such as ThreadCare.
 */
final readonly class ApiClient
{
    /**
     * @param list<string> $profiles the ids of the profiles this client may ask about
     * @param string       $created  ISO 8601, when the client was made
     * @param bool         $plain    made with an http address: its calls are answered without encryption
     */
    public function __construct(
        public string $name,
        #[\SensitiveParameter] public string $secret,
        public array $profiles,
        public string $created,
        public bool $plain = false,
    ) {
    }

    public function mayAccess(string $profile): bool
    {
        return in_array($profile, $this->profiles, true);
    }
}
