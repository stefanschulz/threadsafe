<?php

declare(strict_types=1);

namespace ThreadSafe\Admin;

use ThreadSafe\App\Statistics;
use ThreadSafe\Profile\ProfileStore;
use ThreadSafe\Storage\SpaceCheck;
use ThreadSafe\Web\Html;
use ThreadSafe\Web\Response;

/**
 * The statistics page: how many backups every site has and how the space that they take is spread over the sites. The bars are
 * inline SVG with the width as an attribute, because the content security policy allows no style in the page.
 */
final class StatisticsController
{
    public function __construct(private readonly Services $services)
    {
    }

    /**
     * @param array<string, string> $params
     */
    public function index(Context $context, array $params): Response
    {
        $statistics = (new Statistics(new ProfileStore($this->services->data . '/profiles')))->build();
        $sites = $statistics['sites'];
        $totals = $statistics['totals'];

        if ($sites === []) {
            return View::page($context, 'Statistics', '<p>There are no sites yet. <a href="' . Html::e($context->urls->to('/new-profile')) . '">Make a profile</a> and its backups are counted here.</p>', '/statistics');
        }

        $stat = static fn (string $label, string $value): string => '<div class="stat"><dt>' . Html::e($label) . '</dt><dd>' . Html::e($value) . '</dd></div>';
        $body = '<dl class="stats">' . $stat('Sites', (string) $totals['sites']) . $stat('Backups', (string) $totals['backups']) . $stat('Space used', SpaceCheck::format($totals['bytes']))
            . ($totals['withoutBackups'] > 0 ? $stat('Sites without a backup', (string) $totals['withoutBackups']) : '') . '</dl>';

        $rows = '';
        foreach ($sites as $site) {
            $profile = $site['profile'];
            $share = self::percent($site['share']);
            // a site that has something is seen, however small its share is
            $width = $site['bytes'] > 0 ? max(0.5, $site['share']) : 0.0;
            $note = '';
            if (!$site['readable']) {
                $note = '<span class="share-note problem">The backups cannot be listed: the storage directory cannot be read.</span>';
            } elseif ($site['leftover'] > 0) {
                $note = '<span class="share-note">' . Html::e(SpaceCheck::format($site['leftover'])) . ' of it in unfinished or incomplete backups</span>';
            }
            // a cell names itself for a narrow screen, where the row is a block without the head of the table
            $cell = static fn (string $label, string $value): string => '<td class="num" data-label="' . $label . '">' . ($site['readable'] ? $value : '?') . '</td>';
            $rows .= '<tr><th scope="row"><a href="' . Html::e($context->urls->to('/profiles/' . $profile->id)) . '">' . Html::e($profile->name) . '</a>'
                . '<svg class="share-bar" aria-hidden="true" focusable="false"><rect class="track" width="100%" height="100%" rx="4"/>'
                . ($width > 0 ? '<rect class="value" width="' . sprintf('%.2F', $width) . '%" height="100%" rx="4"/>' : '') . '</svg>' . $note . '</th>'
                . $cell('Backups', $site['counted'] . ' / ' . ($site['keep'] ?? '&ndash;'))
                . $cell('On request', $site['requested'] . ' / ' . $site['keepRequested'])
                . $cell('Pinned', (string) $site['pinned'])
                . $cell('Faulty', (string) $site['faulty'])
                . $cell('Space', Html::e(SpaceCheck::format($site['bytes'])) . '<span class="share">' . Html::e($share) . '</span>') . '</tr>';
        }

        $body .= '<h2>Space by site</h2>'
            . '<div class="scroll"><table class="shares"><thead><tr><th scope="col">Site</th><th scope="col" class="num">Backups</th><th scope="col" class="num">On request</th><th scope="col" class="num">Pinned</th><th scope="col" class="num">Faulty</th><th scope="col" class="num">Space</th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
            . '<p class="hint">The bar and the percentage are the share of a site in the space that all backups take. After a slash stands how many the retention of the profile keeps: of the backups (&ndash; without such a limit; limits by age or size are not shown) and, counted on their own, of those made on request. Pinned and faulty backups are in neither limit.'
            . ($totals['leftover'] > 0 ? ' ' . Html::e(SpaceCheck::format($totals['leftover'])) . ' of the space used is in unfinished or incomplete backups, which the dashboard does not count.' : '')
            . '</p>';

        return View::page($context, 'Statistics', $body, '/statistics');
    }

    /** The share as text: one decimal, and a share that is there but too small for it is not shown as none. */
    private static function percent(float $share): string
    {
        return $share > 0 && $share < 0.05 ? '< 0.1 %' : sprintf('%.1F %%', $share);
    }
}
