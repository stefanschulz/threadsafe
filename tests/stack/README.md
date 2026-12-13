# Docker test stacks

Integration tests run against two PrestaShop 9 stacks defined in `.docker/docker-compose.yml`:

| Stack | Services | Purpose |
|---|---|---|
| **source** | `db` (MariaDB 10.11, MySQL 8.4 or MariaDB 11.8), `prestashop`, `mailpit` | A freshly installed shop at `localhost:8190`, seeded with problem cases and with the live connections of a real shop (`seed-live-links.sql`) |
| **target** | `target-db`, `target-prestashop` | Apache + PHP only, in an **isolated network**. Receives a clone of the source and is then migrated (`localhost:8290`). Its Apache has limits of 5 seconds and 64 MB for `threadsafe-restore.php` and `threadsafe-backup.php` only (`.docker/target-restore-limits.conf`); the shop keeps the limits of the image |
| **web** | `web` (profile `web`) | The web interface of ThreadSafe itself: Apache + PHP 8.4 with limits of 5 seconds and 64 MB, the program directory read-only, the source shop read-only as a site to back up, its own data and storage volumes (the tools container mounts them at `/web-data` and `/web-storage`). Port 80 (`localhost:8390`) has the document root on `public/`; port 81 (`localhost:8391`) has the whole program directory below the web root, to test the `.htaccess` protection |

The target has its own network on purpose: the cloned `parameters.php` still says "database host: `db`", and inside
the target network `db` does not exist. A clone can therefore never read or write the source database by accident,
and before the migration it is broken in exactly the way a restored copy is (HTTP 500).

## Run everything

```bash
tests/stack/run.sh            # seed → clone → PHPUnit phase 1 (incl. the migration of the clone) → oracle → phase 2 → phase 3 (dev mode) → phase 4
                              # (the backup round trip: back up the source shop, restore it into the wiped target with the plain tools and with
                              # `threadsafe restore`, also into another database with another table prefix) → phase 4b (the web interface, group `web-ui`: setup in the
                              # browser, a backup through the pages in many steps, check, download with resume, a run that is continued, two requests at
                              # once, security, the restore kit from the page restoring that backup onto the target, the second factor: switched on through the pages, the
                              # codes of the real `oathtool`, the QR code of the page read by the real `zbarimg`, a recovery code used by two requests at once) → phase 4c (group `trigger`: `threadsafe cron`, the address `/cron/<secret>` by ticks and
                              # through a detached worker under 5 s / 64 MB, a killed trigger continued, retention on real backups) → phase 4d (group `encryption`: the shop backed up for a key
                              # pair, opened by the real `age` tool, restored by the command and through the wizard with the key typed in) → phase 4e (group `backup-tool`: `threadsafe-backup.php`
                              # is put into the working target shop and makes an encrypted backup of it in many steps under 5 s / 64 MB, the probe file answers 403, the parts are downloaded
                              # (one in two requests with `Range`), opened by `age`, restored by `threadsafe restore` into a copy whose tables equal the live shop's, the tool takes itself
                              # off; then a backup of the same shop in a shell in one snapshot, `docs/PHASE12.md` 4.2) → phase 4f (group `agent`: the same tool in the plugin directory of the seeded WordPress 7, whose Apache
                              # now has the limits of 5 s / 64 MB too, paired with its wizard and switched on; the central side - the command line and the real classes with curl - makes a backup through
                              # the agent, fetches the parts with the SHA-256 of the list, one cut in half and resumed with `Range` (Apache answers 206), the site keeps its newest backup, `age` opens it and
                              # `threadsafe restore` puts it into a copy equal to the live site; a stranger, a wrong secret and a replayed request get nothing, `docs/PHASE13.md` 9.9) → phase 5 (disaster recovery: the
                              # target's containers and volumes are destroyed and made again empty; threadsafe-restore.php, served by the target's own
                              # Apache under limits of 5 seconds and 64 MB, brings the shop back)
                              # → phase 6 (group `joomla`: two seeded Joomla sites, Joomla 5.4 and 6, backed up and restored on another domain, into a sub-directory and through
                              # the wizard; `seed-joomla.sh` starts and seeds them, `docs/PHASE6.md` 4.2)
                              # → phase 6b (group `joomla-passkeys`: accounts of the Joomla 6 with passkeys as a second factor, restored onto another host name
                              # by the command and the wizard, the report, the removal, the login with TOTP; `seed-joomla-passkeys.sh`, `docs/PHASE18.md` 4)
                              # → phase 7 (group `fresh`: the service `fresh`, Apache and PHP 8.4 with nothing on it and limits of 5 s / 64 MB; the releases are built
                              # by `tools/build-release.php`, `threadsafe-install.php` installs through the browser interface, the System page updates, a version that cannot
                              # start is taken back; no database needed, `docs/PHASE7.md` 4.2)
                              # → phase 8 (group `wordpress`: three seeded WordPress sites, 7.1, 6.9 and 6.0, backed up and restored on another domain with another table prefix, into a
                              # sub-directory and through the wizard onto `target-wordpress`; the oracle is `wp search-replace --dry-run`; `seed-wordpress.sh` runs before the
                              # web phase because the web interface backs one of the sites up, `docs/PHASE9.md` 4.2; a copy restored with `--mode=dev` sends no mail and keeps search engines out)
                              # → phase 9 (groups `wordpress-disaster-prepare` and `wordpress-disaster-restore`: a seeded WordPress is restored onto the target and backed up there, the target's containers
                              # and volumes are destroyed and made again empty, and the wizard brings the site back on the same address under 5 s / 64 MB, `docs/PHASE9.md` 4.2)
                              # → phase 4i (group `connector-ps`: the PrestaShop module `threadsafeconnector` in a PrestaShop 9 of its own, the service `prestashopconnector` seeded by
                              # `seed-prestashop-connector.sh`, with limits of 5 s / 64 MB: the built ZIP is installed through the module manager of the back office, its page sets the key
                              # and pairs the agent, the central side makes a backup through it and opens it with `age`, the door and nothing else of the module is served, disabling and
                              # enabling keep the pairing, an update keeps the pairing and the archives, an uninstall leaves the archives, `docs/PHASE15.md` 5)
                              # → phase 4j (group `connector-joomla`: the Joomla component `com_threadsafeconnector` in a Joomla 6 on PHP 8.4 of its own, the services `joomlaconnector6` and
                              # `joomlaconnector5` (Joomla 5.4 on PHP 8.3) seeded by `seed-joomla-connector.sh`, with limits of 5 s / 64 MB: the built ZIP is installed with the extension
                              # installer of Joomla, its page sets the key and pairs the agent, the central side makes a backup through it and opens it with `age`, the door is all that
                              # the web server hands out of the component, the switch of the agent keeps the pairing, an update keeps the pairing and the archives, a removal leaves the
                              # archives, and on PHP 8.3 the door answers nothing, `docs/PHASE17.md` 5)
                              # → phase 4k (group `api`: the test is a client of the API and requests a backup from the web interface, of a local and of a remote profile,
                              # with a worker and in ticks, `docs/PHASE19.md`)
tests/stack/cross.sh          # backups across the two kinds of database server (MySQL 8.4 -> MariaDB and back), needs the source seeded on both
```

## Database servers: MariaDB and MySQL

The stack runs on MariaDB 10.11 by default. The same pipeline runs on MySQL 8.4 with its own volumes:

```bash
DB_IMAGE=mysql:8.4 VOLUME_SUFFIX=_mysql tests/stack/run.sh   # one server
tests/stack/matrix.sh                                        # MariaDB 10.11, then MySQL 8.4, then MariaDB 11.8
```

The first start on a new volume installs PrestaShop (a few minutes; `seed.sh` waits for it). The volumes of the variants
stay, so switching back and forth is fast; the containers are recreated on every switch and both variants use the same
ports.

Single steps:

| Script | What it does |
|---|---|
| `seed.sh` | Idempotent. Installs the fixture module `threadsafe_fixture`, loads `tests/fixtures/seed-problem-cases.sql` (CMS text in many URL notations, a foreign domain, a cache table entry, 200,000 log rows) and writes a `php.ini` and a sitemap with host-bound values |
| `clone.sh` | Wipes the target, copies files (without `var/cache` and `cache/smarty`, like a backup) and the database from the source, checks isolation |
| `cross.sh` | Runs the group `cross-server` twice, with the source stack on one kind of database server and the target's database on the other (`TARGET_DB_IMAGE`, `TARGET_DB_SUFFIX` of the compose file): the shop is backed up, restored with `threadsafe restore`, compared table by table; a MySQL 8 collation is refused on MariaDB |
| `seed-joomla.sh` | Idempotent. Makes the databases `joomla5` and `joomla6` on the `db` service, starts the services `joomla5` (port 8195) and `joomla6` (port 8196; profile `joomla`, installed by the image's own installer on the first start), and loads `tests/fixtures/seed-joomla.sql` (content with the site's own domain in every form, a foreign domain, a sub-domain, an e-mail address, a third-party extension, sessions) and the files that a backup leaves out, `.htaccess` and the search-engine friendly addresses |
| `seed-joomla-passkeys.sh` | Idempotent. Gives the seeded Joomla 6 the accounts `pk-totp` (a passkey and TOTP) and `pk-codes` (a passkey and its emergency codes) and a passkey of the passwordless login; the records are saved inside the container through Joomla itself (`seed-joomla-passkeys-inside.php`), because a record written with plain SQL is not listed (`docs/PHASE18.md` section 8) |
| `seed-wordpress.sh` | Idempotent. Makes the databases `wp7`, `wp6` and `wp60` on the `db` service, starts the services `wordpress7` (port 8197), `wordpress6` (8198) and `wordpress60` (8199; profile `wordpress`) and installs and seeds them with WP-CLI from the tools container (`seed-wordpress-inside.sh`, `tests/fixtures/wordpress/seed-*`): content with the site's own address in every notation, a foreign domain, serialized and JSON values, users with roles, transients, a plugin, the drop-ins and the files that a backup leaves out. A WordPress is restored onto the service `target-wordpress` (port 8291): Apache with `mysqli` on the files of the target volume |
| `seed-wordpress-plugins.sh` | Idempotent. Two WordPress sites with the plugins of real sites, for the field test (not part of `run.sh`; the plugins are downloaded from wordpress.org, so it needs the internet): `wordpressshop` (port 8200; WooCommerce with products, a variable product, customers, orders, coupons, two webhooks and made-up payment settings; Yoast SEO with its indexables; Redis Object Cache on the service `redis`, so its drop-in really needs that server) and `wordpresscache` (port 8201; W3 Total Cache with its three drop-ins, configuration and `.htaccess` rules; Elementor with a page whose data names the own address and the CSS it generates). Databases `wpshop` and `wpcache`; the scripts of this step are `seed-wordpress-plugins-inside.sh` |
| `passkeys.sh` | Phase 4h of `run.sh`, also on its own. Makes the installation of the service `web` empty, gives it an administrator and runs `passkey-browser.mjs` against it: a real Chrome (or Edge) with a virtual authenticator drives the web interface behind Apache (5 s / 64 MB) through its own pages (a passkey added and used, a second key, a passkey instead of the code of the second factor, a removed key refused, an IP address refused, the a11y audit of the pages). It needs node and Chrome on the machine that runs it (not in a container) and says so and stops with status 0 if it does not find them. `node tests/stack/passkey-browser.mjs` without `--url` tries it against PHP's built-in server over a throw-away installation |
| `oracle.sh <source\|target>` | Saves the current `.htaccess` and the one PrestaShop itself would generate (`oracle/htaccess-oracle.php`, `Tools::generateHtaccess`) to `.cache/oracle/` |

The scripts need Docker and Bash (Git Bash on Windows works). The PHPUnit tests run inside the `tools` container,
which sits in both networks, and are skipped unless `THREADSAFE_STACK=1` is set (which `run.sh` does).

## The PrestaShop of the module, and a manual round trip

`seed-prestashop-connector.sh` makes the database `psconn` and starts the service `prestashopconnector` (profile `psconnector`, port 8590, back office `/admin-dev`,
`admin@example.com` and the password of `.docker/docker-compose.yml`); the image installs the shop on its first start, which takes a minute or two. It is a shop of its own:
the source shop is the baseline of the migration and restore tests. The test mounts the volume of its files at `/var/www/html` of the tools container
(`docker compose ... run -v threadsafe-dev_psconnector_data:/var/www/html tools ...`, as `run.sh` does), so that the paths in the pointer of the module are the paths of Apache.

To try the module by hand with a central ThreadSafe: build the package (`php tools/build-release.php --version=1.3.0-dev --output=dist/release-dev`), upload
`threadsafe-connector-prestashop-1.3.0-dev.zip` in the back office (*Modules > Module Manager > Upload a module*), open its page, paste a public key, **Save**, **Pair** with the
address `http://prestashopconnector/modules/threadsafeconnector/agent.php` and the plain-http box, switch it on, and give the string to the central side: the service `web` (port 8390) is a
running ThreadSafe in the same network, or use `threadsafe profile add ... --pairing-file=FILE --plain-http` from the tools container.

## The Joomla sites of the component

`seed-joomla-connector.sh` makes the databases `joomlac6` and `joomlac5` and starts the services `joomlaconnector6` (Joomla 6 on PHP 8.4, port 8690) and `joomlaconnector5`
(Joomla 5.4 on PHP 8.3, port 8691, which has no PHP 8.4 image: it only shows that the door says nothing there). The images only unpack Joomla; the script installs it with the command
line installer (`admin` / `Connector-Pass-1234`, a throw-away password of the test sites). They are sites of their own: the Joomla sites of the migration tests are the baseline of
those tests. The test mounts the volume of the first at `/var/www/html` of the tools container, as `run.sh` does, and installs the ZIP with `cli/joomla.php extension:install` as the
user of the web server; the installer of Joomla unpacks next to the ZIP, so the directory of the ZIP must be writable for that user.

## What is seeded

`threadsafe_fixture` stores the shop domain the way real modules do: in a serialized option (with a nested JSON
string and an object), in a JSON option with escaped slashes, as a plain URL, as a bare host name, in a webhook
URL, in two tables (one with a language table) and in a generated file. Look-alikes that must **not** be rewritten
are included: a foreign domain, an e-mail address, a bare host name.

## Extending

- New problem cases: add SQL to `tests/fixtures/seed-problem-cases.sql` or data to the fixture module, remove the
  `THREADSAFE_SEEDED` configuration row (or recreate the source stack) and run `seed.sh` again.
- The end-to-end migration is `tests/Integration/DatabaseMigrationTest.php`: it starts `bin/threadsafe migrate
  prestashop9` as a real process against the clone. `FileMigrationTest` checks the files afterwards, and
  `MigratedSiteTest` (group `after-migration`, run in the second phase) checks the site over HTTP and against the
  `.htaccess` oracle.
- Other variants (SSL on, other table prefix, other PrestaShop version): change `PS_TAG`, `PS_ENABLE_SSL`,
  `DB_PREFIX` in `.docker/.env` and recreate the source stack with `docker compose down -v`.

## Tests that need only a database

Most step tests (`ReadSourceStateTest`, `DiscardCachesTest`, `UpdateConfigurationTest`, `ReplaceContentDomainsTest`,
`StepPipelineTest`) build a small fake PrestaShop (`tests/Support/ScratchShop.php`): a scratch database on the source
database server and a directory tree in the temp folder, both removed after each test. They need the `db` service and
`THREADSAFE_STACK=1`, but not the clone:

```bash
docker compose -f .docker/docker-compose.yml up -d --wait db
docker compose -f .docker/docker-compose.yml --profile tools run --rm -e THREADSAFE_STACK=1 tools vendor/bin/phpunit --testsuite integration --filter ReplaceContentDomainsTest
```

`DatabaseMigrationTest` migrates the real clone (the files of the target stack are mounted into the `tools` container
at `/shops/target`). It changes the target database, so it needs a fresh clone: `run.sh` always clones first.

## The domain inventory (phase 0 tool)

`tools/domain-inventory.php` is a read-only report of where a domain occurs in the database and the files of a PrestaShop. Run it inside the shop container (it has PHP 8.4 and `pdo_mysql`):

```bash
docker cp tools/domain-inventory.php threadsafe-dev-prestashop-1:/tmp/
docker exec threadsafe-dev-prestashop-1 php /tmp/domain-inventory.php --root=/var/www/html --domain=localhost:8190
```
