<?php

declare(strict_types=1);

namespace ThreadSafe\App;

use ThreadSafe\Profile\ProfileStore;
use ThreadSafe\Profile\SiteProfile;
use ThreadSafe\Retention\Retention;
use ThreadSafe\Storage\BackupCatalog;
use ThreadSafe\Storage\BackupEntry;
use ThreadSafe\Storage\LocalStorage;
use Throwable;

/**
 * The numbers of the statistics page: for every site the number of its backups and the space that they take, and the share of
 * each site in the total. Only reads: a missing sidecar file is not written.
 *
 * `backups` counts the complete ones, as the dashboard does. They are split as the retention sees them
 * ({@see \ThreadSafe\Retention\Retention}), each in one group only: `faulty` ones (left alone, pinned or not), of the rest the
 * `pinned` ones, of the rest the ones made on request (`requested`, limited by `keepRequested`), and the others (`counted`, limited
 * by `keep`, which is null without such a limit). The space counts everything that belongs to a backup of
 * the site in its storage directory, also what is left of an unfinished or incomplete one (that part is named on its own).
 */
final class Statistics
{
    public function __construct(private readonly ProfileStore $profiles)
    {
    }

    /**
     * @return array{
     *     sites: list<array{profile: SiteProfile, backups: int, counted: int, keep: ?int, requested: int, keepRequested: int, pinned: int, faulty: int, bytes: int, leftover: int, share: float, readable: bool}>,
     *     totals: array{sites: int, withoutBackups: int, backups: int, bytes: int, leftover: int}
     * } the sites with the most space first, sites with the same space by name; `share` is in percent of all bytes
     */
    public function build(): array
    {
        $sites = [];
        $totals = ['sites' => 0, 'withoutBackups' => 0, 'backups' => 0, 'bytes' => 0, 'leftover' => 0];
        foreach (SiteProfile::sortedByName($this->profiles->all()) as $profile) {
            $site = $this->site($profile);
            $sites[] = $site;
            ++$totals['sites'];
            // a site whose backups cannot be listed is not known to be without any
            $totals['withoutBackups'] += $site['readable'] && $site['backups'] === 0 ? 1 : 0;
            $totals['backups'] += $site['backups'];
            $totals['bytes'] += $site['bytes'];
            $totals['leftover'] += $site['leftover'];
        }

        foreach ($sites as &$site) {
            $site['share'] = $totals['bytes'] > 0 ? (float) ($site['bytes'] * 100 / $totals['bytes']) : 0.0;
        }
        unset($site);
        usort($sites, static fn (array $a, array $b): int => $b['bytes'] <=> $a['bytes']); // stable: equal sizes stay in the order of the names

        return ['sites' => $sites, 'totals' => $totals];
    }

    /**
     * @return array{profile: SiteProfile, backups: int, counted: int, keep: ?int, requested: int, keepRequested: int, pinned: int, faulty: int, bytes: int, leftover: int, share: float, readable: bool}
     */
    private function site(SiteProfile $profile): array
    {
        $backups = 0;
        $groups = ['counted' => 0, 'requested' => 0, 'pinned' => 0, 'faulty' => 0];
        $complete = 0;
        $leftover = 0;
        $readable = true;
        try {
            $storage = new LocalStorage($profile->storage);
            $others = [];
            foreach ((new BackupCatalog($storage))->entries($profile->id, false) as $entry) {
                if ($entry->sidecar !== null && $entry->condition === BackupEntry::COMPLETE) {
                    ++$backups;
                    $sidecar = $entry->sidecar;
                    ++$groups[match (true) {
                        $entry->label() === 'faulty' => 'faulty',
                        $sidecar->pinned => 'pinned',
                        $sidecar->source === 'request' => 'requested',
                        default => 'counted',
                    }];
                    $complete += $entry->sidecar->size();
                } else {
                    $others[$entry->name->base()] = $entry->name;
                }
            }
            // the catalogue does not list a backup that has no finished part
            foreach ($storage->unfinished() as $name) {
                if ($name->profile === $profile->id) {
                    $others[$name->base()] = $name;
                }
            }
            foreach ($others as $name) {
                foreach ($storage->files($name) as $file) {
                    $leftover += (int) @filesize($file);
                }
            }
        } catch (Throwable) {
            $readable = false;
        }

        return ['profile' => $profile, 'backups' => $backups, 'counted' => $groups['counted'], 'keep' => $profile->retention?->keep,
            'requested' => $groups['requested'], 'keepRequested' => $profile->retention->keepRequested ?? Retention::KEEP_REQUESTED, 'pinned' => $groups['pinned'], 'faulty' => $groups['faulty'], 'bytes' => $complete + $leftover, 'leftover' => $leftover, 'share' => 0.0, 'readable' => $readable];
    }
}
