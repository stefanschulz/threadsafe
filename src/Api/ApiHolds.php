<?php

declare(strict_types=1);

namespace ThreadSafe\Api;

use Closure;
use ThreadSafe\Core\AtomicFile;

/**
 * Who holds which backup (docs/PHASE19.md 3.4), in `data/api-holds.json`. A held backup is a pinned one; this file records apart from the pin
 * which clients hold it, and whether a person pinned it as well, so that a release never removes somebody else's pin.
 *
 * One entry per profile and backup: `{"profile": "shop", "backup": "shop_...", "clients": ["threadcare"], "person": false}`.
 */
final class ApiHolds
{
    public function __construct(private readonly string $file)
    {
    }

    /**
     * @return array<string, array{profile: string, backup: string, clients: list<string>, person: bool}> "profile/backup" => entry
     *
     * @throws ApiException
     */
    public function all(): array
    {
        if (!is_file($this->file)) {
            return [];
        }
        $content = @file_get_contents($this->file);
        $data = $content === false ? null : json_decode($content, true);
        if (!is_array($data) || !is_array($data['holds'] ?? null)) {
            throw new ApiException('The file of the held backups "' . $this->file . '" cannot be read.');
        }
        $holds = [];
        foreach ($data['holds'] as $entry) {
            if (is_array($entry) && is_string($entry['profile'] ?? null) && is_string($entry['backup'] ?? null) && is_array($entry['clients'] ?? null)) {
                $holds[$entry['profile'] . '/' . $entry['backup']] = ['profile' => $entry['profile'], 'backup' => $entry['backup'],
                    'clients' => array_values(array_filter($entry['clients'], 'is_string')), 'person' => ($entry['person'] ?? false) === true];
            }
        }

        return $holds;
    }

    /**
     * A person pinned or unpinned a backup in the web interface or with the command: a pin of theirs stays when the clients release it, and
     * unpinning ends the holds.
     *
     * @throws ApiException
     */
    public function byPerson(string $profile, string $backup, bool $pinned): void
    {
        if (!isset($this->all()[$profile . '/' . $backup])) {
            return;
        }
        $this->change(static function (array &$holds) use ($profile, $backup, $pinned): void {
            $key = $profile . '/' . $backup;
            if (!$pinned) {
                unset($holds[$key]);
            } elseif (isset($holds[$key])) {
                $holds[$key]['person'] = true;
            }
        });
    }

    /**
     * @template T
     *
     * @param Closure(array<string, array{profile: string, backup: string, clients: list<string>, person: bool}>&): T $work changes the holds it is given
     *
     * @return T
     *
     * @throws ApiException
     */
    public function change(Closure $work): mixed
    {
        $directory = dirname($this->file);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new ApiException("Cannot create the directory \"$directory\".");
        }
        $lock = @fopen($this->file . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new ApiException('Cannot lock the file of the held backups "' . $this->file . '".');
        }
        @chmod($this->file . '.lock', 0600);
        AtomicFile::adoptOwner($this->file . '.lock', $directory);
        try {
            $holds = $this->all();
            $before = $holds;
            $result = $work($holds);
            if ($holds !== $before) {
                $temporary = $this->file . '.' . bin2hex(random_bytes(3)) . '.tmp';
                $written = @touch($temporary) && @chmod($temporary, 0600)
                    && @file_put_contents($temporary, json_encode(['holds' => array_values($holds)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX) !== false;
                if ($written) {
                    AtomicFile::adoptOwner($temporary, is_file($this->file) ? $this->file : $directory);
                }
                if (!$written || !@rename($temporary, $this->file)) {
                    @unlink($temporary);

                    throw new ApiException('Cannot write the file of the held backups "' . $this->file . '".');
                }
            }

            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
