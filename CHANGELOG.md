# Changelog

All notable changes of ThreadSafe. The format follows [Keep a Changelog](https://keepachangelog.com/); the versions are
[semantic](https://semver.org/). A tag `vX.Y.Z` makes a release only if this file has a section `## [X.Y.Z]` with notes: they are the text
of the GitHub release (see "Making a release" in [AGENTS.md](AGENTS.md)).

## [Unreleased]

## [1.17.0] - 2027-01-02

**The Joomla connector in the list of updates** has a name and a description. **Connectors:** unchanged apart from their version. Proven by the unit tests and by the whole Docker stack on MariaDB 10.11; not run: the Docker stack on MySQL 8.4 and MariaDB 11.8.

### Changed

- `extendant.json` names and describes the Joomla connector, so that the list of updates of Joomla can show both instead of a language key and "No description available".

## [1.16.0] - 2026-12-31

**Leaving out unreadable directories** from the page of a backup, and a tidier web interface. **Connectors:** unchanged apart from their version. Proven by the unit tests and by the whole Docker stack on MariaDB 10.11; not run: the Docker stack on MySQL 8.4 and MariaDB 11.8.

### Added

- A directory that a backup could not read can be left out of later backups from the page: the result of a backup and the details of a backup list these directories to tick (or all at once), and *Leave out the ticked* adds them to the filters.

### Changed

- The page of a running backup or check shows one line of what it does; before, a second line repeated it in nearly the same words.
- An inactive site is grey on the dashboard, on its page and in the schedule table; before, its card kept the colour of the last state.
- The table of the API clients keeps name, fingerprint and date whole; only the profiles wrap, and the button says just *Remove*.
- Passkeys: a field and its button share a line. The buttons below the list of the retention rules keep their distance.

## [1.15.0] - 2026-12-29

**Inactive sites**: a site that needs no backups for a while, such as a project in development, can be switched off instead of removed, and switched on again later. **Connectors:** unchanged apart from their version. Proven by the unit tests and by the whole Docker stack on MariaDB 10.11; not run: the Docker stack on MySQL 8.4 and MariaDB 11.8.

### Added

- A site can be made inactive (*Settings* of the profile, or `profile edit --inactive`): no scheduled or requested backups, nothing removed by retention, and no warnings, until it is made active again. Its profile and backups stay.

## [1.14.0] - 2026-12-28

**A statistics page**: the web interface shows the backups of every site and how the space they take is spread over the sites.

### Added

- A page *Statistics* in the web interface: the backups of every site beside the numbers its retention keeps (those on request, pinned and faulty ones in columns of their own), and its share of the space that all backups take, with what unfinished and incomplete backups use named on its own.

## [1.13.0] - 2026-12-28

**Fixes for restore, backup and schedule**: a restore no longer touches tables that are not its own, survives a lost run state without importing twice, and handles triggers, system versioned tables and `JSON` columns correctly; the web interface has fixes too, one of them for ending a session, so update soon. Restore with the `threadsafe-restore.php` of this release. **Connectors:** they carry the backup engine, so update them (triggers, directories with very many files). Proven by the unit tests and by the whole Docker stack on MariaDB 10.11, MySQL 8.4 and MariaDB 11.8, except the change to ending a session, which ran on MariaDB 10.11 only.

### Added

- Profile setting `prefixTablesOnly` (`--prefix-tables-only`, a box in the profile form): a backup then holds only the tables, views and triggers with the table prefix. The default stays: every table of the database. The connection test and the manifest name the tables without the prefix.

### Fixed

- A restore with another table prefix into the database of the live site rewrote the old domain in the live site's tables too. The adaptation now rewrites only the tables that the restore imported; `migrate` rewrites only the tables of the site's prefix and reports other tables that mention the old domain.
- A backup of a site with tens of thousands of files in one directory spent minutes listing them.
- A request of the API stayed "running" for good when the process that started its backup was ended at the wrong moment.
- A worker started by a question of the API could be taken for a call of cron, so the System page showed a crontab that was not there.
- Ending a session is now final also while another request of it is still running.
- A MariaDB trigger that was created with the database before its name or its table (`CREATE TRIGGER shop.name ...`) kept that name in the backup: a restore into another database on the same server failed with a message, or made the trigger in the source database. The name is now left out, also when an existing backup is restored in ThreadSafe. The body of a trigger is restored as written.
- The API guide did not name the error codes `faulty` and `client-removed` of a failed request.
- A backup with a trigger whose body ends in a comment (`-- ...`, `# ...`) could not be restored on MariaDB. This is corrected for backups made from now on; make a new backup of such a site.
- Replacing the domain set columns with `ON UPDATE CURRENT_TIMESTAMP` to the current time in every row it changed.
- The trigger could continue an interrupted backup while another backup was running. It now waits for the next call.
- On MySQL, `JSON` columns kept the old domain after a restore or a migration, without a word in the report.
- The adaptation of a restore or migration failed on a table with a generated text column that held the old domain.
- Anybody who knew the web address of the installation could block the cron address by asking it with a wrong secret again and again: the right secret then got "not found" too, and scheduled backups did not run. The right secret is now always answered.
- A backup of a site with an agent that was asked for (the button, `threadsafe backup`, the API) could be an earlier one, up to a day old, that was still on the site. It is now always made new; only scheduled backups still fetch what an earlier transfer left there.
- A MariaDB backup with triggers could not be restored on MySQL 8 (`NO_AUTO_CREATE_USER` in the `sql_mode` of the trigger). The restore now leaves out the modes that the server does not know, with a warning for any other than that one; existing backups restore too.
- A restore in steps (the wizard) could create a trigger with the wrong `sql_mode`, which changes what it does, without a message.
- MariaDB `SYSTEM VERSIONED` tables were not seen as tables: a restore in steps could start over without end when the first or the last table was one, and the old domain stayed in them without a message. An import whose tables keep disappearing now stops with a message.
- A restore whose progress could not be saved (a full disk, a process killed at the wrong moment) imported statements twice when it was continued: rows were doubled in tables without a key, and large values could be doubled in part, without a message. The file in progress now starts again from its beginning.
- A restore replaced tables of another application in the target database if the backup held tables of the same names. The preflight now refuses (exit code 2) and names them, also with `--drop-tables`.

## [1.12.0] - 2026-12-25

**WordPress connector: details and a checksum for its updates**: WordPress now shows what is new in the connector, and installs the update only if the download is the file that was published. **Connectors:** the WordPress plugin changed; the Joomla component and the PrestaShop module are unchanged apart from their version. Proven by the unit tests and by the whole Docker stack on MariaDB 10.11; not run: the Docker stack on MySQL 8.4 and MariaDB 11.8, and an update offered by the website itself.

### Added

- WordPress connector: *View details* shows the new version, and an update is installed only if the download fits the checksum that the update address names. An installation by hand is not affected.

## [1.11.0] - 2026-12-25

**Signed releases, and a hint that a newer version exists**: from this version on, the update in the web interface installs only a package that the maintainer has signed, and it can fetch that package itself. Updating from 1.10.0 to this version still works as before, with the SHA-256. **Connectors:** unchanged, no update needed. Proven by the unit tests and by the whole Docker stack on MariaDB 10.11; not run: the Docker stack on MySQL 8.4 and MariaDB 11.8, and fetching a signed release from GitHub, which this is the first one of.

### Added

- An installation says on the overview and on *System > Update* when a newer release exists. It asks GitHub once a day from the schedule trigger (setting `update.check`, on by default), or when you press *Check for a newer version*.
- *System > Update* can download that release and its signature itself; it is used only if the signature fits, and switching to it stays a step of its own.

### Changed

- The update in the web interface installs only a signed package: upload `threadsafe-X.Y.Z.zip.sig` with it, or put it beside the package in `data/updates/`. The command `threadsafe update` takes the SHA-256 as before.

## [1.10.0] - 2026-12-25

**Update notices for the connectors**: WordPress and Joomla can now tell you when there is a new ThreadSafe connector. **Connectors:** the WordPress plugin and the Joomla component have to be updated by hand once, so that they know where to ask; the PrestaShop module is unchanged. Proven by the unit tests and by the whole Docker stack on MariaDB 10.11; not run: the Docker stack on MySQL 8.4 and MariaDB 11.8, and an update offered by the website, which does not serve the update files yet.

### Added

- **The connectors report new versions.** The WordPress plugin and the Joomla component name an update address on `www.the-loom.de`, which their CMS asks by itself; a connector that is installed today has to be replaced by hand once. The address answers once the website offers the packages. The PrestaShop module is unchanged.
- A release carries `extendant.json`, the list of its connector packages for that website.

## [1.9.1] - 2026-12-24

**A simpler login**: the page before the login asks for your password and nothing else. **Connectors:** unchanged, no update needed. Proven by the unit tests and by the whole Docker stack on MariaDB 10.11; not run: the Docker stack on MySQL 8.4 and MariaDB 11.8.

### Changed

- The pages before the login (login, setup) have no footer; it stood alone at the left edge.
- The login asks for the password only. There is one administrator, and the field *User* never did anything else than name it `admin`. A wrong password now says "The password is wrong.".
- The login is two boxes: the password, and below it the button of the passkey.

## [1.9.0] - 2026-12-21

**Safer and easier to start**: the tools make their own key file, an update and a roll-back ask for your password again, and the connectors say where to go next. **Connectors:** the WordPress plugin needs an update (its page is now under *Settings > ThreadSafe*, and it shows the new notice); the Joomla component only gains a button under the message of the installer, so it needs no update; the PrestaShop module is unchanged. Proven by the unit tests and by the whole Docker stack on MariaDB 10.11; not run: the Docker stack on MySQL 8.4 and MariaDB 11.8, and the owner's field test of the new pages.

### Changed

- **An update and a roll-back ask for your password** on the System page, and for a code of the second factor where it is on. The command line is as before.
- **A connector says where to go next.** After the activation the WordPress plugin shows a notice with a link to its page (and has a *Settings* link in the list of plugins); after the installation the Joomla component shows a button to its page under the message of the installer.
- **The page of the WordPress plugin is under *Settings > ThreadSafe*,** no longer under *Tools*. The plugin has to be updated for this; a bookmark of the old address has to be set again.
- **The tools make their own key file.** `threadsafe-install.php`, `threadsafe-restore.php` and `threadsafe-backup.php` no longer ask you to create a key file: on the first visit they write one with a random key, and you read it by FTP or with the file manager of the host. The setup of the web interface does the same with `setup-key.php`. A key file of your own is used as before.

## [1.8.0] - 2026-12-20

**The web interface is easier to read**: *Security* has moved into the *System* page, and the parts of the longer pages are set apart in boxes. Nothing else changes; the connectors need no update. Proven by the unit tests and by the whole Docker stack on MariaDB 10.11; not run: the Docker stack on MySQL 8.4 and MariaDB 11.8.

### Changed

- **Security is a section of the System page**, no longer an entry of the menu (the address `/security` stays). The parts of each section of the System page are set apart in boxes, and the settings are in four groups. The same boxes set apart the settings of a profile and the steps of the restore help.

## [1.7.0] - 2026-12-19

**The profiles of an API client can be changed**, without pairing it again. Nothing else changes; the connectors need no update. Proven by the unit tests and by the whole Docker stack on MariaDB 10.11; not run: the Docker stack on MySQL 8.4 and MariaDB 11.8.

### Added

- **The profiles of an API client can be changed** (*System > API*, *Change profiles*; `threadsafe api client set`). The pairing stays; see [docs/API.md](docs/API.md) section 1.

## [1.6.2] - 2026-12-16

A security release. Updating is recommended. **A site with an agent needs the new agent for two of the fixes:** upload the 1.6.2 ZIP of the connector (WordPress, PrestaShop or Joomla) over the installed one, or replace `threadsafe-backup.php` where the tool is used by itself; the pairing, the settings and the archives stay. **Passkeys on a port other than 443:** passkeys that exist are used at the usual https port; if the interface is opened at another one, set `web.passkeyOrigin` to that address before you log in with a passkey again, or add the passkey again there ([docs/WEB.md](docs/WEB.md), "Passkeys").

### Security

- A new password ends the sessions that were made under the old one.
- The login with a passkey is stricter about the address it is used at, and asking for one stores nothing on the server.
- Entries of the audit log that can come in any number are limited per hour, and calls of the API that change nothing are not written.
- The jobs of the API that are answered with an existing backup take a limited place.
- The number of backups made on request stays limited while other retention rules wait for their go-ahead.
- The agent removes backups from its host only when the confirmed backup is whole there.
- A pairing form of the agent that is refused changes none of its settings.
- The part names in the sidecar file of a backup are checked before they are used.

## [1.6.1] - 2026-12-16

**Security fixes. Please update**: the ThreadSafe installation, and the connector on every Joomla site and every PrestaShop shop that has one (upload the new ZIP over the installed one; the pairing, the settings and the archives stay). The WordPress plugin has no change of its own. Proven by the unit tests and by the Docker stack on MariaDB 10.11 (phases 1 to 4h, with the web interface, the agent, the API, the three connectors and the passkeys); not run: phases 5 to 9, the Docker stack on MySQL 8.4 and MariaDB 11.8.

### Security

- Hardening of the backups of sites with an agent.
- Hardening of the login when a second factor is required (`web.requireTwoFactor`); see [docs/WEB.md](docs/WEB.md) "Passkeys".
- Hardening of the access to the pages of the Joomla component and of the PrestaShop module; see [docs/CONNECTOR.md](docs/CONNECTOR.md) section 2.

## [1.6.0] - 2026-12-15

**The dashboard is the list of sites** (a change of the web interface only): the page *Profiles* is gone and the content is wider. Nothing changes for the backups, the schedules, the API or the agents. Proven by the unit tests, by the web phases of the Docker stack on MariaDB 10.11 (4b, 4h, 4k) and by a look in the browser, in both colour schemes; not run: the Docker stack on MySQL 8.4 and MariaDB 11.8, the contrast audit of the new card.

### Changed

- **The page *Profiles* is gone; the dashboard is the list.** It did nothing the dashboard did not, except for the way to *New site with an agent*, the paths, the retention and the encryption of each profile, and the naming of a damaged profile file. The two ways to a new site (**New profile**, **New site with an agent**) are buttons at the top of the dashboard, in sight however many sites there are; the empty tile after the last card is gone (it is shown only while there are no sites). Every card has three lines with an icon each: the last backup, the next one (*not scheduled*, *paused*) and the schedule in words. A damaged profile file has a card of its own. `/profiles` leads to the dashboard. The paths, the retention and the encryption of a profile are on the page of the profile.
- **The content is wider:** 80 rem instead of 64, like ThreadCare, with more room at the sides on a wide screen; a narrow screen keeps its margin.

## [1.5.0] - 2026-12-14

**A backup on request** (phase 19): a small API for another program, such as one that updates sites and wants a backup first. It builds on 1.4.0. Nothing changes for an installation that makes no client. Proven in Docker on three database servers, with a local and a remote profile. Not tried: with a real client application, on a real host; the new section of the System page was looked at in the dark scheme only.

### Added

- **A backup on request** (phase 19): another program, for example one that updates sites, can ask for a backup of a site and wait for it. It gets a *client* (**System > API** or `threadsafe api client add`) for the profiles you choose, and can request, follow, hold and release backups; it cannot download, delete, restore or change anything. Without a client the addresses do not exist. See [docs/API.md](docs/API.md).
- **Requested backups have their own retention:** they do not count towards `keep`, and at most 3 of them stay (`profile edit --keep-requested=N`), also for a profile without retention rules.

## [1.4.0] - 2026-12-12

**The Joomla component of the connector** (phase 17) and **passkeys after a Joomla restore** (phase 18), with a new logo. It builds on 1.3.0. Field test on one real Joomla 6 site on PHP 8.4: the agent paired (behind HTProtect), a backup checked in full with the secret key, a restore under another host name; the findings are fixed. Not tried: Joomla 5 on PHP 8.4, a web server that ignores `.htaccess`, a site of someone else's.

### Added

- **Passkeys after a Joomla restore onto another host** (phase 18): a passkey belongs to the host name it was registered on and cannot work on another one, so an account whose second factor is a passkey could not log in to the copy. The restore now names those accounts and what else each has to log in with (the wizard in a box *Before you log in* on its last page), and removes the passkeys of one account in the copy on request: the field *Remove the passkeys of* of the wizard, `--mfa-reset=USER` of `threadsafe restore` and `migrate joomla`. Its other factors stay. A restore on the same host reports nothing. Proven in Docker on three database servers. See [docs/JOOMLA.md](docs/JOOMLA.md) section 5.1.
- **The page of the Joomla component names the security extension behind a 403 on its door.** The page asks the web server for the door from the browser; on a 403 it now looks for HTProtect and Admin Tools (their rows in the extensions and their name in the `.htaccess` of the site, read only) and says which one it found and, step by step, which file to release where, instead of a general sentence (`Web\DoorHint`). The page follows the dark mode of the Joomla administration.
- **The connector guide says what to do about a 403 on `agent.php`** (a security extension such as HTProtect or Admin Tools forbids a PHP file it does not know): which file to release and where; found on the first Joomla site paired with the component. See [docs/CONNECTOR.md](docs/CONNECTOR.md) section 2.
- **A page for a key pair of a site with an agent** (`/keys`, linked from the form *New site with an agent*): a site with an agent has its public keys set on the site, and there was no way in the browser to make the pair. The page shows the key file once, with **Save as a file** (to your computer), **Copy** and **Print**, and the public key to enter on the site; the server keeps nothing of the secret half. See [docs/ENCRYPTION.md](docs/ENCRYPTION.md).
- **The ZIP of the WordPress plugin is called `threadsafe-connector-wordpress-X.Y.Z.zip`** (it was `threadsafe-connector-X.Y.Z.zip`), so that the three connectors (`-wordpress-`, `-prestashop-`, `-joomla-`) can be told apart in a release. Only the name of the file changes: the plugin directory in `wp-content/plugins/` stays `threadsafe-connector`, so an installed plugin is updated as before.
- **A Joomla component for the connector** (phase 17): `threadsafe-connector-joomla-X.Y.Z.zip` installs in the extension manager of Joomla 5.4 and 6 (PHP 8.4 or newer; an older PHP is refused at the install), pairs the agent on its page *Components > ThreadSafe Connector* and keeps the workspace in `tmp/`. The component closes the tool next to its door with a `.htaccess`. Proven in Docker on three database servers and tried on one real site. See [docs/CONNECTOR.md](docs/CONNECTOR.md).

### Fixed

- **A Joomla restore onto another host keeps the addresses of the update sites.** An extension whose update server is on the host of the old address (your own extensions, say) had that address rewritten to the new one. The column `location` of `update_sites` is now left alone.
- **A key file given as `--passphrase-file` is refused with the option that was meant** (`--identity-file`), instead of "does not open this file" (and, for a new backup, instead of using the text of the key file as its passphrase).

### Changed

- **A new logo:** a needle and its thread that runs round as a ring, in place of the safe with the restore arrow; in the web interface, the installer, the restore and backup tools and as favicon.

## [1.3.0] - 2026-11-24

**The PrestaShop module of the connector** (phase 15). It builds on 1.2.0. Nothing changes for an installation that does not use the module. Field test on one real PrestaShop 9.0.2 shop on a host without SSH: pairing, two backups, `verify` with the key, the module switched off and on, and a restore with `threadsafe-restore.php`; the findings are fixed below. Not tried: PHP older than 8.4 at the door, a host without `.htaccess`, a shop of someone else's.

### Added

- **A PrestaShop module for the connector** (phase 15): `threadsafe-connector-prestashop-X.Y.Z.zip` installs in the module manager of PrestaShop 9.0 to 9.2, pairs the agent on its *Configure* page and keeps the workspace in `var/`. Same agent, same central side as the WordPress plugin; guide: [docs/CONNECTOR.md](docs/CONNECTOR.md). Proven in Docker on all three database servers with PrestaShop 9.0.2, and on MariaDB 10.11 with 9.1 and 9.2.1; tried on a real shop.

### Fixed

- **The page of the connector on a restored site says why it has no agent.** The tool leaves itself out of every backup, so a shop or site that was restored from a backup misses `threadsafe-backup.php` in the module or plugin directory, and the page said only "install it again". The message now says that a restored copy has no agent and that it needs the module or plugin installed again and paired anew.
- **`threadsafe profile add` detects the website type** when `--type` is left out or is `--type=auto` (it was a required option, and the web form always took *Other website*). The command says which type it took; `--type=NAME` still names it. `profile edit --type=auto` is refused.

- **A new profile in the web interface detects the website type from the directory.** The form started on the first type of the list, *Other website*, and so a Joomla, WordPress or PrestaShop site was always stored as a generic one (`threadsafe-backup.php` did detect it). The type now starts on *Detect from the site*, which takes the first specific type that recognises the directory, else *Other website*; *Look at the site* shows the result in the form, and saving uses it. A type that was chosen by hand is kept.

- **A Windows path that Git Bash has stripped of its backslashes is refused** (on Windows). `C:\sicher\key.txt` typed in Git Bash arrives as `C:sicherkey.txt`, which PHP reads as a path relative to the current directory of drive C, so a command used another file than the one meant. The command line now stops with a hint (quotes or forward slashes) for an argument or for the value of an option that takes a file, a directory or a path. A UNC path or a path without a drive cannot be told from a name and is not caught.

- **A restored PrestaShop shop has the links of its back office again.** PrestaShop links `<admin>/bundles/apiplatform` and `fosjsrouting` to files in `vendor/`; a backup does not keep symbolic links, so a restored shop had the two directories empty (the backup said "Skipped the symbolic link"). The new step `restore-bundle-links` of the PrestaShop type makes them again, relative, or copies the files where the host does not allow links. The list is a data file, `plugins/prestashop9/resources/bundle-links.json`.

- **The button that copies the pairing string did nothing** on the page of the WordPress plugin (and of the PrestaShop module): the page did not bring the script of the button. It does now; the wizard of the tool was not affected.

## [1.2.0] - 2026-11-22

**Passkeys for the web interface** (phase 14). It builds on 1.1.0. Nothing changes for an installation that does not register a passkey: the login with a password (and the second factor, if it is on) stays. Field test: a passkey of Windows Hello on a live system over https, made and used for the login, without findings. Proven in Docker with a real Chrome and a virtual authenticator, on all three database servers; **not tried by hand:** a phone, a security key, a synced passkey of a password manager, the second factor with a passkey, removing a key, `web.requireTwoFactor`. Bug reports will fill these in.

### Added

- **Passkeys for the web interface.** A passkey logs in with a fingerprint, a face or the screen lock of a device (a phone, Windows Hello, a Mac, a security key, a password manager) instead of a password and a code, and it cannot be handed to a fake page. It is a login of its own that counts as two factors; the password login stays, with the second factor if that is on, as the way back when a device is lost. *Security → Passkeys* adds (up to ten), renames and removes them and shows which are synced; the login page has the button **Log in with a passkey**, and the page of the code offers a passkey in place of the code. Keys of the kinds ES256, EdDSA and RS256 are checked in plain PHP (`openssl`, `sodium`), with no library. Passkeys need https (or `localhost`) and a host name, are bound to the host name of the first one, and for an installation behind a proxy that ends https the setting `web.passkeyOrigin` gives the address. `web.requireTwoFactor` counts a passkey login (a password alone does not count). `php bin/threadsafe admin passkey [list | remove NAME | remove-all]` is the way back, the System page has a row for them, and the file `data/passkeys.json` holds public keys only. A failed answer waits for nothing and counts nowhere, so that nobody can shut the door for the owner; it is in the audit log. See `docs/WEB.md` "Passkeys" and `docs/PHASE14.md`.
## [1.1.0] - 2026-11-22

The **connector** (phase 13): a site that cannot run ThreadSafe itself (no second website, no cron) is backed up by `threadsafe-backup.php` working as an **agent**, and a ThreadSafe elsewhere plans, pulls, checks and keeps the backups. For WordPress a **plugin** installs and pairs the agent. Everything that the two candidates 1.1.0-rc.1 and 1.1.0-rc.2 brought is below; the user guide is [docs/CONNECTOR.md](docs/CONNECTOR.md). **Nothing changes for an installation that does not use it:** the agent is off in every tool that has not been paired, and a stranger who asks it gets the same answer as for a file that is not there. An installation of 1.0.0 can be updated from the System page (or with `threadsafe update`); the format of the files in `data/` has not changed.

Field test: a week of seven nights by schedule with the plugin on a real WordPress host (backups of about 1.9 GB in four encrypted parts, all of them opened and checked with the secret key), and a restore on a new domain.

### Added

- **The user guide of the connector**, [docs/CONNECTOR.md](docs/CONNECTOR.md): the plugin, the file, the central side, security, update and limits.
- **A button copies the pairing string** in the wizard of `threadsafe-backup.php` and on the page of the WordPress plugin. The button of the key pair works on a host without https too: it selects the text and copies it by hand where the clipboard API is not allowed, and says "Copied".

### Changed

- **A backup no longer carries the warning "The storage directory is inside the site".** It was there in every backup of the WordPress plugin (and of any profile whose storage lies in the site) and gave each one the status `ok-with-warnings`, although the storage is left out of the archive on purpose. The warning stays in the test of the profile (`profile test`, the profile page), where it can be acted on. The restore no longer shows it for older backups that carry it.

## [1.1.0-rc.2] - 2026-11-17

The second release candidate of 1.1.0: the **WordPress plugin** of the connector (phase 13, milestone 5) and the fixes of the review of rc.1. It is a pre-release for the field test with the plugin on a real host. The week of rc.1 with the tool set up by hand ran seven nights out of seven without a problem.

### Added

- **The WordPress plugin `threadsafe-connector`** (`threadsafe-connector-X.Y.Z.zip` in the release). Upload it in the admin area and activate it: the page under *Tools > ThreadSafe* takes your public key, what to leave out and the size of a part, pairs the site with a central ThreadSafe (the pairing string is shown once) and switches the agent on and off. The plugin carries no logic of its own: it holds `threadsafe-backup.php`, and a plugin update keeps the pairing and the backups, because they live in `wp-content/uploads/threadsafe-<random>/`, outside the plugin directory. Deactivating the plugin closes the agent; deleting it removes the pairing and leaves the backups unless the box says otherwise. It needs PHP 8.4 and says so instead of failing on an older PHP.
- **The page of the plugin points out the archives of other backup plugins** (UpdraftPlus, All-in-One WP Migration, BackWPup, BackUpWordPress and others) that lie on the site, and leaves them out with one click. They are backups already and can be many gigabytes; nothing is left out unasked.

### Changed

- **The page of the WordPress plugin folds.** State, What to back up and The agent are sections that open and close; the one that is next (or that a form was just posted in) is open, the ones that are done are closed and say in one line what they hold ("1 public key, 2 patterns left out", "Paired with the profile site, the agent is on"). The four steps are shown only until the agent is paired and on.

### Fixed

- **`profile test` said "a backup is running there now"** for the latest run of a site with an agent, whatever its status. It says so only while the run is going on.

- **A site that was taken over could fill the disk and the memory of the central ThreadSafe.** A part of a backup was written for as long as the site sent, whatever size it had listed, and an answer of the agent was collected in memory without an end. A transfer is now cut at the size that was listed, an answer at 4 MB, and a sidecar file above 4 MB is not fetched.
- **Anybody who knew the address of an agent could stop the backups of the site.** Requests without a good signature were counted for all senders together, and while the count made the next attempt wait, the signed request of the central ThreadSafe was turned away too, which ended its run. The signature of every request is checked now (a secret of 256 random bits needs no protection against guessing); wrong ones are still logged in `agent.log`, and only the log is slowed down, so that a flood cannot fill the disk. The list of addresses that may ask closes the agent to everybody else and is still the advice.
- **The agent accepted a request whose nonce it could not write down** (a full disk), so that the request could have been sent a second time within the time window. It is refused now.

## [1.1.0-rc.1] - 2026-11-10

The first release candidate of 1.1.0: the **connector**, first cut (phase 13). A site that cannot run ThreadSafe itself (no second website, no cron) is backed up by `threadsafe-backup.php` working as an **agent**, and a ThreadSafe elsewhere plans, pulls and keeps the backups. It is a pre-release for a field test of a week by schedule; the WordPress plugin that installs and pairs the agent is not part of it yet, and the user documentation follows with 1.1.0 (the plan and what is built: [docs/PHASE13.md](docs/PHASE13.md) section 9). **Nothing changes for an installation that does not use it:** the agent is off in every tool that has not been paired, and a stranger who asks it gets the same answer as for a file that is not there. An installation of 1.0.0 can be updated to this version from the System page (or with `threadsafe update`); the format of the files in `data/` has not changed.

### Added

- **The agent in `threadsafe-backup.php`.** A signed API (status, start, tick, list, part, done, abort): every request carries a time, a nonce and a signature over method, path, body and time, made with a secret that only the pairing holds; the time window is 120 s and a nonce is accepted once. It makes **encrypted backups only** (the host never holds the secret key), keeps the newest backups after one is safe elsewhere (`keepOnHost`), and never removes one that has not been fetched. Set it up on the new page *The agent* of the wizard (pair, switch on and off, who may ask, plain http only on request) or in a shell with `php threadsafe-backup.php agent --setup ...`. The workspace (settings, run records, archives) can lie outside the directory of the tool, so that a replaced tool keeps the pairing and the archives (`THREADSAFE_WORKSPACE`, `--workspace`).
- **A site with an agent as a profile** on the central ThreadSafe: `threadsafe profile add <id> --pairing-file=FILE --storage=DIR`, or the form *New remote profile* in the web interface. The backup, the schedule, the retention, the catalog, `verify` and the restore treat it like any other profile. The central side starts the backup on the site step by step, brings the parts over with resume (`Range`, checked by SHA-256) and tries again after a failure that may pass. `profile test` asks the agent and reports its version, the clock, the limits and the free space of the site.

### Known limits of this candidate

- The tool has no button to remove itself when it was used only as an agent: switch the agent off, forget the pairing, delete the files.
- `profile test` of a site with an agent says "a backup is running there now" for the last run on the site, whatever its state.
- A run that the central side gives up leaves the run on the site marked as running for up to 3 x 0.6 x `max_execution_time` seconds (7 minutes at 240 s); a new backup started within that time takes that run up instead of making another.
- `backup` and `restore` on the command line print nothing between their first and their last line.
- Not tried: a full disk on the site (the free space the agent reports is that of the volume, not of the quota), two requests at once, a restore of an agent's backup with the wizard.
- Tried in the field so far: one WordPress site on a host with PHP 8.4 as `cgi-fcgi` and a firewall plugin (backups of 10.5 GB and 1.8 GB, `verify` with the key, a restore on a new domain). A week by schedule is what this candidate is for.

### Fixed

- **A restore ended as failed because the server could not look up the new name.** The self-test asks the restored site over HTTP, by its new domain, from the server itself. When the DNS record is not there yet (or a container has no resolver), every request fails on the lookup of the name and nothing is known about the site; the restore stopped with "the adaptation failed", although files, database and adaptation were done and the site worked. When **every** request of the self-test fails on the lookup of the name (and no `--self-test-url` names another address), the self-test now ends with a warning that says so and what to do, and the restore is done. Any other reason for no answer (connection refused, timeout, certificate), a page that answers wrongly and one page that fails while another answers are failures as before. Found in the field on a WordPress site; the same change is in the self-tests of PrestaShop, Joomla and the generic type.
- **The message of a failed self-test said nothing about how to go on.** It tells now that "Try the failed step again" (on the command line the same command) asks the self-test once more. That way existed before (a failed run goes on from the state of its last good tick); a unit test proves it for the self-test.

## [1.0.0] - 2026-11-05

The first stable release. The program is the one of 0.10.0-beta.4 (no code changed); what changed is the status: the owner field-tested it on real sites and servers and closed the beta phase.

**What was tried in the field:** PrestaShop, Joomla and WordPress sites, backed up (by the app, and by `threadsafe-backup.php` with a key pair and with a passphrase), restored on another domain with the wizard `threadsafe-restore.php`, the installation and the update from the System page, the schedule, the encrypted backups, and the two-factor login (also a recovery code). The Docker proof runs on MariaDB 10.11, MySQL 8.4 and MariaDB 11.8.

**Known limits** (named, not hidden): a WordPress shop with WooCommerce or a caching plugin has not been tried on a real site (it is proven in Docker with the plugins of real shops); sites of other people have not been tried much, so please report what you find; restoring over an existing installation, remote storage, a WordPress multisite and a MySQL 8 backup onto MariaDB are not supported (see [docs/RESTORE.md](docs/RESTORE.md) section 9). An installation of 0.9.0-beta.1 or later can be updated to this version from the System page (or with `threadsafe update`); the format of the files in `data/` has not changed.

## [0.10.0-beta.4] - 2026-11-05

Three fixes of the restore from the field test: the done page of the wizard shows the warnings of the adaptation, the buttons to the restored site come back for an encrypted backup, and a sentence in the report of older backups of `threadsafe-backup.php` that said nothing about the restore is left out. An installation of 0.9.0-beta.1 or later can be updated to this version from the System page (or with `threadsafe update`); the format of the files in `data/` has not changed.

### Fixed

- **No buttons "Open the site" and "Administration login" after the restore of an encrypted backup.** The page "The tool is gone" reads the type and the new domain from the archive, but the secret key or passphrase of an encrypted backup is not in the session any more once the run has started (the run has it until the files are unpacked), so the archive could not be opened and the page said nothing. It reads the manifest that the run kept now. Found in the field (backups of `threadsafe-backup.php` are encrypted by default).
- **The done page of the restore wizard did not show the warnings of the adaptation.** It listed the warnings of the checks before the restore and of the extraction, and a table of the steps, but not what the steps themselves had to say: a value that kept the old domain because it would not fit its column (0.10.0-beta.3), structured values that could not be parsed, a table without a primary key. The command line printed them, the wizard did not. The page lists them now ("Please read", with the step and the table.column; at most 30). Found in the field.
- **The restore of a backup made with `threadsafe-backup.php` before 0.10.0-beta.3 still showed "The backup itself reported: Storage: The storage directory is inside the site ...".** The sentence is part of the report inside the archive, so 0.10.0-beta.3 (which does not write it into new backups) could not remove it from old ones. The restore (command and wizard) now leaves out exactly this sentence for backups of the backup tool (profile `site`); every other warning of a report is shown as before. Found in the field.

## [0.10.0-beta.3] - 2026-11-05

Three fixes from the field test: a restore that stopped on a value that no longer fitted its column, a warning that frightened without reason, and a button that did nothing visible. An installation of 0.9.0-beta.1 or later can be updated to this version from the System page (or with `threadsafe update`); the format of the files in `data/` has not changed.

### Fixed

- **The restore failed in the step "replace-content-domains" with "Data too long for column 'old_url'".** A new domain that is longer than the old one made a value in a nearly full `varchar` column (found: the redirects of a Joomla site) too long for the column, and the server refused the `UPDATE` (error 1406) and stopped the whole step, after the files and the database had been restored. The replacement now knows the length of every text column: a value that would not fit keeps the old domain, and the report (also the plan of a dry run) says how many values of which column; the run goes on. It is the replacement that all website types share (PrestaShop, Joomla, WordPress, generic). Found in the field.
- **A backup made with `threadsafe-backup.php` carried the warning "The storage directory is inside the site ... a web server could serve its files", which the restore showed as "The backup itself reported".** The tool puts its archive into `.threadsafe-backup/storage-<random>/` on purpose (closed by `.htaccess`, unguessable, and the run does not start if the probe can fetch it), so the warning was noise. It is not given for that directory any more; a storage that the person chose inside the site still gets it. Backups made before keep the sentence in their report; it is harmless. Found in the field.
- **"Give up this backup" in `threadsafe-backup.php` did nothing visible.** While a step was working (the tool is in a step almost all the time) the server refused to remove the run, and the page just reloaded and went on. The button now stops the page from starting new steps, says "Giving up ... waiting for the step that is working to end", asks the server again every 1.5 seconds until the step has ended (at most its time budget), and then removes the backup and shows the summary. If the step that was working turns out to be the last one, the page shows the finished backup instead of removing it. Found in the field.

## [0.10.0-beta.2] - 2026-11-05

Two small hardenings from the review of the update, the crypto and the controllers; no vulnerability was found. An installation of 0.9.0-beta.1 or later can be updated to this version from the System page (or with `threadsafe update`); the format of the files in `data/` has not changed.

### Fixed

- **A line break at the end of an id, a version or a route was accepted.** PHP's `$` matches before a final line break, so `"shop\n"` was a valid profile id and `/profiles/shop%0A` a route. The patterns of ids, run ids, versions, the random part of a backup name, the work directories of the backup tool, the cron secret and the router have the modifier `D` now. Nothing could be reached by it; found by the review of the update, the crypto and the controllers (see [docs/PHASE12.md](docs/PHASE12.md) section 8).
- **A failed update did not put back `two-factor.json`.** The copy of the state files that an update takes (and restores if the new version does not start) was made before the second factor existed. Today no migration touches that file, so nothing was lost; it is in the copy now.

## [0.10.0-beta.1] - 2026-11-04

The new tool **`threadsafe-backup.php`** (a backup of a site that has no ThreadSafe), the findings of a security review and a scan with OWASP ZAP, and the first fix from the field test of that tool. An installation made with 0.9.0-beta.1 or later can be updated to this version from the System page (or with `threadsafe update`); the format of the files in `data/` has not changed.

### Added

- **`threadsafe-backup.php`**, a new file of every release (beside the installer and the restore tool, and in `SHA256SUMS`): a backup of a site **that has no ThreadSafe**, as one file with a wizard. Upload it with a key file `threadsafe-backup-key.php` to the site, open it in the browser, and it detects the application (PrestaShop 9, Joomla, WordPress or any site with a database), makes the standard backup in steps that fit the limits of a web request, and offers a **download per part** that can be resumed. The archive is **encrypted by default** (a key pair made in the wizard, whose secret key is shown once and stored nowhere; a public key; or a passphrase), lies in a closed directory with a random name, and the run does not start if a test shows that the directory can be fetched through the web server. The tool backs up only its own directory or a parent, never itself, and deletes itself on request (the archive stays unless you say otherwise). In a shell: `php threadsafe-backup.php backup --recipient=age1...` (one process, one consistent snapshot of the database; encryption is a choice that must be made). Restore with `threadsafe-restore.php`. No schedule, no retention, no list of sites: it is for the one-off backup. Documentation: [docs/BACKUP.md](docs/BACKUP.md) section 11; plan and what was proven: [docs/PHASE12.md](docs/PHASE12.md). **Tried in Docker on all three database servers, and in the field with a real PrestaShop site (backup and restore worked after one fix, see "Fixed").**

### Changed

- **More security headers.** A scan with OWASP ZAP of the web interface (authenticated, 25 minutes of active scan, plus an unauthenticated baseline) found no vulnerability, but headers that were missing: `Permissions-Policy` (camera, microphone, geolocation, payment and USB off), `Cross-Origin-Opener-Policy: same-origin` and `Cross-Origin-Resource-Policy: same-origin` are now on every page of the web interface and of the three single-file tools, and the style sheet, the script, the fonts and the icon that Apache sends as files got `X-Content-Type-Options: nosniff` and the resource policy from `public/.htaccess` (they had none; the same files sent through `index.php?asset=` had `nosniff` already). Not added: `Cross-Origin-Embedder-Policy` (it protects nothing here and can break a page that loads something from another site), and the `Server` header of Apache (a setting of the host: `ServerTokens Prod`). See [docs/PHASE12.md](docs/PHASE12.md) section 8.
- **Single-file tools on a web server that ignores `.htaccess` (nginx, IIS).** The summary page of `threadsafe-restore.php` now asks the web server for a small file in its state directory (where the database is unpacked as plain SQL) and **does not start the restore while it can be fetched**; the summary of `threadsafe-backup.php` looks at the directory of the tool as well as at the directory of the archive, and the tool's data directory (profile, run records) has a name of 128 random bits (`.threadsafe-backup/data-<random>/`). Found by a code review; see [docs/PHASE12.md](docs/PHASE12.md) section 8.
- The stubs of `threadsafe-restore.php` and `threadsafe-install.php` are made by one class (`Build\ToolStub`); the generated stubs are byte for byte the same as before.
- `Download` and `ByteRange` (the resumable download) live in `src/Web` now, so that the web interface and the backup tool send a file in the same way; they are part of `threadsafe-restore.php` (a few KB).
- The radio buttons of the wizards (`Html::css()`) are drawn in the colours of the design, so that they are visible in the dark scheme.

### Fixed

- **A backup with `utf8mb4_uca1400_ai_ci` was refused on MariaDB 11.4.** The restore's check wanted MariaDB 11.5, the version that made this collation the default; the collations of the UCA 14.0.0 family exist from 11.4 on (looked up on 10.11.18, 11.3.2 and 11.4.13). The rule is one function now (`Preflight::collationObstacle`) with a unit test per server and collation; the refusal on 11.3 and older and on MySQL stays, and its hint names 11.4. Found in the field test of `threadsafe-backup.php`.
- **The database connection with PDO ran several statements sent in one call.** `Connection::run()` is what the restore's importer uses for every statement of a dump, and `pdo_mysql` allows multi-statements by default (`mysqli` already refused them), so a statement that the splitter took for one could have carried a second. The PDO connection now sets `MYSQL_ATTR_MULTI_STATEMENTS` off; a test runs both drivers with two statements in one call (the second is refused and not run). A dump of a database with hostile content (cells and names that look like the end of a statement, `DELIMITER`, comments, a trigger with such a body) is restored by both drivers, in one tick and in one tick per statement, with equal checksums and nothing else done (`HostileDumpTest`).
- **A backup is code, and the documentation did not say so.** [docs/RESTORE.md](docs/RESTORE.md) section 1 and [docs/ENCRYPTION.md](docs/ENCRYPTION.md) section 2 now say: restore only a backup that you made yourself or that comes from a source you trust (it puts files into the web root and runs its SQL as it is; `age` encryption to a public key does not show who made the file). Found by a code review of the SQL import; see [docs/PHASE12.md](docs/PHASE12.md) section 8.
- **Web interface: the backups of a profile are tested too.** The System page asked the browser only whether `data/` can be fetched. It now does the same for the storage directory of every profile that lies below the document root (a file `probe.txt` in it): a web server that ignores `.htaccess` (nginx) would otherwise hand out the backups, whose names have 32 random bits only. See [docs/WEB.md](docs/WEB.md) "System".
- **Web interface: a stranger no longer learns which addresses exist.** `GET /logout` or any other address with the wrong method answered 405 with an `Allow` header before the login was asked for, while an address that does not exist redirected to the login. Now every address redirects to the login until you are logged in.
- **The slow-down of wrong keys and passwords could be got round with requests that arrive together.** The throttle looked at the wait and noted the attempt in two steps, so 30 guesses sent at once against a fresh state were all compared (and only one or two noted). An attempt is now counted before the key, password, code or trigger secret is checked, in one step under a lock on the file (`Throttle::begin()`); it applies to the key of the three single-file tools, the login, the second factor, the setup and the trigger address of the web interface, and the Security page. Found by a code review; see [docs/PHASE12.md](docs/PHASE12.md) section 8.
- **The error page of the three single-file tools told a stranger where they are.** An error before the key was shown (a directory that cannot be made, say) printed the message of the error and the absolute path of the state directory to anybody who asked for the file. Now only a person who has shown the key (a login, or a session) sees them; everybody else gets a general sentence, and the detail goes to the error log of the host. Found by a code review; see [docs/PHASE12.md](docs/PHASE12.md) section 8.
- A file that the backup cannot read gave **two warnings** that contradicted each other: "Stored empty, the file cannot be read" and then "The file changed while it was backed up (read 0 bytes, N when scanned)". Only the first, which names the cause, is given now; a change while a file is read still gets its own warning. [docs/BACKUP.md](docs/BACKUP.md) says what usually makes a file unreadable and what to do.

## [0.9.0-beta.4] - 2026-10-31

The web login can have a **second factor**: a code from an authenticator app. An installation made with 0.9.0-beta.1 to beta.3 can be updated to this version from the System page (or with `threadsafe update`); the factor is off until you switch it on on the new page *Security*. Going back to a release from before it logs in with the password only, see "Changed".

### Added

- A **second factor for the login** of the web interface: a code of six digits from an authenticator app (the standard TOTP of RFC 6238: Aegis, 2FAS, FreeOTP, Google Authenticator, Microsoft Authenticator, a password manager), asked for after the password. It is switched on on the new page **Security** (menu) in three steps: the password again, the key into the app (a **QR code** that the program draws itself, or the key as text), one code; then ten **recovery codes** are shown once. The password alone opens nothing; a code works once; the codes have a throttle of their own; the login ends after five minutes or five wrong codes; switching on or off ends every other login. The way back from a lost phone: a recovery code, `php bin/threadsafe admin two-factor --disable` (it also removes a file that cannot be read), or deleting `data/two-factor.json`. A file of the factor that cannot be read refuses the login instead of letting the password alone in.
- The setting `web.requireTwoFactor` (a box on *System → Settings*, or `admin set web.requireTwoFactor true`): a login without a second factor then reaches the Security page and nothing else. While the factor is off, the installation check of the System page warns that the login is one password.
- `threadsafe admin two-factor [status | --disable]`; `admin status` names the state too.

### Changed

- **Rolling back to a release from before the second factor** logs in with the password only (that release does not know the file `two-factor.json`); the roll-back button on *System → Update* says so when the file exists. The file stays, and the factor is on again with the next newer release.
- `src/Auth` (the second factor) belongs to the web interface and is not part of `threadsafe-restore.php` or the installer.

Documentation: [docs/WEB.md](docs/WEB.md) "Security"; the plan and what was proven: [docs/PHASE11.md](docs/PHASE11.md).

## [0.9.0-beta.3] - 2026-10-30

A small release: the web interface gets an About page. An installation made with 0.9.0-beta.1 or 0.9.0-beta.2 can be updated to this version from the System page (or with `threadsafe update`).

### Added

- The page **About** (behind the login, `/about`), reached from the **version under the name** in the menu: the version, the license (GPL-3.0-or-later, with the text at `/about/license`), the copyright (&copy; 2026 Stefan Schulz, The Loom), the source code, the fonts that are part of the program (IBM Plex, SIL Open Font License) and a block of plain facts for a report of a problem (version, PHP and its limits, drivers, website types; no paths, no secrets) with a copy button. The pages before the login no longer print the version, and the footer no longer repeats it.

## [0.9.0-beta.2] - 2026-10-30

Two fixes found in the field test of 0.9.0-beta.1 on a second host: the installer on a host where the rewrite rule of the `.htaccess` does not work as written, and a backup in the browser that showed no sign of life. An installation made with beta.1 can be updated to this version from the System page (or with `threadsafe update`); the `.htaccess` of the document root is not touched by an update, see the first entry.

### Fixed

- Installer: on a host where the rewrite rule of the `.htaccess` goes round in a circle (every address answered 500, also the style sheet, so the setup page had no style), the installer now writes `RewriteBase` into the `.htaccess` of the document root, from the address it runs at, also for a sub-directory. An installation made with 0.9.0-beta.1 needs the line `RewriteBase /` by hand ([INSTALL.md](INSTALL.md), "When something does not work").
- Web interface of an installation from a release: the style sheet, the script, the favicon and the fonts are always asked for through `index.php?asset=...`, so a rewrite rule that does not work can no longer take away the look of the pages.
- A step of work in a web request (backup, check, restore, installation, update) is now at most 20 seconds long, whatever `max_execution_time` says. A host that reports 50000 seconds made one step the whole backup: eight minutes in one request, with no bar, no label and no sign of life on the page.

## [0.9.0-beta.1] - 2026-10-30

The first release, a **beta**: everything below is built and tested on a Docker stack with MariaDB 10.11, MySQL 8.4 and MariaDB 11.8, and has been used on the maintainer's own sites and server (a PrestaShop shop, a Joomla site, a WordPress site, the installer and the update on a shared host). It has not yet met a variety of other people's sites. Not yet tried on a real site: a WordPress shop with WooCommerce or a caching plugin (only in the Docker lab), a WordPress in a sub-directory or with `wp-config.php` above the site, and the installer on a customer's server. Please report what you find. Not built: remote storage (SFTP, S3), restoring over an existing installation, WordPress multisite.

### Added

- The **Schedule** page (menu): the times of all profiles in one sortable table (by profile, website type and next run), with plain settings instead of cron - every few hours, daily, on chosen days of the week, on a day of the month -, one form for one or several profiles at once, a preview of the next runs, and **pause and resume** of a schedule. The profile form has the same fields; the command line takes `--schedule="daily at 03:30"`, `--pause-schedule` and `--resume-schedule`. The schedule is stored as a plain object in the profile file (no cron text).
- Restore wizard: when the tool is deleted at the end, the page offers buttons that open the restored site and the login of its administration (the website type names the paths: `Restorable::links()`).
- Restore: the option to delete the existing tables of the target database first (`--drop-tables`; a box with a warning in the wizard), for a database that is not empty and has tables with the prefix of the restore.
- The pages of a running backup, check, restore and installation show what the step that is working does right now and a clock, and the buttons "Continue" and "Try the failed step again" can be pressed only where they make sense.
- Restoring a backup into an empty directory and database, on another domain, path or database, with the adaptation of the application
  (PrestaShop 9, Joomla 5 and 6, and any site by the domain in its database): the command `threadsafe restore` and the single file
  `threadsafe-restore.php` with a wizard for a host where nothing else is installed.
- Site profiles and the backup engine: standard ZIP archives with plain SQL dumps, in steps that fit a web request; verify, delete,
  download, pin.
- The web interface: profiles, backups with progress, checks, downloads, the dashboard and the System page.
- One trigger (`threadsafe cron` or an address), schedules, retention, and backups encrypted in the format of `age`.
- The Joomla website type, with a dev mode for a live to dev copy.
- The **WordPress** website type (6.0 and later): backup, restore and `migrate wordpress` on another domain, in a sub-directory, with another database and another table prefix (`wp-config.php` and the old address in the content are adapted, serialized and JSON values stay valid, the user roles follow the prefix, cache drop-ins are switched off), a dev mode for a live to dev copy (no mail, search engines kept out), and a refusal of multisite networks. Documentation: `docs/WORDPRESS.md`.
- A WordPress restore waits while the site shows its maintenance page (an update that its own cron started) and for that cron to finish, and drops the CSS files that Elementor generated from the content (they name the old address). The dev mode of a WordPress copy pauses the webhooks of WooCommerce, so that the copy does not post to the services of the live shop.
- A logo (a safe with a restore arrow) in the menu and the login of the web interface, in the heading of the installer and of `threadsafe-restore.php`, as favicon, and in
  the README.
- Release packages: `threadsafe-X.Y.Z.zip`, the web installer `threadsafe-install.php` (also a ZIP archive), `threadsafe-restore.php` and `SHA256SUMS`,
  reproducible, built by the release workflow; `threadsafe doctor`; updates from a package checked by its SHA-256, switched by a pointer
  and taken back by themselves if the new version does not start.
