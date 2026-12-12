# Phase 19 - A backup on request: the interface for an update companion

Status: **concept (2026-12-11, asked for by the owner). Nothing is built, and nothing is to be built until the owner says so.** The decisions of section 7 are open.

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
| `profiles` | nothing | the profiles of this client: id, name, last usable backup (name, time, status) |
| `request` (profile, request id, reason, `maxAge`) | queues a backup; the same request id twice queues once | a job: `queued`, `running`, `done`, `failed`. With `maxAge`, a usable backup that is young enough is answered as `done` at once and nothing is made |
| `status` (job) | where no worker runs, does one tick of the work | state, progress, and for `done` the backup: name, time, size, status, encrypted or not, the address of its page |
| `hold` / `release` (backup) | pins a backup that this client requested; release removes only a pin that the client set | the new state |

`reason` is a short text for the list and the audit log, for example `before update: akismet 5.3 to 5.4`.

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
- A held backup is a pinned backup. At most 3 per profile can be held by clients, so that a stolen key cannot fill the storage.

An older ThreadSafe reads the source `request` as unknown and counts such a backup like any other. A pin is lost when a sidecar file is made again from the archive, as today.

### 3.5 Security

- Off until a client exists.
- A wrong signature gets the same "not found" as any address that does not exist. It never delays a signed request (the rule of docs/PHASE13.md 9.11).
- Per profile: one open request, and at least one hour between two backups that were really made.
- HTTPS only, except where the web interface already allows otherwise.
- Every call that changes something is written to the audit log with the name of the client.
- The web interface still holds no secret key. An encrypted backup is checked quickly only, so `done` means *written and complete*, not *proven restorable*. The companion must say it that way.

A stolen client key allows: seeing the names and backup times of the given profiles, making a backup per profile per hour, and holding three. It gives no access to the content of a backup.

### 3.6 What stays out

Restoring (over an existing installation is still not possible), downloading, notifications about updates, and anything that changes a site.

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

### 7.2 Open, with a recommendation

| # | Question | Recommendation |
|---|---|---|
| 1 | Signed requests or a bearer token? | Signed, as the agents: the code exists and the key never travels |
| 2 | Who goes first, a due schedule or a request? | The due schedule; a request waits |
| 3 | Own retention for requested backups, or the rules of the profile? | Own number, default 3 |
| 4 | Where are clients managed? | Command first, the page in work package 5 |
| 5 | May a client ask for more than one profile? | Yes, a list per client |
