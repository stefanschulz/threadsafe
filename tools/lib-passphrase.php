<?php

declare(strict_types=1);

/**
 * Asks for a passphrase without showing it: `stty` on a Unix terminal, PowerShell on Windows. Input that is not a terminal (a pipe) is
 * read as it comes, one line.
 */
function passphrase(string $question): string
{
    fwrite(STDERR, "$question: ");
    if (!stream_isatty(STDIN)) {
        $line = fgets(STDIN);
    } elseif (PHP_OS_FAMILY === 'Windows') {
        $line = shell_exec('powershell -NoProfile -Command "[System.Net.NetworkCredential]::new(\'\', (Read-Host -AsSecureString)).Password"');
    } else {
        shell_exec('stty -echo');
        try {
            $line = fgets(STDIN);
        } finally {
            shell_exec('stty echo');
            fwrite(STDERR, "\n");
        }
    }

    return rtrim((string) $line, "\r\n");
}
