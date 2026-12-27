# The connector: back up a site that cannot run ThreadSafe

For a site on a host where ThreadSafe cannot live (no second website, no cron, no shell), but where a single PHP file can run. A small **agent** on the site makes the backups when a ThreadSafe elsewhere (the **central** one: your computer, a server of your own) asks it to. The central ThreadSafe plans them, pulls the parts over, checks them, keeps them and applies the retention, like for any other profile. The design and its reasons are in [PHASE13.md](PHASE13.md).

Terms: the **agent** is `threadsafe-backup.php` working in a mode that answers signed requests; the **pairing** is the shared secret and the address that tie one site to one profile of the central ThreadSafe; the **pairing string** is what you copy from the site to the central side once.

## 1. What you need

- On the site: PHP 8.4 or newer, and for WordPress the plugin and for PrestaShop the module below, or the file `threadsafe-backup.php` of a release ([BACKUP.md](BACKUP.md) section 11).
- On the central side: ThreadSafe 1.1.0 or newer ([INSTALL.md](../INSTALL.md)), with the web interface or the command line.
- A key pair for the backups: they are **always encrypted** and the site never holds the secret key ([ENCRYPTION.md](ENCRYPTION.md)). The wizard of the tool can make one, and so can the web interface of the central ThreadSafe (*Profiles > New site with an agent > make one here*, the page `/keys`): the secret key is shown once and offered as a file to save on your computer, this server keeps nothing of it, and you enter only the public key on the site. Keep the secret key somewhere else than on the site.

## 2. Set it up with a plugin or a module

### WordPress (the plugin)

1. Download `threadsafe-connector-wordpress-X.Y.Z.zip` from the release, upload it in the WordPress admin area (*Plugins > Add New > Upload*) and activate it. It needs PHP 8.4 and says so instead of failing on an older PHP.
2. Open *Settings > ThreadSafe* (the notice after the activation and the *Settings* link in the list of plugins lead there). The page folds: the section that is next is open, the done ones say in a line what they hold.
3. **What to back up:** paste your **public key** (`age1...`), say what to leave out and the size of a part. If the page finds archives of other backup plugins (UpdraftPlus, All-in-One WP Migration, BackWPup and others), it offers a button to leave them out; nothing is left out unasked. Save.
4. **The agent:** give the id of the profile (the name of the profile on the central side), check the address (it must be the public address of `agent.php` of the plugin), optionally the addresses that may ask, and press **Pair**. The **pairing string** is shown **once**: copy it with the button. It holds the secret of the pairing; treat it like a password.
5. Switch the agent **on**.

Where things live: the plugin is in `wp-content/plugins/threadsafe-connector/`; the settings, the pairing and the archives are in `wp-content/uploads/threadsafe-<random>/`, outside the plugin directory, so that a plugin update keeps them. A pointer file `wp-content/threadsafe-agent.php` finds that directory. All of it is left out of the backups, and a restored copy of the site has no agent (a copy cannot use the pairing of the live site).

### PrestaShop (the module)

For PrestaShop 9.0 (a shop with one shop, no multistore). It does the same as the plugin and looks the same.

1. Download `threadsafe-connector-prestashop-X.Y.Z.zip` from the release and upload it in the back office (*Modules > Module Manager > Upload a module*). It needs PHP 8.4 and says so instead of failing on an older PHP.
2. Open the module's *Configure* page as an employee with the profile *SuperAdmin* (the page opens for nobody else). Steps 3 to 5 of the WordPress plugin are the same: your public key and what to leave out, the id of the profile and **Pair** (the pairing string is shown **once**), then switch the agent **on**. The address to enter is that of `modules/threadsafeconnector/agent.php` on the public address of the shop.

Where things live: the module is in `modules/threadsafeconnector/`; the settings, the pairing and the archives are in `var/threadsafe-<random>/`, outside the module, so that an update of the module keeps them; the web server does not serve `var/`. A pointer file `modules/threadsafe-agent.php` finds that directory. All of it is left out of the backups, and a restored copy of the shop has no agent.

PrestaShop's `modules/.htaccess` denies every PHP file; the module brings its own `.htaccess` that opens only `agent.php`. On a web server that ignores `.htaccess` (nginx) the door answers 403 and `profile test` says so: allow that one file in the server's configuration. Disabling the module switches the agent off, enabling it brings the same pairing back, and uninstalling removes the pairing and leaves the archives unless the box on the page says otherwise. Clearing the cache does not touch the workspace.

### Joomla (the component)

For Joomla 5.4 and 6 on **PHP 8.4 or newer**. Joomla 5 can run on older PHP; the component then refuses to install and says so, and a Joomla 5 site on PHP 8.3 cannot use the connector. It is one component, `com_threadsafeconnector`, and does the same as the plugin and the module.

1. Download `threadsafe-connector-joomla-X.Y.Z.zip` from the release and install it in the administration (*System > Install > Extensions > Upload Package File*), or with `php cli/joomla.php extension:install --path=FILE` as the user of the web server (the installer of Joomla unpacks next to the ZIP, so that directory must be writable for that user).
2. Open *Components > ThreadSafe Connector* (the installer shows a button to it) as a *Super User* (the page opens for nobody else). Steps 3 to 5 of the WordPress plugin are the same: your public key and what to leave out, the id of the profile and **Pair** (the pairing string is shown **once**), then switch the agent **on**. The address to enter is that of `components/com_threadsafeconnector/agent.php` on the public address of the site; the page asks the web server whether the door is reachable.

Where things live: the component is in `components/com_threadsafeconnector/` (the door `agent.php` and the tool) and `administrator/components/com_threadsafeconnector/` (the page); the settings, the pairing and the archives are in `tmp/threadsafe-<random>/`, which an update of the component and the cleaning of the cache of Joomla do not touch; a pointer file `tmp/threadsafe-agent.php` finds that directory. All of it is left out of the backups, and a restored copy of the site has no agent.

Joomla has no `.htaccess` around a component, so the component brings one that closes the tool next to the door (`threadsafe-backup.php` answers 403 from outside; only `agent.php` is meant to be reached). On a web server that ignores `.htaccess` (nginx) add that rule to the server's configuration: deny `components/com_threadsafeconnector/threadsafe-backup.php`. **Switching the component off in the extension manager does not close the door**: Joomla runs no code of the component then. Use **Switch it off** on the page of the component (or uninstall it). Uninstalling removes the pointer and the pairing and leaves the archives unless the box on the page says otherwise.

**`profile test` says "The agent answered HTTP 403 ... Forbidden".** That is the web server (or a firewall in front of it), not the agent: the agent answers a plain "Not found." to anybody it does not trust, never an HTML page. Something on the site refuses to run a PHP file that it does not know, and `agent.php` is new to it. On a Joomla site the usual causes are a security extension: **HTProtect** (its shield writes an `.htaccess` that forbids everything but what it knows; under *HTProtect > Protection shield > Advanced settings* (German: *Schutzschild > Erweiterte Einstellungen*) put `components/com_threadsafeconnector/agent.php` into the field *Allow individual files directly* (*Einzeldateien direkt freigeben*), one file per line, then *Save + write .htaccess* (*Speichern + .htaccess schreiben*)) or **Admin Tools** (*Web Application Firewall > .htaccess Maker*: add the file to the files that may be reached directly, save and apply). Release only this one file, not the folder: the tool `threadsafe-backup.php` next to it must stay closed. The door is safe to open, every request is signed ([section 5](#5-security-in-short)). If neither is installed, look at the error log of the web server (it names the rule), at the `.htaccess` files above the component and at the rights of the file (`644`, the folder `755`), and ask the host about a firewall that turns away requests without a browser (the central side sends `User-Agent: ThreadSafe/<version>`). The page of the component helps: it asks the web server for the door from your browser (*Can the central ThreadSafe reach the door of the agent?*), and on a 403 it looks for HTProtect and Admin Tools (in the extensions of the site and by name in the `.htaccess` of its root; it only reads) and says which one it found and what to release. Field test, 2026-12-09: a Joomla site with HTProtect; the file released in HTProtect, the pairing worked.

## 3. Set it up with the file (any PHP site)

Use `threadsafe-backup.php` as in [BACKUP.md](BACKUP.md) section 11: in the wizard the step *The agent* pairs the site and switches the agent on and off; in a shell `php threadsafe-backup.php agent --setup ...` does the same. `THREADSAFE_WORKSPACE` (or `--workspace`) puts the settings and the archives outside the directory of the tool, so that a replaced tool keeps them.

## 4. The central side

Put the pairing string into a file (it is a secret: not on the command line), then:

```bash
threadsafe profile add shop --pairing-file=pairing.txt --storage=/var/backups/shop
threadsafe profile test shop       # the agent's version, the clock, the limits, the free space
threadsafe backup shop             # one backup now
threadsafe verify shop --identity-file=key.txt
```

In the web interface the form *New remote profile* takes the string. An existing profile gets a new pairing with `threadsafe profile edit shop --pairing-file=FILE`. A profile with an agent is scheduled, kept and restored like any other ([SCHEDULE.md](SCHEDULE.md), [RESTORE.md](RESTORE.md)): the central side starts the backup on the site step by step, brings the parts over with resume (checked by SHA-256) and tries again after a failure that may pass. The site keeps the newest archives (`keepOnHost`) and removes one only after it was fetched. A **scheduled** backup fetches a backup that an earlier transfer left on the site, if it is less than a day old, instead of making another one. A backup that you start yourself (the button, `threadsafe backup`) or that a program requests through the [API](API.md) is always made new; if one is already being made on the site, it is finished first and a new one follows.

## 5. Security in short

- Every request is signed (time, a nonce that counts once, method, path and body) with the secret of the pairing; the time window is 120 seconds. To anybody else the agent looks like a file that is not there.
- A request without a good signature never makes a good one wait. It is logged in `agent.log` (the log alone is slowed down).
- The list of addresses that may ask closes the agent to everybody else; set it when the central side has a fixed address.
- The central side does not trust what a site sends: a part is cut at the size that was listed, an answer at 4 MB.
- Plain `http` is refused unless you ask for it in the setup; use https.
- Deactivate the plugin or module (or switch the agent off) and the central `profile test` says the agent does not answer; activate it again and the same pairing works. Deleting the plugin removes the pairing and leaves the archives unless the box says otherwise.

## 6. Updating and removing

**Update notices.** The WordPress plugin and the Joomla component tell their CMS where to ask for a new version: `https://www.the-loom.de/extensions/threadsafe/`. The CMS asks there by itself, as it does for other extensions, and offers the update in its own list; where nothing is there, it simply reports none. The WordPress plugin also answers *View details* with the notes of the new version, and installs an update only if the download has the SHA-256 that the address names for it (Joomla does that itself). A connector installed from a release up to 1.9.1 does not know the address: install the newer ZIP by hand once. The PrestaShop module has no update notice; download the ZIP of the release. The connectors carry the version of the ThreadSafe release, so a notice can appear for a release whose notes say that the connectors are unchanged.

An update of the plugin, module or component (upload the newer ZIP over it and replace) keeps the pairing, the settings and the archives. To remove everything by hand: switch the agent off, forget the pairing on the plugin page, delete the plugin and the directory `wp-content/uploads/threadsafe-<random>/`.

## 7. Limits

- **Tried in the field:** one WordPress site on a host with PHP 8.4 as `cgi-fcgi` behind a firewall plugin, backups of 1.8 to 10.5 GB with the file tool, then seven nights of the plugin (about 1.9 GB each, four encrypted parts), `verify` with the key, and a restore with `threadsafe-restore.php` on a new domain. **Not tried:** a site of someone else's, a shop with WooCommerce on this host, a full disk on the site (the free space the agent reports is that of the volume, not of the quota), two requests at once.
- **One agent, one profile.** There is no remote storage in this version, and a restore always goes through the wizard or the command with the key.
- The tool has no button that removes itself when it was used only as an agent (section 6).
- `backup` and `restore` on the command line print nothing between their first and their last line.
- A run that the central side gives up leaves the run on the site marked as running for up to 7 minutes; a new backup started within that time takes it up instead of making another.
- The PrestaShop module is proven in Docker (PrestaShop 9.0.2 on three database servers, 9.1 and 9.2.1 on MariaDB 10.11) and was tried on one real shop (PrestaShop 9.0.2: pairing, two backups, `verify`, off and on, a restore with the wizard). PHP older than 8.4 at the door and a host without `.htaccess` are not tried; a restored shop has no agent (the tool leaves itself out of every backup), so the module is installed and paired anew there.
- The Joomla component is proven in Docker (Joomla 6 on PHP 8.4 on three database servers; Joomla 5.4 on PHP 8.3 only shows that the install is refused and the door is silent) and was tried on one real site (Joomla 6 on PHP 8.4, behind HTProtect). Joomla 5 on PHP 8.4 was not available as an image. A restored site has no agent: the component is installed and paired anew there.
- Other satellites are not part of this release.
