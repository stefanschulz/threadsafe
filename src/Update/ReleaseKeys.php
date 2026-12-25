<?php

declare(strict_types=1);

namespace ThreadSafe\Update;

/**
 * The public keys that releases are signed with (docs/PHASE20.md 3.1): the key in use and a spare. `tools/signing-key.php` writes this
 * file. An empty list (a fork) means that there is no signature to ask for.
 */
final class ReleaseKeys
{
    /** @var list<string> Ed25519 public keys in base64 */
    public const array PUBLIC_KEYS = [
        'sb2OeNgYqZBHmyi9S0/ee104bnMDG12thEK2k6h0qCc=',
        'x1lCAepwkLMH1OE3sQKH4QF8GemT9xBmY+bAT+h9l1M=',
    ];
}
