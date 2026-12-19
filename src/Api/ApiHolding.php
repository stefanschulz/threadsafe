<?php

declare(strict_types=1);

namespace ThreadSafe\Api;

use ThreadSafe\Profile\ProfileStore;
use ThreadSafe\Storage\BackupCatalog;
use ThreadSafe\Storage\BackupEntry;
use ThreadSafe\Storage\LocalStorage;

/**
 * `hold` and `release` (docs/PHASE19.md 3.2, 3.4): a client keeps a backup that it requested or was answered with from retention.
 */
final class ApiHolding
{
    /** The most backups of one profile that clients can hold, all clients together. */
    public const int LIMIT = 3;

    private readonly ApiHolds $holds;

    private bool $changed = false;

    public function __construct(private readonly string $data, private readonly ProfileStore $profiles)
    {
        $this->holds = new ApiHolds($data . '/api-holds.json');
    }

    /** Whether the last {@see hold()} or {@see release()} changed anything; a call that is repeated, or that finds nothing to do, does not. */
    public function changed(): bool
    {
        return $this->changed;
    }

    /**
     * @return bool whether the backup is pinned now
     *
     * @throws ApiRefusal
     * @throws ApiException
     */
    public function hold(ApiClient $client, string $profile, string $backup): bool
    {
        $this->changed = false;
        [$storage, $entries] = $this->storage($client, $profile);
        $entry = $entries[$backup] ?? null;
        if ($entry === null || $entry->sidecar === null) {
            throw new ApiRefusal('unknown-backup', 'There is no such backup.', 404);
        }

        return $this->holds->change(function (array &$holds) use ($client, $profile, $backup, $storage, $entries, $entry): bool {
            $key = $profile . '/' . $backup;
            $hold = $holds[$key] ?? null;
            if ($hold !== null && in_array($client->name, $hold['clients'], true) && $entry->sidecar->pinned) {
                return true;
            }
            if (!$this->answeredWith($client, $profile, $backup)) {
                throw new ApiRefusal('not-yours', 'A client holds only a backup that it requested or was answered with.', 403);
            }
            if ($hold === null) {
                $held = 0;
                foreach ($holds as $other) {
                    // a backup that is gone does not count
                    if ($other['profile'] === $profile && isset($entries[$other['backup']])) {
                        ++$held;
                    }
                }
                if ($held >= self::LIMIT) {
                    throw new ApiRefusal('hold-limit', 'Clients hold ' . self::LIMIT . ' backups of this profile already; release one first.', 409);
                }
                $hold = ['profile' => $profile, 'backup' => $backup, 'clients' => [], 'person' => $entry->sidecar->pinned];
            }
            if (!in_array($client->name, $hold['clients'], true)) {
                $hold['clients'][] = $client->name;
            }
            if (!$entry->sidecar->pinned) {
                $storage->writeSidecar($entry->name, $entry->sidecar->withPinned(true));
            }
            $holds[$key] = $hold;
            $this->changed = true;

            return true;
        });
    }

    /**
     * Gives up the hold of this client. The pin goes with the last hold, unless a person pinned the backup.
     *
     * @return bool whether the backup is still pinned
     *
     * @throws ApiRefusal
     * @throws ApiException
     */
    public function release(ApiClient $client, string $profile, string $backup): bool
    {
        $this->changed = false;
        [$storage, $entries] = $this->storage($client, $profile);
        $entry = $entries[$backup] ?? null;

        return $this->holds->change(function (array &$holds) use ($client, $profile, $backup, $storage, $entry): bool {
            $key = $profile . '/' . $backup;
            $hold = $holds[$key] ?? null;
            if ($hold === null || !in_array($client->name, $hold['clients'], true)) {
                return $entry?->sidecar?->pinned === true;
            }
            $hold['clients'] = array_values(array_diff($hold['clients'], [$client->name]));
            $this->changed = true;
            if ($hold['clients'] !== []) {
                $holds[$key] = $hold;

                return $entry?->sidecar?->pinned === true;
            }
            unset($holds[$key]);
            if ($entry?->sidecar === null) {
                return false;
            }
            if (!$hold['person'] && $entry->sidecar->pinned) {
                $storage->writeSidecar($entry->name, $entry->sidecar->withPinned(false));
            }

            return $hold['person'];
        });
    }

    /**
     * A removed client holds nothing any more, and one that lost a profile holds nothing of it.
     *
     * @param list<string> $keep the profiles whose holds stay
     */
    public function releaseAll(ApiClient $client, array $keep = []): void
    {
        foreach ($this->holds->all() as $hold) {
            if (in_array($client->name, $hold['clients'], true) && !in_array($hold['profile'], $keep, true) && $this->profiles->exists($hold['profile'])) {
                $this->release(new ApiClient($client->name, $client->secret, [$hold['profile']], $client->created), $hold['profile'], $hold['backup']);
            }
        }
    }

    private function answeredWith(ApiClient $client, string $profile, string $backup): bool
    {
        foreach ((new ApiJobStore($this->data . '/api-jobs.json'))->all() as $job) {
            if ($job->client === $client->name && $job->profile === $profile && ($job->backup['name'] ?? null) === $backup) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{LocalStorage, array<string, BackupEntry>} the storage of the profile and its backups by name
     *
     * @throws ApiRefusal
     */
    private function storage(ApiClient $client, string $profile): array
    {
        if (!$client->mayAccess($profile) || !$this->profiles->exists($profile)) {
            throw new ApiRefusal('unknown-profile', 'This client has no such profile.', 404);
        }
        $storage = new LocalStorage($this->profiles->load($profile)->storage);
        $entries = [];
        foreach ((new BackupCatalog($storage))->entries($profile, false) as $entry) {
            $entries[$entry->name->base()] = $entry;
        }

        return [$storage, $entries];
    }
}
