<?php

declare(strict_types=1);

namespace ThreadSafe\Update;

use Closure;
use ThreadSafe\Core\Version;

/**
 * Gets the package of a release and its signature from GitHub (docs/PHASE20.md 3.4). The addresses are made here, from the version;
 * nothing that an answer says is followed but the redirect of a download, and only over https. What arrives is not trusted: the
 * signature is checked by whoever uses it.
 */
final class Fetch
{
    private const string BASE = 'https://github.com/stefanschulz/threadsafe/releases/download/';
    private const int MOST = 33554432;
    private const int HOPS = 4;

    /**
     * @param (Closure(string): array{status: int, location: ?string, body: string})|null $request for tests; default: one GET
     *                                                                                         that follows nothing
     */
    public function __construct(private readonly ?Closure $request = null)
    {
    }

    /**
     * @return array{package: string, signature: string}
     *
     * @throws UpdateException
     */
    public function release(string $version): array
    {
        if (!Version::isValid($version)) {
            throw new UpdateException('That is not a version.');
        }
        $url = self::BASE . "v$version/threadsafe-$version.zip";
        $signature = $this->get("$url.sig");

        return ['package' => $this->get($url), 'signature' => $signature];
    }

    private function get(string $url): string
    {
        $name = basename($url);
        // GitHub answers with a redirect to where the file is: followed, but never away from https
        for ($hop = 0; $hop < self::HOPS && str_starts_with($url, 'https://'); $hop++) {
            $answer = ($this->request ?? self::request(...))($url);
            if ($answer['status'] === 200 && $answer['body'] !== '' && strlen($answer['body']) < self::MOST) {
                return $answer['body'];
            }
            if ($answer['status'] < 300 || $answer['status'] >= 400 || $answer['location'] === null) {
                break;
            }
            $url = $answer['location'];
        }

        throw new UpdateException("Could not download $name from GitHub. Try again, or upload the package by hand.");
    }

    /** @return array{status: int, location: ?string, body: string} */
    private static function request(string $url): array
    {
        $context = stream_context_create(['http' => ['timeout' => 30, 'user_agent' => 'ThreadSafe', 'follow_location' => 0, 'ignore_errors' => true]]);
        $body = @file_get_contents($url, false, $context, 0, self::MOST);
        // file_get_contents() sets this
        $headers = http_get_last_response_headers() ?? [];
        $status = preg_match('#^HTTP/\S+ (\d{3})#', $headers[0] ?? '', $m) === 1 ? (int) $m[1] : 0;
        $next = preg_grep('/^location:/i', $headers) ?: [];

        return ['status' => $status, 'location' => $next === [] ? null : trim(substr((string) reset($next), 9)), 'body' => (string) $body];
    }
}
