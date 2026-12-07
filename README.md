# DAViCal with LDAP (Docker Compose)

CalDAV/CardDAV server [DAViCal](https://www.davical.org/) on FrankenPHP (Caddy + PHP 8.4) with PostgreSQL.
Users and groups come from an LDAP directory. Local accounts such as `admin` work as well.

## Overview

| Service             | Image / build                    | Purpose                                                                   |
|---------------------|----------------------------------|---------------------------------------------------------------------------|
| `davical-db`        | `postgres:19.0-trixie`           | Database; imports the newest backup when the data directory is empty      |
| `davical`           | `./davical` → `davical-frankenphp:local` | Web UI and CalDAV/CardDAV on port 80 in the container             |
| `davical-ldap-sync` | same image                       | Periodically syncs users and groups from LDAP (sidecar)                   |
| `davical-backup`    | `postgres:19.0-trixie`           | Daily database backup to `data/backups/` (sidecar)                        |

```
.
├── docker-compose.yaml
├── .env                     # passwords and LDAP access (not committed, see .gitignore)
├── .env.example             # template for .env
├── data/                    # not committed
│   ├── davical_dump.sql     # original migration dump (fallback for restore)
│   └── backups/             # daily backups davical-YYYYmmdd-HHMMSS.sql.gz
├── scripts/                 # scripts mounted into stock images
│   ├── initdb/
│   │   └── 10-import-dump.sh  # creates the DB roles and imports the newest backup
│   └── backup/
│       ├── backup.sh          # one backup + cleanup
│       └── backup-loop.sh     # schedule for the backup sidecar
├── davical-pgdata/          # PostgreSQL data directory (bind mount, not committed)
├── ldap-ca/ca.pem           # optional: CA of the LDAP server for ldaps/StartTLS (not committed)
└── davical/                 # build context of the DAViCal image
    ├── Dockerfile           # FrankenPHP + DAViCal r1.1.13 + AWL r0.65
    ├── Caddyfile            # web server, .well-known redirects, URL rewrite
    ├── config.php           # DAViCal configuration, reads environment variables
    ├── php-production.ini   # errors to the log only, deprecations suppressed
    ├── entrypoint.sh        # DB role passwords, schema update, CA
    ├── ldap-sync.php        # one sync run
    └── ldap-sync-loop.sh    # endless loop for the sidecar
```

## Setup

1. Copy `.env.example` to `.env` and fill in the values (see [Configuration](#configuration)).
2. Optional: place the LDAP server's CA certificate as `ldap-ca/ca.pem`.
3. Start:
   ```sh
   docker compose up -d --build
   ```
4. Check:
   ```sh
   docker compose ps                       # davical: healthy
   docker logs davical-ldap-sync           # sync run without errors
   curl -u 'max:<LDAP password>' http://localhost:8080/caldav.php/max/
   ```

After changing `.env` or files under `davical/`, rebuild or recreate the containers.
`docker compose restart` does not re-read `.env`:

```sh
docker compose up -d --build davical davical-ldap-sync
```

### Startup sequence

1. **`davical-db`:** On the **first** start with an empty `davical-pgdata/`, `scripts/initdb/10-import-dump.sh`
   creates the roles `davical_dba` and `davical_app` and imports the newest backup from `data/backups/`,
   falling back to `data/davical_dump.sql` (see [Restore](#restore)). Later starts do nothing here.
2. **`davical`** (waits until the DB is healthy):
   - sets the passwords of both DB roles using the Postgres superuser,
   - brings the schema up to DAViCal r1.1.13 with `update-davical-database`,
   - starts FrankenPHP.
3. **`davical-ldap-sync`** (waits until `davical` is healthy, i.e. the schema is current):
   runs every `DAVICAL_LDAP_SYNC_INTERVAL` seconds. After an error it retries after
   `DAVICAL_LDAP_SYNC_RETRY` seconds (default 60).
4. **`davical-backup`** (waits until the DB is healthy): catches up a missed backup immediately, then backs up
   daily at `DAVICAL_BACKUP_TIME`.

## Configuration

All settings come from environment variables. `.env` overrides the defaults in `docker-compose.yaml`.

### Database and ports

| Variable               | Default        | Meaning                                         |
|------------------------|----------------|-------------------------------------------------|
| `POSTGRES_USER`        | `postgres`     | superuser, only for init and role passwords     |
| `POSTGRES_PASSWORD`    | `postgres`     |                                                 |
| `POSTGRES_DB`          | `davical`      | database name                                   |
| `DAVICAL_APP_PASSWORD` | `davical_app`  | password of the application role `davical_app`  |
| `DAVICAL_DBA_PASSWORD` | `davical_dba`  | password of the schema owner role `davical_dba` |
| `DAVICAL_PORT`         | `8080`         | host port of DAViCal, bound to `127.0.0.1` only |

PostgreSQL is not published to the outside. DAViCal and the sync reach the DB internally at
`davical-db:5432`. For admin access see [Database access](#database-access).

### LDAP

LDAP is active as soon as `DAVICAL_LDAP_URI` is set. If it is empty, only local DAViCal accounts exist.

| Variable                          | Default                     | Meaning                                                                |
|-----------------------------------|-----------------------------|------------------------------------------------------------------------|
| `DAVICAL_LDAP_URI`                | –                           | e.g. `ldaps://ldap.example.org`                                        |
| `DAVICAL_LDAP_STARTTLS`           | `false`                     | `true` = StartTLS with `ldap://`                                       |
| `DAVICAL_LDAP_BIND_DN`            | –                           | service account for search and sync                                    |
| `DAVICAL_LDAP_BIND_PW`            | –                           |                                                                        |
| `DAVICAL_LDAP_USER_BASE`          | –                           | base DN of the users, e.g. `ou=people,dc=example,dc=org`               |
| `DAVICAL_LDAP_USER_FILTER`        | `(objectClass=inetOrgPerson)` |                                                                      |
| `DAVICAL_LDAP_USER_ATTR`          | `uid`                       | attribute holding the login name (AD: `sAMAccountName`)                |
| `DAVICAL_LDAP_GROUP_BASE`         | –                           | base DN of the groups; empty = no group sync                           |
| `DAVICAL_LDAP_GROUP_FILTER`       | `(objectClass=groupOfNames)` |                                                                       |
| `DAVICAL_LDAP_GROUP_MEMBER_ATTR`  | `member`                    | `posixGroup`: `memberUid`                                              |
| `DAVICAL_LDAP_LOCAL_USERS`        | `admin`                     | accounts that stay local and are never touched by the sync             |
| `DAVICAL_LDAP_LOCAL_GROUPS`       | –                           | groups that stay local (not deactivated when missing in LDAP)          |
| `DAVICAL_LDAP_SYNC_INTERVAL`      | `3600`                      | seconds between two sync runs                                          |

List separators:
- `*_BASE`: separate multiple base DNs with `;`, because `,` is part of the DN.
- `*_LOCAL_USERS` and `*_LOCAL_GROUPS`: separate names with `,`.

In `.env`, `=` and `,` need no escaping. Single quotes are safest, because Compose evaluates neither `$`
nor backslashes inside them:

```
DAVICAL_LDAP_USER_BASE='ou=people,dc=example,dc=org'
```

### Further settings

| Variable                              | Default                  | Meaning                                           |
|---------------------------------------|--------------------------|---------------------------------------------------|
| `DAVICAL_SYSTEM_NAME`                 | `DAViCal CalDAV Server`  | name shown in the web UI                          |
| `DAVICAL_ADMIN_EMAIL`                 | `admin@example.invalid`  | admin address shown in the web UI                 |
| `DAVICAL_LOCALE`                      | `de_DE`                  | language of the UI and of new users               |
| `DAVICAL_LDAP_MODIFIED_ATTR`          | `modifyTimestamp`        | modification time, drives user updates            |
| `DAVICAL_LDAP_FULLNAME_ATTR`          | `cn`                     | display name of the user                          |
| `DAVICAL_LDAP_EMAIL_ATTR`             | `mail`                   | email of the user                                 |
| `DAVICAL_LDAP_GROUP_NAME_ATTR`        | `cn`                     | principal name of the group                       |
| `DAVICAL_LDAP_GROUP_FULLNAME_ATTR`    | `cn`                     | display name of the group                         |
| `DAVICAL_LDAP_SYNC_RETRY`             | `60`                     | seconds until retry after a sync error            |
| `DAVICAL_LDAP_GROUP_TO_BINDINGS_SYNC` | `true`                   | group memberships → calendar bindings: `true`, `false`, `remove` (see [Group calendars](#group-calendars)) |

Backup and restore variables: see [Backup](#backup).

## Authentication

`config.php` sets `authenticate_hook['optional'] = true`. On every login DAViCal therefore checks:

1. **the password in the DAViCal DB first.** This is required for local accounts such as `admin`.
2. **then LDAP**, if that does not match: search for `(&<USER_FILTER>(<USER_ATTR>=<login>))` below
   `USER_BASE` with the service account, then bind with the user's DN and password.

So that **only** the LDAP password is valid for LDAP users, the sync sets the local password of all
non-local accounts to `!ldap`. DAViCal never accepts this value, so old passwords from the dump no longer work.

### Login name (`DAVICAL_LDAP_USER_ATTR`)

The login name in DAViCal is the value of the LDAP attribute set in `DAVICAL_LDAP_USER_ATTR`, default **`uid`**
(`config.php`: `mapping_field['username']`). Example: the entry `uid=max,ou=people,dc=example,dc=org`
logs in as `max`. The attribute is used in three places:

- **Login:** search with `(&<USER_FILTER>(uid=<entered name>))`, then bind with the DN of the entry found.
- **Sync:** the value becomes the user name in DAViCal and thus part of all paths, e.g. `/max/calendar/`
  or `/max/family-holidays/`.
- **Groups:** if members are stored as DNs in `member`, the sync reads this attribute for each DN to map it to
  the DAViCal user.

**Be careful when changing the attribute**, e.g. to `mail` or, with AD, to `sAMAccountName`: if a user's name
changes as a result, DAViCal creates them as a **new** user with an empty calendar and address book. The next sync
deactivates the old account; its data remains under the old path. A switch therefore requires renaming the user
names in the database as well.

### Why the sync sidecar is needed

At login DAViCal only creates or updates the user who is logging in. Only the sync handles:

- taking over groups and memberships from LDAP,
- deactivating users that were deleted in LDAP,
- creating all users up front, so they can be selected for shares before their first login,
- locking local passwords of LDAP accounts (see above),
- binding group calendars into the members' homes (see [Group calendars](#group-calendars)).

Trigger a sync manually:

```sh
docker exec davical-ldap-sync php /usr/local/share/davical-ldap-sync.php
```

## URLs and clients

DAViCal is published on **`127.0.0.1:8080` only**. From other machines it is reachable solely through the
[reverse proxy](#reverse-proxy), which exposes CalDAV/CardDAV and free/busy but not the admin UI.

| Purpose            | URL                                                                      |
|--------------------|--------------------------------------------------------------------------|
| Admin web UI       | `http://localhost:8080/` on the host, otherwise via SSH tunnel (below)   |
| Autodiscovery      | `https://calendar.example.com/.well-known/caldav` or `/carddav`          |
| Calendar           | `https://calendar.example.com/caldav.php/<user>/calendar/`               |
| Address book       | `https://calendar.example.com/caldav.php/<user>/addresses/`              |

From another machine the admin UI is only reachable via SSH tunnel (see [Admin UI via SSH tunnel](#admin-ui-via-ssh-tunnel)).

Caddy internally passes paths without `caldav.php` (e.g. `/max/calendar/`) on to `caldav.php`.
Excluded are the start page, `*.php` and static files.
HTTPS is disabled in the container (`auto_https off`). For access from outside, put a TLS reverse proxy in front
(see [Reverse proxy](#reverse-proxy)).

### Client setup

Best practice: enter **only the server** – `https://calendar.example.com` – plus user name and password.
Clients (Apple Calendar/Contacts on macOS/iOS, DAVx5, Thunderbird) discover everything else via RFC 6764
autodiscovery:

```
/.well-known/caldav              →  /caldav.php/                (301)
PROPFIND current-user-principal  →  /caldav.php/max/
PROPFIND calendar-home-set       →  /caldav.php/max/
PROPFIND Depth 1                 →  /caldav.php/max/calendar/, /caldav.php/max/family-holidays/, …
```

New calendars, e.g. a new group calendar binding, then appear automatically without maintaining URLs.

**The canonical URLs contain `/caldav.php/`.** Clients use the `href`s from the server's responses, not the URL that
was entered, and DAViCal always prefixes them with the script name (`ConstructURL()` in `always.php`, derived from
`SCRIPT_NAME`). A short URL such as `/max/` is only cosmetic at input: the server still answers with
`/caldav.php/max/…`. Making DAViCal emit short paths would require tampering with `SCRIPT_NAME`; this is not supported.
DAViCal's `href`s are paths without protocol and host, so it does not matter that DAViCal itself only sees HTTP
behind the proxy.

If a client insists on an explicit URL:

| Purpose                              | URL                                                      |
|--------------------------------------|----------------------------------------------------------|
| Account (finds all calendars)        | `https://calendar.example.com/caldav.php/max/`           |
| Single calendar                      | `https://calendar.example.com/caldav.php/max/calendar/`  |
| Address book                         | `https://calendar.example.com/caldav.php/max/addresses/` |
| Free/busy of a user (iCalendar)      | `https://calendar.example.com/freebusy.php/max/`         |

### Reverse proxy

Publicly, only CalDAV/CardDAV and free/busy should be reachable, not the admin UI. Besides `caldav.php`, DAViCal
has about 15 further PHP entry points (`admin.php`, `setup.php`, `upgrade.php`, `tools.php`, `metrics.php`, …),
so the proxy uses an **allowlist** rather than blocking individual files. Example for Caddy:

```caddyfile
calendar.example.com {
	# Only CalDAV/CardDAV and free/busy – everything else (admin UI, setup.php, …) is blocked
	@dav {
		path /caldav.php /caldav.php/*
		path /freebusy.php /freebusy.php/*
		path /.well-known/caldav /.well-known/carddav
	}
	handle @dav {
		reverse_proxy localhost:8080
	}
	handle {
		respond 404
	}
}
```

| Request                                                                  | Result                               |
|--------------------------------------------------------------------------|--------------------------------------|
| `/caldav.php/…`, `/freebusy.php/…`                                       | passed through, DAViCal asks for login (401) |
| `/.well-known/caldav`, `/.well-known/carddav`                            | 301 → `/caldav.php/`                 |
| `/`, `admin.php`, `setup.php`, `upgrade.php`, `public.php`, CSS, …      | 404                                  |
| `/caldav.php/../admin.php`, `/caldav.php%2f..%2fadmin.php`               | 404 (Caddy normalises the path first) |

Notes:
- **TLS:** with a plain host name as above, Caddy obtains a certificate itself and port 80 only redirects to HTTPS.
  `http://calendar.example.com { … }` serves port 80 without TLS. Clients log in with Basic Auth, so the **LDAP
  passwords would travel in clear text**. Only do that if TLS terminates somewhere else in front of it.
- **Free/busy requires a login:** `$c->public_freebusy_url` is not set, so `freebusy.php` uses the same
  authentication as CalDAV. Anonymous free/busy would need that option in `config.php`.
- **Short paths** such as `/max/calendar/` are blocked by the proxy on purpose; autodiscovery and the URLs above
  do not need them (see [Client setup](#client-setup)).
- **Port 8080 is local only:** `docker-compose.yaml` publishes DAViCal as `127.0.0.1:${DAVICAL_PORT:-8080}:80`, so the
  allowlist cannot be bypassed via `<host>:8080`. The proxy must therefore run on the same host
  (`reverse_proxy localhost:8080`). If it runs elsewhere, publish the port only on an interface that the proxy
  host alone can reach, otherwise the admin UI is exposed again.

## Flow: new user

1. Create the user in LDAP, below `DAVICAL_LDAP_USER_BASE`, matching `DAVICAL_LDAP_USER_FILTER`,
   with a password.
2. **After the next sync run at the latest**, or already at the first login, DAViCal creates:
   - the principal with name (`cn`) and email (`mail`),
   - the calendar `/<user>/calendar/` and the address book `/<user>/addresses/`,
   - the local password `!ldap`, set by the sync.
3. Default privileges for other users: only read free/busy and deliver invitations
   (`read-free-busy`, `schedule-deliver`, DAViCal default).
4. If the user is a member of an LDAP group, the sync adds the membership.
5. If name or email change in LDAP, DAViCal picks this up at the next login or sync
   (based on `modifyTimestamp`).
6. If the user is deleted in LDAP, the next sync deactivates them. Their data stays in DAViCal.

### Personal calendar and address book

Calendar and address book are created **automatically and only once**, namely when DAViCal creates the principal
(`sync_user_from_LDAP()` → `CreateHomeCollections()`). The names come from `home_calendar_name` (`calendar`) and
`home_addressbook_name` (`addresses`) in `config.php`. The user has full privileges on them.
An admin does not need to create anything for new LDAP users.

Not automatic:
- **Existing users** do not get missing calendars or address books afterwards, not even after deleting them
  themselves. The admin then creates them in the UI, or the user in the client.
- **Groups** get neither calendar nor address book (see below).
- **Shares** with other users or groups.

The output of a sync run shows whether a new user was created (`- creating record for users : …`):

```sh
docker exec davical-ldap-sync php /usr/local/share/davical-ldap-sync.php
```

## Flow: new group

1. Create the group in LDAP, below `DAVICAL_LDAP_GROUP_BASE` (`groupOfNames` with `member` DNs).
2. The **next sync run** creates the group as a group principal and takes over its members.
   This does not happen at login.
3. When members are added or removed in LDAP, the sync reconciles that. If the group is deleted in LDAP,
   the sync deactivates it, unless it is listed in `DAVICAL_LDAP_LOCAL_GROUPS`.
4. **The sync creates no calendars for groups and grants no privileges.** The admin does that in the UI.
   Membership alone gives no access; it only takes effect through privileges granted **to the group**.
5. As soon as the group has calendars and the members may read them, the next sync run binds them into every
   member's home (see below).

### Group calendars

A group can have any number of calendars, e.g. `/family/holidays/` and `/family/everyday/`. Clients, however, only
find calendars in the user's home. The sync therefore creates a **binding** (table `dav_binding`) for every member
and every calendar of the group:

```
/family/holidays/  →  /max/family-holidays/   "Holidays (Family)"
/family/everyday/  →  /max/family-everyday/   "Everyday (Family)"
```

**Display name of the binding:** `<calendar display name> (<group display name>)`.
The calendar name comes first so it stays readable when a client truncates long names at the end.
- The calendar name is the "Displayname" field of the group calendar in the UI. If it is empty, the sync uses the
  path name, e.g. `holidays`.
- The group name is the display name of the group principal, from LDAP via `DAVICAL_LDAP_GROUP_FULLNAME_ATTR`
  (default `cn`). If it is missing, the sync uses the group name.
- The name is stored in each binding (`dav_binding.dav_displayname`); DAViCal does not compute it dynamically.
  The sync recomputes it on every run and corrects deviations, so renames in the UI show up in the clients after
  the next sync run. The path of the binding does not change.
- If a member changes the name on the server through their client, the next sync resets it.

Further rules:
- **Only with read access:** a binding is only created if the member may read the calendar according to DAViCal's
  privileges. Through the privileges in the UI the admin therefore also controls who sees which group calendar.
  The binding itself grants nothing; access is always governed by the privileges on the group calendar.
- **Reconciled on every run:** new members, new calendars and new read privileges get bound. Removed members,
  revoked read privileges and deactivated groups get unbound. When a group calendar is deleted, its bindings
  disappear immediately.
- **Only its own bindings:** the sync only manages bindings owned by the group (`dav_owner_id`).
  Bindings created by users or in the UI are never touched.
  If the path in the home is already taken, e.g. by the user's own calendar `family-holidays`, the sync skips the
  binding and logs it.
- **Exceptions:** no address books; no local groups (`DAVICAL_LDAP_LOCAL_GROUPS`).
- **Control** via `DAVICAL_LDAP_GROUP_TO_BINDINGS_SYNC`:

  | Value            | Behaviour on every sync run                                                          |
  |------------------|--------------------------------------------------------------------------------------|
  | `true` (default) | reconcile bindings as described above                                                |
  | `false`          | do nothing. Existing bindings remain but are no longer maintained: leavers keep them, newcomers get none |
  | `remove`         | remove all bindings created by the sync. Manual bindings and local groups stay untouched |

  An invalid value leaves the bindings unchanged and logs a warning.
  After a change, recreate the sidecar: `docker compose up -d davical-ldap-sync`.
  To switch off the sync of groups and memberships itself, leave `DAVICAL_LDAP_GROUP_BASE` empty.

## Manual admin tasks (web UI)

Log in at `http://localhost:8080/` on the host (or through the SSH tunnel, see below) as the local `admin`.

- **Set up group calendars:**
  1. Open the group's principal and create one or more calendars, e.g. `holidays` and `everyday`.
  2. Grant privileges: in the group's grants, give the group itself the desired privileges,
     e.g. read + write, so that all members receive them. Privileges on an individual calendar
     take precedence, e.g. `holidays` may only be read.
  3. Binding into the members' homes is not necessary; the next sync run does it
     (immediately: `docker exec davical-ldap-sync php /usr/local/share/davical-ldap-sync.php`).
- **Shares between people:** a user grants a person or group privileges on their principal
  or on individual calendars, e.g. "family may read my calendar".
  Users can do this themselves in the UI or in the client; the admin can do it for them.
- **Admin privileges:** further admins get the role `Admin` in the UI. An LDAP account with admin privileges can only
  log in with its LDAP password. The sync warns if no active admin is left.
- **Local accounts:** are created and maintained in the UI. Their names must be listed in `DAVICAL_LDAP_LOCAL_USERS`,
  otherwise the sync locks their password.

Do not change in the UI, because the sync overwrites it: name and email of LDAP users, group memberships
of LDAP groups, passwords of LDAP users, the group calendar bindings created by the sync.

### Admin UI via SSH tunnel

DAViCal is bound to `127.0.0.1:8080` on the Docker host. An SSH tunnel forwards a port on your machine to that
address, so to DAViCal the request looks as if it came from the host itself:

```
browser ──► localhost:8080 (your machine) ══SSH══► Docker host: localhost:8080 ──► container davical:80
```

1. **Open the tunnel** (on your machine; `<host>` = Docker host you have SSH access to):
   ```sh
   ssh -L 8080:localhost:8080 <user>@<host>
   ```
   Local port `8080` → `localhost:8080` as resolved **on the host**, not on your machine.
2. **Keep the SSH session open**; the tunnel only exists while it runs.
3. Open **`http://localhost:8080/`** in the browser.
4. Log in as **`admin`** with the **local DAViCal password**. LDAP accounts with the `Admin` role use their LDAP
   password.
5. When done, end the SSH session; this closes the tunnel.

Variants:
- **Local port 8080 already in use:** pick another local port, e.g.
  `ssh -L 18080:localhost:8080 <user>@<host>`, then open `http://localhost:18080/`.
- **Tunnel only, no shell, in the background:** `ssh -fN -L 8080:localhost:8080 <user>@<host>`;
  stop it with `pkill -f 'L 8080:localhost:8080'`.
- **Permanently in `~/.ssh/config`:**
  ```
  Host davical-admin
    HostName <host>
    User <user>
    LocalForward 8080 localhost:8080
  ```
  Then `ssh davical-admin` is enough.
- **Windows:** `ssh -L …` works the same in PowerShell (OpenSSH is built in). In PuTTY:
  *Connection → SSH → Tunnels*, source port `8080`, destination `localhost:8080`.

Notes:
- **If Docker runs on your own machine**, no tunnel is needed; open `http://localhost:8080/` directly.
- **The tunnel is encrypted**, even though DAViCal itself only speaks HTTP; the admin password only travels inside
  the SSH connection.
- **SSH access to the host is the gate:** whoever has it can reach the admin UI; the DAViCal login applies on top.

## Operations

### Backup

The sidecar `davical-backup` backs up the database **daily at 00:30** (local time, `TZ=Europe/Berlin`) with `pg_dump`.

- **Location:** `data/backups/davical-YYYYmmdd-HHMMSS.sql.gz` on the host. The timestamp in the name is the local
  time of the backup. Each backup is first written as `*.partial` and renamed only after `pg_dump` succeeded,
  so an aborted backup never carries a valid name. Leftover `*.partial` files are deleted after one day.
- **Schedule:** the loop in `scripts/backup/backup-loop.sh` waits until the next `DAVICAL_BACKUP_TIME`.
  If, when the container starts, the backup of the last scheduled time is missing (e.g. because the host was off
  at 00:30), it is taken immediately. If a backup fails, it is retried every 5 minutes.
- **Retention** (after every backup, based on the date in the file name):
  - all backups of the last `DAVICAL_BACKUP_KEEP_DAYS` days (default 10, today included),
  - one backup per **month end** for the last `DAVICAL_BACKUP_KEEP_MONTHS` months (default 6). The month-end backup is
    the earliest backup of the following month, normally the one from the 1st at 00:30. It holds the complete state
    of the last day of the month. If it is missing, the next later one counts.
  - always the newest backup.
- **Manual backup:** `docker exec davical-backup bash /opt/backup/backup.sh`
- **Log:** `docker logs davical-backup`
- `data/backups/` is on the same host as the database. That does not protect against a disk failure,
  so back up the directory externally as well.

| Variable                      | Default | Meaning                                         |
|-------------------------------|---------|-------------------------------------------------|
| `DAVICAL_BACKUP_TIME`         | `00:30` | time of the daily backup (local time)           |
| `DAVICAL_BACKUP_KEEP_DAYS`    | `10`    | days whose backups are all kept                 |
| `DAVICAL_BACKUP_KEEP_MONTHS`  | `6`     | number of month-end backups kept                |
| `DAVICAL_RESTORE_FILE`        | –       | restore: import a specific dump instead of the newest |

### Restore

Data is only imported into an **empty** data directory `davical-pgdata/`, by `scripts/initdb/10-import-dump.sh`.
Which file:

1. `DAVICAL_RESTORE_FILE`, if set (path in the container, e.g. `/dump/backups/davical-20261201-003000.sql.gz`),
2. otherwise the **newest** backup in `data/backups/`. Sorting uses the timestamp in the file name,
   not the modification time, so it stays correct even if backups were copied or restored from elsewhere.
   `*.partial` is never picked.
3. otherwise the original migration dump `data/davical_dump.sql`.

Procedure:

```sh
docker compose down
mv davical-pgdata davical-pgdata.old-$(date +%Y%m%d)   # set aside, do not delete
# optional in .env: DAVICAL_RESTORE_FILE=/dump/backups/davical-20261201-003000.sql.gz
docker compose up -d
docker logs davical-db 2>&1 | grep -i import            # shows the imported file
```

Afterwards `davical` brings the schema up to date at startup. Once everything works,
delete `davical-pgdata.old-*` and remove `DAVICAL_RESTORE_FILE` again.

Notes:
- The import runs with `ON_ERROR_STOP`. If it fails, `davical-db` stops with an error in the log. **Then empty
  `davical-pgdata/` again**, because the Postgres image does not import again into an existing data directory.
- Newer `pg_dump` versions clear the `search_path` during restore. DAViCal's check constraint on `dav_binding`
  (`real_path_exists()`) then cannot find the table `collection`, and the bindings would be missing.
  The init script therefore sets the `search_path` to `public` during the import.
- DB roles and their passwords are not part of the dump. The init script creates the roles,
  `davical` sets the passwords at startup.

### Database access

PostgreSQL has no published port. Admins use `psql` in the `davical-db` container.
Inside the container local connections use `trust`, so no password is needed.
Anyone allowed to run `docker exec` therefore has full DB access.

```sh
# as superuser (values from POSTGRES_USER / POSTGRES_DB, even if changed in .env)
docker exec -it davical-db sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB"'

# as DAViCal's schema owner or application role
docker exec -it davical-db sh -c 'psql -U davical_dba -d "$POSTGRES_DB"'
docker exec -it davical-db sh -c 'psql -U davical_app -d "$POSTGRES_DB"'

# single query without an interactive session
docker exec davical-db sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "SELECT username, active FROM usr ORDER BY user_no;"'
```

Useful queries:

```sql
-- principals (type_id 1 = user, 3 = group)
SELECT type_id, username, displayname, user_active FROM dav_principal ORDER BY type_id, username;
-- calendars and address books
SELECT dav_name, is_calendar, is_addressbook FROM collection ORDER BY dav_name;
-- group memberships
SELECT g.username AS group_name, m.username AS member
  FROM group_member gm
  JOIN dav_principal g ON g.principal_id = gm.group_id
  JOIN dav_principal m ON m.principal_id = gm.member_id;
-- group calendar bindings
SELECT dav_name, dav_displayname FROM dav_binding ORDER BY dav_name;
```

Do not change LDAP users' data directly in the DB (name, email, password, memberships), because the sync overwrites it.

### Logs and versions

- **Logs:** `docker compose logs -f davical davical-ldap-sync davical-backup`. PHP errors go to stderr; `Deprecated`
  notices from DAViCal/AWL under PHP 8.4 are suppressed.
- **Versions:** DAViCal and AWL are pinned in the `Dockerfile` via `DAVICAL_VERSION` / `AWL_VERSION`.
  The schema update at startup migrates the DB automatically.
