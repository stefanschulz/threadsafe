# Phase 19 - A backup on request: the interface for an update companion

Status: **in the build (the owner said to start on 2026-12-13; concept of 2026-12-11). All seven work packages are built and proven in Docker; it is released as 1.5.0 (prepared 2026-12-14), and ThreadCare calls it (its package 8, in its Docker stack; its notes of 2026-12-14 say a first update with a backup ran on a real site, with nothing unusual).** The decisions are settled (section 7, 2026-12-13).

## 1. Goal and why

Akeeba Panopticon was discontinued (announced 2026-12-08). The owner considers a **separate application** that watches many Joomla and WordPress sites and updates them by rule, with a fresh backup before each update. It is called **ThreadCare** (chosen 2026-12-12), and *the companion* in this text.

ThreadSafe gets **no update features** (decided 2026-11-11, unchanged). It only learns to answer another program that asks: *back up this profile now, and tell me how it went*.

The schedule of the companion must not depend on the schedule of ThreadSafe. So the companion decides **when**, and ThreadSafe does the backup.

**Done when:** a client with its own key can request a backup of a profile it was given, follow it to success or failure without any cron job of ThreadSafe running at that moment, and keep that backup from retention while a failed update is looked at.

## 2. What exists and what is missing

| Part | State |
|---|---|
| A backup run in ticks, from the browser, the command or the trigger; one backup at a time (`App\BackupService`) | exists |
| A detached worker where the host allows it (`App\WorkerLauncher`), one tick per request elsewhere (`App\TriggerService`) | exists |
| Backups of local sites and of sites behind a connector through the same run | exists |
| Signed requests with time, nonce and replay store (`Web\AgentSignature`, `AgentReplayStore`) | exists, used between ThreadSafe and its agents |
| Pinned backups that retention never deletes | exists, set by hand |
| An address that another program may call, with its own key | **missing** (`/cron/<secret>` only runs what is due) |
| A queue for requested backups | **missing** |
| Retention for backups made on request | **missing** |

## 3. Design

### 3.1 Clients

A **client** is a name, a secret and a list of profiles. It is made on the command line or on a page of the web interface, and the secret is shown once, as a pairing string. Without a client the addresses do not exist. Several clients may exist, and each can be removed.

A client may do exactly what section 3.2 lists. It can not download, delete, restore, change a profile or a schedule, see a profile it was not given, or learn any password or key.

### 3.2 Four calls

All are signed like a request to an agent. They live under `/api/`.

| Call | Does | Answers |
|---|---|---|
| `profiles` | nothing | the profiles of this client: id, name, the site (the address for a remote profile, the path for a local one), last usable backup (name, time, status) |
| `request` (profile, request id, reason, `maxAge`) | queues a backup; the same request id twice queues once | a job: `queued`, `running`, `done`, `failed`. With `maxAge`, a usable backup that is young enough, counted from its start, is answered as `done` at once and nothing is made |
| `status` (job) | where no worker runs, does one tick of the work | state, progress, and for `done` the backup: name, time, size, status, encrypted or not, the address of its page |
| `hold` / `release` (backup) | pins a backup that this client requested or was answered with through `maxAge`; release removes only a pin that the client set | the new state |

`reason` is a short text for the list and the audit log, for example `before update: akismet 5.3 to 5.4`.

A job ends as `done` for a backup with the status `ok`, `ok-with-warnings` (with the number of warnings) or `unverified`, and as `failed` for `faulty`.

A request that is not accepted (the limit of 3.5, an open request, a profile the client was not given) is answered with a reason code and a sentence.

### 3.3 Who does the work

A request must not wait for the next cron call: on some hosts cron is one HTTP GET a day.

- Where a worker can be started, `request` starts it, as the trigger does.
- Elsewhere every `status` call does one tick. The companion asks until the job ends, and that drives the backup. A cron job of ThreadSafe is then not needed for requested backups.
- One backup at a time stays. A request waits while another backup runs, and `status` says so.
- A request that nobody has asked about for a day is dropped, and so is one that has not started after a day.

### 3.4 Retention and holding

Requested backups would push the nightly ones out of `keep`. Therefore:

- The sidecar gets the source `request`, next to `manual` and `schedule`.
- Requested backups do not count towards `keep`. They have their own number in the profile, **3** by default.
- `maxAgeDays` and `maxBytes` apply to them as to all others, and the newest usable backup is never deleted.
- A held backup is a pinned backup. At most 3 per profile can be held by clients, so that a stolen key cannot fill the storage. Who holds a backup is recorded apart from the pin, so that a release never removes a pin that a person or another client set.

An older ThreadSafe reads the source `request` as unknown and counts such a backup like any other. A pin is lost when a sidecar file is made again from the archive, as today.

### 3.5 Security

- Off until a client exists.
- A wrong signature gets the same "not found" as any address that does not exist. It never delays a signed request (the rule of docs/PHASE13.md 9.11).
- Per profile: one open request, and at least one hour between two backups that were really made. Only a backup that was written counts: a failed one does not use up the hour.
- HTTPS only, except where the web interface already allows otherwise.
- Every call that changes something is written to the audit log with the name of the client.
- The web interface still holds no secret key. An encrypted backup is checked quickly only, so `done` means *written and complete*, not *proven restorable*. The companion must say it that way.

A stolen client key allows: seeing the names and backup times of the given profiles, making a backup per profile per hour, and holding three. It gives no access to the content of a backup.

### 3.6 What stays out

Restoring (over an existing installation is still not possible), downloading, notifications about updates, and anything that changes a site.

### 3.7 What the development of the companion showed (2026-12-13)

ThreadCare has built its side up to the backup (its docs/PHASE2.md). It knows a backup as `start`, `status`, `describe`, `hold` and `release`, asks with a `maxAge` of one hour, holds the backup of a failed update and releases it when a person has ticked the failure off. Five points were missing or unclear in the design; they were settled as decisions 6 to 10 of section 7.2 and are part of the design above.

| Point | Why it matters |
|---|---|
| With `maxAge` the answer may be a nightly backup, but a client may hold only one that it requested (3.2) | The backup of a failed update could not be kept |
| `profiles` answers id, name and last backup, nothing about the site | With the wrong profile chosen, a site is updated behind the backup of another one, and nobody notices |
| No answer is defined for a request that is not accepted (limit, open request, profile not given), nor whether a failed backup counts for the hour | The companion must tell a person why nothing was updated |
| `done` answers "with its status", but not which statuses end in `done` | The companion goes on or stops by `done` and `failed` |
| It is not said from when `maxAge` counts | The backup holds the state of the site when it began |

Not a matter of this phase, but to be said by the companion: a restore goes into an empty directory and an empty database (docs/RESTORE.md), also after a failed update.

## 4. Work packages

| # | Content |
|---|---|
| 1 | Clients: store, command (`api client add`, `list`, `remove`), pairing string |
| 2 | The signed addresses `profiles`, with replay store and audit |
| 3 | The queue, `request` and `status`, worker and tick |
| 4 | Source `request`, its retention, `hold` and `release` |
| 5 | The web interface: the clients, the source and reason in the list of backups |
| 6 | Docker proof: a script as client, one profile with a worker and one in ticks, a local and a remote profile |
| 7 | Documentation (`docs/API.md`, WEB.md, SCHEDULE.md) |

**Work package 1, as built** (2026-12-13): `Api\ApiClientStore` keeps the clients in `data/api-clients.json` (mode 0600, locked), `Cli\ApiCommand` is `threadsafe api client add NAME --profile=ID ... --url=ADDRESS | list | remove NAME`, and `Api\ApiPairing` makes the pairing string `tsc1:<base64url of {"v":1,"url":...,"client":...,"secret":...,"fp":...}>`. Its prefix differs from the agent's `ts1:`. `url` is given on the command line, because ThreadSafe does not know under which address it is reached; the calls will be below it under `api/`. The profiles are not in the string: the client asks for them. A client is not changed in place: another list of profiles or a new secret means remove and add. Adding and removing is written to the audit log. `src/Api` is part of the web interface and left out of the restore tool, the backup tool and the installer.

**Work package 2, as built** (2026-12-13): `GET api/profiles` (`Api\ApiEndpoint`, routed by `Admin\Kernel`). A request carries the headers of an agent request (`X-ThreadSafe-Time`, `-Nonce`, `-Signature`, `Web\AgentSignature`) and `X-ThreadSafe-Client` with the client's name; the signature covers the method, the path and query as sent, the time, the nonce and the body. Every answer holds `"api": 1`; a time is UTC, `YYYY-MM-DDTHH:MM:SSZ`. Errors of a signed request are JSON with `error` and `message` (`clock`, `replay`, `unknown`, `method`, `failed`). Without a client, or without a good signature, the answer is that of an address that does not exist; refused requests are noted in `throttle/api.log`, slowed down, and make no signed request wait. The nonces are in `data/api-nonces`. A profile that was deleted or cannot be read is left out of the answer. Two points the design did not say: like the trigger address, the API works while the web interface is switched off (it exists only while there is a client); and plain http is answered to a client that was made with an `http://` address (or from the machine itself), to no other. Where the web server cannot rewrite addresses, the client is made with `--url=https://host/path/index.php/`. Tried behind the Apache of the service `web`; the stack proof is work package 6.

**Work package 3, as built** (2026-12-13): `POST api/request` with a JSON body `{"profile", "requestId", "reason"?, "maxAge"?}` and `GET api/status?job=ID`. Both answer the job: `job`, `profile`, `requestId`, `state`, `progress` while it is open, `backup` once there is one (`name`, `time`, `size`, `status`, `warnings`, `encrypted`, `page`: the path below the address of the web interface), and `error` with `message` for `failed` (`failed`, `faulty`, `unknown-profile`, `not-started`, `dropped`, `client-removed`). Refusals: `unknown-profile` (404), `bad-request` (400), `open-request` (409), `too-soon` (429, with `retryAfter` and the header `Retry-After`), `unknown-job` (404). `requestId` is up to 64 of `A-Z a-z 0-9 _ . -`; asking again with it answers the same job. The reason is cut to one line of 200 characters. The hour of 3.5 counts from the start of the last backup that was made on request (nightly ones do not count; a faulty one was written and does). The jobs are in `data/api-jobs.json` (`Api\ApiQueue`); an ended one is kept 30 days.

The work is done by `App\TriggerService`, so there is one place that runs backups unattended: what is going is finished first, then what is due, then the queue. `request` starts a worker where one can be started; `status` does what a call of the trigger address does (which includes a due schedule, so a request cannot wait for a cron job that does not exist), without noting a heartbeat. `threadsafe cron` and the address work off the queue as well. Until work package 4 a requested backup is recorded like a manual one and counts for retention. Known: a worker that `request` started notes its heartbeat as the command does, so the System page can take it for a working crontab (to be settled in work package 5). Tried behind the Apache of the service `web`, with a worker and in ticks, with a local profile; a remote profile is not tried.

**Work package 4, as built** (2026-12-13): a requested backup has the source `request` in its sidecar file (for a remote profile ThreadSafe writes it after the fetch). Retention: such backups do not count towards `keep`; `retention.keepRequested` (default 3, `profile edit --keep-requested=N`, no field in the web forms yet, which keep it) limits them; `maxAgeDays` and `maxBytes` apply to all. The limit of the requested ones also applies to a profile without any rules, and then without a go-ahead, after each backup; it removes no other backup and no leftovers. `POST api/hold` and `api/release` with `{"profile", "backup"}` answer `profile`, `backup`, `held`, `pinned`; refusals: `unknown-backup` (404), `not-yours` (403), `hold-limit` (409: three held backups of a profile, all clients together). Who holds is in `data/api-holds.json` (`Api\ApiHolds`, `ApiHolding`): a release keeps the pin while another client holds, or if a person pinned it before or afterwards; unpinning by a person ends the holds; `api client remove` releases what the client held. A client can hold what a job of its own names, so for as long as the job is kept (30 days).

**Work package 5, as built** (2026-12-13): the section *API* of the System page (`Admin\ApiClientController`): the clients, a form for a new one (name, profiles, the address, prefilled from the request), the pairing string shown once, and removal. The list of backups marks a requested one "(on request)" with the client and the reason; both come from the job, so they are gone after 30 days while the mark stays. The page of a backup names "a program, through the API". A worker that a request or a `status` call started gets `THREADSAFE_REQUESTED=1` and notes no heartbeat, so the System page does not take it for a working crontab. Looked at in a browser (dark scheme only; the contrast audit was not run).

**Work package 6, as built** (2026-12-13): `tests/Integration/ApiStackTest.php` (group `api`, phase 4k of `run.sh`). The test is the client: signed calls to the service `web` (Apache, 5 s / 64 MB), for a local profile (a directory and the database of the seeded shop) and a remote one (the agent of the backup tool on the seeded WordPress 7, installed, paired and removed by the test), each with a worker and in ticks: `profiles`, a wrong secret, `request`, the same `requestId` again, `status` until done, the source `request`, no heartbeat, `hold`, `release`, and `maxAge`. Green on MariaDB 10.11, MySQL 8.4 and MariaDB 11.8, the test class alone, and on 2026-12-14 in the whole `tests/stack/matrix.sh`, which passed on all three. That run needed two fixes of the tests themselves: phase 1 of `run.sh` now leaves out the connector groups, and the test of a killed trigger kills it only once a file of the dump exists.

**Work package 7, as built** (2026-12-13): the user guide `docs/API.md` (setup, calls, jobs, holding, refusals, how a call is signed), in the release package; `docs/WEB.md`, `docs/SCHEDULE.md`, `README.md` and `CHANGELOG.md` updated.

## 5. Tests

Unit tests for the signature checks, the limits, the queue and the retention rules. In the stack: a request behind the Apache with limits of 5 s and 64 MB, followed to the end by `status` calls only, with no trigger running.

## 6. Risks

| Risk | Answer |
|---|---|
| A big or remote site takes hours | The companion has a time limit and skips the update; the backup goes on |
| A request meets the nightly schedule | One at a time; the companion waits |
| A second door into the web interface | Off by default, four calls, nothing that reveals content |
| The format becomes a promise to other programs | The calls carry a version number from the start |

## 7. Decisions

### 7.1 Settled

- No update features in ThreadSafe (2026-11-11).
- The companion decides the time of a backup, not the schedule of ThreadSafe (2026-12-11).
- Restoring stays a task of a person (2026-12-11).

### 7.2 Settled on 2026-12-13 (the owner followed every recommendation)

| # | Question | Decision |
|---|---|---|
| 1 | Signed requests or a bearer token? | Signed, as the agents: the code exists and the key never travels |
| 2 | Who goes first, a due schedule or a request? | The due schedule; a request waits |
| 3 | Own retention for requested backups, or the rules of the profile? | Own number, default 3 |
| 4 | Where are clients managed? | Command first, the page in work package 5 |
| 5 | May a client ask for more than one profile? | Yes, a list per client |
| 6 | May a client hold a backup that `maxAge` answered with but that it did not request? | Yes: it may hold what it was answered with; the limit of 3 stays |
| 7 | What does `profiles` say about the site? | The address for a remote profile, the path for a local one |
| 8 | How is a request refused, and does a failed backup count for the hour? | A reason code and a sentence; only a backup that was written counts |
| 9 | Which backup statuses end a job as `done`? | `ok`, `ok-with-warnings` (with the number of warnings) and `unverified`; `faulty` ends as `failed` |
| 10 | From when does `maxAge` count? | From the start of the backup |
