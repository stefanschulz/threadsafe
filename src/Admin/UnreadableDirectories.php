<?php

declare(strict_types=1);

namespace ThreadSafe\Admin;

use ThreadSafe\Backup\Filters;
use ThreadSafe\Profile\ProfileException;
use ThreadSafe\Profile\ProfileStore;
use ThreadSafe\Web\Html;

/**
 * The directories that a backup could not read, to be ticked and added to the exclusions of the profile.
 *
 * The paths come from the warnings of the backup ({@see \ThreadSafe\Backup\Scanner}). A site with an agent is left alone: its filters are not
 * the ones of the profile here.
 */
final class UnreadableDirectories
{
    private const string WARNING = 'Cannot read the directory: /';

    /** The name of a tick box, followed by its number: a path cannot be a field name, PHP would change it. */
    public const string TICK = 'dir_';

    private const int LIMIT = 50;

    /**
     * The path of the directory if it can be written as a pattern that matches it and nothing else, otherwise null.
     */
    public static function excludable(string $path): ?string
    {
        $path = trim($path, '/');

        return strpbrk($path, '*?') === false && Filters::problem('/' . $path) === null ? $path : null;
    }

    /**
     * @param list<string> $warnings the warnings of the backup
     * @param string       $from     where the button leads back to: "run:<id>" or "backup:<name>"
     */
    public static function render(Context $context, ProfileStore $store, string $profileId, array $warnings, string $from): string
    {
        $paths = [];
        foreach ($warnings as $warning) {
            if (str_starts_with($warning, self::WARNING) && ($path = self::excludable(substr($warning, strlen(self::WARNING)))) !== null) {
                $paths[$path] = true;
            }
        }
        if ($paths === []) {
            return '';
        }
        try {
            $profile = $store->load($profileId);
            $filters = new Filters($profile->excludePaths);
        } catch (ProfileException) {
            return '';
        }
        if ($profile->isRemote()) {
            return '';
        }

        $rows = '';
        $open = 0;
        foreach (array_slice(array_keys($paths), 0, self::LIMIT) as $number => $path) {
            $path = (string) $path;
            $done = $filters->excludes($path, true);
            $open += $done ? 0 : 1;
            $rows .= '<tr><td class="select">' . ($done ? '' : '<input type="checkbox" name="' . self::TICK . $number . '" value="' . Html::e($path) . '" aria-label="Leave out /' . Html::e($path) . '">') . '</td>'
                . '<td><code class="path">/' . Html::e($path) . '</code>' . ($done ? ' <span class="hint">left out from the next backup on</span>' : '') . '</td></tr>';
        }
        $all = $open > 0 ? '<input type="checkbox" data-select-all aria-label="Tick all directories">' : '';
        $table = '<div class="scroll"><table class="unreadable"><thead><tr><th scope="col" class="select">' . $all . '</th><th scope="col">Directory</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
        if ($open > 0) {
            $table = View::form($context, "/profiles/$profileId/exclude", $table . '<input type="hidden" name="from" value="' . Html::e($from) . '">'
                . '<button type="submit" class="secondary">Leave out the ticked</button>');
        }

        return '<h2>Directories that could not be read</h2><p class="hint"><em>Leave out the ticked</em> adds them to the filters of the profile,'
            . ' so that later backups do not try to read them. It does not change this backup.</p>' . $table;
    }
}
