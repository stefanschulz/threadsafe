<?php

declare(strict_types=1);

namespace ThreadSafe\Joomla;

use ThreadSafe\Core\Notice;
use ThreadSafe\Replace\DomainMapping;

/**
 * What a restore onto another host says about passkeys (docs/PHASE18.md 3.1 and 3.2). A passkey belongs to the host it was registered on (Joomla
 * gives the host of the request as the id of the relying party), so on another host it cannot work, and no restore can change that.
 *
 * The input is plain data that {@see Steps\ReportPasskeys} reads from the restored database: the user name and the method of every record of
 * `#__user_mfa` whose method is switched on (the options are never read), and the number of passkeys of the passwordless login
 * (`#__webauthn_credentials`). Joomla counts an account whose only record is the emergency codes (`backupcodes`) as one without a second factor,
 * so such records alone make no account here either.
 */
final class PasskeyReport
{
    public const string PASSKEY = 'webauthn';

    public const string EMERGENCY_CODES = 'backupcodes';

    /** @var array<string, string> method => how the report names it */
    private const array NAMES = [
        'totp' => 'TOTP',
        'email' => 'a code by email',
        'yubikey' => 'YubiKey',
        'fixed' => 'a fixed code',
        self::EMERGENCY_CODES => 'emergency codes',
    ];

    /**
     * The old and the new host if the host changes, else null. Without a mapping the restore stays on its domain; a port or a path alone does not
     * change the host a passkey belongs to, a "www." in front does.
     *
     * @param list<DomainMapping> $domains
     *
     * @return array{string, string}|null
     */
    public static function hostChange(array $domains): ?array
    {
        $mapping = $domains[0] ?? null;
        if ($mapping === null) {
            return null;
        }
        $from = explode(':', $mapping->from, 2)[0];
        $to = explode(':', $mapping->to, 2)[0];

        return $from === $to ? null : [$from, $to];
    }

    /**
     * The accounts with a passkey as a second factor and their other methods, sorted by user name.
     *
     * @param list<array{user: string, method: string}> $records
     *
     * @return array<string, list<string>> user name => the other methods (emergency codes last), empty if the passkey is the only one
     */
    public static function accounts(array $records): array
    {
        $methods = [];
        foreach ($records as $record) {
            $methods[$record['user']][$record['method']] = true;
        }
        $accounts = [];
        foreach ($methods as $user => $own) {
            if (!isset($own[self::PASSKEY])) {
                continue;
            }
            $others = array_keys(array_diff_key($own, [self::PASSKEY => true, self::EMERGENCY_CODES => true]));
            sort($others);
            if (isset($own[self::EMERGENCY_CODES])) {
                $others[] = self::EMERGENCY_CODES;
            }
            $accounts[(string) $user] = $others;
        }
        ksort($accounts, SORT_STRING);

        return $accounts;
    }

    /**
     * The notices of the report: nothing on the same host or when nobody has a passkey.
     *
     * @param list<array{user: string, method: string}> $records
     *
     * @return list<Notice>
     */
    public static function notices(array $records, int $passwordless, string $from, string $to): array
    {
        $notices = [];
        $accounts = self::accounts($records);
        if ($accounts !== []) {
            $lines = [];
            foreach ($accounts as $user => $others) {
                $real = array_values(array_diff($others, [self::EMERGENCY_CODES]));
                if ($real !== []) {
                    $lines[] = "\"$user\": also " . self::names($others) . '.';
                } elseif ($others !== []) {
                    $lines[] = "\"$user\": only emergency codes; this account cannot log in without them.";
                } else {
                    $lines[] = "\"$user\": no other factor; this account cannot log in.";
                }
            }
            $notices[] = Notice::warning(sprintf(
                '%s a passkey as a second factor; passkeys do not work under "%s" (they belong to "%s"). %s Log in with your password and another factor; or restore again with your user name in "Remove the passkeys of" (--mfa-reset on the command line), and your passkeys are removed in the copy.',
                count($accounts) === 1 ? '1 account uses' : count($accounts) . ' accounts use',
                $to,
                $from,
                implode(' ', $lines),
            ), Notice::LOGIN);
        }
        if ($passwordless > 0) {
            $notices[] = Notice::info(sprintf(
                '%s of the passwordless login %s not work under "%s"; the password does.',
                $passwordless === 1 ? '1 passkey' : "$passwordless passkeys",
                $passwordless === 1 ? 'does' : 'do',
                $to,
            ), Notice::LOGIN);
        }

        return $notices;
    }

    /** @param list<string> $methods */
    private static function names(array $methods): string
    {
        $names = array_map(static fn (string $method): string => self::NAMES[$method] ?? $method, $methods);
        if (count($names) < 2) {
            return implode('', $names);
        }
        $last = array_pop($names);

        return implode(', ', $names) . ' and ' . $last;
    }

    private function __construct()
    {
    }
}
