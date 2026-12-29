# The API: a backup on request

Another program can ask ThreadSafe for a backup of a site and wait for it, for example an application that updates sites and wants a backup first. That is all the API
does. It cannot download, delete or restore a backup, change a profile or a schedule, or read a password or a key. Why it is built this way: [PHASE19.md](PHASE19.md).

## 1. Set it up

A **client** is a name, a secret and a list of profiles. Without a client the addresses below `api/` do not exist.

In the browser: **System > API**, choose a name, the profiles and the address of the web interface as the client reaches it, then **Make the client**. Or in a shell:

```bash
php bin/threadsafe api client add companion --profile=shop --profile=blog --url=https://backup.example.org/
php bin/threadsafe api client set companion --profile=shop --profile=blog --profile=wiki
php bin/threadsafe api client list
php bin/threadsafe api client remove companion
```

The **pairing string** (`tsc1:...`) is shown once. It is as secret as a password; enter it in the client. It holds the address, the name of the client, its secret and
a fingerprint of the secret, which the list shows too. Which profiles a client may ask about can be changed afterwards (*Change profiles* beside the client, or `api client set`, which takes the whole new list): its pairing stays, and the client gets the new list with its next `api/profiles` (in ThreadCare: *Read profiles again*). A profile taken away is closed to it at once: the backups of it that the client held are released, and a requested backup that has not started yet fails with `unknown-profile`. To change the address or the secret, remove the client and make a new one.

The address should be `https://`. A client that was made with an `http://` address may call unencrypted.

The web interface does not have to be switched on for the API.

## 2. The calls

| Call | Method | Sends | Answers |
|---|---|---|---|
| `api/profiles` | GET | nothing | `profiles`: for each `id`, `name`, `site` (the address of a remote profile, the path of a local one) and `lastBackup` (`name`, `time`, `status`, or null) |
| `api/request` | POST | `profile`, `requestId`, optional `reason` and `maxAge` | a job |
| `api/status?job=ID` | GET | nothing | the job |
| `api/hold` | POST | `profile`, `backup` | `profile`, `backup`, `held`, `pinned` |
| `api/release` | POST | `profile`, `backup` | the same |

Bodies and answers are JSON; every answer has `"api": 1`.

### A job

| Field | |
|---|---|
| `job`, `profile`, `requestId` | what was asked |
| `state` | `queued`, `running`, `done`, `failed` |
| `progress` | a sentence, while `queued` or `running` |
| `backup` | when `done`: `name`, `time` (UTC, when the backup began), `size` in bytes, `status` (`ok`, `ok-with-warnings`, `unverified`), `warnings`, `encrypted`, `page` (its page, relative to the address of the web interface) |
| `error`, `message` | when `failed`: a code and a sentence |

- `requestId` is chosen by the client: 1 to 64 of `A-Z a-z 0-9 _ . -`. Sending the same one again answers with the same job, so a call that got no answer can simply be repeated.
- `reason` is one line of up to 200 characters. It is written to the audit log and shown in the list of backups, for example `before update: akismet 5.3 to 5.4`.
- `maxAge` is a number of seconds: a usable backup that began no longer ago than that answers as `done` at once, and nothing is made. Without it, or if there is none that young here, a new backup is made, also of a site with an agent: what an earlier transfer left on the site is not taken for it, and a backup that was already being made there is finished and followed by a new one.
- `done` means *written and complete*, not *proven restorable*: the web interface holds no secret key, so an encrypted backup is checked quickly only. Say it that way to people.
- A restore goes into an empty directory and an empty database ([RESTORE.md](RESTORE.md)), also after a failed update.

### Waiting

Call `status` until the state is `done` or `failed`, for example every few seconds. A request whose process was ended before it could note its backup is put right by a later call, five minutes on. **Keep calling:** where the host cannot start a worker, each call does one step of the
backup. A cron job of ThreadSafe is not needed for requested backups. One backup runs at a time; a request waits for another one. A request that has not started after a
day, or that nobody asked about for a day, is dropped. An ended job is forgotten after 30 days; of the jobs that `maxAge` answered without making a backup, the newest 100 per client and profile are kept.

`failed` has the codes `failed` (the log of the host says why), `unknown-profile`, `not-started`, `dropped`, `faulty`, `client-removed` and `inactive-profile` (the profile was switched off before the backup began). With `faulty` the backup was written, but its check found it faulty: the answer holds `backup` too, and it counts for the limit of one backup an hour. `client-removed` means the client was removed while the request was open; its own calls are not accepted any more.

### Holding a backup

A held backup is pinned: retention never deletes it. A client can hold a backup that a job of its own made or was answered with, at most **3 per profile** for all
clients together. `release` removes only the pin that clients set: it stays while another client holds the backup, or if a person pinned it. A person who unpins it ends the
holds. Removing a client releases what it held. Release what you do not need any more; because the job is forgotten after 30 days, hold within that time.

### Refusals

A refused call answers with `error`, `message` and, where waiting helps, `retryAfter` in seconds (also the `Retry-After` header).

| Status | `error` | |
|---|---|---|
| 400 | `bad-request` | a field is missing or wrong, or the `requestId` was used for another profile |
| 403 | `clock` | the clocks differ by more than 120 seconds; `hostTime` says what the host thinks |
| 403 | `replay` | this nonce was seen before |
| 403 | `not-yours` | `hold` of a backup the client did not ask for |
| 404 | `unknown` | there is no such call |
| 404 | `unknown-profile`, `unknown-job`, `unknown-backup` | not there, or not for this client |
| 405 | `method` | GET instead of POST, or the other way round |
| 409 | `open-request` | a request for this profile has not ended |
| 409 | `inactive-profile` | the profile is inactive: no backup is made of it (`docs/WEB.md`, "Inactive sites") |
| 409 | `hold-limit` | clients hold 3 backups of this profile already |
| 429 | `too-soon` | at most one backup an hour is made on request; only a backup that was written counts |

A call without a valid signature gets the same "Not found" (404, plain text) as any address that does not exist.

## 3. Signing a call

Every call carries four headers:

| Header | |
|---|---|
| `X-ThreadSafe-Client` | the name of the client |
| `X-ThreadSafe-Time` | the time, in seconds since 1970 |
| `X-ThreadSafe-Nonce` | new for every call: 16 to 64 of `A-Z a-z 0-9 _ -` |
| `X-ThreadSafe-Signature` | see below |

The signature is HMAC-SHA256 with the secret (the text as it is in the pairing string) over these six lines, joined with `\n` and without one at the end, encoded as
base64url without `=`:

```
TS1
GET
/backup/api/status?job=0123456789abcdef01234567
1765620000
9f2c41d07a6b4e1c8d3a5b60
e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855
```

That is: `TS1`, the method, **the path and query exactly as sent** (with the directory the web interface is in, and `index.php/` where the address has it), the time, the
nonce, and the SHA-256 of the body in hex (above: of an empty body).

The pairing string is `tsc1:` followed by base64url of `{"v":1,"url":"...","client":"...","secret":"...","fp":"..."}`. The calls go to `url` + `api/...`.

## 4. What happens to requested backups

They are listed like all others, marked "(on request)". They do not count towards `keep` of the profile; instead at most **3** of them stay
(`profile edit ID --keep-requested=N`), also for a profile without retention rules. See [SCHEDULE.md](SCHEDULE.md) section 5.

## 5. If the secret is stolen

Whoever has it can see the names and backup times of the client's profiles, make one backup per profile per hour, and hold three. They get nothing of the content of a
backup. Remove the client; the audit log says what was done in its name.
