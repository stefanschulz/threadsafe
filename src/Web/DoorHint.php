<?php

declare(strict_types=1);

namespace ThreadSafe\Web;

/**
 * What the page of the Joomla component says when the web server refuses the door of the agent (HTTP 403): a security extension of the site
 * that forbids every PHP file it does not know is the usual cause (docs/CONNECTOR.md section 2, found on a site with HTProtect). The page
 * looks for the two that are known to do it, in the extensions of the site and in the `.htaccess` of its root, and names the one it found with
 * the way to release the door; it only reads, and it never changes a setting of such an extension.
 */
final class DoorHint
{
    public const string HTPROTECT = 'htprotect';

    public const string ADMIN_TOOLS = 'admintools';

    /** The most of an `.htaccess` that is read: the rules of a security extension are near the top, and a file of megabytes is not one. */
    public const int HTACCESS_LIMIT = 262144;

    /**
     * The security extensions that are in the site: by the elements of its extensions (`com_htprotect`, `com_admintools`, `plg_system_htprotect` ...) and
     * by their names in the `.htaccess` (they write a comment with their name where their rules begin).
     *
     * @param list<string> $elements the `element` column of the rows of `#__extensions` that may be one of them
     *
     * @return list<string> HTPROTECT and / or ADMIN_TOOLS, in this order
     */
    public static function found(array $elements, string $htaccess): array
    {
        $text = strtolower($htaccess);
        $names = strtolower(implode(' ', $elements));
        $found = [];
        if (str_contains($names, 'htprotect') || str_contains($text, 'htprotect')) {
            $found[] = self::HTPROTECT;
        }
        if (str_contains($names, 'admintools') || str_contains($text, 'admin tools') || str_contains($text, 'admintools')) {
            $found[] = self::ADMIN_TOOLS;
        }

        return $found;
    }

    /**
     * What to say for a 403 on the door, in parts, so that the page can set it out: what happened, why it is not the agent, and for each extension
     * that was found the steps that release the door (or, with none, where to look). Plain text; the page escapes it.
     *
     * The names of the menus are those of the English documentation of the extensions (the component speaks English only).
     *
     * @param list<string> $found the result of {@see found()}
     * @param string       $path  the path of the door in the site, e.g. `components/com_threadsafeconnector/agent.php`
     *
     * @return array{summary: string, lead: string, file: string, ways: list<array{title: string, steps: list<string>}>, more: string}
     */
    public static function forbidden(array $found, string $path): array
    {
        $ways = [];
        if (in_array(self::HTPROTECT, $found, true)) {
            $ways[] = ['title' => 'HTProtect is installed', 'steps' => [
                'Open HTProtect > Protection shield > Advanced settings.',
                'Enter the file in the field "Allow individual files directly", on a line of its own.',
                'Press "Save + write .htaccess".',
            ]];
        }
        if (in_array(self::ADMIN_TOOLS, $found, true)) {
            $ways[] = ['title' => 'Admin Tools is installed', 'steps' => [
                'Open Admin Tools > Web Application Firewall > .htaccess Maker.',
                'Add the file to the files that may be reached directly.',
                'Save and apply.',
            ]];
        }
        if ($ways === []) {
            $ways[] = ['title' => 'No security extension was found', 'steps' => [
                'Look at the error log of the web server: it names the rule.',
                'Look at the .htaccess files above the component and at the rights of the file.',
                'Ask the host about a firewall.',
            ]];
        }

        return [
            'summary' => 'No: the web server refuses the door (403).',
            'lead' => 'The agent itself never answers like that, so a rule of the site or of the host does. It has to let this file through (only that file; the tool next to it must stay closed):',
            'file' => $path,
            'ways' => $ways,
            'more' => 'More in docs/CONNECTOR.md, section 2.',
        ];
    }

    private function __construct()
    {
    }
}
