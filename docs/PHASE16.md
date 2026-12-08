# Phase 16 - A source of finished archives: pull the built-in backup of another tool over SFTP (first user: AzuraCast)

Status: **rejected (2026-12-04, decided with the owner; nothing was built, no spike ran).** Kept as the record of the idea and of why it was dropped, see section 10. Written from the owner's request and from the state of the radio server on 2026-12-04; the first version of this plan did not read the code of this repository; on 2026-12-04 the parts it names were read (`SiteProfile`, `RemoteBackupRun`, `AgeSealer`, `Postproc`, `BackupName`, `Verifier`, `composer.json`) and the plan was corrected (section 8, finding 1). What a spike must still confirm is marked **to check**. Companions: [PHASE13.md](PHASE13.md) (the central side and the agent: the reason for a central instance), [PHASE15.md](PHASE15.md) (the same argument, a backup on the host it protects is the weak point), [CONCEPT.md](CONCEPT.md) ("A remote source (idea, not planned)" and the later `Postproc` engine for SFTP), [SCHEDULE.md](SCHEDULE.md), [ENCRYPTION.md](ENCRYPTION.md).

## 1. Goal and why now

The owner runs a web radio on **AzuraCast** (a Docker application with its own database inside the container, see section 9). AzuraCast makes a good backup of itself (database and settings, optionally the media) as one ZIP. Those ZIPs lie on the server they protect. The owner wants them **taken off the server**, kept, checked and encrypted by a central ThreadSafe, the way PHASE13 does for WordPress sites.

AzuraCast is **not a website type** of ThreadSafe (PrestaShop, Joomla, WordPress, generic) and cannot be: its database is not reachable the way `pdo_mysql` access in the site types expects, and its own backup is the consistent one. So ThreadSafe must not make a second backup of AzuraCast. It must **fetch the archives the tool already made**. The built-in backup is used, not bypassed.

**Done when:** a profile of the new kind `archive-source` pulls every new ZIP from a remote directory over SFTP with a read-only account, verifies it, encrypts it with `age`, applies the retention rules of the profile, runs from the schedule, and `verify` proves the newest copy. Proven in Docker first (section 5), then against the radio server.

## 2. What exists and what is missing

| Part | State |
|---|---|
| Central instance: profiles, schedule, retention, `verify`, web interface | done (README, PHASE4, PHASE8) |
| Encryption in the format of `age`, public keys on the host, secret key elsewhere | done (ENCRYPTION.md); **a finished ZIP can be encrypted as a file:** `AgeSealer::encryptFile($source, $target, $recipients)` and `sealStream()` exist (read 2026-12-04; spike 5 only has to prove it on a real AzuraCast ZIP) |
| Remote access through the agent over signed HTTPS | done for WordPress and PrestaShop; **not usable here**: the radio host has no PHP site to put an agent in |
| A profile that is not a site (no path, no database) | **exists since phase 13:** a remote profile (`SiteProfile::isRemote()`, the block `remote`, `RemoteSettings`) has no path and no database, and `RemoteBackupRun` already lists, pulls with resume and a check by SHA-256, stores, finishes and applies the retention. The new source is **a second kind of that block**, not a new top-level type (3.1) |
| The catalog accepts a foreign archive | **missing:** `BackupName` wants `<profile>_<YYYYMMDD-HHMMSS>_<8 hex>` with the endings `zip.age`, `zip` and `json`, and `Verifier` compares a ThreadSafe manifest (counts, the parts it names) with the sidecar file; an AzuraCast ZIP has neither. The pull stores it under such a name and writes the sidecar file itself, and `verify` gets a branch of its own for this kind (3.4) |
| An SFTP client | **missing**: `composer.json` requires only `php`, `ext-json`, `ext-mbstring` and `ext-pdo` (checked 2026-12-04); `phpseclib` would be the first library, and it must not enter `threadsafe-restore.php`, `threadsafe-backup.php` or the installer (`RestoreBuilder`, `InstallBuilder`) |
| `Postproc` | **does not fit:** it runs after the project's own backup and is the hook for the way out (an export); a pull is the other direction |
| State of "which remote file was already pulled" | **missing** |
| Documentation, a Docker stack service with an SSH server, tests | **missing** |

## 3. Design

### 3.1 A source profile, not a site profile

`profile add radio --source=sftp://backupsat@host:22/srv/azuracast-backups --pattern='*.zip' --identity-file=... --host-key=SHA256:... --storage=/var/backups/threadsafe/radio`. It is a **remote profile of the kind "archive source"** (the block `remote` gets a `kind`; `--source` takes the place of `--pairing-file`, as `profile add` already treats the two as the two ways to make a remote profile) and keeps the website type `remote`. It has no `--path`, no database, no restore target. The commands `backup`, `verify`, `profile test` and the schedule keep their names; for this type `backup` means "pull what is new".

### 3.2 What one run does

1. Connect, check the **pinned host key** (a mismatch stops the run; no silent trust on first use), list the directory.
2. Take the files that match the pattern and are **not yet in the state file** (name, size, modification time).
3. **Skip a file that may still be written.** AzuraCast writes the ZIP while it runs. A file counts as complete only when its size is the same in two listings at least 60 seconds apart *and* it is older than 2 minutes (decision 7.2 (3); spike 3 shows how AzuraCast names and finishes its files).
4. Download to a temporary name, resumable by offset, in blocks, never the whole file in memory.
5. Check it: size as listed, the ZIP opens and its central directory is readable, SHA-256 of the plaintext is recorded.
6. Encrypt with `age` for the profile's public keys, write the archive and a small manifest (original name, source, size, SHA-256 of the plaintext, time of the pull, tool version), remove the temporary file.
7. Record the file in the state, apply the retention of the profile (the existing rules).

The run **never changes or deletes anything on the source.** The account cannot (3.5).

### 3.3 Why encrypt a file that is already a backup

The AzuraCast ZIP holds the database: account names, password hashes, API keys, settings. On the source it lies in clear. On the central side it must not. Encryption is applied **after** the pull and **before** the file is kept; the secret key is never on the central host (as in ENCRYPTION.md).

### 3.4 Verify and restore

`verify` decrypts with an identity file, checks the manifest and the ZIP. It cannot be the `Verifier` of the project's own archives unchanged (section 2: the manifest of a backup counts files, tables and parts that a foreign ZIP does not have): this kind gets its own check, which compares the SHA-256 of the plaintext with the one recorded at the pull and reads the central directory of the ZIP. **ThreadSafe does not restore AzuraCast.** `restore` for this type prints what to do: decrypt, copy the ZIP to the server, and hand it to AzuraCast's own restore (**to check** against the AzuraCast documentation: the utility script `docker.sh` has a restore command). A restore that was never tried is not a backup, so the field test (work package 6) includes one real restore into a second AzuraCast.

### 3.5 The account on the source: read-only and nothing else

Not a code topic, but part of the user guide and of "done": a dedicated account (for example `backupsat`), key login only, no password, listed in `AllowUsers`, in the group that may read the directory, and in `sshd_config`:

    Match User backupsat
        ForceCommand internal-sftp -R
        AllowTcpForwarding no
        X11Forwarding no
        PermitTTY no

`internal-sftp -R` makes the session read-only. As a second wall the directory must not be group-writable: the container writes as its own user (owner), the group only reads, so mode `2750` instead of `2770`. The **central test** (`profile test`) tries to detect a writable account and says so (a warning, not an error).

### 3.6 The SFTP client

Options: `phpseclib` (pure PHP; works where ThreadSafe runs without shell, shared hosting included), the `ssh2` extension (rarely installed), or the `sftp` binary through `proc_open` (not recommended: AGENTS.md says not to rely on `exec` / `proc_open`, which shared hosts often disable; where a child process is started anyway, its standard input is `/dev/null` and its environment is cleaned). Recommendation in 7.2 (1): `phpseclib`, loaded only by profiles of this type, so everything else stays free of the dependency. CONCEPT.md names its costs: slow for many small files (not our case: a few large ZIPs), credentials in the instance (a key file in the workspace, mode 0600).

### 3.7 Where ThreadSafe must run

The central instance needs **outbound port 22** to the radio server. Many shared hosts block it. Spike 2 settles this on the owner's central host before anything else is built. If it is blocked, this phase is replaced by the agent route over HTTPS (a tiny HTTP front on the source host); that is a different design and not planned here.

### 3.8 Media, left out of the first cut

The radio's media files are large and change little. The AzuraCast backup is made **without** media on purpose (a ZIP with media is as big as the library). A mirror of a directory (new and changed files, no deletions) is a second, larger feature with its own state and retention. It is **not** part of this phase (decision 7.2 (4)); work package 7 only keeps the door open.

### 3.9 Security

A central host that holds the private key of the read-only account can read the source's backups (clear ZIPs). The key is kept mode 0600 in the workspace, not in the web root, never in logs or command lines (AGENTS.md: passwords only as `--...-file` or environment). The account has no other rights. A pinned host key defeats a man in the middle. A stranger who can reach the SSH port can try the key login: `fail2ban` on the source is expected.

**The source is not trusted by the central side** (the rule of `docs/PHASE13.md` 9.11 for a site with an agent applies here too): what the listing says is cut at what the run asked for (a limit on the number of entries and on the size of one file, set in the profile); a name that does not match the pattern, holds a path separator or `..`, or is not a regular file (a link, a directory) is skipped and reported, never fetched; the file is stored under a name that the pull makes itself (3.2 step 6), never under the one the source gave; the ZIP is checked at its central directory and never unpacked on the central host.

## 4. Work packages

0. **Spikes** (section 6).
1. Source interface and the `sftp` engine behind it; profile fields; the state file; `profile add`/`edit` for the new type.
2. The pull run (3.2): listing, completeness check, resumable download, ZIP check, encryption, manifest.
3. Retention, schedule and `verify` for the type; `restore` prints the hand-over text (3.4).
4. Web interface: the profile form fields, the test button (connect, host key, listing, count of readable files, warning when the account is writable).
5. Tests: unit tests with a fake SFTP source; the Docker stack service (section 5) with an OpenSSH server, a read-only account, sample ZIPs, a half-written file, a 1 GB file; `composer check` green (PHPStan level 8).
6. Documentation (a section in BACKUP.md or CONNECTOR.md, the source-server guide of 3.5, README, AGENTS, CHANGELOG) and the **field test** on the radio server, including one real restore.
7. Optional, own phase later: the media mirror (3.8).

## 5. Infrastructure for local development and tests (Docker)

A new service in the test stack (profile `sftpsource`): an OpenSSH server with `internal-sftp -R` for a test account, a pinned host key, and a directory of fixtures: a small valid ZIP, a ZIP that is cut off, a file that grows while it is listed, a 1 GB file. The same service proves the "account is writable" warning with a second account.

## 6. Spikes (work package 0)

1. **phpseclib on PHP 8.4** against that server: key login with and without passphrase, host key check, a resumed download of 1 GB with constant memory, behaviour on a dropped connection.
2. **Outbound port 22** from the owner's central host to the radio server: open or blocked.
3. **How AzuraCast finishes its files:** the name of a nightly backup (the manual one was `manual_backup_YYYYMMDD_HHMM.zip`), whether it is written under another name first, and how long writing takes with a real library. Decides the completeness rule of 3.2.
4. **Where a source profile fits** in `src/`: answered by reading (section 8, finding 1): as a kind of the remote block, next to `RemoteBackupRun`; `Postproc` does not fit. The spike is now a small one: a throw-away profile of that kind through `ProfileStore`, `profile list` and `profile test`, and what the web pages show for it.
5. **Encrypting a finished file** with `AgeSealer::encryptFile()` on a real AzuraCast ZIP (one of 1 GB), constant memory, and read back with the real `age` tool.

## 7. Decisions

### 7.1 Settled (by the request)

- The built-in backup of AzuraCast stays and is the source; ThreadSafe does not make a second one.
- The copy that is kept off the server is encrypted and handled by the central retention rules.
- Access is by a read-only account on the source.

### 7.2 Open (my recommendation first)

1. **SFTP client:** `phpseclib`, loaded only by this profile type. Alternative: the `sftp` binary. The extension `ssh2` is not assumed.
2. **Host key:** pinned fingerprint in the profile, a mismatch stops the run. Alternative (not recommended): trust on first use.
3. **A finished file:** size unchanged across two listings at least 60 seconds apart and older than 2 minutes. Alternative: wait for a marker file, if AzuraCast offers none this stays as is.
4. **Media in this phase:** no (3.8).
5. **Name of the kind:** `archive-source`, a kind of the remote block (3.1), so that later sources (another SFTP directory, S3) fit under the same name with a `--source` URL.
6. **Retention defaults for this type:** the existing defaults; the radio's own ZIPs are small, so a long history is cheap.
7. **Is this ThreadSafe's job?** README and CONCEPT describe a backup and migration tool for PHP web applications; this is the first feature that backs up nothing of a website. Recommendation: yes, as a small, clearly named exception, because it is the same central instance, the same encryption and the same retention, and the radio's own backup is the consistent one. The owner decides.

## 8. Findings

1. **The plan read against the code (2026-12-04, by reading only; no spike has run).**
    - A profile without a path and without a database exists (phase 13): `SiteProfile::isRemote()`, `RemoteSettings`, `RemoteBackupRun` (list, pull with resume and SHA-256, store, finish, retention). The new source is a kind of that block, not a new top-level type; section 2, 3.1 and decision 7.2 (5) say so now.
    - `AgeSealer::encryptFile()` and `sealStream()` encrypt a finished file; the question of section 2 is answered, spike 5 proves it on a real ZIP.
    - `Postproc` runs after the project's own backup and is the hook for an export; it does not fit a pull.
    - `composer.json` requires no library; `phpseclib` would be the first, and it stays out of the three single-file tools.
    - **Underestimated:** the catalog and `verify`. `BackupName` and `Verifier` know only the project's own archives (name pattern, endings, a manifest with counts and parts); the pull must store the foreign ZIP under a name of that pattern and write the sidecar file, and `verify` needs a branch of its own (3.4). The web pages and `restore` must show a hand-over text for this kind instead of the restore wizard.
    - **Missing in the first plan:** the rules of distrust for a source (3.9).
    - **Open for the owner:** whether a feature that backs up nothing of a website belongs in ThreadSafe (7.2 (7)); where the central host is and whether it may reach port 22 (spike 2, the plan's section 9).
2. The spikes have not run.

## 9. The source as it stands (2026-12-04, for the user guide and the field test)

- AzuraCast 0.24.1, Stable release channel, Docker, in `/var/azuracast` on Ubuntu Server 24.04 LTS. The Docker file `docker-compose.override.yml` mounts the host directory `/srv/azuracast-backups` over the container's backup directory.
- The nightly backup (without media, seven copies kept) is set in the AzuraCast administration. One manual backup of an empty station was about 12 KB.
- The container writes as user ID 1000 (the AzuraCast default; on this server that ID belongs to a person's login by accident), the directory is mode `2770`, group `radiobackup`, new files get that group (set-group-ID) and mode `644`. **To change for the read-only account:** mode `2750` (3.5), then confirm in the next nightly run that AzuraCast can still write there.
- SSH on the server: key login only, named accounts, `AllowUsers` lists them; the pulling account has to be added there.
- Not decided: where the central ThreadSafe runs (spike 2).

## 10. Decision: rejected (2026-12-04)

The owner dropped the phase. **Why:** a source of finished archives makes ThreadSafe a collector of other tools' archives, not a backup tool: it would back up nothing of a website itself and restore nothing itself, and it would bring the first library (`phpseclib`), a second kind of catalog entry (a foreign ZIP without the manifest of a backup) and a `verify` of its own for one application. That is beside the task of the project (CONCEPT.md: backup and migration of PHP web applications).

**What to do instead for the radio server:** AzuraCast keeps making its own backup; a cron job on a second machine copies the new ZIPs (`rsync` or `rclone` over SSH with a read-only account, optionally encrypted with `age`), and the old ones are removed there with `find -mtime`. The read-only account of section 3.5 and the facts of section 9 stay useful for that.

**Update 2026-12-06 (what was actually set up):** the owner chose the simplest form: the ZIPs are fetched **by hand** (SFTP client, at least weekly); no second machine, no read-only account `backupsat`, and the directory stays at mode `2770`, group `radiobackup`. AzuraCast's own scheduled backup was skipped on the first night because a manual backup had run within the last 24 hours (a documented behaviour as quoted by the owner from an old ticket, not verified here). The backup is therefore made by a cron job on the radio host (`/etc/cron.d/azuracast-backup`, daily 03:00 UTC, `azuracast_cli azuracast:backup --exclude-media`, `auto_*.zip` older than 7 days removed); the AzuraCast setting is off. Without `--exclude-media` the ZIP holds the music library (about 400 MB for the test library); the library itself is **not** backed up by this job.

**If the idea comes back:** the honest form is not a pull of whatever lies in a directory but a satellite in the sense of phases 13 and 15 (a driver on the host that starts the application's own backup, a forced SSH command with `start`, `status`, `list` and the read of a part, and a second counterpart next to `AgentClient` in `RemoteBackupRun`). It would still restore nothing itself and still need the catalog and `verify` work of section 8, finding 1, so it needs a reason that this plan did not have. The findings of section 8 hold what that work would be.
