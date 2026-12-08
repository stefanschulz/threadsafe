<?php

declare(strict_types=1);

namespace ThreadSafe\Joomla\Steps;

use ThreadSafe\Core\Context;
use ThreadSafe\Core\Plan;
use ThreadSafe\Core\Step;
use ThreadSafe\Core\StepResult;
use ThreadSafe\Database\Connection;
use ThreadSafe\Joomla\PasskeyReport;
use ThreadSafe\Joomla\State;

/**
 * On another host: says which accounts use a passkey as a second factor and whether each has another way in, and how many passkeys of the
 * passwordless login there are (docs/PHASE18.md 3.2). Reads only the user name and the method of the records of `#__user_mfa`, never their
 * options, and only records of methods that are switched on (Joomla ignores the others at the login). Changes nothing.
 */
final class ReportPasskeys implements Step
{
    public function id(): string
    {
        return 'report-passkeys';
    }

    public function title(): string
    {
        return 'Report the passkeys that do not work on the new host';
    }

    public function plan(Context $context): Plan
    {
        $plan = new Plan();
        $change = PasskeyReport::hostChange(State::request($context)->domains);
        if ($change === null) {
            return $plan;
        }
        $db = State::connection($context);
        // the account whose passkeys the next step removes is that step's to report
        $reset = RemovePasskeys::user($context);
        $records = array_values(array_filter(self::records($db), static fn (array $record): bool => $reset === null || mb_strtolower($record['user']) !== mb_strtolower($reset)));
        foreach (PasskeyReport::notices($records, self::passwordless($db), $change[0], $change[1]) as $notice) {
            $plan->notice($notice);
        }

        return $plan;
    }

    public function apply(Context $context, Plan $plan): StepResult
    {
        return new StepResult(0);
    }

    /** @return list<array{user: string, method: string}> */
    private static function records(Connection $db): array
    {
        $mfa = $db->table('user_mfa');
        $users = $db->table('users');
        $extensions = $db->table('extensions');
        if (!$db->tableExists($mfa) || !$db->tableExists($users)) {
            return [];
        }
        $rows = $db->select(
            'SELECT u.' . $db->quote('username') . ' AS user_name, m.' . $db->quote('method') . ' AS method'
            . ' FROM ' . $db->quote($mfa) . ' m JOIN ' . $db->quote($users) . ' u ON u.' . $db->quote('id') . ' = m.' . $db->quote('user_id')
            . ' WHERE m.' . $db->quote('method') . ' = ? OR m.' . $db->quote('method') . ' IN (SELECT e.' . $db->quote('element') . ' FROM ' . $db->quote($extensions) . ' e'
            . ' WHERE e.' . $db->quote('type') . " = 'plugin' AND e." . $db->quote('folder') . " = 'multifactorauth' AND e." . $db->quote('enabled') . ' = 1)',
            [PasskeyReport::EMERGENCY_CODES],
        );

        return array_map(static fn (array $row): array => ['user' => (string) $row['user_name'], 'method' => (string) $row['method']], $rows);
    }

    private static function passwordless(Connection $db): int
    {
        $table = $db->table('webauthn_credentials');

        return $db->tableExists($table) ? (int) $db->scalar('SELECT COUNT(*) FROM ' . $db->quote($table)) : 0;
    }
}
