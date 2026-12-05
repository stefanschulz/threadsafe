# Phase 17 - The Joomla satellite of the connector

Status: **planned (2026-12-05, asked for by the owner: "the last satellite that is missing"). Nothing is built, no spike has run.** The plan follows [PHASE15.md](PHASE15.md) (the PrestaShop module) and [PHASE13.md](PHASE13.md) (the agent, the central side and the WordPress plugin: read 3.5, 9.11 and 9.12 first); Joomla was written down there as "later" (3.5, decision 8, work package 8 of section 5) and is now asked for. What the code is said to hold was read on 2026-12-05 (`Web\AgentPlugin`, `Build\ConnectorBuilder`, the satellites of WordPress and PrestaShop, the stack services `joomla5` and `joomla6`); what only a spike can tell is marked **to check**. User guide of the connector: [CONNECTOR.md](CONNECTOR.md); the Joomla type of ThreadSafe: [JOOMLA.md](JOOMLA.md).

(Phase 16, a source of finished archives, was rejected on 2026-12-04 and keeps its number.)

## 1. Goal and why now

A Joomla 5 or 6 site on a host that cannot run ThreadSafe (no second website, no cron, often no SSH) is backed up by an **extension installed in Joomla's own extension manager**: it places `threadsafe-backup.php`, shows the pairing string once, switches the agent on and off, and sets the public keys, the patterns and the size of a part. The agent is the same as in the WordPress plugin and the PrestaShop module; the central ThreadSafe plans, pulls, keeps and restores as before. The Joomla type of ThreadSafe (phase 6) already backs up, restores and migrates Joomla sites; the connector only brings the agent to a site where nothing else can be installed.

**Done when:** the package `threadsafe-connector-joomla-X.Y.Z.zip` installs in the extension manager of Joomla 5 and 6 (and by `extension:install`), is paired on its page, a backup through it is pulled by a central ThreadSafe and verified, it can be switched off and on, updated and uninstalled, and the owner has tried it on a real Joomla site. Proven in Docker first (phase 4j of `run.sh`, group `connector-joomla`, all three database servers), then on the owner's site.

## 2. What exists and what is missing

| Part | State |
|---|---|
| The agent in `threadsafe-backup.php` (library mode, signed API, start, steps, list, parts) | done (phase 13); unchanged |
| `Web\AgentPlugin` with a site type | done for `wordpress` and `prestashop9` (`SITE_TYPES`); **missing:** `joomla` with `configuration.php` |
| The Joomla type of ThreadSafe (reads `configuration.php`, backs up, restores) | done (phase 6, field-tested) |
| `Build\ConnectorBuilder` with a kind | done for `wordpress` and `prestashop` (`KINDS`); **missing:** `joomla` (a package: a ZIP with a manifest, see 3.1) |
| The Docker services `joomla5` (5.4, PHP 8.3) and `joomla6` (6, PHP 8.4), seeded by `tests/stack/seed-joomla.sh` | exist (profile `joomla`); **to check:** PHP 8.3 of `joomla5` is below the 8.4 that the tool needs (see 3.7) |
| The extension: system plugin, a page, the manifest, install script | **missing** |
| A phase of `run.sh`, a test class, the documentation, the release | **missing** |

## 3. Design

### 3.1 A thin wrapper again, as a package

The extension does what the plugin and the module do and nothing more (PHASE13.md 3.5): place the tool, show the state and the pairing string once, switch the agent on and off, set the public keys, the patterns and the part size. It carries no logic of the backup and loads nothing of Joomla for a tick. PHASE13.md 3.5 thought of a system plugin only; the pairing needs a page with buttons (*Save*, *Pair*, *Switch on*), which a plugin's parameter form cannot hold, so the extension is a **package** (`pkg_threadsafeconnector`) of two parts:

- **a system plugin** `plg_system_threadsafeconnector`: the install and the switch (enabled/disabled in the plugin manager is the switch, as the pointer file is in WordPress), the files of the agent (the entry file `agent.php`, the tool), and the checks of PHP;
- **a small administrator component** `com_threadsafeconnector`: one view with the form (state, pairing, keys, patterns, part size), protected by Joomla's own token and by the permission `core.manage`.

**To check (spike 4):** whether the component can be left out, with the page as a custom field of the plugin's parameters (less code, worse form), and how much of Joomla 5 and 6 the component needs (a namespaced MVC with a service provider is the way of both; no code is shared with the 3.x style).

### 3.2 The door

In WordPress the entry file `agent.php` is reached directly, in PrestaShop the shipped `.htaccess` denies it and a module `.htaccess` makes a hole. Joomla ships `htaccess.txt` (to be renamed `.htaccess`), which sends requests for files that do not exist to `index.php` and lets existing files through; **to check (spike 2):** that a file in `plugins/system/threadsafeconnector/` is reached by its address on Apache and nginx, whether a shop-specific `.htaccess` or the `web.config` of IIS changes that, and what the door answers when the plugin is off (the same plain "Not found." as everywhere: the central side takes it as final, AGENTS.md "A site with an agent is not trusted..."). The three variants A, B and C of PHASE15.md 3.2 apply: the plugin directory itself, a hole made by an `.htaccess` of the plugin, and a second place.

### 3.3 Where things live

The plugin is in `plugins/system/threadsafeconnector/`, the component in `administrator/components/com_threadsafeconnector/`; an update replaces both, so the **workspace** (the state, the pairing, the archives) lives **elsewhere**: `tmp/threadsafe-<random>/` is the first candidate (writable by Joomla everywhere, not served as a rule), but Joomla empties parts of `tmp/` (the installer, updates) and `administrator/cache`; **to check (spike 3):** what survives an update of Joomla, the clean-up of the cache and the *Global Check-in*, the modes of the files PHP creates, and what the default filters of the Joomla type already leave out of a backup (`tmp`, `cache`). A **pointer file** names the workspace (`threadsafe-agent.php` beside `configuration.php`'s directory, or in `plugins/system/`, **to check**), as in 9.2 of PHASE13.md. A restored copy of the site has no agent (a copy cannot use the pairing of the live site), as for the other two; the tool and the workspace are left out of every backup (`BackupTarget::selfExcludes`), and the page of a restored copy says why the file is missing (the text of `CHANGELOG.md` 1.3.0).

### 3.4 What the page asks

The same as PHASE15.md 3.4, in the form Joomla 5 and 6 give it: the state of the agent and the probe of the directory, the free space, the clock difference, the time of the last backup; the pairing string, shown once; the public keys, the patterns, the part size; the switch. One click is the same as one request to `AgentPlugin`.

### 3.5 `AgentPlugin` with a site type

`SITE_TYPES` gets `'joomla' => ['Joomla', 'configuration.php']`; the constructor parameters already name the root, the "content" directory (where the pointer lies and an update does not reach), the tool's directory and the script. **To check (spike 1):** that `ProfileService::autodetect()` with the root of a Joomla site makes the profile of the type `joomla` with the database access of `configuration.php` (it did for PrestaShop without change).

### 3.6 Security

Unchanged from PHASE13.md 3.6 and 9.11: signed requests, a nonce that counts once, an allow list, https, the secret key never on the host, a stranger must not be able to keep the door shut. New for Joomla: the form is protected by the token of Joomla and by `core.manage` (the access level of a super user is the least that may pair a site), the pairing string is shown once and not kept in a parameter of the plugin (a parameter is stored in the database and exported by the backup of the site).

### 3.7 PHP and Joomla versions

The tool needs PHP 8.4; Joomla 5 runs on PHP 8.1 and up, Joomla 6 on 8.3 and up. The manifest says `<php_minimum>8.4</php_minimum>` so that Joomla refuses the package on an older PHP before anything is unpacked, and the plugin checks it again before it does anything else. The stack's `joomla5` runs PHP 8.3 and cannot serve for the proof of the package; **to check (spike 5):** an image `5.4-php8.4-apache` (the images of 5 stop at 8.3 according to the comment in `docker-compose.yml`; if so, Joomla 5 is proven with a PHP 8.4 added to the image or not at all, and the guide says so).

### 3.8 Install, update, uninstall

The extension manager *Install > Upload Package File* is the real way for the owner (no SSH); `php cli/joomla.php extension:install --path=...` and `--url=` are the way of the Docker proof (**to check:** that both Joomla 5 and 6 have the command). The install script (`script.php`) puts the tool in place and refuses an old PHP; the uninstall removes the workspace and, only if a box is ticked, the archives (as in the other two). An update replaces the program files and keeps the workspace. Distribution: the ZIP in the GitHub release; the JED takes a self-unpacking single file no better than wordpress.org does (PHASE13.md 3.5).

## 4. Work packages

| # | Package | Result |
|---|---|---|
| 0 | Spikes (section 6): the door, the workspace, PHP 8.4 for Joomla 5, `extension:install`, the minimum of the component | findings in section 8; the plan corrected |
| 1 | `AgentPlugin` with the site type `joomla` (tests: a Joomla layout in PHPUnit, the other two unchanged) | green `composer check` |
| 2 | The system plugin: manifest, install script, the entry file, the pointer, the switch | installs in the stack, answers `profile test` |
| 3 | The component with the page: settings, pairing, the switch, the self-test | pairs through the page |
| 4 | `Build\ConnectorBuilder` makes `threadsafe-connector-joomla-X.Y.Z.zip` (the package with its two extensions; the release workflow, `SHA256SUMS`, `tools/test-release.php`) | the ZIP in a release |
| 5 | The Docker proof (section 5), all three database servers | phase 4j of `run.sh`, group `connector-joomla` |
| 6 | Documentation: `CONNECTOR.md` section for Joomla, `JOOMLA.md`, `README.md`, `AGENTS.md` table, `CHANGELOG.md` | the user guide |
| 7 | The owner's field test on a real Joomla site (pair, two backups, `verify`, off and on, a restore with the wizard) | report in section 8 |

Release: `1.4.0` (a new minor, as 1.1.0 and 1.3.0 were), with a candidate only if the owner wants one. The ZIP name `threadsafe-connector-joomla-X.Y.Z.zip`; the other two keep theirs.

## 5. Infrastructure for local development and tests (Docker)

The services `joomla5` and `joomla6` exist (profile `joomla`, seeded by `tests/stack/seed-joomla.sh`, the volumes `joomla5_data` and `joomla6_data`). The connector needs **sites of its own**, as the PrestaShop module has `prestashopconnector` (a module in the source shop would change what the migration tests compare): two services `joomlaconnector5` and `joomlaconnector6` (profile `joomlaconnector`, the limits of 5 s and 64 MB for the door only), each with a database of its own, installed by the image's own installer on the first start, **to check:** the trap that the image of 9.2 of PrestaShop had (a start script that stops after a successful install, PHASE15.md section 8, item 17). The test mounts the volume of the files at `/var/www/html` of the tools container so that the paths in the pointer are the paths of Apache (PHASE15.md section 8, item 11). It does what `PrestaShopConnectorStackTest` does: install the package, set up and pair it on its page, a backup through it, off and on, an update, an uninstall, and the door on another PHP.

## 6. Spikes (work package 0)

1. **Detection:** does `AgentPlugin`, with the root of a Joomla site, build the profile of the type `joomla` with the database access of `configuration.php`.
2. **The door:** can `plugins/system/threadsafeconnector/agent.php` be reached on Apache with the shipped `.htaccess` (and with a hole made by the plugin's own); on nginx; what does an off plugin answer.
3. **The workspace:** where it can live so that neither the cleaning of `tmp/` and the cache, nor an update of the extension or of Joomla, removes it; the modes of the files PHP creates there.
4. **The page:** the least code that gives a form with a token on Joomla 5 and 6 (a component with one view, or the parameters of the plugin); the permission; what the `Registry` of the plugin is for (small settings) and what stays in the workspace (secrets).
5. **PHP 8.4 for Joomla 5:** an image or a build for the proof; and the manifest's `php_minimum`: does Joomla 5 refuse the package on 8.3 before it unpacks.
6. **Install paths:** the upload in the extension manager, `extension:install`, and by hand over FTP (a package is a ZIP of ZIPs: the files of the two extensions go to the right directories by hand?).
7. **The rules of the package:** the manifest of a package, the names of the extensions (`element`), the script's methods, and what the validator of the JED would want if the package ever goes there.

## 7. Decisions

### 7.1 Settled (by the request)

- A Joomla satellite is built, after the WordPress plugin (1.1.0) and the PrestaShop module (1.3.0); the agent and the central side stay as they are.
- It follows the pattern of the other two: a thin wrapper, the same tool as a library, the pointer, the workspace outside the extension, nothing of the backup in it.
- Proven in Docker first, then tried by the owner on a real Joomla site.

### 7.2 Open (my recommendation first)

1. **Settled (owner, 2026-12-05): a package of plugin and component** (3.1), not a plugin only: the pairing needs a page with buttons. Alternative: the plugin alone with a form in its parameters (less code, no buttons).
2. **The workspace in `tmp/threadsafe-<random>/`**, if spike 3 shows that it survives the clean-ups; else `media/` or `images/` with a protection, or the directory above the web root if the host allows it.
3. **Joomla versions:** 5.4 and 6 (the owner's real site is Joomla 6 on PHP 8.4, settled 2026-12-05, so the field test needs no special case); older versions are not served (the Joomla type of ThreadSafe knows 5 and 6 only).
4. **Settled (owner, 2026-12-05): refuse and say so.** The package needs PHP 8.4 and says so in its manifest; a Joomla 5 site on 8.3 cannot use it. Alternative (not recommended): lower the tool's minimum for the agent only.
5. **Multisite and several languages:** not an issue for Joomla (one site per installation); the page is English only, as the rest.
6. **Settled (owner, 2026-12-05): the release `1.4.0` at once, no candidate** (as 1.2.0 and 1.3.0).
7. **A page of the component also for the central side?** No: the central side is the ThreadSafe web interface, as for the other two.

## 8. Findings

None yet. The spikes have not run.
