<?php

declare(strict_types=1);

namespace ThreadSafe\Api;

use Closure;
use JsonException;
use ThreadSafe\Core\AtomicFile;
use ThreadSafe\Profile\SiteProfile;
use ThreadSafe\Web\AgentPairing;

/**
 * The clients of the API in `data/api-clients.json` (docs/PHASE19.md 3.1), mode 0600. The secrets are in the file as they are: a signature is
 * checked with the secret itself. A change reads and writes under a lock.
 */
final class ApiClientStore
{
    /** A client name looks like a profile id: it goes into logs, pairing strings and commands. */
    public const string NAME_PATTERN = SiteProfile::ID_PATTERN;

    public function __construct(private readonly string $file)
    {
    }

    /**
     * @return list<ApiClient> sorted by name
     *
     * @throws ApiException
     */
    public function all(): array
    {
        return array_values($this->read());
    }

    /** @throws ApiException */
    public function find(string $name): ?ApiClient
    {
        return $this->read()[$name] ?? null;
    }

    /**
     * Makes a client with a new secret.
     *
     * @param list<string> $profiles
     *
     * @throws ApiException the name is not valid or taken, no profile is given, or the file cannot be written
     */
    public function add(string $name, array $profiles, string $created, bool $plain = false): ApiClient
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new ApiException("\"$name\" is not a valid client name: up to 40 characters, a-z, 0-9, \"-\" and \"_\", starting with a letter or digit.");
        }
        $profiles = array_values(array_unique($profiles));
        if ($profiles === []) {
            throw new ApiException('A client needs at least one profile.');
        }

        return $this->locked(function () use ($name, $profiles, $created, $plain): ApiClient {
            $clients = $this->read();
            if (isset($clients[$name])) {
                throw new ApiException("There is a client \"$name\" already: remove it first to give it a new secret.");
            }
            $clients[$name] = new ApiClient($name, AgentPairing::secret(), $profiles, $created, $plain);
            $this->write($clients);

            return $clients[$name];
        });
    }

    /**
     * Gives a client another list of profiles. Its secret stays, so the pairing that the client holds goes on working.
     *
     * @param list<string> $profiles
     *
     * @throws ApiException there is no such client, no profile is given, or the file cannot be written
     */
    public function changeProfiles(string $name, array $profiles): ApiClient
    {
        $profiles = array_values(array_unique($profiles));
        if ($profiles === []) {
            throw new ApiException('A client needs at least one profile.');
        }

        return $this->locked(function () use ($name, $profiles): ApiClient {
            $clients = $this->read();
            $old = $clients[$name] ?? throw new ApiException("There is no client \"$name\".");
            $clients[$name] = new ApiClient($name, $old->secret, $profiles, $old->created, $old->plain);
            $this->write($clients);

            return $clients[$name];
        });
    }

    /**
     * @return bool false: there was no such client
     *
     * @throws ApiException
     */
    public function remove(string $name): bool
    {
        return $this->locked(function () use ($name): bool {
            $clients = $this->read();
            if (!isset($clients[$name])) {
                return false;
            }
            unset($clients[$name]);
            $this->write($clients);

            return true;
        });
    }

    /**
     * @return array<string, ApiClient>
     *
     * @throws ApiException the file exists and cannot be read or does not hold what this class writes
     */
    private function read(): array
    {
        if (!is_file($this->file)) {
            return [];
        }
        $content = @file_get_contents($this->file);
        if ($content === false) {
            throw new ApiException('Cannot read the file of the API clients "' . $this->file . '".');
        }
        try {
            $data = json_decode($content, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ApiException('The file of the API clients is not valid JSON: ' . $e->getMessage(), 0, $e);
        }
        if (!is_array($data) || !is_array($data['clients'] ?? null) || !array_is_list($data['clients'])) {
            throw new ApiException('The file of the API clients does not hold a list of clients.');
        }

        $clients = [];
        foreach ($data['clients'] as $entry) {
            if (!is_array($entry) || !is_string($entry['name'] ?? null) || preg_match(self::NAME_PATTERN, $entry['name']) !== 1
                || !is_string($entry['secret'] ?? null) || preg_match(AgentPairing::SECRET_PATTERN, $entry['secret']) !== 1
                || !is_array($entry['profiles'] ?? null)) {
                throw new ApiException('The file of the API clients holds a client without a name, a secret or profiles.');
            }
            $profiles = array_values(array_filter($entry['profiles'], static fn (mixed $id): bool => is_string($id) && preg_match(SiteProfile::ID_PATTERN, $id) === 1));
            $clients[$entry['name']] = new ApiClient($entry['name'], $entry['secret'], $profiles, is_string($entry['created'] ?? null) ? $entry['created'] : '', ($entry['plain'] ?? false) === true);
        }
        ksort($clients);

        return $clients;
    }

    /**
     * @param array<string, ApiClient> $clients
     *
     * @throws ApiException
     */
    private function write(array $clients): void
    {
        ksort($clients);
        $list = [];
        foreach ($clients as $client) {
            $list[] = ['name' => $client->name, 'secret' => $client->secret, 'profiles' => $client->profiles, 'created' => $client->created, 'plain' => $client->plain];
        }
        $temporary = $this->file . '.' . bin2hex(random_bytes(3)) . '.tmp';
        $written = @touch($temporary) && @chmod($temporary, 0600)
            && @file_put_contents($temporary, json_encode(['clients' => $list], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX) !== false;
        if ($written) {
            // Run as root, the file still has to be readable for the web server.
            AtomicFile::adoptOwner($temporary, is_file($this->file) ? $this->file : dirname($this->file));
        }
        if (!$written || !@rename($temporary, $this->file)) {
            @unlink($temporary);

            throw new ApiException('Cannot write the file of the API clients "' . $this->file . '".');
        }
    }

    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     *
     * @throws ApiException
     */
    private function locked(Closure $work): mixed
    {
        $directory = dirname($this->file);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new ApiException("Cannot create the directory \"$directory\".");
        }
        $lock = @fopen($this->file . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new ApiException('Cannot lock the file of the API clients "' . $this->file . '".');
        }
        @chmod($this->file . '.lock', 0600);
        AtomicFile::adoptOwner($this->file . '.lock', $directory);
        try {
            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
