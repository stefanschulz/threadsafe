<?php

/**
 * Run inside a Joomla container by seed-joomla-passkeys.sh (docs/PHASE18.md 5): makes the accounts of the passkey proof and saves their
 * multi-factor records through Joomla's own MfaTable, which encrypts the options with the site's secret and adds the emergency codes with
 * the first factor, as Joomla does when a person sets a factor up. A record written with plain SQL would not be listed (docs/PHASE18.md
 * section 8, finding 2). The passkey records need not work as passkeys: the restore reads only their method and account.
 *
 * Environment: PASSKEY_PASSWORD (the password of the accounts), PASSKEY_TOTP (the Base32 key of the TOTP record).
 */

declare(strict_types=1);

const _JEXEC = 1;
define('JPATH_BASE', '/var/www/html/administrator');
require JPATH_BASE . '/includes/defines.php';
require JPATH_BASE . '/includes/framework.php';

use Joomla\CMS\Factory;
use Joomla\Component\Users\Administrator\Table\MfaTable;
use Joomla\Database\DatabaseInterface;

// the application, as administrator/includes/app.php makes it, without executing it: a Table asks for it
$container = Factory::getContainer();
$container->alias('session.web', 'session.web.administrator')
    ->alias('session', 'session.web.administrator')
    ->alias(\Joomla\CMS\Session\Session::class, 'session.web.administrator')
    ->alias(\Joomla\Session\Session::class, 'session.web.administrator')
    ->alias(\Joomla\Session\SessionInterface::class, 'session.web.administrator');
Factory::$application = $container->get(\Joomla\CMS\Application\AdministratorApplication::class);

JLoader::registerNamespace('Joomla\\Component\\Users\\Administrator', JPATH_ADMINISTRATOR . '/components/com_users/src');

$password = (string) getenv('PASSKEY_PASSWORD');
$totp = (string) getenv('PASSKEY_TOTP');
if ($password === '' || $totp === '') {
    fwrite(STDERR, "PASSKEY_PASSWORD and PASSKEY_TOTP are needed\n");
    exit(1);
}

/** @var \Joomla\Database\DatabaseDriver $db */
$db = Factory::getContainer()->get(DatabaseInterface::class);

/** A Super User with the password, made once. */
function account(\Joomla\Database\DatabaseDriver $db, string $name, string $password): int
{
    $id = (int) $db->setQuery($db->getQuery(true)->select('id')->from('#__users')->where('username = ' . $db->quote($name)))->loadResult();
    if ($id > 0) {
        $db->setQuery('INSERT IGNORE INTO #__user_usergroup_map (user_id, group_id) VALUES (' . $id . ', 8)')->execute();

        return $id;
    }
    $user = (object) [
        'name' => $name, 'username' => $name, 'email' => $name . '@example.org', 'password' => password_hash($password, PASSWORD_BCRYPT),
        'block' => 0, 'sendEmail' => 0, 'registerDate' => gmdate('Y-m-d H:i:s'), 'activation' => '', 'params' => '{}', 'requireReset' => 0,
    ];
    $db->insertObject('#__users', $user, 'id');
    $map = (object) ['user_id' => (int) $user->id, 'group_id' => 8];
    $db->insertObject('#__user_usergroup_map', $map);

    return (int) $user->id;
}

/** A multi-factor record of an account, saved through MfaTable. */
function factor(\Joomla\Database\DatabaseDriver $db, int $user, string $method, string $title, array $options): void
{
    /** @var MfaTable $table */
    $table = Factory::getApplication()->bootComponent('com_users')->getMVCFactory()->createTable('Mfa', 'Administrator');
    $table->bind(['user_id' => $user, 'title' => $title, 'method' => $method, 'default' => 0, 'options' => $options]);
    if (!$table->store()) {
        throw new RuntimeException("The $method record of user $user is not saved.");
    }
}

/**
 * A passkey of an account, saved as the WebAuthn plugin saves one after a registration: a credential source in the options, so that Joomla lists it
 * and asks for it at the login (a record without one is skipped). Its key is random bytes: it is never used to sign anything.
 */
function passkey(int $user, string $id): void
{
    JLoader::registerNamespace('Joomla\Plugin\Multifactorauth\Webauthn', JPATH_PLUGINS . '/multifactorauth/webauthn/src');
    $source = new \Webauthn\PublicKeyCredentialSource($id, 'public-key', [], 'none', new \Webauthn\TrustPath\EmptyTrustPath(), \Symfony\Component\Uid\Uuid::fromString('00000000-0000-0000-0000-000000000000'), random_bytes(77), (string) $user, 0);
    (new \Joomla\Plugin\Multifactorauth\Webauthn\CredentialRepository($user))->saveCredentialSource($source);
}

// a run that stopped half-way leaves records; start from none
$db->setQuery('DELETE m FROM #__user_mfa m JOIN #__users u ON u.id = m.user_id WHERE u.username IN (' . $db->quote('pk-totp') . ', ' . $db->quote('pk-codes') . ')')->execute();
$db->setQuery('DELETE FROM #__webauthn_credentials WHERE id = ' . $db->quote('test-passwordless-1'))->execute();

// "pk-totp": a passkey and TOTP; "pk-codes": a passkey and only the emergency codes that come with it
passkey(account($db, 'pk-totp', $password), 'test-credential-1');
factor($db, account($db, 'pk-totp', $password), 'totp', 'Phone', ['key' => $totp]);
passkey(account($db, 'pk-codes', $password), 'test-credential-2');

// a passkey of the passwordless login (plg_system_webauthn) of the first administrator; only its row is counted
$credential = (object) ['id' => 'test-passwordless-1', 'user_id' => hash('sha256', 'seedadmin'), 'label' => 'Passwordless', 'credential' => '{}'];
$db->insertObject('#__webauthn_credentials', $credential);

foreach ($db->setQuery('SELECT u.username, m.method FROM #__user_mfa m JOIN #__users u ON u.id = m.user_id ORDER BY u.username, m.method')->loadRowList() as [$name, $method]) {
    echo "$name $method\n";
}
