<?php

declare(strict_types=1);

namespace ThreadSafe\Update;

use Closure;
use ThreadSafe\Core\Version;

/**
 * The newest release of ThreadSafe as GitHub names it, for a hint (docs/PHASE20.md 3.3). The question carries nothing about this
 * installation; of the answer only the tag is read. Without an answer there is no hint.
 */
final class NewestRelease
{
    private const string URL = 'https://api.github.com/repos/stefanschulz/threadsafe/releases/latest';
    private const string NOTES = 'https://github.com/stefanschulz/threadsafe/releases/tag/v';
    private const int AGE = 86400;
    private const int RETRY = 3600;

    /** @param (Closure(): (string|false))|null $fetch for tests; default: the request to GitHub */
    public function __construct(private readonly string $data, private readonly ?Closure $fetch = null)
    {
    }

    /** Whether this PHP can ask at all. */
    public static function possible(): bool
    {
        return filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN);
    }

    /** Asks once a day, after a failure once an hour. */
    public function refresh(int $now): void
    {
        $stored = $this->stored();
        if ($now - $stored['readAt'] >= self::AGE && $now - $stored['triedAt'] >= self::RETRY) {
            $this->ask($now);
        }
    }

    /** Asks now. False: there was no usable answer; what was known before is kept. */
    public function ask(int $now): bool
    {
        if ($this->fetch === null && !self::possible()) {
            return false;
        }
        $answer = ($this->fetch ?? self::download(...))();
        $version = is_string($answer) ? self::parse($answer) : null;
        $stored = $version === null ? ['triedAt' => $now] + $this->stored() : ['triedAt' => $now, 'readAt' => $now, 'version' => $version];
        @file_put_contents($this->file(), json_encode($stored, JSON_THROW_ON_ERROR), LOCK_EX);

        return $version !== null;
    }

    /** The newest release if it is newer than the version given, or null. */
    public function newer(string $current = Version::CURRENT): ?string
    {
        $version = $this->stored()['version'];

        return $version !== '' && version_compare($version, $current, '>') ? $version : null;
    }

    /** The page with the notes of a release; made here, never taken from an answer. */
    public static function notes(string $version): string
    {
        return self::NOTES . $version;
    }

    /** "1.2.3" of the tag "v1.2.3". */
    private static function parse(string $json): ?string
    {
        $data = json_decode($json, true);
        $tag = is_array($data) ? ($data['tag_name'] ?? null) : null;
        $version = is_string($tag) && str_starts_with($tag, 'v') ? substr($tag, 1) : '';

        return Version::isValid($version) ? $version : null;
    }

    private static function download(): string|false
    {
        $context = stream_context_create(['http' => ['timeout' => 5, 'user_agent' => 'ThreadSafe', 'follow_location' => 0]]);

        return @file_get_contents(self::URL, false, $context, 0, 200000);
    }

    private function file(): string
    {
        return $this->data . '/update-release.json';
    }

    /** @return array{triedAt: int, readAt: int, version: string} */
    private function stored(): array
    {
        $data = json_decode(is_file($this->file()) ? (string) file_get_contents($this->file()) : '', true);
        $data = is_array($data) ? $data : [];
        $version = $data['version'] ?? null;

        return [
            'triedAt' => is_int($data['triedAt'] ?? null) ? $data['triedAt'] : 0,
            'readAt' => is_int($data['readAt'] ?? null) ? $data['readAt'] : 0,
            'version' => is_string($version) && Version::isValid($version) ? $version : '',
        ];
    }
}
