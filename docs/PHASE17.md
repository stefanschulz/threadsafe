# Phase 17 - The Joomla satellite of the connector

Status: **planned (2026-12-05, asked for by the owner: "the last satellite that is missing"). The spikes of work package 0 ran the same day (section 8); nothing else is built.** The plan follows [PHASE15.md](PHASE15.md) (the PrestaShop module) and [PHASE13.md](PHASE13.md) (the agent, the central side and the WordPress plugin: read 3.5, 9.11 and 9.12 first); Joomla was written down there as "later" (3.5, decision 8, work package 8 of section 5) and is now asked for. What the code is said to hold was read on 2026-12-05 (`Web\AgentPlugin`, `Build\ConnectorBuilder`, the satellites of WordPress and PrestaShop, the stack services `joomla5` and `joomla6`); what only a spike can tell is marked **to check**. User guide of the connector: [CONNECTOR.md](CONNECTOR.md); the Joomla type of ThreadSafe: [JOOMLA.md](JOOMLA.md).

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
| `Build\ConnectorBuilder` with a kind | done for `wordpress` and `prestashop` (`KINDS`); **missing:** `joomla` (one component: a ZIP with its manifest, see 3.1) |
| The Docker services `joomla5` (5.4, PHP 8.3) and `joomla6` (6, PHP 8.4), seeded by `tests/stack/seed-joomla.sh` | exist (profile `joomla`); **to check:** PHP 8.3 of `joomla5` is below the 8.4 that the tool needs (see 3.7) |
| The extension: one component with the page, the entry file, the manifest and the install script | **missing** |
| A phase of `run.sh`, a test class, the documentation, the release | **missing** |

## 3. Design

### 3.1 A thin wrapper again, as one component

The extension does what the plugin and the module do and nothing more (PHASE13.md 3.5): place the tool, show the state and the pairing string once, switch the agent on and off, set the public keys, the patterns and the part size. It carries no logic of the backup and loads nothing of Joomla for a tick. PHASE13.md 3.5 thought of a system plugin; the spikes (section 8) showed that a plugin has nothing to do here (it hears no event, and enabling or disabling it in the plugin manager does not reach the door), and that the pairing needs a page with buttons (*Save*, *Pair*, *Switch on*), which a plugin's parameter form cannot hold. So the extension is **one administrator component** `com_threadsafeconnector` (decision 7.2 (8), settled by the owner on 2026-12-05):

- **the page:** one view with the form (state, pairing, keys, patterns, part size, the switch), protected by Joomla's own token and by the permission `core.manage` (spike 4: one entry file is enough in Joomla 5.4 and 6.2);
- **the entry file of the agent** `agent.php` and the **tool**, placed by the install script, which also refuses PHP below 8.4 (spike 5) and makes the workspace; the uninstall script removes the workspace and, only if a box is ticked, the archives.

### 3.2 The door

In WordPress the entry file `agent.php` is reached directly, in PrestaShop the shipped `.htaccess` denies it and a module `.htaccess` makes a hole. Joomla ships `htaccess.txt` (to be renamed `.htaccess`), which sends requests for files that do not exist to `index.php` and lets existing files through, and has no `.htaccess` in `plugins/` or `components/`: **a file in an extension directory is reached by its address on Apache** (spike 2, section 8), with the search-engine friendly addresses on or off. Variant A of PHASE15.md 3.2 (the extension directory itself) is enough. **Still to check:** nginx, the `web.config` of IIS, and a host whose own rules deny PHP below `components/`. The door answers the same plain "Not found." as everywhere when the agent is off (the central side takes it as final, AGENTS.md "A site with an agent is not trusted..."); what the entry file reads for that is the pointer, not the state of the extension in Joomla.

### 3.3 Where things live

The component is in `administrator/components/com_threadsafeconnector/` (the page) and `components/com_threadsafeconnector/` (the entry file of the agent and the tool), **to settle in work package 2**: the door can stand in either directory (spike 2). An update replaces them, so the **workspace** (the state, the pairing, the archives) lives **elsewhere**: `tmp/threadsafe-<random>/`, which survives the clean-ups of Joomla (spike 3, section 8) and which the Joomla type already leaves out of a backup (`/tmp`). `tmp/` is served, so the workspace carries the protection files and its random name, as the WordPress workspace does. A **pointer file** names the workspace and is the switch of the agent (spike 2: the plugin manager is not): `threadsafe-agent.php` in a directory that an update does not reach, as in 9.2 of PHASE13.md (**to check:** next to `configuration.php`, or in `tmp/`). A restored copy of the site has no agent (a copy cannot use the pairing of the live site), as for the other two; the tool and the workspace are left out of every backup (`BackupTarget::selfExcludes`), and the page of a restored copy says why the file is missing (the text of `CHANGELOG.md` 1.3.0).

### 3.4 What the page asks

The same as PHASE15.md 3.4, in the form Joomla 5 and 6 give it: the state of the agent and the probe of the directory, the free space, the clock difference, the time of the last backup; the pairing string, shown once; the public keys, the patterns, the part size; the switch. One click is the same as one request to `AgentPlugin`.

### 3.5 `AgentPlugin` with a site type

`SITE_TYPES` gets `'joomla' => ['Joomla', 'configuration.php']`; the constructor parameters already name the root, the "content" directory (where the pointer lies and an update does not reach), the tool's directory and the script. **To check (spike 1):** that `ProfileService::autodetect()` with the root of a Joomla site makes the profile of the type `joomla` with the database access of `configuration.php` (it did for PrestaShop without change).

### 3.6 Security

Unchanged from PHASE13.md 3.6 and 9.11: signed requests, a nonce that counts once, an allow list, https, the secret key never on the host, a stranger must not be able to keep the door shut. New for Joomla: the form is protected by the token of Joomla and by `core.manage` (the access level of a super user is the least that may pair a site), the pairing string is shown once and not kept in a parameter of the plugin (a parameter is stored in the database and exported by the backup of the site).

### 3.7 PHP and Joomla versions

The tool needs PHP 8.4; Joomla 5 runs on PHP 8.1 and up, Joomla 6 on 8.3 and up. The manifest says `<php_minimum>8.4</php_minimum>` as documentation, but **Joomla does not enforce it** (spike 5): the install script refuses an older PHP with a message (`preflight()` returns `false`), and the entry file and the page check it again before they do anything else. The stack's `joomla5` runs PHP 8.3, and **no Joomla 5 image with PHP 8.4 exists** (`joomla:5.4-php8.4-apache` is not published), so for Joomla 5 the proof shows the refusal on 8.3, and the owner's Joomla 6 site is the field test of the working package.

### 3.8 Install, update, uninstall

The extension manager *Install > Upload Package File* is the real way for the owner (no SSH); `php cli/joomla.php extension:install --path=...` and `--url=` are the way of the Docker proof (**to check:** that both Joomla 5 and 6 have the command). The install script (`script.php`) puts the tool in place and refuses an old PHP; the uninstall removes the workspace and, only if a box is ticked, the archives (as in the other two). An update replaces the program files and keeps the workspace. Distribution: the ZIP in the GitHub release; the JED takes a self-unpacking single file no better than wordpress.org does (PHASE13.md 3.5).

## 4. Work packages

| # | Package | Result |
|---|---|---|
| 0 | Spikes (section 6): the door, the workspace, PHP 8.4 for Joomla 5, `extension:install`, the minimum of the component | **done 2026-12-05**, findings in section 8; the plan corrected |
| 1 | `AgentPlugin` with the site type `joomla` (tests: a Joomla layout in PHPUnit, the other two unchanged) | green `composer check`; **done 2026-12-05** (section 8, item 2) |
| 2 | The component, install side: manifest, install script (refuses PHP below 8.4, places the tool, makes the workspace), the entry file `agent.php`, the pointer, the uninstall | installs in the stack, answers `profile test` |
| 3 | The page of the component: settings, pairing, the switch, the self-test | pairs through the page |
| 4 | `Build\ConnectorBuilder` makes `threadsafe-connector-joomla-X.Y.Z.zip` (one component: the manifest, the page, the entry file, the install script and the tool; the release workflow, `SHA256SUMS`, `tools/test-release.php`) | the ZIP in a release |
| 5 | The Docker proof (section 5), all three database servers | phase 4j of `run.sh`, group `connector-joomla` |
| 6 | Documentation: `CONNECTOR.md` section for Joomla, `JOOMLA.md`, `README.md`, `AGENTS.md` table, `CHANGELOG.md` | the user guide |
| 7 | The owner's field test on a real Joomla site (pair, two backups, `verify`, off and on, a restore with the wizard) | report in section 8 |

Release: `1.4.0` (a new minor, as 1.1.0 and 1.3.0 were), with a candidate only if the owner wants one. The ZIP name `threadsafe-connector-joomla-X.Y.Z.zip`; the other two keep theirs.

## 5. Infrastructure for local development and tests (Docker)

The services `joomla5` and `joomla6` exist (profile `joomla`, seeded by `tests/stack/seed-joomla.sh`, the volumes `joomla5_data` and `joomla6_data`). The connector needs **sites of its own**, as the PrestaShop module has `prestashopconnector` (a module in the source shop would change what the migration tests compare): two services `joomlaconnector5` (the refusal on PHP 8.3) and `joomlaconnector6` (profile `joomlaconnector`, the limits of 5 s and 64 MB for the door only), each with a database of its own, installed by the image's own installer on the first start, **to check:** the trap that the image of 9.2 of PrestaShop had (a start script that stops after a successful install, PHASE15.md section 8, item 17). The test mounts the volume of the files at `/var/www/html` of the tools container so that the paths in the pointer are the paths of Apache (PHASE15.md section 8, item 11). It does what `PrestaShopConnectorStackTest` does: install the package, set up and pair it on its page, a backup through it, off and on, an update, an uninstall, and the door on another PHP.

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

1. **Settled (owner, 2026-12-05): a component with a page, not a plugin only** (3.1): the pairing needs a page with buttons. (First settled as a package of plugin and component; decision 8 made it one component.) Alternative: the plugin alone with a form in its parameters (less code, no buttons).
2. **The workspace in `tmp/threadsafe-<random>/`**, if spike 3 shows that it survives the clean-ups; else `media/` or `images/` with a protection, or the directory above the web root if the host allows it.
3. **Joomla versions:** 5.4 and 6 (the owner's real site is Joomla 6 on PHP 8.4, settled 2026-12-05, so the field test needs no special case); older versions are not served (the Joomla type of ThreadSafe knows 5 and 6 only).
4. **Settled (owner, 2026-12-05): refuse and say so.** The package needs PHP 8.4 and says so in its manifest; a Joomla 5 site on 8.3 cannot use it. Alternative (not recommended): lower the tool's minimum for the agent only.
5. **Multisite and several languages:** not an issue for Joomla (one site per installation); the page is English only, as the rest.
6. **Settled (owner, 2026-12-05): the release `1.4.0` at once, no candidate** (as 1.2.0 and 1.3.0).
7. **A page of the component also for the central side?** No: the central side is the ThreadSafe web interface, as for the other two.
8. **Settled (owner, 2026-12-05): one component, no plugin, no package** (from the spikes). The system plugin has nothing to do: it subscribes to no event, it is not the switch (the plugin manager does not reach the door, section 8, spike 2) and the door can stand in the component's own directory. A **single component** `com_threadsafeconnector` (the page, the entry file `agent.php`, the install script that refuses PHP below 8.4 and puts the tool in place, the uninstall that removes the workspace) is less to build, to ship and to explain than a package of two. Recommendation: one component. Alternative: the package of plugin and component as planned in 3.1, if the owner wants a plugin that can be switched in the manager (it would only be a label). Joined with this: **the component in the legacy form (one entry file) or the modern form (a service provider, a dispatcher, an MVC)** - the legacy form works in Joomla 5.4 and 6.2 and is far less code; the modern form is the one Joomla will keep. Recommendation: the modern form only if the spike of work package 3 finds the legacy loader marked as deprecated in 6.x, else the legacy form.

## 8. Findings

1. **The spikes, run on 2026-12-05 in Docker (Joomla 6.2.0 on PHP 8.4.27 and Joomla 5.4.10 on PHP 8.3.36, MariaDB 11.8; the throw-away package is in `tools/spikes/joomla-connector/`, the detection script is `tools/spikes/joomla-connector-detect.php`).**
    - **Spike 1, detection: works unchanged.** `ProfileService::autodetect('/joomla')` answers `joomla` and reads host, name and prefix from `configuration.php`. In code only the entry `'joomla' => ['Joomla', 'configuration.php']` in `AgentPlugin::SITE_TYPES` and the messages are missing (work package 1 is small).
    - **Spike 2, the door: a file in the plugin directory is reached directly, with the shipped `htaccess.txt` renamed to `.htaccess`** (200 for `plugins/system/threadsafespike/agent.php`, also with a POST and a path behind it, with search-engine friendly addresses on or off). Joomla has no `.htaccess` in `plugins/` and denies no PHP file there. Variant A of PHASE15.md 3.2 (the plugin directory itself) is enough. **Not tried:** nginx, IIS (`web.config`), and a host whose own rules deny PHP below `plugins/`.
    - **Disabling the plugin does not close the door.** The plugin was installed with `enabled = 0` and its file was served all the same; Joomla calls no code of a plugin when it is disabled or enabled in the plugin manager. So the manager is **not** the switch of the agent (PHASE13.md 3.5 assumed it). The switch is the pointer file, as in WordPress, and it is set by the page of the component; the entry file reads only the pointer. What the plugin manager says must not be taken for the state: the page shows the pointer's state, and the install script **enables** the plugin (or the package needs no plugin at all, see decision 7.2 (8)).
    - **Spike 3, the workspace in `tmp/threadsafe-<random>/`: it survives.** `cache:clear` and `cache:clean` of the CLI left it alone, and reading the code of the installer (`InstallerHelper::cleanupInstall`) and of the update (`UpdateModel`) shows that Joomla deletes only the files it made itself in `tmp/` (a package and its unpacked folder). The Joomla type of ThreadSafe already leaves `/tmp` out of a backup. **`tmp/` is served:** `tmp/threadsafe-abc/state.json` answered 200 (there is no `.htaccess` in `tmp/`, only an `index.html`), so the workspace needs the protection files and the random name that the WordPress workspace has, and the page says that an nginx host ignores an `.htaccess`. **Not tried:** a real update of Joomla itself, and a host that cleans `tmp/` by cron.
    - **Spike 4, the page: a component with one entry file is enough, in Joomla 5.4 and 6.2.** `administrator/components/com_threadsafespike/threadsafespike.php` with a form, `Session::getFormToken()` and `Session::checkToken()`, loaded through Joomla's legacy component loader (`LegacyComponent`), worked after a login: the page answered 200, a POST with the token passed and one without it was refused, and `core.manage` is checked with `getIdentity()->authorise()`. A component with a service provider and a namespaced MVC (the modern form) costs about four more files; the legacy form is simpler and exists in both versions, but Joomla may drop it in a later major, so work package 3 decides (decision 7.2 (8)).
    - **Spike 5, PHP: `<php_minimum>` is not enforced.** A package, a plugin and a component with `php_minimum` 9.9 installed without a word, on PHP 8.4, and a package with 8.4 installed on Joomla 5.4 with PHP 8.3 as well. The guard is the install script: a `preflight()` that returns `false` after `enqueueMessage(..., 'error')` stops the install with that message (tested). The tag stays in the manifest as documentation. **There is no Joomla 5 image with PHP 8.4** (`joomla:5.4-php8.4-apache` and `5-php8.4-apache` do not exist), so the proof for Joomla 5 can only show the refusal on PHP 8.3; the owner's site is Joomla 6 on PHP 8.4.
    - **Spike 6, install paths:** `php cli/joomla.php extension:install --path=FILE` installs a package in both versions (it needs the web user, `su -s /bin/sh www-data -c ...`, and a file that user can read), `extension:list` shows the three extensions (the plugin disabled, as said), and `extension:remove <id of the package>` (it asks `yes`) runs the `uninstall` and `postflight` methods and removes both children; the workspace in `tmp/` stays, so the script removes it itself. **Not tried:** the upload in the extension manager of the browser, and an install by hand over FTP (a package is a ZIP of ZIPs; the owner's field test is where it is tried). A second install of the same package runs as `update` (`preflight`/`postflight` with that type) and keeps the files that are not in the package.
    - **Spike 7, the rules of the package:** the manifest of a package (`type="package"`, `<files folder="packages">` with the ZIPs of the plugin and the component, `<scriptfile>`), a plugin with `<namespace path="src">`, `services/provider.php` and a class that is a `CMSPlugin` and a `SubscriberInterface`, and a script class `Pkg_<Name>InstallerScript` all work as written. Not looked at: what the validator of the JED wants.
2. **Work package 1 as built (2026-12-05).** `AgentPlugin::SITE_TYPES` has the entry `joomla` (`Joomla`, `configuration.php`), the doc comments of the constructor name Joomla; nothing else in the class changed, as spike 1 said. `tests/Unit/Web/AgentPluginJoomlaTest` (6 tests, 20 assertions) builds a Joomla site in a temporary directory (`libraries/src/Version.php` of 6.2.0, the fixture `configuration-6.2.php`, `administrator/`, `components/com_threadsafeconnector/`) and checks: the workspace in `tmp/threadsafe-<random>/` and the pointer in the site root (where the test puts it; **the place of the pointer is still decision of work package 2**), the profile of the type `joomla` with the entry file, the pointer and the workspace left out, another type refused with "not recognised as a Joomla site", a configuration without a database named in the message, no archives of WordPress backup plugins looked for, and the uninstall that keeps the archives unless asked. The WordPress and PrestaShop tests did not change.
3. The work packages 2 to 7 have not started.

