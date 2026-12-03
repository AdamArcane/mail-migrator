# Laravel-managed development and Docker distribution

## Fresh installation

After cloning, run `bash setup.sh` as a non-root user. It installs supported
Debian/Ubuntu or Arch dependencies, validates the bundled imapsync and native
sandbox, installs locked Composer packages and starts the app in the background.
See the [README](../README.md) for supported systems, the full dependency list,
options and operator/provider configuration. Existing configuration and data are
preserved; setup leaves a running instance alone and does not apply unreviewed
migrations to a populated database.

## Start, stop and restart

Run these from the source directory on the machine executing the app:

```sh
composer dev
```

This starts the development web server, Laravel queue listener and Laravel
scheduler together. Edit source and refresh. Ctrl+C stops scheduling, waits for
any active migration to finish, then stops the workers and web server.

For a detached session that survives closing SSH:

```sh
composer dev -- --background
php artisan migrator:dev status
php artisan migrator:dev stop
php artisan migrator:dev restart --background
```

Stop is a graceful request; use `status` to see when it has finished. Restart
waits for the previous runtime and active migration before starting again.
A second start is rejected. Use `--host=127.0.0.1 --port=8080` to select the
listener. The default is loopback port 8080. For remote access, see the
[deployment guide](deployment.md).

The native runtime runs without systemd units, cron entries, sudo rights or a
Docker daemon. Keep legacy services and timers disabled when using the launcher.
Start the native runtime manually after a reboot or configure a process
supervisor. Docker's restart policies supervise the packaged distribution.

## Laravel scheduling and execution

Schedules are defined in `routes/console.php`. Laravel enqueues one unique
`DispatchMigration` job every 15 seconds and checks notifications each minute.
`schedule:work` begins its first schedule at the next minute boundary. The queue
uses the existing SQLite database and has only one dispatch job queued or running.
No mailbox credentials are serialized in queue payloads.

The development command uses `queue:listen` so application code reloads for each
job; an active transfer continues with its loaded code. The existing runner
retains approval, immutable scope, preflight, attempt fencing, leases, progress,
Google token renewal and verified stop cleanup. Dispatch and notifications
are controlled by Laravel instead of host timers. Health checks use scheduler
and worker heartbeats and failed queue records, without inspecting host services.

Operators can pause a queued or running copy from its details page. A running
copy remains in "Pausing" until worker, relay and temporary credential cleanup
is confirmed. Resume reopens the saved destination and folder setup for connection
review, preflight and approval; already copied messages are checked and skipped.
If the source connection has expired or cannot be renewed, the recipient must
reconnect before the operator can resume. Cancellation is still available while
a migration is pausing or paused.

In **Settings → Migration follow-up**, administrators can configure how long
to retain mailbox access, the suggested and maximum monitoring duration,
the interval between passes, the grace period for the final check, the
runtime limit for each pass, and the delay before retrying a temporary
connection failure. Retention is off at zero hours. The worker captures the
retention policy when it starts the initial copy and starts the retention
clock when the copy completes.

Set **Keep copying new mail (hours)** in migration setup to monitor immediately
after completion. While both mailbox connections are still retained, completed
migration details also offer **Rerun migration** and **Start monitoring**. A
manual rerun runs one catch-up pass. Monitoring begins with an immediate pass
and schedules one final check at expiration. All passes use the approved
folders, destination mappings and date filters. A final check can include mail
that arrives shortly after the window ends.

**Stop monitoring** clears pending work and lets an active pass finish. The
initial result remains completed even if a follow-up fails. Reruns do not
extend the original retention deadline. A monitoring window started before
that deadline can continue until it closes. The app removes request-level
credentials and releases mailbox references once both the retention period
and follow-up work have ended.

The migrations list has a separate archived view. Archiving preserves the status
and attempt history, while preventing edits and dispatch until restoration.
Queued work can resume after restoration. A running or stopping transfer must
finish before archiving or deleting. Permanent deletion requires typing `DELETE`
and removes the migration record, attempts, connection events and related alerts;
messages already copied to a destination mailbox are unaffected.

Useful commands:

```sh
php artisan schedule:list
php artisan migrator:runtime-health
php artisan queue:failed
```

After investigating a failed dispatch, `php artisan queue:forget <uuid>` removes
its queue record. Review the mailbox attempt and use the operator's recovery flow
instead of blindly retrying a copy. Queue jobs have one attempt and bounded
execution. Reservation expiry remains longer than the job timeout.

The launcher records process identity and owns a single-instance lock under
`storage/framework/runtime`. Logs are `storage/logs/dev.log` for detached launcher
messages and `storage/logs/dev-workers.log` for queue/scheduler output. Web request
URLs are not logged by the launcher, protecting bearer invitation and OAuth URLs.
The operator migration details page shows the ten most recent IMAP invitation
connection checks, including a safe failure category and the server settings
used. It does not store passwords or raw server responses. Checks made before
this history was added cannot be recovered from these logs.

## Native runtime dependencies

Laravel still needs PHP and supporting executables. Native transfers currently
require Linux with user namespaces, PHP 8.4+ CLI, Composer, Python 3, socat,
Bubblewrap and imapsync 2.326 with its Perl dependencies. PHP needs pcntl, posix,
SQLite/PDO SQLite, curl, mbstring, XML/DOM, fileinfo, OpenSSL and sodium. Nginx and
PHP-FPM are not required for development.

On Debian/Ubuntu, PHP and the transfer dependencies can be installed with:

```sh
sudo apt-get install php-cli php-sqlite3 php-curl php-mbstring php-xml composer python3 socat bubblewrap \
  libauthen-ntlm-perl libcgi-pm-perl libcrypt-openssl-rsa-perl libdata-uniqid-perl \
  libfile-copy-recursive-perl libfile-tail-perl libio-socket-inet6-perl libio-socket-ssl-perl \
  libio-tee-perl libhtml-parser-perl libjson-webtoken-perl libmail-imapclient-perl \
  libparse-recdescent-perl libproc-processtable-perl libmodule-scandeps-perl libreadonly-perl \
  libregexp-common-perl libsys-meminfo-perl libterm-readkey-perl libunicode-string-perl \
  liburi-perl libwww-perl libencode-imaputf7-perl libdist-checkconflicts-perl libfile-slurper-perl
```

The reviewed imapsync 2.326 Perl source is bundled in
`third_party/imapsync` and mounted read-only into the native sandbox. Setup
verifies its SHA-256
`d81180a612f69678d0fed5286ac4459559380df5fa5b5a8976e262a9066cb69d`.
See the [upstream installation guidance](https://imapsync.lamiral.info/INSTALL.d/INSTALL.Ubuntu.txt)
for platform-specific prerequisites. Choose Docker distribution when you want
these dependencies supplied in images rather than installed individually.

The native executor starts Bubblewrap directly as the current user. It exposes
only the staged credentials and two Unix relay sockets, with private network and
PID namespaces, a read-only system filesystem and no app directory/database.
It drops capabilities and applies memory, CPU-time and wall-clock limits.
Cancellation checks PID start identity to prevent signaling a reused PID, stops
the worker process tree, and confirms cleanup before acknowledging cancellation.
It does not call systemd, sudo or Docker. A host that blocks unprivileged user
namespaces needs a suitable namespace policy or the packaged Docker method;
isolation is never silently disabled.

## Data and configuration

Preserve `.env`, the application key, provider and SMTP settings, saved
credentials and the active SQLite database when switching runtimes. Keep any
retained snapshots separate from active data and run only one runtime per
installation.

Private per-attempt files now live under `storage/framework/worker` by default,
created automatically with owner-only permissions. `ARCANE_WORKER_ROOT` can select
another private location. Existing `worker/mailboxes.local` and
`~/.config/arcane-imap-worker` remain supported. Optional `ARCANE_MAILBOX_CONFIG`
and `ARCANE_DESTINATION_DIR` select equivalent locations when packaging.

For a fresh native checkout, follow the README to install dependencies, create a
new `.env` and database, generate a new key once and run migrations. For an
existing checkout, preserve its `.env`, key and database and run `composer dev`.
Do not cache configuration, routes or views during development. Pause the runtime
and wait for active transfers before coordinated schema or worker updates.

## Docker distribution

Docker Compose runs the same application with four services:

- `app`: the web server and Laravel application.
- `queue`: Laravel's queue worker and the approved endpoint relays.
- `scheduler`: Laravel's scheduler.
- `transfer`: imapsync in a separate network-disabled container.

The transfer container has no app keys, environment file, database, public port,
Docker socket or privileged host access. It receives a bounded transfer request
and staged credentials through a private shared runtime volume, and connects
only through the queue's approved Unix relays. It has read-only system files and
CPU, memory and process limits. A stale client heartbeat stops the transfer;
container restarts never replay a previously claimed request. Progress streams
back to Laravel, and cancellation waits for confirmed process cleanup.

On a **new installation**, configure a private `.env` with `DB_DATABASE` set to
`/var/lib/migrator/database.sqlite`, an appropriate `APP_URL`, operator/provider
configuration and a unique `APP_KEY`, then:

```sh
docker compose build
docker compose run --rm --no-deps --user www-data app php artisan migrate --force
docker compose up -d
```

After initial setup, `docker compose up -d` starts everything. The destination
host needs Docker/Compose, the source/configuration, and persistent volumes; it
needs no host PHP, Python, Perl, cron, systemd worker units or Docker socket mount.
The `migrator-data` and `migrator-storage` volumes persist the database, sessions
and shared Laravel locks. `worker-config` is optional storage for legacy mailbox
configuration and saved destination files; populate it only if that workflow is
used. Normally an explicitly approved request supplies its scoped credentials.

To stop the packaged app, stop `scheduler` first, allow current transfers to
finish, then use `docker compose stop`. Do not use volume-removal flags on a real
installation. Native-to-Docker migration requires an explicit consistent copy
of the active database, matching key and any needed sessions/configuration while
all writers are stopped. Stop any native listener using the same port before
starting Compose.

## Validation

```sh
composer test
python3 -m unittest discover -s tests -p 'test_*.py'
python3 tests/native_worker_smoke.py
python3 tests/development_runtime_smoke.py
python3 tests/setup_smoke.py
```

The native worker smoke check uses temporary local TLS IMAP fixtures, verifies
filesystem/network isolation and process-tree cancellation, and needs no sudo.
The development smoke check uses a disposable database/storage tree and checks
start, duplicate protection, Laravel scheduling and queue processing, HTTP
readiness, and shutdown.
Neither connects to real mailboxes or sends test email.

After `docker compose build`, `python3 tests/distribution_runtime_smoke.py` checks
the complete packaged stack using fixture configuration, a free port and temporary
project volumes. It requires Docker access and removes only its own fixture
resources. It checks HTTP readiness, sidecar TLS, and confirmed cancellation.

In a disposable Compose installation, validate the packaged transfer path with:

```sh
docker compose exec -u www-data queue python3 tests/native_worker_smoke.py --runtime sidecar
```
