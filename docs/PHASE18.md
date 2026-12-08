# Phase 18 - Passkeys as a second factor after a Joomla restore

Status: **planned (2026-12-08, asked for by the owner); nothing is built, no spike has run.** The decisions of section 7.2 were gone through with the owner on 2026-12-08 and follow the recommendations.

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

Whether the emergency codes of the account stay when no other factor is left, and what Joomla does then (asks to set up a factor again if the group is forced to use one, `forceMFAUserGroups`), is a question for the spike (section 6).

### 3.4 Security

The restore runs with access to the files and the database of the copy, so removing a factor there grants nothing that the person did not have; it is a convenience, logged in the report (which account, how many passkeys). It never touches the source site. Nothing secret is read or written: the user name is no secret, and the records are deleted, not read.

## 4. Work packages

| # | Package | Result |
|---|---|---|
| 0 | Spikes (section 6) | findings in section 8; the plan corrected |
| 1 | The step that reads `#__user_mfa` after the import and makes the finding (3.2); the host comparison (3.1) | unit tests with a scratch database; integration test against the stack's Joomla with records made by the spike's way |
| 2 | The field `mfaReset` and the step that removes the passkeys of one account (3.3); the option of the commands | tests: removed only in the copy, only `webauthn`, only that account; unknown name a warning |
| 3 | The wizard: the box on the last page, the field before the start | the wizard tests |
| 4 | The Docker proof: a Joomla 6 with accounts that have passkey records (one also TOTP, one only emergency codes), restored onto another host by the command and by the wizard, the report checked, one account reset and logged in with its password and TOTP; all three database servers | a group of `run.sh` |
| 5 | Documentation: `JOOMLA.md` (restore, limits, when something goes wrong), `RESTORE.md`, `CHANGELOG.md`, `AGENTS.md` | the user guide |
| 6 | The owner's field test: a restore of the real site onto another host | report in section 8 |

## 5. Infrastructure for local development and tests (Docker)

The stack's Joomla 6 (`joomla6`, or a site of its own as in phase 17) gets accounts with multi-factor records. A real passkey cannot be registered without a browser and an authenticator; the records are made by the spike's way (section 6, question 2).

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
5. **Release:** **decided (a):** with the next minor after 1.4.0, `1.5.0` (recommended); (b) together with 1.4.0, which waits for the field test of phase 17.

## 8. Findings

None yet.
