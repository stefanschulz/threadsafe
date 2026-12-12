# Phase 18 - Passkeys as a second factor after a Joomla restore

Status: **planned (2026-12-08, asked for by the owner); the spikes ran on 2026-12-08 (section 8); work packages 1 (the report), 2 (the removal), 3 (the wizard), 4 (the Docker proof) and 5 (the documentation) are built; the owner's field test (6) is done (2026-12-12). Released as 1.4.0, together with phase 17.** The decisions of section 7.2 were gone through with the owner on 2026-12-08 and follow the recommendations.

## 1. Goal and why now

The owner restored a Joomla site and could not log in with the passkey that the account uses as a **second factor** (Joomla's multi-factor authentication: password plus passkey). TOTP on the phone saved the login. A passkey is bound to the host name of the site: Joomla's WebAuthn code gives the host of the current request as the id of the relying party (`plugins/system/webauthn/src/Authentication.php`, `Uri::getInstance()->toString(['host'])`), and a browser or device offers a passkey only on that very host. On another domain (a local copy, staging, a move) a passkey cannot work, and no restore can change that: it is what protects passkeys against phishing.

What a restore can do: **say so before the restoring administrator needs to log in, and on request take the dead passkeys out of that administrator's account**, so that the password (and any other factor) brings them in. The other accounts are the administrator's to handle afterwards, in Joomla's own user manager (an administrator can remove the factors of another user there).

**Done when:** a restore of a Joomla site onto another host (the wizard and `threadsafe restore` / `migrate joomla`) reports which accounts have a passkey as a second factor and whether each has another way in; and the restoring administrator can name one account whose passkeys are removed in the restored copy, after which that account logs in with its password and its remaining factors. A restore onto the same host changes and reports nothing about passkeys. The Docker proof runs on all three database servers.

## 2. What exists and what is missing

| Part | State |
|---|---|
| The restore of Joomla 5 and 6: fields of the wizard (`JoomlaRestore::fields()`: old domain, new domain, base path, mode), settings, the steps after the import (`plugins/joomla/src/Steps/`), findings in the report (`HasFindings`, `ReadJoomlaState`) | done (phase 6, field-tested) |
| Knowledge of Joomla's multi-factor records: the table `#__user_mfa` (`user_id`, `title`, `method`, `default`, `options` encrypted with the `secret` of `configuration.php`, ...); the methods `webauthn` (passkey), `totp`, `email`, `yubikey`, `fixed` and the emergency codes `backupcodes` | seen in Joomla 6.2 (2026-12-08); **missing:** a step that reads it after the import |
| A warning in the report and on the last page of the wizard | **missing** |
| A field "remove the passkeys of this account" and the step that does it | **missing** |
| A proof with a real passkey record | **missing**: the stack's Joomla has no `webauthn` record; one has to be made (spike) |

## 3. Design

### 3.1 When it applies

Only when the **host changes**: the new domain (`to`) is given and its host differs from the old one (`from`, or the host the old site was reached under). A restore onto the same host keeps the passkeys working and says nothing about them. A change of the base path alone does not matter (the relying party is the host).

### 3.2 The report (part 1)

A step after the import (next to `ReadJoomlaState`) reads `#__user_mfa` joined with `#__users` and groups the records per account: which accounts have a `webauthn` record, and which other methods each has. It reads only `user_id`, `method` and the user name; never `options` (secrets, and encrypted anyway). The result is a finding of the report and a box on the last page of the wizard and in the output of the command, worded for the administrator who is about to log in:

> 2 accounts use a passkey as a second factor; passkeys do not work under `new.example.org` (they belong to `old.example.org`). `admin`: also TOTP. `editor`: only emergency codes. Log in with your password and another factor, or have the passkeys of your account removed (field "Remove the passkeys of").

An account whose only factors are passkeys (emergency codes aside) is named as one that cannot log in unless its emergency codes are at hand.

### 3.3 Removing the passkeys of one account (part 2)

A field of the restore, `mfaReset` ("Remove the passkeys of this account", a user name, empty by default), in the wizard and as an option of `threadsafe restore` and `migrate joomla`. It is the restoring administrator's own account, as the owner said; the other accounts are left alone and are handled in Joomla afterwards. The step deletes the `webauthn` records of that one account in the **restored** database, never in the backup or the original. A user name that does not exist, or an account without passkeys, is a warning, not an error: the restore goes on.

When no other factor of the account is left, the step also deletes its emergency codes (`backupcodes`), as Joomla itself does when the second-to-last factor is removed (section 8, finding 1); the account then logs in with its password, and an account in a group that must use a second factor is asked to set one up after the password.

### 3.4 Security

The restore runs with access to the files and the database of the copy, so removing a factor there grants nothing that the person did not have; it is a convenience, logged in the report (which account, how many passkeys). It never touches the source site. Nothing secret is read or written: the user name is no secret, and the records are deleted, not read.

## 4. Work packages

| # | Package | Result |
|---|---|---|
| 0 | Spikes (section 6) | findings in section 8; the plan corrected |
| 1 | The step that reads `#__user_mfa` after the import and makes the finding (3.2); the host comparison (3.1) | **done** (section 8): unit tests of the report; an integration test on a scratch database with the tables of the stack's Joomla 6 |
| 2 | The field `mfaReset` and the step that removes the passkeys of one account (3.3); the option of the commands | **done** (section 8): removed only in the copy, only `webauthn` (and the emergency codes when nothing else is left), only that account; unknown name a warning |
| 3 | The wizard: the box on the last page, the field before the start | **done** (section 8): the wizard tests |
| 4 | The Docker proof: a Joomla 6 with accounts that have passkey records (one also TOTP, one only emergency codes), restored onto another host by the command and by the wizard, the report checked, one account reset and logged in with its password and TOTP; all three database servers | **done** (section 8): the group `joomla-passkeys`, phase 6b of `run.sh` |
| 5 | Documentation: `JOOMLA.md` (restore, limits, when something goes wrong), `RESTORE.md`, `CHANGELOG.md`, `AGENTS.md` | **done** (section 8): `JOOMLA.md` section 5.1 |
| 6 | The owner's field test: a restore of the real site onto another host | report in section 8 |

## 5. Infrastructure for local development and tests (Docker)

The stack's Joomla 6 (`joomla6`, or a site of its own as in phase 17) gets accounts with multi-factor records. A real passkey cannot be registered without a browser and an authenticator, and need not be: the records are saved through Joomla's own `MfaTable` by a small script inside the Joomla container, which encrypts them with the site's secret (section 8, finding 2).

## 6. Spikes (work package 0)

1. **The records:** the columns and the methods of `#__user_mfa` in Joomla 5.4 and 6; whether the emergency codes (`backupcodes`) are one record per account; what Joomla does at the login when an account in a group that must use a second factor has no factor left, or only emergency codes.
2. **Making a passkey record for the test:** with a real Chrome and a virtual authenticator (as phase 14 does for ThreadSafe's own passkeys, `tests/stack/passkey-browser.mjs`), or by writing a record that Joomla accepts as a `webauthn` method of an account (it need not work as a passkey, only be listed).
3. **The host:** where the restore knows the old host and the new one for every way in (wizard, `restore`, `migrate joomla`), also when the new domain is left empty.
4. **The passwordless login of Joomla** (the plugin `plg_system_webauthn` without multi-factor): its credentials are in `#__webauthn_credentials` and die on another host as well, but the password still works there; whether the report should name them too (recommendation: one line, no field).

## 7. Decisions

### 7.1 Settled (by the request)

- Both parts are built: the report (3.2) and the removal of the passkeys of one account (3.3).
- The removal is for the restoring administrator's own account; other accounts are handled in Joomla afterwards.
- Joomla first; it is the case that was met.

### 7.2 Gone through with the owner (2026-12-08): every decision follows the recommendation, (a)

1. **What the removal takes out:** **decided (a):** only the `webauthn` records of the account (recommended: what is dead goes, a working TOTP stays); (b) every factor of the account.
2. **When the field is offered:** **decided (a):** always, its help saying that it matters only on another host (recommended: simple, and the administrator knows best); (b) only when the host changes.
3. **The passwordless login (6, question 4):** **decided (a):** one line in the report, nothing removed (recommended); (b) nothing.
4. **WordPress and PrestaShop:** **decided (a):** not in this phase; written down as a limit (recommended: WordPress has no passkeys of its own, they come from plugins that store them differently, and no real case is known); (b) the same report for the known WordPress plugins.
5. **Release:** **decided (a):** with the next minor after 1.4.0, `1.5.0` (recommended); (b) together with 1.4.0, which waits for the field test of phase 17. **Changed (owner, 2026-12-12): (b), both phases are released as 1.4.0.**

## 8. Findings

### Work package 0: the spikes (2026-12-08, Joomla 6.2.0 on PHP 8.4 and Joomla 5.4.10 on PHP 8.3, the stack's `joomlaconnector6` and `joomlaconnector5`)

The code of the multi-factor login is the same in both versions (`MultiFactorAuthenticationHandler`, `MfaTable`, `Helper\Mfa`); what follows holds for both.

1. **The records (question 1).** `#__user_mfa` has `id`, `user_id`, `title`, `method`, `default`, `options` (mediumtext, `###AES128###...`: encrypted with the `secret` of `configuration.php`), `created_on`, `last_used`, `tries`, `last_try`. The emergency codes are **one record per account**, method `backupcodes`; `MfaTable` makes it by itself when the first other factor of an account is saved, and when the second-to-last record is deleted through Joomla (the last being the emergency codes), it deletes the emergency codes too.
   - `Helper\Mfa::getUserMfaRecords()` **drops every record whose options cannot be decrypted or are empty**, and **an account whose only record is the emergency codes counts as one without any factor**. Such an account logs in with the password alone (tried: the `webauthn` record deleted with SQL, the `backupcodes` record left, the login went straight to the control panel).
   - An account in a group that must use a second factor (`forceMFAUserGroups` of `com_users`) and has no factor left is sent to the page that sets one up after the password (`com_users.mandatory_mfa_setup`); it is logged in, so it can set up a new factor there. Read in the code, not tried.
   - Consequence for the design: the step of 3.3 deletes the `webauthn` records of the account and then, like `MfaTable`, the `backupcodes` record **if no other factor is left** (otherwise old emergency codes would be taken over by the next factor the account sets up). The report of 3.2 counts only records of active methods; an account with only emergency codes is not one that "uses" a second factor.
   - The `secret` of `configuration.php` must stay as it is: with another secret every record becomes unreadable and Joomla silently drops the second factor of every account. `WriteConfiguration` keeps it (it is among the values that stay byte for byte); a test of work package 1 holds it there.
2. **A passkey record for the tests (question 2).** A record written with plain SQL and options `{}` is **not** listed and not asked for (it cannot be decrypted, see 1). A record saved through Joomla's own `MfaTable` (a small PHP script run inside the Joomla container: `includes/framework.php`, the namespace of `com_users` registered with `JLoader`, `HTTP_HOST` and `SCRIPT_NAME` set) is encrypted with the site's secret, gets its emergency codes, is listed as *Passkey* and is asked for at the login (the captive page appeared and said "Passkeys is only available on HTTPS"). It need not be a working passkey: the restore reads only `method` and `user_id`. So work package 4 makes its records this way, no browser needed; a TOTP record with a known key the same way lets the stack test log in with the second factor (`oathtool`, as in phase 11).
3. **The host (question 3).** Joomla stores its own address nowhere (`live_site` is usually empty); the old domain `from` is the most frequent host in the content (`JoomlaRestore::sourceDomain()`), and the new one `to` is what the restoring person gives (the wizard proposes the host it is served at). The steps see both as `MigrationRequest::$domains` (`from` → `to`) for the wizard, `restore` and `migrate joomla` alike. With `to` left empty the request is a restore in place (`$domains === []`): the person said the domain stays, and the report says nothing about passkeys then. So 3.1 stands: the host changes when `$domains` is not empty and the host of `to` differs from that of `from` (a port or path alone does not count). A copy that is put on another host with `to` left empty is a mistake that breaks more than passkeys; the field of 3.3 is offered anyway (decision 2).
4. **The passwordless login (question 4).** `#__webauthn_credentials` (`id`, `user_id`, `label`, `credential`) keeps as `user_id` not the id of the account but a **user handle**, an HMAC-SHA-256 of the id with a key derived from the site's secret (`CredentialRepository::getHandleFromUserId()`). The restore could compute it, but it does not need to: decision 3 is one line, so the report counts the rows ("3 passkeys of the passwordless login do not work under the new host; the password does") and names no accounts.

What changes in the plan: 3.2 counts only active methods (emergency codes alone are no factor); 3.3 also removes the emergency codes when no other factor is left; work package 4 makes its records with Joomla's `MfaTable` inside the container instead of a browser; work package 1 holds that `secret` stays.

### Work package 1: the report (2026-12-08)

As built: `ThreadSafe\Joomla\PasskeyReport` holds the rules as plain functions (the host comparison of 3.1, the accounts and their other methods, the wording of the notices), and the step `Steps\ReportPasskeys` (id `report-passkeys`, after `discard-caches`, before `self-test`) reads the data and puts the notices into its plan. It changes nothing, so its notices are in the report of a dry run as well; they reach the report of the command and the steps of the last page of the wizard as every notice does (the box of its own is work package 3).

- The host changes when the request has a mapping and the host names of `from` and `to` differ; a port alone does not count, a `www.` does. Without a mapping the step does not touch the database.
- The query joins `#__user_mfa` with `#__users` and takes only `username` and `method`, and only records whose method is switched on (a plugin of the group `multifactorauth` that is enabled) or the emergency codes; `options` is never read. An account without a passkey is not named; one whose other factor is switched off counts as "only emergency codes".
- One warning names every account with a passkey ("also TOTP and emergency codes", "only emergency codes; this account cannot log in without them", "no other factor; this account cannot log in"); one info line counts the passkeys of the passwordless login (`#__webauthn_credentials`). A table that is missing counts as empty.
- That the `secret` of `configuration.php` stays was already held by `WriteConfigurationTest` (the five changed values and nothing else); no new test.

Tests: `tests/Unit/Joomla/PasskeyReportTest.php` (5 tests), `JoomlaTypeTest` (the order of the steps), `tests/Integration/JoomlaPasskeyReportTest.php` (group `joomla`: a scratch database with the structure and the extensions of the stack's Joomla 6 and five accounts; the same host says nothing, another host names three accounts and two passwordless passkeys, nothing is changed), green on MariaDB 10.11, MySQL 8.4 and MariaDB 11.8.

### Work package 2: the removal (2026-12-08)

As built: the setting `mfaReset` (a user name) comes from the field *Remove the passkeys of* of the wizard (`JoomlaRestore::fields()`, the last field, always offered, empty by default; `restoreSettings()` trims it) and from the option `--mfa-reset=USER` of `threadsafe restore` and `migrate joomla` (`JoomlaType::options()`); `RequestBuilder` puts it into `MigrationRequest::$options`. The step `Steps\RemovePasskeys` (id `remove-passkeys`, after `report-passkeys`) finds the account by its user name as the database compares it (Joomla's tables ignore case), plans one deletion of its `webauthn` records and, when the account has no other record but its emergency codes, a second one of those; apply deletes them in the restored database and writes a note to the journal (account, how many). It works on any host: the field does not depend on the host change (decision 2).

- An unknown user name or an account without passkeys is a warning of the plan; nothing is deleted and the run goes on.
- The notice says how the account logs in afterwards: with the password and its other factors, or with the password alone (and, in a group that must use a second factor, Joomla asks to set one up after the login).
- `ReportPasskeys` leaves out the account that `RemovePasskeys` handles, so the report does not warn about passkeys that are about to go.
- Other factors count as Joomla counts them in `MfaTable`: any record that is not a passkey or the emergency codes, switched on or not. A factor whose plugin is switched off therefore keeps the emergency codes, although the report (which counts only what is switched on) calls the account one with "only emergency codes"; both follow Joomla.

Tests: `tests/Unit/Joomla/RemovePasskeysTest.php` (5 tests: nothing asked without a name, the passkeys go and the other factors stay, the emergency codes go when nothing else is left, unknown name and an account without passkeys, the report leaves the account out), `JoomlaRestoreTest`, `JoomlaTypeTest` and `JoomlaMigrationTest` (field, option, setting); `JoomlaPasskeyReportTest` deletes in a real database (only that account, a name in other case, a second run changes nothing), green on MariaDB 10.11, MySQL 8.4 and MariaDB 11.8. `JoomlaSite::context()` of the tests takes `options`.

### Work package 3: the wizard (2026-12-08)

As built: the field *Remove the passkeys of* is on the page of the settings with the other fields of the type since work package 2 (the wizard draws what `JoomlaRestore::fields()` gives). New is the box **Before you log in** on the last page, above "Please read". So that the wizard, which is core, learns nothing about Joomla, a notice says by its target that it is about logging in to the restored site: `Notice::LOGIN` (`'login'`). The steps `ReportPasskeys` and `RemovePasskeys` give that target to all their notices (before: `passkeys` and `mfaReset`); `Wizard::loginNotices()` collects these notices of every level from the report of the adaptation (each once), `Wizard::loginBox()` draws them (warnings in the colour of `fail`), and `adaptationWarnings()` leaves them out of the list of warnings. The command line prints them as before, with the other notices of the step.

- The warning of the report now says what to do when the restore is already over: log in with the password and another factor, or restore again with the user name in *Remove the passkeys of* (`--mfa-reset`). A restore cannot be asked again after it ran; the field is meant to be filled before, which the help of the field says.

Tests: `tests/Unit/Web/WizardAdaptationWarningsTest.php` (two more: the login notices go into their own box and not into the warnings, the box escapes and marks the warnings), `PasskeyReportTest` (the new wording). The box on a real done page is part of the Docker proof of work package 4.

### Work package 4: the Docker proof (2026-12-08)

As built: `tests/stack/seed-joomla-passkeys.sh` (idempotent, marker `.threadsafe-passkeys-seeded`) runs `seed-joomla-passkeys-inside.php` inside the container of the seeded Joomla 6 and gives it two Super Users with a throw-away password: **pk-totp** (a passkey and TOTP with a known key) and **pk-codes** (a passkey and only the emergency codes that come with it), and one passkey of the passwordless login. `tests/Integration/JoomlaPasskeyStackTest.php` (group `joomla-passkeys`, phase 6b of `run.sh`, after phase 6 because it wipes the target too) backs the site up and restores it twice:

- **by the command** with `--mfa-reset=pk-totp`: the output reports one account (pk-codes, only emergency codes; the named account is left out), the removal and the passkey of the passwordless login; in the copy only the passkey of pk-totp is gone; pk-totp is asked for its second factor after the password, and with a TOTP code made by `oathtool` it is logged in; pk-codes is asked for its second factor too and is not logged in;
- **through the wizard** with *Remove the passkeys of* = pk-codes: the done page has the box *Before you log in* with the report (pk-totp: also TOTP and emergency codes), the removal and the passwordless line, and the warning stands nowhere else on the page; in the copy pk-codes has no record left (no other factor, so its emergency codes went too) and logs in with its password alone.

What the proof found (none changes the code):

1. **A passkey belongs to the host name, not to the port.** The stack serves the source and the target on `localhost` with two ports, so a restore from one to the other is no change of host and, rightly, reports nothing (3.1). The proof restores onto the name `copy.example` (the target's Apache answers any name, and Joomla with an empty `live_site` too).
2. **A passkey record without a credential source is skipped by Joomla**, as one with no options: the account is not asked for it. The seed saves the passkeys the way the WebAuthn plugin does after a registration, through its `CredentialRepository` with a `PublicKeyCredentialSource` whose key is random bytes (it never signs anything); then the account is asked for it, and the captive page is drawn. The records are saved with the administrator application of Joomla made (not executed) and the table taken from the MVC factory of `com_users` (a `new MfaTable()` has no user factory).
3. Until the second factor is given, Joomla answers every request of the administrator with a redirect (307) to its captive page; the test reads the form of the TOTP record there (`record_id`) and posts the code.

Tests: the groups `joomla-passkeys` and `joomla` together (11 tests, with the passkey accounts in the seeded Joomla 6, so the restores of phase 6 carry them too) green on MariaDB 10.11, MySQL 8.4 and MariaDB 11.8; `composer check` green. `seed-joomla-passkeys-inside.php` needs Joomla's classes and is left out of PHPStan (`phpstan.neon.dist`), as the oracle of the PrestaShop container is.

### Work package 5: the documentation (2026-12-08)

As built: [JOOMLA.md](JOOMLA.md) has a section 5.1 *Passkeys after a move* (why a passkey dies on another host name, what the report says and where, the two ways in, what happens to the other accounts and to the passwordless login), the option and field in the table of section 5, the two steps in the list of what is adapted, a limit in section 8, three messages in section 9 and phase 6b in section 10. [MIGRATE.md](MIGRATE.md) section 13 names the steps and `--mfa-reset`; [RESTORE.md](RESTORE.md) section 3 names the field and the box *Before you log in*; `CHANGELOG.md` has the entry under *Unreleased*, next to the Joomla component of phase 17 (the two go out together as 1.4.0, decision 5 as changed on 2026-12-12).

- The plan said that a restore on the same host "changes and reports nothing about passkeys". It reports nothing; a name given in *Remove the passkeys of* is still honoured there, which the documentation says.

### Work package 6: the owner's field test (2026-12-12)

On a real Joomla site, restored under another host name (together with the field test of phase 17, [PHASE17.md](PHASE17.md) section 8). The owner reported the tests green. One finding of that restore is not about passkeys and is fixed: the addresses of update sites on the old host were rewritten ([JOOMLA.md](JOOMLA.md) section 4).
