# Phase 20 - Signed releases, and a hint that a newer one exists

Status: **planned (2026-12-25, asked for by the owner). Work packages 0 (the spike, section 8), 1 (the signature), 2 (the check in the update), 3 (signing a release), 4 (the hint), 5 (fetching) and 6 (proof and documentation) are done (section 9); 1.11.0 is the first signed release.** The decisions of 7.2 are settled (2026-12-25, every recommendation followed).

## 1. Goal and why

Updating an installation means downloading `threadsafe-X.Y.Z.zip` from GitHub only to upload it again, and nothing says that there is something to download. Some releases close security problems, so an installation should be able to say that it is behind.

The only check of the origin of a package is the SHA-256 that the person copies from the release page. It proves that the file arrived whole. It does not prove who made it: whoever can change the file on that page can change the sum next to it (docs/PHASE7.md, risk 7). ThreadSafe holds the passwords of the databases of its sites, so a package deserves a proof of origin, and a button that fetches one must not exist without it.

This phase takes up two things that phase 7 left for later (decision 2: a check for new versions; decision 3: signed releases). ThreadCare has built the same; its code is the model (`src/Release/Signature.php`, `Fetch.php`, `src/Update/NewestRelease.php` there).

## 2. What exists and what is missing

| Exists | Missing |
|---|---|
| Update from an uploaded or FTP-placed package, with password and second factor; `Update\UpdateRun` verifies SHA-256, manifest, version, data format, requirements | a signature; a public key in the program |
| `threadsafe update <zip> --sha256=...` | nothing (it stays as it is) |
| The release workflow publishes the release at once, on a tag | a step that signs before anyone sees the release |
| The page *System > Update* links to the releases and calls nobody | the newest version; fetching it |
| The trigger (`TriggerService`, command and address) | the daily question |

## 3. Design

### 3.1 The signature

- **Ed25519 with ext-sodium**, which ThreadSafe uses already for encrypted backups. The signed text is `ThreadSafe release\n<SHA-256 of the ZIP>\n`: the file can be hashed as a stream, and the first line keeps a signature from meaning anything else. The version and the program name are inside the ZIP (the manifest) and so are covered.
- `threadsafe-X.Y.Z.zip.sig` is an asset of the release: the signature in base64.
- The **public keys** are part of the program (`src/Update/`), a list: the key in use and a **spare** whose private half is stored apart and offline. If the first one is lost or leaks, the next release is signed with the spare and brings a new list; nobody has to touch an installation.
- The private keys are made once by `tools/signing-key.php`, encrypted with a passphrase, outside the repository. They are not on GitHub, not in the workflow and not on a web server.
- A build without a public key (a fork) keeps today's SHA-256 and has no fetch button.
- ThreadSafe has its own keys. It does not share one with another project.

### 3.2 Where the signature is required

- **Web interface** (upload, a file from `data/updates/`, fetch): the signature, instead of the typed SHA-256. The `.sig` is uploaded with the package, or lies beside it in `data/updates/`.
- **Command line:** `threadsafe update` keeps `--sha256`, without a signature. Whoever has a shell can change the program anyway. This is also the way out on a host without ext-sodium, for a package from before this phase, and for a lost pair of keys.
- **Going back** to the previous release (*Go back*, `--rollback`) is unchanged: it uses what is on the disk.
- A signed older package still verifies. It needs the box for an older version, as today.

### 3.3 The hint

- The trigger (both doors) asks `https://api.github.com/repos/stefanschulz/threadsafe/releases/latest` once a day, after a failure once an hour, with a time limit of 5 seconds, after its own work and only if time is left. Drafts and pre-releases are not in that answer.
- Only the tag is read, and only if it has the shape of a version. It is stored in `data/`; nothing else of the answer is used.
- The request carries no version, no address and no data of the installation beyond what any request shows GitHub: the address of the server.
- A newer version is shown on the overview and on *System > Update*, with a link to its notes that ThreadSafe builds itself. *System > Update* also has *Check now*, for installations without a cron call.
- Only an installation from a release asks (a clone is updated with Git).
- Setting `update.check`, on by default (decision 1 in 7.2). Where PHP may not open addresses (`allow_url_fopen`), the page says that it cannot look.

### 3.4 Fetching

*Get X.Y.Z* on *System > Update* asks for the password and the second factor, like an upload. It downloads the ZIP and its `.sig` from addresses made from the version (never from an answer), follows redirects only to `https`, stops at 32 MiB, and stores both in `data/updates/`. From there on it is the existing run in ticks, with one addition: the version in the manifest must be the one that was asked for. Nothing is switched without *Switch to X.Y.Z*. Nothing is ever installed by itself.

The action is in the audit log (`update.fetched`).

### 3.5 Releasing

1. The workflow creates the release **as a draft**, so that no installation hears of a version that the web interface would refuse.
2. The maintainer runs `php tools/sign-release.php <private key> X.Y.Z`. It downloads the ZIP of the draft, **compares it byte for byte with a build made locally from the tag** (section 8), signs, attaches the `.sig` and publishes the release. A difference stops it.
3. Without step 2 the release stays a draft. `AGENTS.md`, "Making a release", says so.

The comparison is what gives the signature its meaning. Without it the maintainer would vouch for whatever GitHub hands back.

The website that offers the connector updates reads the attachments of published releases; it sees a release when step 2 has run.

### 3.6 What stays out

- No automatic update, no mail about a new version.
- No signature for `threadsafe-install.php`, `threadsafe-restore.php`, `threadsafe-backup.php` or the connector archives. The update of an installation is what the signature protects.
- No fetching on the command line.
- No change to ThreadCare.

## 4. Work packages

| # | Package | Content |
|---|---|---|
| 0 | Spike | Is a build from the tag on the maintainer's machine file-identical to the workflow's (the autoloader of `vendor/` above all)? If not, how to make it so |
| 1 | The signature | `Update\Signature`, the list of public keys, `tools/signing-key.php`; unit tests |
| 2 | Verify in the update | `UpdateRun` and `UpdateController`: the signature in the web interface; the command unchanged |
| 3 | The release | the draft in `release.yml`, `tools/sign-release.php` with the comparison; `tools/test-release.php` signs with a key of its own, refuses a wrong signature and installs a signed package |
| 4 | The hint | `Update\NewestRelease`, the call in `TriggerService`, `update.check`, *Check now*, overview and *System > Update* |
| 5 | Fetching | `Update\Fetch` and the button |
| 6 | Proof and documentation | phase 7 of `run.sh` updates with a signed package on the fresh host; `docs/WEB.md` "Updating", `INSTALL.md`, `README.md`, `CHANGELOG.md`, `AGENTS.md`, a note in docs/PHASE7.md 3.5 |

The first release with a public key is installed as before (the old program checks the sum). From the release after it, the web interface asks for the signature.

## 5. Tests

- Unit: a signature that fits, one of another key, of the spare key, of a changed file, no `.sig`, no key in the build, no ext-sodium; the answers of GitHub (newer, same, older, not a version, nothing); redirects (to `http`, too many); a fetched package of another version.
- No test calls GitHub. Fetch and hint take the function that gets the address.
- `tools/test-release.php` and phase 7 of `run.sh` as in package 3 and 6. All three database servers, as always.

## 6. Risks

1. **The key is lost or leaks.** The spare (3.1). Both lost: the command line, or FTP.
2. **A release is forgotten as a draft.** The workflow says in its summary that the release waits for the signature.
3. **The local build differs without reason** and blocks signing (a new Composer or zlib version in the image or in the workflow). The tool then lists the files that differ and signs nothing; the image is brought up to date first.
4. **The host cannot reach GitHub.** No hint, no button that works; uploading stays.
5. **What the signature does not cover:** the maintainer's own machine and the repository. It protects the way from the signing to the installation.

## 7. Decisions

### 7.1 Settled

- Nothing is installed without a person (phase 7).
- The command line keeps the SHA-256.

### 7.2 Settled on 2026-12-25 (the owner followed every recommendation)

| # | Question | Decision |
|---|---|---|
| 1 | Is the daily question on or off by default? Phase 7 said off, because GitHub learns the address of the server | **On**, with the setting to switch it off: a hint that nobody switched on does not tell anyone about a security fix |
| 2 | Ed25519 with sodium, or ECDSA with openssl as ThreadCare does? | **Sodium.** ThreadSafe uses it already |
| 3 | Is the release a draft until it is signed? | **Yes** |
| 4 | A spare key from the start? | **Yes.** It costs one more key pair once |
| 5 | Version | **1.11.0** |

## 8. Findings of the spike

**Work package 0, 2026-12-25: a local build of a tag is byte-identical to the workflow's.** `git archive v1.10.0` into an empty directory, then in the `tools` container (PHP 8.4.25, Composer 2.11.1): `composer install --no-dev` and `php tools/build-release.php --version=1.10.0` with `SOURCE_DATE_EPOCH` set to the time of the tagged commit. All eight files that `SHA256SUMS` lists have the same sums as the published release, the `vendor/` autoloader inside the ZIP included.

For `tools/sign-release.php`:

- Comparing the SHA-256 of the two ZIP files is enough; a comparison file by file is needed only to say what differs.
- Build from `git archive` of the tag, not from the working tree: it has no uncommitted or untracked file and has the line endings of the repository.
- The archive has no `.git`, so `SOURCE_DATE_EPOCH` must be given.
- Build in the container. A build with a PHP on the Windows host was not tried.

One release was compared. A later difference of versions between the image and the workflow shows as a refusal to sign (risk 3).

## 9. As built

**Work package 1, 2026-12-25.** `Update\Signature` (sign and check), `Update\ReleaseKeys` (the list of public keys as a PHP constant; the owner made the key in use and the spare on 2026-12-25), `Build\SigningKey` (the encrypted file of a private key: Argon2id and XSalsa20-Poly1305), `tools/signing-key.php` (both key pairs at once, refuses the repository, existing files and a list that has keys) and `tools/lib-passphrase.php`; `tests/Unit/Update/SignatureTest.php`. Nothing uses the signature yet. The tool was tried in the container with piped input; the hidden input of a real terminal, on Windows through PowerShell, was not tried.

**Work package 2, 2026-12-25.** The check is in `Admin\UpdateController`, not in `Update\UpdateRun`, which is unchanged: the controller checks the signature of the file's SHA-256 and hands that sum to the run, which hashes the file again, so what is unpacked is what was checked. An uploaded package that is refused is removed. The form has the file field for the `.sig` instead of the SHA-256; a package in `data/updates/` needs it beside it. `FreshHostTest` gives the installed program a public key of its own and signs what it uploads (phase 7 of `run.sh`, run alone: green); `UpdateControllerTest` has the cases with and without keys. Differs from the plan: `INSTALL.md`, `docs/WEB.md` and `CHANGELOG.md` are done here, not in package 6.

**Work package 3, 2026-12-25.** The workflow creates the release as a draft and says so in its summary. `tools/sign-release.php` does the steps of 3.5; `--dry-run` sends nothing to GitHub and leaves the signature in `dist/sign/`. It was tried as a dry run with a throw-away key on the published 1.10.0: downloaded, built from the tag in the container, the same bytes, signed; a wrong passphrase stops it first. **Not tried until the first release after this:** the draft of the workflow, downloading from a draft, attaching the signature and publishing. Differs from the plan: a difference of the two packages is reported as such, without the list of files (both stay in `dist/sign/`); and `tools/test-release.php` checks the signature code and the keys of the built package, but installs no signed package - phase 7 of `run.sh` does that.

**Work package 4, 2026-12-25.** `Update\NewestRelease` (`data/update-release.json`), the setting `update.check`, the question at the end of `TriggerService::work()` and of an idle `call()`, the button and the hint on *System > Update* and the hint on the overview; `NewestReleaseTest`. No test calls GitHub; the real request was made once by hand in the container and named 1.10.0. The stack tests were not run for this package.

**Work package 5, 2026-12-25.** `Update\Fetch` and the action `fetch` of `Admin\UpdateController`; `FetchTest` and two cases in `UpdateControllerTest`. The download from GitHub was tried once by hand in the container with 1.10.0: the package arrived through the redirect; 1.10.0 has no `.sig`, so fetching a whole release can be seen only with the first signed one. Differs from the plan: the fetched package is stored as `data/updates/upload-....zip` like an uploaded one and the signature is not kept beside it.

**Work package 6, 2026-12-25.** The whole stack test (`tests/stack/run.sh`) on MariaDB 10.11 is green (22 groups), phase 7 with a signed package on the fresh host among them; MySQL 8.4 and MariaDB 11.8 were not run. `README.md`, `INSTALL.md`, `docs/WEB.md` and `docs/PHASE7.md` 3.5 say what the update does now. The page *System > Update* and the hint on the overview were looked at in a browser; the two buttons touched each other and are apart now (after the stack run; checked with lint, PHPStan and `UpdateControllerTest`).

**The first signed release, 1.11.0, 2026-12-25.** The workflow made the draft, the owner ran `tools/sign-release.php` (the build of the tag was the same as the package of the draft), which attached the signature and published. Checked afterwards on the published release: the files match `SHA256SUMS`, the signature fits with the keys in the program, and `NewestRelease` and `Fetch` found, downloaded and accepted it. An installation that fetches a release with the button was seen with the next one: the owner updated to 1.12.0 that way on 2026-12-25, and it worked.
