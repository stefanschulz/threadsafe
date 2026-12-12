<?php

declare(strict_types=1);

namespace ThreadSafe\Web;

/**
 * The logo in its small form (`.design/favicon.svg`, docs/DESIGN.md "The logo") as markup the pages can carry: the graphite tile with the needle and the
 * almost closed ring of thread in brass. The wizards (`threadsafe-restore.php`, `threadsafe-install.php`) are single files and the interface is served under a
 * policy that allows no inline style, so it is written with presentation attributes only - never a `style` attribute - and lives here, in the code, where
 * every page can reach it.
 */
final class Logo
{
    private const string TILE = '#1b232c';

    private const string BRASS = '#e0a13d';

    /**
     * The mark as an inline element, for the menu and the heading of a wizard. It has the shapes of the favicon: the full logo
     * (`.design/logo.svg`) has lines too thin for the 2.25 rem it gets there. It is decoration: the name stands next to it.
     *
     * @param string $class the CSS class that gives it its size
     */
    public static function svg(string $class = 'logo'): string
    {
        return str_replace('<svg ', '<svg class="' . htmlspecialchars($class, ENT_QUOTES) . '" aria-hidden="true" focusable="false" ', self::favicon());
    }

    /**
     * The favicon: the needle with its eye and the ring, heavier and without the loop, so that it holds at 16 and 32 px. `public/favicon.svg` is this, as a file; a test keeps them equal.
     */
    public static function favicon(): string
    {
        $ink = self::TILE;
        $brass = self::BRASS;

        return '<svg viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" fill-rule="evenodd" stroke-linecap="round" stroke-linejoin="round">'
            . '<g transform="matrix(1,0,0,1,-0,0.000033)">'
            . '<path d="M20,0C22.208,0 24,1.792 24,4L24,20C24,22.208 22.208,24 20,24L4,24C1.792,24 0,22.208 0,20L0,4C0,1.792 1.792,0 4,0L20,0Z" fill="' . $ink . '"/>'
            . '</g>'
            . '<g transform="matrix(0.84,0,0,0.84,1.92,1.92)">'
            . '<g transform="matrix(-0,-1.12747,-1.186994,0,26.278844,26.240106)">'
            . '<path d="M7.879,13.032C6.921,10.305 3.343,11.625 3.404,15.011C3.512,20.999 9.515,22 12,22C17.471,21.978 21.96,17.471 21.96,12C21.96,6.514 17.446,2 11.96,2C8.392,2 5.084,3.91 3.3,7" fill="none" fill-rule="nonzero" stroke="' . $brass . '" stroke-width="2"/>'
            . '</g>'
            . '<g transform="matrix(0.866025,0.5,-0.363673,0.6299,6.200726,-0.384299)">'
            . '<path d="M12,0C12.6,3.6 14.9,10 14.9,15.5L14.9,19.5C14.9,21.091 13.591,22.4 12,22.4C10.409,22.4 9.1,21.091 9.1,19.5L9.1,15.5C9.1,10 11.4,3.6 12,0ZM10.75,15.85L10.75,19.35C10.75,20.036 11.314,20.6 12,20.6C12.686,20.6 13.25,20.036 13.25,19.35L13.25,15.85C13.25,15.164 12.686,14.6 12,14.6C11.314,14.6 10.75,15.164 10.75,15.85Z" fill="' . $brass . '"/>'
            . '</g>'
            . '</g>'
            . '</svg>';
    }

    /** The favicon as an address that needs no file, for the pages that are single files. */
    public static function faviconUri(): string
    {
        return 'data:image/svg+xml;base64,' . base64_encode(self::favicon());
    }

    private function __construct()
    {
    }
}
