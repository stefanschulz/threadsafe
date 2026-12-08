<?php

declare(strict_types=1);

namespace ThreadSafe\Joomla\Steps;

use ThreadSafe\Core\Change;
use ThreadSafe\Core\Context;
use ThreadSafe\Core\Notice;
use ThreadSafe\Core\Plan;
use ThreadSafe\Core\Step;
use ThreadSafe\Core\StepResult;
use ThreadSafe\Database\Connection;
use ThreadSafe\Joomla\PasskeyReport;
use ThreadSafe\Joomla\State;

/**
 * Removes the passkeys (the multi-factor method `webauthn`) of the one account that the restoring person names (`mfaReset`, docs/PHASE18.md
 * 3.3), in the restored database, so that the account logs in with its password and its other factors on a host where the passkeys cannot work.
 * Its other factors stay. When no other factor is left, its emergency codes go too, as Joomla does itself when the second-to-last factor is
 * removed (docs/PHASE18.md section 8, finding 1); an account in a group that must use a second factor is then asked to set one up after the
 * password. A user name that does not exist, or an account without passkeys, is a warning: nothing is removed and the run goes on.
 */
final class RemovePasskeys implements Step
{
    public function id(): string
    {
        return 'remove-passkeys';
    }

    public function title(): string
    {
        return 'Remove the passkeys of one account';
    }

    public function plan(Context $context): Plan
    {
        $plan = new Plan();
        $user = self::user($context);
        if ($user === null) {
            return $plan;
        }
        $db = State::connection($context);
        $found = self::find($db, $user);
        if ($found === null) {
            return $plan->notice(Notice::warning("There is no account \"$user\"; no passkeys were removed.", Notice::LOGIN));
        }
        [$id, $name, $passkeys, $others, $codes] = $found;
        if ($passkeys === 0) {
            return $plan->notice(Notice::warning("The account \"$name\" has no passkey as a second factor; nothing was removed.", Notice::LOGIN));
        }
        $table = 'table ' . $db->table('user_mfa');
        $plan->add(Change::delete($table, "the passkeys of the account \"$name\" (id $id)", count: $passkeys));
        if ($others === 0 && $codes > 0) {
            $plan->add(Change::delete($table, "the emergency codes of the account \"$name\": no other factor is left", count: $codes));
        }
        $plan->notice(Notice::info($others > 0
            ? "\"$name\" logs in with the password and the other factors of the account."
            : "\"$name\" logs in with the password alone; if a group of the account must use a second factor, Joomla asks to set one up after the login.", Notice::LOGIN));

        return $plan;
    }

    public function apply(Context $context, Plan $plan): StepResult
    {
        $user = self::user($context);
        if ($user === null) {
            return new StepResult(0);
        }
        $db = State::connection($context);
        $found = self::find($db, $user);
        if ($found === null || $found[2] === 0) {
            return new StepResult(0);
        }
        [$id, $name, , $others] = $found;
        $table = $db->quote($db->table('user_mfa'));
        $where = ' WHERE ' . $db->quote('user_id') . ' = ? AND ' . $db->quote('method') . ' = ?';
        $removed = $db->execute('DELETE FROM ' . $table . $where, [$id, PasskeyReport::PASSKEY]);
        $codes = $others === 0 ? $db->execute('DELETE FROM ' . $table . $where, [$id, PasskeyReport::EMERGENCY_CODES]) : 0;
        $context->journal->note('passkeys removed', ['table' => $db->table('user_mfa'), 'account' => $name, 'passkeys' => $removed, 'emergencyCodes' => $codes]);

        return new StepResult($removed + $codes);
    }

    /** The user name the request names, or null. */
    public static function user(Context $context): ?string
    {
        $user = State::request($context)->options['mfaReset'] ?? null;

        return is_string($user) && trim($user) !== '' ? trim($user) : null;
    }

    /**
     * The account and its records: id, user name as stored, number of passkeys, of other factors (any method but passkeys and emergency codes,
     * switched on or not, as Joomla counts them) and of emergency code records. Null if there is no such account. The name is compared as the
     * database compares it (Joomla's tables are case-insensitive).
     *
     * @return array{int, string, int, int, int}|null
     */
    private static function find(Connection $db, string $user): ?array
    {
        $users = $db->table('users');
        $mfa = $db->table('user_mfa');
        if (!$db->tableExists($users) || !$db->tableExists($mfa)) {
            return null;
        }
        $rows = $db->select('SELECT ' . $db->quote('id') . ', ' . $db->quote('username') . ' FROM ' . $db->quote($users) . ' WHERE ' . $db->quote('username') . ' = ?', [$user]);
        if (count($rows) !== 1) {
            return null;
        }
        $id = (int) $rows[0]['id'];
        $counts = [PasskeyReport::PASSKEY => 0, PasskeyReport::EMERGENCY_CODES => 0, '' => 0];
        $methods = $db->select('SELECT ' . $db->quote('method') . ' AS method, COUNT(*) AS n FROM ' . $db->quote($mfa) . ' WHERE ' . $db->quote('user_id') . ' = ? GROUP BY ' . $db->quote('method'), [$id]);
        foreach ($methods as $row) {
            $method = (string) $row['method'];
            $counts[isset($counts[$method]) && $method !== '' ? $method : ''] += (int) $row['n'];
        }

        return [$id, (string) $rows[0]['username'], $counts[PasskeyReport::PASSKEY], $counts[''], $counts[PasskeyReport::EMERGENCY_CODES]];
    }
}
