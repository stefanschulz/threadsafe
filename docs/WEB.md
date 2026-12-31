# The web interface

The web interface is the browser view of what the command line does: it shows all sites and the state of their backups at a glance, creates and changes site profiles, makes and checks backups, lets you download them, and hands you the tools to restore one. It adds nothing the command line cannot do (`profile`, `backup`, `backups`, `verify`, `restore`, see [BACKUP.md](BACKUP.md) and [RESTORE.md](RESTORE.md)); both use the same code and the same files, so you can mix them.

How it was designed and built, and the measurements behind it: [PHASE4.md](PHASE4.md).

## What to know first

- **One administrator, one password, and a second factor or a passkey if you set one up** (a code from an authenticator app on your phone, [Security](#security), or a fingerprint, a face or a screen lock on a device, [Passkeys](#passkeys)). There are no other users or roles.
- **It is off until you switch it on.** A fresh installation answers "not found" on every address and writes nothing. That is on purpose: a tool that can read the files and the databases of all your sites should not offer a login just because it was unpacked on a web server.
- **A backup made in the browser is made in steps.** Every request of the page does a few seconds of work (about 60 % of the PHP time limit) and the next request goes on. You may close the page: the backup stops after the step in hand and can be **continued from where it was**. The database is then read table by table, not in one consistent snapshot as in a command line run (the backup says so in its details). For a shop that changes while it is backed up, prefer the command line for the backups you rely on.
- **One backup at a time**, in the whole installation, whether it was started in the browser or on the command line.
- **The interface does not restore.** Restoring is done by the separate tool `threadsafe-restore.php` on the target server; the interface builds it for you.
- The pages are in English only.

## Installing

**[INSTALL.md](../INSTALL.md) is the guide**: the web installer `threadsafe-install.php` for a host with FTP and a browser (it makes the layout below by itself), the package unpacked by hand, and a clone. This chapter is the reference for the pieces: where the web server points, and the data directory. An installation made by the installer has the home (program in `releases/<version>/`, `data/`, `bin/threadsafe`, the pointer `current.php`) next to the document root, which holds only a stub `index.php` and an `.htaccess`; the chapter [Updating](#updating) is for such installations.

The rest of this chapter is about a directory (a clone of the repository, or an unpacked package) with PHP 8.4 or newer and, for a clone, `composer install --no-dev` run once. The extensions `zlib`, `hash`, `json` and `mbstring` are needed, and `pdo_mysql` or `mysqli` for sites with a database; `sodium` only if backups are to be encrypted (it is a suggestion in `composer.json`, not a requirement, so that a host without it can still install and use everything else). The **System** page (below) tells you what your server lacks.

### Where the web server points

Make **`public/`** the document root. That directory holds only `index.php`, `app.css`, `app.js` and the fonts (`fonts/`, seven WOFF2 files of IBM Plex and their license); `src/`, `data/`, `plugins/`, `vendor/` and the rest are then not reachable by any address.

**Apache:** `public/.htaccess` hands every address to `index.php` (it needs `mod_rewrite` and `AllowOverride All` for that directory; without them set `web.prettyUrls` to `false`, see the settings below, and the pages are `index.php?route=/profiles` instead).

**nginx** (not tried in the test stack; the rule is the usual front controller):

```nginx
server {
    server_name backup.example.org;
    root /srv/threadsafe/public;

    location / {
        try_files $uri /index.php?$query_string;
    }
    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root/index.php;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
    }
    location ~ /\. { deny all; }
}
```

**A host where you cannot change the document root** (shared hosting): put the whole ThreadSafe directory below the web root, for example into `public_html/threadsafe/`. The `.htaccess` in its top directory then closes everything, and the one in `public/` opens `public/` again. The interface is then at `https://example.org/threadsafe/public/`. This works on Apache only and it is the weaker layout: the System page and the test below tell you whether the data directory is really closed. Better: keep the **data directory** outside the web root (`THREADSAFE_DATA=/home/you/threadsafe-data`, set in the environment of the web server, e.g. `SetEnv THREADSAFE_DATA ...` in the Apache configuration or the PHP-FPM pool, and also in the shell for the command line).

### The data directory

Everything the installation keeps is in `data/` next to the program (or in `THREADSAFE_DATA`). It holds database passwords of sites and the hash of your password, so it is created with mode 0700 and closed to the web server by an `.htaccess` and an empty index page; it belongs to the user the web server runs as.

| Path | What |
|---|---|
| `admin.json` | the administrator: user name and the password **hash** (Argon2id, or bcrypt where PHP has no Argon2id), mode 0600 |
| `config.json` | the settings below; only what differs from the defaults |
| `profiles/` | one JSON file per site profile (may hold a database password), mode 0600 |
| `runs/` | the state of backups and checks that are going or just ended |
| `sessions/` | the sessions (file names are hashes of the cookie) |
| `throttle/` | the failed logins and setup attempts that slow guessing down |
| `two-factor.json` | the second factor ([Security](#security)): the secret of the app and the hashes of the recovery codes, mode 0600 |
| `passkeys.json` | the passkeys ([Passkeys](#passkeys)): public keys, counters and names only, mode 0600 |
| `audit.log` (+ `.1`, `.2`) | what was done, one JSON line each |
| `audit-limits.json` | how often the entries that are limited per hour came ([below](#the-audit-log)) |
| `passkey-challenges.json` | the logins with a passkey of the last five minutes, so that a challenge is used once |
| `cache/` | the `threadsafe-restore.php` built for the page |
| `probe.txt` | the file for the test whether the data directory can be fetched |

The profile form marks its required fields with a star (the id, the site directory, and the name and user of the database while the access is entered here). The fields of the database are switched off (dimmed, dashed) while the access is read from the site's own configuration; they keep what was typed in them. Two parts explain themselves on request, with a small "?" button: **How the filters work** (the two lists, "Leave out also" and "Tables of which only the structure is kept", are always applied; the box "Use the filters of the website type" only decides whether the type's own lists are added on top) and **Which keys? How do I get them?** (public and secret key, the three ways to make a pair, several keys; the text of [ENCRYPTION.md](ENCRYPTION.md) section 3 in short).

The **storage directory** of a profile (where its backups are) is a directory you name; keep it outside the web root. Left empty in the form it is `backups/<id>` in the home of the installation (beside `data/`; the grey suggestion in the field says where), which is removed with the home when ThreadSafe is removed. On a host with `open_basedir` the directory must lie inside the allowed ones, and the test of the profile says so when it does not. ThreadSafe puts protection files into it (`.htaccess`, `web.config`, an empty `index.php`) for the case that it is not.

## Switching it on

Either on the command line, in the program directory:

```bash
php bin/threadsafe admin password        # asks twice, or: --password-file=FILE, or THREADSAFE_ADMIN_PASSWORD
php bin/threadsafe admin enable
php bin/threadsafe admin status          # on or off, administrator set, the settings
```

The password has at least 10 characters. It is never an option of the command (the shell history and the process list would keep it).

Or, where you have no shell, **in the browser**: switch the interface on (the installer has done so) and open it. Without an administrator it makes a file `setup-key.php` with a random key in the data directory and shows a single page, the setup. Read the file by FTP or with the file manager of your host, type the text between the quotes and choose the password. The setup then switches the interface on and deletes the key file. (The file is PHP on purpose: a plain text file would be handed out to anyone who asks for it. A key file of your own is used as it is; it also opens the setup while the interface is off, so remove it if you change your mind.)

`php bin/threadsafe admin disable` switches it off again; the command line is not affected.

**Use https.** Over plain http (from any other machine than the server itself) the login and the setup ask you to confirm that you know the password crosses the network in clear text, and the System page warns about it.

### Logging in

Wrong passwords are slowed down: after three, the next try has to wait 5 seconds, then 10, doubling up to 5 minutes; during the wait even the right password is not accepted. A success clears it. A session ends after two idle hours (a setting) and after 12 hours in any case; logging in again always makes a new session. A new password (`php bin/threadsafe admin password`) ends every session: all browsers log in again.

**With a second factor** (page [Security](#security)) the login has two steps: the password, then a page that asks for the six digits that the app shows, or for a recovery code. The password alone opens nothing: between the two steps the session is only half a login, and every page but the second step answers it like a stranger. The code has its own throttle (three free tries, then 5 s doubling to 5 minutes, separate from the one of the passwords), the second step ends after 5 minutes and after five wrong codes (the password is asked again), and **a code works once**: the one you used a moment ago is refused, wait for the next. The page of the second step shows the time of the server in UTC after a wrong code, because a code is only right while the clocks of the phone and of the server agree (to about a minute).

**With a passkey** the login page has a second way in, the button **Log in with a passkey** ([Passkeys](#passkeys)): no password and no code, because the device checks you and counts as two factors. The challenge is handed to the browser in a signed cookie (on the page of the code: kept in the session that waits there) and opens nothing until the device has signed it; it is good for five minutes and logs in once, and the answer makes a new session. Nothing waits and nothing counts for it, so that nobody can shut the door for you by trying. The page of the code offers a passkey in place of the code.

## Using it

### The menu and the colour scheme

The menu is on the left: **Dashboard**, **Schedule**, **Statistics**, **System**, each with an icon and a name; at the top the logo of ThreadSafe, at the bottom the colour scheme and **Log out**. The arrow at the top **folds the menu to the icons** (the names are then in the tooltips and stay available to screen readers); on a narrow screen the menu is always folded. The **switch at the bottom has three positions: Auto** (the scheme of your system or browser, the default), **Light** and **Dark**. Both choices are kept in two cookies of this page (`threadsafe_nav`, `threadsafe_theme`; they hold one word each, are sent to no one else and have no other use), so the next page is drawn right from the start. The switch and the arrow need script; without script the menu is open and the scheme is the system's. Before the login the page has the mark and the switch in a bar on top. The look is described in [DESIGN.md](DESIGN.md).

### Dashboard

At the top is a **strip of figures**: *Sites*, *Backups*, *In storage* and *Needs a look* (the number of sites with a warning or a problem; amber or red when it is not zero), and *Running* while a backup is going. Each cell has its label above and its value below, with a thin line between the cells; on a narrow screen the cells stack. Below the cards, **Recent activity** shows the last five events of the audit log; the button *See more* leads to the whole log on the System page.

A card for every site, kept short: the **name** in bold with a **pencil** beside it (it edits the profile; no label, a tooltip *Edit profile*), the state on a badge, the **newest backup** (date, time and state) and the **next scheduled backup** (date and time, if the profile has a schedule), the backup that is going, and the **warnings**. Two buttons: **Back up now** and **Profile** (the page of the site with its backups, settings and retention). How long ago, how big and how many backups are on the profile page. The dates and times are shown in the time zone of your browser, without seconds; the tooltip has what the server wrote. The warnings:

| Warning | When |
|---|---|
| no backup yet / no backup that can be used | the storage holds nothing usable |
| no successful backup for N days | older than the setting (7 days) |
| the newest backup is faulty / incomplete | a check found damage, or parts are missing |
| the last backup failed (with the reason) | a run failed and was not dismissed |
| a backup was interrupted | it can be continued or given up |
| little free space | less than 1.2 times the size of the last backup |
| storage not writable / without protection files | |
| the site directory no longer exists | |

A card is **Healthy**, **Needs a look** or **Problem**; the words are on the badge, the colour is only a help. Above the cards is a **filter by website type**: *All* and one entry per type that your profiles have (for example *Other website*, *PrestaShop 9*), each with its number; the chosen one is brass. The entries are links (`/?type=prestashop9`), so the choice is in the address, can be bookmarked and works without script; an unknown type shows all. The totals and the activity below are not filtered. The two ways to a new site are **buttons at the top of the page**, next to the title: **New profile** and **New site with an agent** (a site that cannot run ThreadSafe, [CONNECTOR.md](CONNECTOR.md)). They stay in sight however many sites there are; only while there are no sites yet, the page also shows two empty tiles with a plus for them. Every card has **three lines, always the same, each with an icon in place of its label** (a tooltip names it): the **last backup** (date, time and state, a link to it; *No backup yet*), the **next backup** (*not scheduled* where the profile has no schedule, *paused* while it is paused) and the **schedule** in words (*Every day at 03:30*, *No schedule*). A profile whose file is damaged has a card of its own with the reason. Everything on the dashboard is read cheaply (the small `.json` file next to every backup, the disk, the run records): it opens no archive and asks no database. The database is tried only by the **Test the connection** button.

### Statistics

How many backups every site has, and how the space that they take is spread over the sites. Above, the number of sites, of backups and the space in total (and, if there are any, the number of sites without a backup). Below, one row per site, the one with the most space first: its name (a link to its profile) with a bar for its share of the total, its backups in four columns, and its space with that share in percent.

The four columns split the complete backups, each into one of them: *Backups* those that *keep* of the profile limits, shown beside that number (`4 / 5`; `–` without a limit by number); *On request* those made through the API, beside their own limit (`keepRequested`, 3 if not set); *Pinned*; and *Faulty* (also a pinned one that is faulty), which the retention leaves alone ([SCHEDULE.md](SCHEDULE.md) section 5). Limits by age or size are not shown. On a narrow screen each site is a block with its numbers below the bar. The space counts everything that belongs to a backup of the site in its storage directory, also what is left of an **unfinished or incomplete** backup: it takes the room too. That part is named under the bar, and below the table for all sites, so a total that is higher than *In storage* on the dashboard is explained. What a removed profile left behind is not counted. A backup that is being made shows as unfinished while it runs.

Like the dashboard, the page reads the small files next to the backups and the sizes of files; it opens no database and writes nothing.

### Site profiles

There is no list of profiles of its own: the dashboard is the list (`/profiles` leads there). Each card has the **name** with a pencil that edits it, the website type, the three lines above, the button that backs up and the **Profile** button that leads to the page of the profile (its backups, checks and settings). The schedule, the retention and the keys are set on the edit page of the profile, in the sections *Schedule*, *Retention* and *Encryption*; the paths, the retention and the encryption of a profile are on its page.

**The page of a profile** (the eye on its card) has a head that is always there - the **name** with the pencil that edits it, the type and the state (*Healthy*, *Needs a look*, *Problem*) on badges, the two paths, and what needs a look - and one main action at the right of the title, **Back up now** (or *Follow the backup* / *Continue the backup* while a run is going or interrupted). Under the head are three **sections**, one at a time (`/profiles/shop`, `?tab=retention`, `?tab=settings`; links, so they work without script):

- **Backups** (opens first): a backup that is going or a check that is going, **Back up with options** (folded: ignore the space check, encrypt this one backup with a passphrase) and the list of the backups with their actions.
- **Retention:** the rules, what they would delete now, the last run, the go-ahead and the button *Apply the rules now*.
- **Settings:** database, filters, structure-only tables, encryption, archives and the note, then **Edit**, **Test the connection** and **Keys**, and at the bottom, set apart, **Remove the profile**.

**The form** (new profile and edit are the same form) is a card for each theme. Two are open because they are needed: **Site** (name, website type, site directory with the button *Look at the site*, the note; the id when creating) and **Storage** (storage directory, compression, part size). Four are folded and say in their line what they are set to - **Database** (*Read from the site* or *Entered here*), **What to back up** (the filters and the tables of which only the structure is kept), **Automation** (the schedule and the retention) and **Encryption** (the public keys) - so that one sees what is set without opening them. When a mistake is reported, every section is open. The buttons (*Test and create* / *Test and save*, *Only test*, *Cancel* and the box *Save without testing*) stand in a bar that stays at the lower edge of the window while the form is scrolled. The form needs no script.

*New profile* (the button at the top of the dashboard). The website type starts on **Detect from the site**: enter the site directory and press **Look at the site**, and ThreadSafe takes PrestaShop 9, Joomla or WordPress if the directory is one, else *Other website*; the form then shows the type it found (you can also choose a type yourself, for a directory that is none of them). You see what ThreadSafe found (for PrestaShop: the version, the back office folder, the database from `app/config/parameters.php`, how much the type leaves out of a backup by default; for Joomla and for WordPress the same - the version, the database from `configuration.php` or `wp-config.php`, the table prefix and, for WordPress, the addresses `siteurl` and `home`, the active plugins and the drop-ins; a multisite is refused - see [JOOMLA.md](JOOMLA.md) and [WORDPRESS.md](WORDPRESS.md)). Give an id (letters, digits, hyphens, underscores; it becomes part of the file names of the backups and cannot be changed) and the storage directory, and press **Test and create**: the profile is tested first (files readable, database reachable, privileges, storage writable, free space ...) and **stored only if the test passes**, unless you tick *Save without testing*. **Only test** shows the report and stores nothing.

The database is read from the site's own configuration where the type can do that, so no second copy of the password exists. For other sites choose *Enter it here*; the password is stored in the profile file and is never shown again (an empty field on an existing profile keeps it).

The form has a *Schedule* part in the section *Automation* (how often - every few hours, every day, on chosen days of the week, on a day of the month -, the time, and *Paused*; the same fields as on the Schedule page; the time zone is the one of the System page; something must call the trigger, see the System page) and a *Retention* part (keep at most N backups, delete after D days, stay under a size). On the profile page the **Retention** box shows the rules, **what they would delete now and why**, and when they last ran; *Apply the rules now* deletes those backups and also tells the trigger that you have seen the rules (a rule that would delete more than one backup waits for that). See [SCHEDULE.md](SCHEDULE.md) (schedules, the trigger, retention) and [BACKUP.md](BACKUP.md) 4.6.

The form also has an *Encryption* section: the **public keys** (one per line, `age1...`; a mistyped one is refused, its checksum is checked) that the backups of this profile are encrypted for. **Keys** on the profile page (or the link in the form) opens the page where a **key pair is made**: the secret key is shown **once**, as the key file of `age-keygen`, with buttons to **copy** it, **save it as a file** and **print** it (the print view shows only the key), and the public key with its own copy button. ThreadSafe keeps nothing of the secret key - not in the profile, the session or the audit log. Only after you tick *I have stored the secret key somewhere else than on this server* is the public key put into the profile. Without the secret key the encrypted backups cannot be opened by anyone; you may also make the pair on your own computer and enter only the public key. See [ENCRYPTION.md](ENCRYPTION.md) and [BACKUP.md](BACKUP.md) section 5.

*Remove* asks first. The profile goes; the site is not touched; the backups stay unless you tick *Also delete its backups*.

### Directories that cannot be read

A backup warns about a directory that it cannot read (*Cannot read the directory: ...*): its files are not part of the backup. If that is as it should be,
the table below the warnings (on the page of the finished backup and on the details of a backup) adds it: tick the directories (or all of them with the
box in the head) and press *Leave out the ticked*. They go into the filters of the profile,
anchored at the site root. Later backups do not enter it and do not warn. The filters can be changed in *Settings* at any time. The table is missing
for a site with an agent, for a name that a pattern cannot express (`*` or `?` in it), and on the details of an encrypted backup, which does not show its warnings.

### Inactive sites

A site that needs backups only now and then (a project in development, say) can be switched off instead of removed: *Settings* of the profile,
*Make inactive* (or `profile edit <id> --inactive`). Everything of the profile stays as it is. While it is inactive:

- its schedule starts no backup, and a companion's request for a backup is refused;
- retention removes nothing by itself, so that its last backups do not grow too old and go;
- nothing about it needs a look: the dashboard lists it after the others, marked *Inactive*.

*Back up now*, the pages of its backups, downloads and restores work as before, and its backups count in the statistics. *Make active*
(`--active`) switches it on again; the schedule counts from that moment, so nothing is made up.


### About

The **version under the name** at the top of the menu (it is hidden with the labels when the menu is folded, and on a phone) leads to the page **About**, behind the login: the version, the license (GPL-3.0-or-later; the text itself is at `/about/license`), whose the program is, the source code, the fonts that are part of it (IBM Plex, SIL Open Font License) and a block of plain facts for a report of a problem - the version, the data format, how it was installed, PHP with its SAPI, `memory_limit` and `max_execution_time`, the database drivers, the website types - without paths and without secrets, with a button to copy it. The pages before the login do not print the version (the addresses of the style sheet and of the script still carry it, so that a new version is a new address for the browser's cache).

### Schedule

**Schedule** in the menu is the one place for the times at which profiles are backed up by themselves; [SCHEDULE.md](SCHEDULE.md) has the rules behind it.

- **The table** has a line for every profile: its name (a link to its page), the website type, **when it runs** in words (*Every day at 03:30*, *Every Monday and Thursday at 02:15*, *Every 6 hours at :15*, *On the 1st of every month at 04:00*, *Not scheduled*, and a *Paused* mark), the **next run** in the time zone of the installation (which the page names; a paused or unscheduled profile has none) and what became of the **last scheduled run** (made, running, skipped because the trigger came too late, failed and tried again or given up). Profiles whose next runs lie within ten minutes of each other say that they run one after the other.
- **Sorting and filtering.** The heads *Profile*, *Type* and *Runs* are links: one press sorts by it, a second turns the order round (the arrow and `aria-sort` say which way). *Runs* sorts by the next run, earliest first; paused and unscheduled profiles stay behind the others whichever way it goes. The website type can be filtered as on the dashboard. The choice is in the address and works without script.
- **Changing.** *Change* in a line opens the form for that profile. Tick several lines (the box in the head ticks all) and press **Change the selected** to give them the same schedule in one go - the form starts with *Leave as it is*. **Pause** and **Resume** act on the ticked lines or, with the small button, on the one line. The form shows the **next three runs** (*Show the next runs*) before *Save*; a wrong value is an error next to the form and nothing is saved. Every change is in the audit log (`schedule.changed`, `schedule.paused`, `schedule.resumed`, with the old and the new schedule).
- **The trigger.** The page shows the same warning as the dashboard when a scheduled profile exists and the trigger stays away: a schedule is only a promise, the trigger keeps it ([SCHEDULE.md](SCHEDULE.md) section 4).
- Profile files that cannot be read are named above the table; the dashboard names them and says what is wrong with each.

### Security

**Security**, a section of the **System** page (its address is `/security`), is where the **second factor** of the login is switched on and off. It is a code of six digits from an authenticator app (Aegis, 2FAS, FreeOTP, Google Authenticator, Microsoft Authenticator, a password manager: the standard TOTP of RFC 6238, 30 seconds), asked for after the password. Why: a backup holds the files and the database of a site, and the profiles hold database passwords ([Security in short](#security-in-short)); a stolen, reused or guessed password should not be enough.

**Switching on** takes three steps, each on this page:

1. **Your password again.** Asked on purpose: a stranger at an open session cannot switch the factor on (and lock you out) or off. The program makes a secret and keeps it in your session, **not in a file yet**.
2. **Add the key to the app.** Scan the **QR code** with the camera of the app, or choose "enter a key" in the app and type the key shown below it (32 characters in groups of four; *Copy* copies it), or, on the phone itself, press the link under it. The program draws the QR code itself; it is black on white in both colour schemes because a scanner needs the contrast. Then enter the code that the app shows now.
3. **The recovery codes** appear once: ten codes like `K7QD-2MWX-9RHT`, each of which works once in place of the code of the app. **Store them somewhere else than on this server and apart from your phone** (a password manager, a printout; the page has *Copy*, *Save as a file* and *Print*). The server keeps only their hashes. The page is not shown again: new codes can be made, see below.

From then on the login asks for a code after the password, **every other login of this interface ends** (also one that waits for a code), and the page shows since when the factor is on and how many recovery codes are left (a warning at three or fewer).

**New recovery codes** and **Switch off** need your password and a code of the app (or a recovery code). New codes replace all ten. A code that was used for the login a moment ago is refused here too: wait for the next one. Wrong passwords on this page count in the throttle of the login, wrong codes in the throttle of the codes.

**If the phone is lost**, in the order to try:

1. Use a **recovery code** on the second step of the login (the link *Lost the phone?*), then make new codes here.
2. With a shell: `php bin/threadsafe admin two-factor --disable` (also removes a file that cannot be read).
3. With FTP or the file manager: delete the file `two-factor.json` in the data directory.

Whoever can do the second or the third already holds the data of the installation, so they open no new door. Switching **on** is done in the browser only, so that the key is never on a terminal or in a log; `php bin/threadsafe admin two-factor` (or `admin status`) tells whether it is on and how many recovery codes are left, and never the secret.

**Make it a requirement.** The setting `web.requireTwoFactor` (a box on *System → Settings*, or `php bin/threadsafe admin set web.requireTwoFactor true`) makes a login without a second factor reach this page and nothing else, until one is on; it is in force at once. A login with a **passkey** meets it ([Passkeys](#passkeys)); a password alone does not. It is off by default, and while the factor is off the *Installation check* of the System page carries a warning ("The login has only a password", or, when passkeys exist, that the password alone still logs in).

**What is stored:** `data/two-factor.json` (mode 0600) holds the secret of the app (it cannot be a hash, the program has to compute the codes: the same trust as the database passwords in the profiles, so keep the data directory closed), the last step that was accepted, and the hashes of the recovery codes. It is a file of its own, so that changing the password cannot lose it. A file that exists but cannot be read **refuses the login** (the page says how to repair it: the command above); it never reads as "no second factor". What the factor does not cover: the command line (whoever has a shell has the data), the trigger address `/cron/<secret>` (a secret that starts backups and nothing else), and `threadsafe-restore.php` (its own access key). An HTTP authentication in front of the interface stays a good idea. The design and its limits: [PHASE11.md](PHASE11.md).

### Passkeys

A **passkey** logs in with your fingerprint, your face or the screen lock of a device instead of a password and a code (WebAuthn). A phone, a Windows Hello PIN or fingerprint, a Mac or Android device, a security key such as a YubiKey and a password manager that stores passkeys can all hold one. Why: a password and a code can be typed into a fake page that passes them on at once; a passkey cannot, because the browser signs the request together with the real address of the page. A passkey is a **login of its own**: it counts as two factors (the device checks that it is you, and you hold the device), so it asks for no password and no code. The password login stays, with the second factor if that is on: it is the way back when a device is lost.

**Where it works.** Passkeys need a secure page and a host name: the interface must be opened over **https** (browsers also allow them on plain `http` for `localhost`), and by its **host name**, not by an IP address. The page *Security* says why when it cannot offer them. Behind a proxy that ends https the page cannot see that the browser used https; set the address once, in the setting `web.passkeyOrigin` (*System → Settings*, "Address for passkeys", or `php bin/threadsafe admin set web.passkeyOrigin https://admin.example.com`). The headers of a proxy (`X-Forwarded-*`) are never trusted for this. The passkeys belong to the port of the address they were added at, too. Those that were added with a version before 1.6.2 are used at the usual https port: an interface that is opened at another one (such as 8443) needs `web.passkeyOrigin`, or a passkey that is added again there. PHP needs the extension `openssl` (ES256 and RS256 keys, which every device makes) and, for keys of the kind EdDSA, `sodium`; the *Installation check* names what is missing.

**Adding one** (*Security → Passkeys*): give it a name (which device is it?), enter your password again (asked on purpose, like for the second factor), press *Add a passkey* and confirm on the device. Up to ten passkeys can exist. Adding or removing one ends every other login of this interface. The list shows, for each key, its name, its kind, when it was made and when it was last used. **Synced** means that the device said the key may be backed up (a phone's account, a password manager); **only on this device** keys are lost with the device. Rename a key with the small form in its row; remove it with your password.

**Logging in.** The login page shows **Log in with a passkey** (only where passkeys exist and can work, and only to a browser with JavaScript). The browser lists the passkeys of this site, the device asks for your fingerprint, face or PIN, and you are in with a new session. If a second factor is on, the page of the code offers **Use a passkey instead of the code** after the password. A request for a challenge grants nothing and a failed answer **does not slow anything down**: an answer cannot be guessed (it needs the signature of the device), and a wait that a stranger could start would shut the door for you. Failed answers and keys that look copied (the counter of the device did not go up) are in the audit log.

**Bound to a host name.** A passkey works only at the host name that the first one was made at, shown above the list. If the installation moves to another name, the passkeys stop working (the password login stays); `php bin/threadsafe admin passkey remove-all` clears them and new ones are made at the new address.

**With `web.requireTwoFactor`** a login with a passkey meets the requirement, and so does the first passkey, made in a session that waits for its second factor. A password alone does not, however many passkeys there are. Once a passkey is registered (and no authenticator app is set up), log in with the passkey: the password alone leads to a page that says so. If the passkey is lost or cannot be used at this address, remove the passkeys on the server (below) and set up a new second factor.

**If a device is lost**, in the order to try:

1. Log in with the password (and the code of the app, if that is on), and remove the key on this page. With `web.requireTwoFactor` this needs the app or another passkey.
2. With a shell: `php bin/threadsafe admin passkey list`, then `remove NAME` or `remove-all`.
3. With FTP or the file manager: delete the file `passkeys.json` in the data directory.

The password login is never touched by any of this, and a file of the passkeys that cannot be read takes the passkeys away for the moment and nothing else (the page and the *Installation check* say so). Adding a passkey is done in the browser only, because the key lives on the device.

**What is stored:** `data/passkeys.json` (mode 0600) holds, for each passkey, its id, its **public** key, its counter, the flags for a synced key, a name and two dates, and the host name and the user handle that the keys were made with. There is no secret in it: a copy of the file lets nobody in. It is a file of its own, so that changing the password cannot lose it. The attestation of a device (which make and model it is) is not checked. The design and its limits: [PHASE14.md](PHASE14.md).

### Backing up

*Back up now* (on the card, or on the profile page) opens the page of the run: a progress bar, what the last step did, **what the step that is working does right now** ("dumping table ps_product (12 of 299), 5000 rows so far", asked from the server every two seconds while the step works), a clock (the time of the step and the time since the run began, which shows that the page is alive in the half minute a step can take), and a **Cancel the backup** button. If the storage seems to have too little room the backup stops with a message; the profile page has an option to go on anyway.

- **Closed the page, lost the connection, the server stopped?** The run becomes *interrupted* about a minute after its last step (longer where the PHP time limit is long). Its page then offers **Continue** (from the saved place, to the same archive that an uninterrupted run would have made) and **Give it up** (removes what it wrote). The command line can do the same: `php bin/threadsafe backup --resume=RUN` and `backups --discard-run=RUN --yes`.
- **A passphrase for one backup:** the start form has a field *Encrypt this backup with a passphrase* (**Suggest one** makes a passphrase of five groups of four characters in the browser, **Copy** copies it). That backup is encrypted for the passphrase only, not for the public keys of the profile. The passphrase is kept only in the state of the run until it ends; write it down before you start. One under 12 characters that was not suggested is refused.
- **A second backup** is refused while one is going, with a link to the running one. An *interrupted* run does not block a new one.
- **A failed backup** removes what it wrote; its page keeps the reason until you dismiss it.
- Browsers without script get a button *Do the next step* instead of the automatic stepping.

### The backups of a site

On the profile page, newest first: when it was made (your local time, the UTC time as the tooltip), size and number of parts, duration, application and version, and the **state**:

| State | Meaning |
|---|---|
| ok | made without warnings (or checked and found intact) |
| ok, with warnings | made, but something was skipped (symbolic links, vanished files, very large cells ...); the details page lists it |
| not checked | found without a record of how it was made (copied in, or the record was lost); only a check says whether it is intact |
| FAULTY | a check found damage |
| INCOMPLETE | parts named in the record are missing or have another size |
| unfinished | only leftovers of a run that did not end |

**Pin it** (on the details page) keeps a backup out of reach of the retention rules; the table then says "(pinned)".

**Details** shows the manifest: when and with what it was made, application, how many files and tables, how the database was read, what was left out, the parts with their SHA-256, the addresses of the shop, warnings.

An encrypted backup shows "(encrypted)" in the state column, and its details page says for which keys or that it is for a passphrase. The web interface holds no key, so **Check** does the quick check of an encrypted backup (size and SHA-256 of the sealed files) and says so; the full check is `php bin/threadsafe verify <profile> --identity-file=FILE`.

**Check** reads every part, compares its size and SHA-256 with the record, reads it as an archive (every entry against its CRC32) and compares the manifest and the counts. It works in steps like a backup and reports the result; a faulty backup is marked in the list. Only one check runs at a time. (`php bin/threadsafe verify` does the same on the command line; `--quick` skips the archive reading.)

**Delete** asks first, removes the parts and the record, and cannot be undone. A backup that a run is still writing, or a check is reading, cannot be deleted.

### Downloading

*Download* lists the parts with their size and SHA-256. Press a button and the browser fetches that part. The address contains a random token that works for that one part, in your session, for two hours; it stops working when you log out. The download can be **resumed** (browsers do it by themselves, `curl -C -` too).

An encrypted backup is downloaded as it is on the server (`.zip.age`, as `application/octet-stream`); only the key opens it, here or elsewhere.

A download through the browser is a convenience, not a dependable transport for large archives: PHP, the web server, a proxy or a CDN in front, and your connection all have limits. Above a size (500 MB by default, a setting) the page says so and gives the **absolute path** on the server, example `scp` and `rsync` commands (with `USER@HOST` for you to fill in) and the checksums to compare afterwards. For several gigabytes use the server's own file access.

If the web server can send files by itself, you can let it (it then also does the ranges and spares PHP): *Apache* with `mod_xsendfile` (`XSendFile on` and `XSendFilePath` for the storage directories) and the setting `X-Sendfile`; *nginx* with an internal location, for example

```nginx
location /ts-files/ { internal; alias /; }
```

and the settings `X-Accel-Redirect` and `/ts-files/`. Try it with a small file first; the headers are tested, a web server that honours them is not part of the test stack.

### Restoring: the restore help

The page of a backup has **How to restore it**: the four steps (get the tool and a key, upload them with the parts, open the tool, answer the questions), the parts to upload with their checksums, and what the target needs (PHP 8.4, an empty directory with room for the files, an empty database if the backup has one). Two buttons make the tools:

- **Download threadsafe-restore.php**: the single-file tool, built from this installation (about 230 KB, the same for every backup and every website type; kept in `data/cache/` so that the second request is instant).
- **Download a key file** (or *Show a new key instead*), if you do not want to read the key by FTP: `threadsafe-restore-key.php` with a new random key, to upload next to the tool. The key is **not stored** on this server; keep it until the restore is done and delete the file afterwards. Without a key file the tool makes one itself on the first visit.

For an **encrypted** backup the help says so: the wizard asks, on its first page, for the backup's **secret key** (or the passphrase it was made for), which this server does not have, and the target PHP needs the `sodium` extension. The size of `threadsafe-restore.php` is about 275 KB with the decryption in it.

What `threadsafe-restore.php` then does, what it checks and refuses, and how to read its messages: [RESTORE.md](RESTORE.md).

### The System page

The page has seven **sections**, side by side under the title; one is shown at a time. They are links (`/system`, `/system?tab=cron`, `/system?tab=settings`, `/security`, `/system?tab=update`, `/system?tab=api`, `/system?tab=activity`), so the choice is in the address and works without script. The parts of a section are set apart in boxes. The section *Security* is about the login and is described under [Security](#security).

**General** - what is known about the installation:

- **Installation check:** the PHP version and the length of one step, the extensions, whether a PHP command line binary is found, https, whether the login has a second factor (a warning while it is one password) and the passkeys (how many, bound to which host name, and why they cannot be used if that is so), running as root, how this program is installed (a clone, or a release with its home and the previous release), the data directory (writable, permissions, closed), and for every profile the site directory, **left-over `threadsafe-restore.php`, `threadsafe-restore-key.php` or `.threadsafe-restore` in it**, and the storage (writable, protection files, free space). A left-over restore tool on a web server is a risk; remove it. The same list is available on the command line as `php bin/threadsafe doctor` (exit code 2 if something stops ThreadSafe), also before the interface is switched on; `doctor --release=release.json` says whether the host can run the version that a release package describes.
- **Can the data directory be fetched?** The page writes a small file into `data/` and your browser asks for it at the addresses where `data/` would be served if the program lay below the web root (for an installation from a release whose home lies below the document root, also at the address of the home, `/threadsafe-home/data/probe.txt`). "Not reachable" is what you want. If it says **REACHABLE FROM OUTSIDE**, anyone can fetch your profiles and sessions: close it at once (make `public/` the document root, or move the data directory out with `THREADSAFE_DATA`). With `public/` as the document root nothing in `data/` is served at all, and the test says so. The same test is made for the **storage directory of every profile that lies below the document root** (the layout "below the document root" of the installer keeps the backups in `threadsafe-home/backups/`, and a profile can name any directory): the page writes `probe.txt` into it and asks for it at its address. A backup there is closed by an `.htaccess` (and a `web.config`) only, which nginx does not read: if the test says REACHABLE, fetch no backup that is not encrypted from there, move the storage outside the web root, or close the directory with a rule of the server.
- **Trigger:** when the trigger (the cron job that makes the scheduled backups happen) called last, a warning when it stays away, and how many profiles have a schedule. How to call it is on the *Cron* section.

**Cron** - what to put into the crontab of the host: the command line, and the address with its secret for a cron that can only fetch an address, with buttons to make, replace or remove the secret (after pressing one you come back here). See [BACKUP.md](BACKUP.md) 4.5.

**Settings** - the form of the next chapter (after saving you come back to it).

**Update** - for an installation from a release (made by the installer, `threadsafe-install.php`): the installed version, a hint when a newer release exists, a button that fetches it, the upload of a signed package, the update in steps with a progress bar, and a button that goes back to the previous release. See the next chapter. An installation from a clone is told to use `git pull` and `composer install`.

**Activity** - the audit log, the last 50 events; the button *See more* under the last five events on the dashboard leads straight to it (`/system?tab=activity`).

**API** - the programs that may ask for a backup of some profiles: make a client (its pairing string is shown once), change the profiles it may ask about and remove it. Backups made that way are marked "(on request)" in the list, with the client and the reason it gave. See [API.md](API.md).

### Updating

**An update and a roll-back are confirmed with your password**, and with a code of the app (or a recovery code) where the second factor is on: somebody who has got hold of a logged-in session cannot change the program. A passkey does not stand in for the password here. Wrong entries count in the throttle of the login. The command line asks for nothing, because whoever has a shell can write the program anyway.

An installation from a release looks once a day whether there is a newer one: the schedule trigger asks GitHub for the latest release (nothing is sent but what any request shows, the address of the server), and the overview and *System → Update* say so. *Check for a newer version* on that page asks at once, also without a cron call. The setting `update.check` (*System → Settings*, on by default) switches the daily question off; where PHP may not open addresses (`allow_url_fopen`), nothing is asked. Nothing is fetched or installed by itself. Where a newer version is known, the page offers *Get X.Y.Z and check it*: with your password (and second factor) ThreadSafe downloads the package and its signature from GitHub, over https, uses them only if the signature fits and the version is the one that was offered, and goes on as with an upload. To do it by hand, download `threadsafe-X.Y.Z.zip` and its signature `threadsafe-X.Y.Z.zip.sig` from the release page, then on *System → Update* upload both (a package larger than the upload limit of the host, or put there by FTP, goes into `data/updates/`, with its `.sig` file beside it, and is offered in a list). The web interface installs only a package that the maintainer of ThreadSafe has signed; a package of a release without a `.sig` file is installed with the command. So is one on a host whose PHP has no sodium extension. A build without a key (a fork) asks for the SHA-256 instead.

The command line takes the SHA-256 from `SHA256SUMS` of the release page, without a signature: `php <home>/bin/threadsafe update threadsafe-X.Y.Z.zip --sha256=<hash> --url=https://example.org/threadsafe`.

What happens, in this order, and what stays untouched until the step before it has passed:

1. **Check.** In the web interface the signature must fit the file (a refused upload is removed, and nothing starts); on the command line the SHA-256 of the file must be the one you gave (otherwise nothing is installed); the manifest `release.json` must be readable; the version must be newer (an older one only if you tick the box); the data directory must not be of a newer format than the package writes; this host must meet the requirements of the package (PHP, extensions). Nothing has changed.
2. **Unpack** into `releases/X.Y.Z.partial/` beside the running release, every file checked against its hash in the manifest. The running program is not touched.
3. **Switch**, once nothing is running (no backup, check or trigger; the update waits, it never interrupts): a copy of the small state files (profiles, configuration, schedule, retention state, administrator) goes to `data/update-backup/`, the release gets its name, and the pointer `current.php` is rewritten. Then the **health check**: ThreadSafe asks its own address for a page that only the new version can answer, with a token it has just stored. If the new version does not answer, or answers as another version, **the pointer and the state files are put back** and the page says what happened. The new version migrates the data at its first start (the health check is that start). A host whose PHP may not make a request to its own address (`allow_url_fopen` off) cannot be checked; the page says so, and says how to go back. A host that cannot reach its own address (a firewall, NAT without loop-back, a certificate PHP does not know; the page then says "no answer" and gives PHP's reason) would take back every update: tick **Do not start the new version to check it** on the form, and the update is switched without the check (on the command line the check is made only with `--url`). Then nothing is taken back by itself; if the page does not open afterwards, go back as described below. Without the rewrite rule (`web.prettyUrls` false) the check asks `index.php?route=/health/<token>` when the path is answered with a 4xx.
4. **After.** The previous release stays for a roll-back (the button *Go back*, or `update --rollback`; the data is not touched, because a release reads the data of the one before it - **with one exception:** a release from before the second factor knows nothing of the file `two-factor.json`, so after going back the login asks for the password only; the file stays, and the factor is on again as soon as a newer release is active. The page says so when the file exists. The same holds for `passkeys.json` and a release from before the passkeys: the login asks for the password, and the keys work again with a newer release); older releases are removed. The audit log has `update.applied` or `update.rolled_back`. Make a new `threadsafe-restore.php` from the page *Restore*, so that your copy of it is the new version.

If the web interface itself cannot start after an update and the health check was skipped, go back by hand: write the name of the previous release into `current.php` (the second line is JSON: `{"release":"0.1.0","previous":null}`), or run `php <home>/releases/<previous>/bin/threadsafe update --rollback`.

### Settings

On the System page, or in `data/config.json` (only what differs from the default is stored; unknown keys and values out of range are refused).

| Key | Default | Meaning |
|---|---|---|
| `web.enabled` | `false` | the interface exists (set with `admin enable`/`disable`; not on the page, so that you cannot lock yourself out) |
| `web.prettyUrls` | `true` | addresses like `/profiles/shop`; `false` gives `index.php?route=/profiles/shop` for a host without the rewrite rule |
| `web.sessionIdleMinutes` | 120 | idle minutes before the login is asked again (5 to 1440) |
| `web.requireTwoFactor` | `false` | a login without a second factor reaches the Security page and nothing else until one is on; a passkey login meets it ([Security](#security), [Passkeys](#passkeys)) |
| `web.passkeyOrigin` | empty | the address that passkeys are bound to, such as `https://admin.example.com` (scheme, host name, optional port; no path), for an installation behind a proxy that ends https; empty: taken from the page itself ([Passkeys](#passkeys)) |
| `dashboard.warnAfterDays` | 7 | warning when the newest good backup is older |
| `download.warnAbove` | 500 MB | size above which the download page warns (at least 1 MB) |
| `download.accel` | `none` | `none`, `sendfile` or `nginx` |
| `download.accelPrefix` | empty | for `nginx`: the internal location, e.g. `/ts-files/` |
| `audit.maxBytes` | 5 MB | the audit log is rotated at this size, two older files are kept |
| `schedule.timezone` | empty | the time zone in which the schedules of the profiles are read, e.g. `Europe/Berlin`; empty = the time zone of PHP |
| `schedule.graceMinutes` | 360 | how late a scheduled backup may still be made up (1 to 10080); an older scheduled time is given up |
| `schedule.expectedIntervalMinutes` | 15 | how often the trigger is meant to come (1 to 1440); the warning about a trigger that stays away is derived from it |
| `cron.mode` | `auto` | `auto`, `worker` or `ticks`: how the address of the trigger does its work |
| `update.check` | true | whether the trigger asks GitHub once a day for a newer release (docs/PHASE20.md) |

The four rows from `schedule.timezone` on are for the scheduled backups ([BACKUP.md](BACKUP.md) 4.5); they are on the *Settings* section of the System page too. On the command line: `php bin/threadsafe admin set KEY VALUE` (for example `admin set schedule.timezone Europe/Berlin`; an empty value is written as `""`); `admin status` lists all settings. The secret of the trigger address is not a setting (this file is shown on the page): it is in `data/cron-secret`.

### The audit log

`data/audit.log` records, one JSON line each: setup, logins and failed logins, logout, profile created / changed / removed / tested, backup started / finished / failed / given up, check started / done, backup deleted, downloads (start and end, bytes sent), restore tool and key made, settings changed, password changed and interface switched on or off from the command line, passkeys (`passkey.added`, `passkey.removed`, `passkey.removed.all`, `passkey.register.failed`, `login.passkey.failed`, `login.passkey.clone` for a counter that did not go up, `login.passkey.unwritten`, a login with `"mfa":"passkey"`; each failure names the check that failed and never holds a key, a challenge or a signature), the second factor (`twofactor.enabled`, `twofactor.disabled`, `twofactor.recovery.made`, a login with its kind: `"mfa":"totp"` or `"mfa":"recovery"`, `login.recovery` with how many codes are left, `login.code.failed`, `security.password.failed`, `security.code.failed`, `login.refused` for a file of the factor that cannot be read). It never holds a password, a key, a token, a cookie or a file content; a field whose name sounds like a secret is dropped before writing. Entries that can come in any number (a failed login with a passkey; a request, a hold or a release of an [API](API.md) client) are written up to a number per hour, so that they do not push the older entries out of the log: then one line `audit.limited` says so, and the first entry of a later hour says how many were not written (`notWritten`).

## Security in short

- Off by default; the setup in the browser needs the key from a file that only someone with access to the files of the server can read.
- **Passkeys** ([Passkeys](#passkeys)): a login with a fingerprint, a face or a screen lock that cannot be handed to a fake page; bound to the host name, the file holds public keys only, a failed answer is audited and slows nothing down, and the password login stays the way back.
- **An optional second factor** (a code from an authenticator app, [Security](#security)): the password alone then opens nothing, a code works once, the codes have their own throttle, recovery codes work once and are kept as hashes, and a damaged file of the factor refuses the login.
- Passwords only as hashes; slowed-down guessing; a new session at every login; cookies are `HttpOnly` and `SameSite=Strict` (and `Secure` over https); sessions end after idle and absolute times.
- Every change is a `POST` with a token that belongs to the session, and requests that name another origin are refused; nothing changes on a plain link.
- A strict content security policy (no inline script or style, no other origin), no framing, no caching of pages.
- The storage is never served by path; a download needs the token of your session.
- Files that are not meant for the web are closed by the document root or by `.htaccess`; the System page tests it from your browser.
- The [API](API.md) does not exist until a client is made; a client can ask for backups and hold them, never read them.
- **A compromised interface can read every site on the server.** Run it behind https, keep the web server's user unprivileged, consider an additional HTTP authentication in front, and switch it off (`admin disable`) when you do not need it. The command line is the preferred way for anything automated.

## When something does not work

| Symptom | Cause and remedy |
|---|---|
| Every address says "Not found" | the interface is off (`php bin/threadsafe admin status`), or no administrator exists and there is no `setup-key.php` |
| The login page works, all other pages say "Not found" or the server's own error | the rewrite rule is missing: enable `mod_rewrite` and `AllowOverride All`, add the nginx rule, or set `web.prettyUrls` to `false` in `data/config.json` |
| Every address, also the style sheet, answers 500 and the server's error page fails as well | the rewrite rule goes round in a circle: add `RewriteBase /` (the path of the directory in the address, with a slash at both ends) below `RewriteEngine On` in the `.htaccess`, or set `web.prettyUrls` to `false`. An installation from a release asks for its style sheet, script and fonts through `index.php?asset=...` and never needs the rule for them (since 0.9.0-beta.2) |
| "Too many wrong attempts" | wait the seconds it names; it clears after a right password |
| The code of the app is always wrong | the clocks: a code is right only while the clock of the phone and the clock of the server agree to within about a minute; the page of the second step names the time of the server in UTC. Set the clock of the phone to "automatic". A code that was used a moment ago is refused: wait for the next one |
| "The second factor cannot be checked, so the login is refused" | the file `data/two-factor.json` cannot be read or is damaged. Repair it, or switch the factor off with `php bin/threadsafe admin two-factor --disable`, or delete the file |
| The phone is lost | a recovery code on the second step; otherwise `php bin/threadsafe admin two-factor --disable` ([Security](#security)) |
| There is no "Log in with a passkey" button | no passkey exists, or the page is not the host name that they are bound to (shown on *Security*), or it is not https (and not `localhost`), or the browser has no JavaScript, or PHP has no `openssl`. The page *Security* and the *Installation check* name the reason |
| "The passkey was not accepted" | the device does not hold a passkey of this site any more (it was removed here), or the answer was refused: the audit log names the check (`login.passkey.failed`); use the password and add the key again |
| The passkeys stopped working after a move | they are bound to the old host name; log in with the password and make new ones at the new address, or clear the old ones with `php bin/threadsafe admin passkey remove-all` |
| The backup stops after a few steps | the connection was lost or the page was closed: open the run again and press Continue |
| "Another backup is running" | one at a time; follow the running one, or give an interrupted one up |
| A step fails with a PHP memory or time message | the limits of the host are lower than a single unit of work needs; the profile page's test and the System page show them. Use the command line for that site |
| Downloads break off | see Downloading: fetch the file with `scp` / `rsync` |
| "Cannot create the directory ..." / the interface cannot write | the data directory must belong to the user the web server runs as |
| The session ends at once | the host does not keep the session files (a cleaner of temporary files, a read-only directory): `sessions/` in the data directory must be writable |

## Limits

- One administrator; no roles; English only.
- Passkeys: ES256, EdDSA and RS256 keys, up to ten, one administrator, bound to one host name; the attestation (which make of device) is not checked, there is no passkey in the autofill list of a field (the button is the way in), and no login with a passkey alone, without the password login as the way back. Not in `threadsafe-restore.php` and the other single-file tools (they have an access key, not a login).
- The second factor is a code of an app (TOTP) or a passkey: no code by mail or SMS, no "remember this browser", and no code is asked again before a download or an update (the session is the unit). It protects the web login, not the command line, the trigger address or `threadsafe-restore.php`.
- Backups made in the browser read the database table by table (no snapshot); the command line can take a snapshot.
- Storage is a local directory; there is no remote storage (SFTP, S3). Schedules, retention and encryption exist ([SCHEDULE.md](SCHEDULE.md), [ENCRYPTION.md](ENCRYPTION.md)).
- The interface cannot restore, and the restore tool restores only onto an empty directory and database ([RESTORE.md](RESTORE.md) section 9).
- The web server modes `X-Sendfile` and `X-Accel-Redirect` and the nginx rule above are documented but not tried in the test stack.
- Tested on Apache with `mod_php`; PHP-FPM and nginx should work the same way (nothing in the code depends on the SAPI) but are not in the test stack.
