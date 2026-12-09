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
     * The sentence for a 403 on the door: what it is, and for each extension that was found the way to release the door.
     *
     * @param list<string> $found the result of {@see found()}
     * @param string       $path  the path of the door in the site, e.g. `components/com_threadsafeconnector/agent.php`
     */
    public static function forbidden(array $found, string $path): string
    {
        $text = 'No: the web server refuses the door (403). The agent itself never answers like that, so a rule of the site or of the host does, and it has to let ' . $path . ' through (only that file; the tool next to it must stay closed).';
        if (in_array(self::HTPROTECT, $found, true)) {
            $text .= ' HTProtect is installed: in HTProtect > Schutzschild > Erweiterte Einstellungen enter ' . $path . ' in the field "Einzeldateien direkt freigeben", then "Speichern + .htaccess schreiben".';
        }
        if (in_array(self::ADMIN_TOOLS, $found, true)) {
            $text .= ' Admin Tools is installed: in Admin Tools > Web Application Firewall > .htaccess Maker add ' . $path . ' to the files that may be reached directly, save and apply.';
        }
        if ($found === []) {
            $text .= ' No security extension was found; look at the error log of the web server (it names the rule), at the .htaccess files above the component, at the rights of the file, and ask the host about a firewall.';
        }

        return $text . ' More in docs/CONNECTOR.md, section 2.';
    }

    private function __construct()
    {
    }
}
