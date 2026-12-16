<?php

declare(strict_types=1);

namespace ThreadSafe\Admin;

use Closure;

/**
 * The challenge of a login with a passkey, for a visitor who has no session (docs/PHASE14.md 3.3). Nothing is stored for asking: the challenge and
 * the time go to the browser in a cookie, signed with a key of this installation. What is stored is a challenge that has logged somebody in, until
 * it would have run out, so that it does so once.
 */
final readonly class LoginChallenge
{
    public const string COOKIE = 'threadsafe_passkey';

    /**
     * @param Closure(): int $clock the time in seconds
     */
    public function __construct(private string $key, private string $spentFile, private int $seconds, private Closure $clock)
    {
    }

    /**
     * @param string $challenge base64url
     *
     * @return string the value of the cookie
     */
    public function issue(string $challenge): string
    {
        $body = ($this->clock)() . '.' . $challenge;

        return $body . '.' . $this->sign($body);
    }

    /**
     * @return string|null the challenge (base64url) of a cookie that was issued here and has not run out, else null
     */
    public function read(?string $value): ?string
    {
        if ($value === null || preg_match('/\A(\d{1,12})\.([A-Za-z0-9_-]{16,128})\.([0-9a-f]{64})\z/', $value, $m) !== 1) {
            return null;
        }
        if (!hash_equals($this->sign($m[1] . '.' . $m[2]), $m[3])) {
            return null;
        }
        $age = ($this->clock)() - (int) $m[1];

        return $age < 0 || $age > $this->seconds ? null : $m[2];
    }

    /**
     * Uses a challenge up, after its answer was found right.
     *
     * @return bool false if it was used before, or if that cannot be told or written down
     */
    public function spend(string $challenge): bool
    {
        $handle = @fopen($this->spentFile, 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            if ($handle !== false) {
                fclose($handle);
            }

            return false;
        }
        try {
            $spent = json_decode((string) stream_get_contents($handle), true);
            $now = ($this->clock)();
            $keep = [];
            foreach (is_array($spent) ? $spent : [] as $id => $until) {
                if (is_int($until) && $until >= $now) {
                    $keep[(string) $id] = $until;
                }
            }
            $id = hash('sha256', $challenge);
            if (isset($keep[$id])) {
                return false;
            }
            $keep[$id] = $now + $this->seconds;
            $json = (string) json_encode($keep);
            rewind($handle);
            $written = ftruncate($handle, 0) && fwrite($handle, $json) === strlen($json) && fflush($handle);
            @chmod($this->spentFile, 0600);

            return $written;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function sign(string $body): string
    {
        return hash_hmac('sha256', $body, $this->key);
    }
}
