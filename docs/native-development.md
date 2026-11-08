# Native development and optional Docker execution

## Current environment

The active source is `/home/deploy/arcane-mail-migrator` on `ats-mm`.
Nginx listens only on `127.0.0.1:8080`; the existing Tailscale Serve configuration
continues to provide HTTPS and verified operator identity. PHP-FPM runs as the
checkout owner and reads source directly, with opcode caching disabled.

The existing `.env`, `APP_KEY`, OAuth configuration, SMTP settings, saved worker
credentials and transfer limits were preserved. The active SQLite database is
`/var/lib/migrator/database.sqlite`, owned by the checkout owner with mode `0600`
inside a private directory. It was copied consistently using SQLite's backup API
from the old Docker volume, and all original application tables were verified.
An additive migration created Laravel's `jobs` and `failed_jobs` tables.

The old Docker app is stopped. Its original volume remains intact as a cutover
snapshot; it is **not** the active database and does not receive new changes.
Do not start both web runtimes or restore that old database over current data.
Infrastructure snapshots must now include the native database and matching key.

## Everyday commands

Run these on the server, from the source directory:

```sh
php artisan migrate:status
php artisan queue:failed
sudo systemctl status arcane-mail-web arcane-mail-php arcane-mail-queue
sudo journalctl -u arcane-mail-web -u arcane-mail-php -u arcane-mail-queue -n 50
```

Edit source and refresh the browser. `queue:listen` reloads Laravel for each
queued job, so future jobs see source changes without a worker restart. A job
already running continues with its loaded code. Do not restart workers during a
mailbox copy just to pick up an edit. The web app reloads `.env` on each request;
the queue listener loads a fresh environment for each job. Restart PHP only for
PHP INI or FPM configuration changes, and Nginx for web-server configuration changes.

Use `composer install` for locked dependency changes and `php artisan migrate`
for schema changes. For coordinated schema or worker updates, stop the dispatch
and notification timers, allow active work to finish, then stop the queue
listener, apply changes, validate, and resume the queue and timers. Do not clear
the application cache while a unique dispatch job is queued or running.

## Laravel workers

`arcane-imap-test.timer` invokes `php artisan migrator:dispatch` about every
15 seconds. That command queues a unique `App\Jobs\DispatchMigration` job on the
database-backed `migrations` queue. Only one dispatch job may be queued or running.
The payload contains no mailbox credentials. `arcane-mail-queue.service` runs
Laravel's queue listener. The host runner remains responsible for the exclusive
lock, approved mailbox/folder scope, preflight checks, leases, progress, token
renewal and verified cancellation cleanup.

Each dispatch job has one attempt. Failures remain visible in Laravel's failed
jobs and the existing migration attempt history. A failed queue job is a dispatch
failure, not permission to retry an uncertain mailbox copy. Review the migration
state and use the operator's existing recovery flow. Queue reservation expiry
(26000 seconds) exceeds both the bounded runner and job timeout; it must not be
shortened below them.

Operational notification checks also report stopped queue listeners and failed
jobs on the `migrations` queue. After investigating a dispatch failure, use
`php artisan queue:forget <uuid>` to acknowledge that queue record; do not blindly
retry it. Existing per-migration attempt history is retained separately.

Native imapsync runs in a transient systemd unit under the checkout owner's UID,
inside Bubblewrap with private PID and network namespaces, a read-only system
filesystem, no capabilities, no access to the checkout or database, and CPU,
memory and process limits. Only its staged credential files and two Unix relay
sockets are exposed. Certificate checks and the host's public-address validation
remain enabled. Cancellation stops the entire unit/cgroup before acknowledging
cleanup; dispatch also cleans up orphaned units after a killed runner.

The service identity needs permission to run the scripts' `sudo -n systemd-run`
and `sudo -n systemctl stop` operations. The installer does not grant sudo rights.
Use an operator-controlled host identity; web workers should not be deployed as
this development identity on a future public installation without a separate
privileged execution boundary.

## Installing on another Linux host

The native worker backend requires systemd, Bubblewrap, Python 3, socat and
imapsync **2.326** with its Perl dependencies. The web app needs PHP 8.4+ with
SQLite/PDO SQLite, curl, mbstring, XML/DOM, fileinfo, OpenSSL and sodium; queue
workers also need CLI pcntl and posix. Install Composer, Nginx and PHP-FPM.
On this Ubuntu host PHP 8.5 is used; the locked dependencies are unchanged.

For Debian/Ubuntu, the dependency packages are:

```sh
sudo apt-get install php-cli php-fpm php-sqlite3 php-curl php-mbstring php-xml composer nginx bubblewrap socat \
  libauthen-ntlm-perl libcgi-pm-perl libcrypt-openssl-rsa-perl libdata-uniqid-perl \
  libfile-copy-recursive-perl libfile-tail-perl libio-socket-inet6-perl libio-socket-ssl-perl \
  libio-tee-perl libhtml-parser-perl libjson-webtoken-perl libmail-imapclient-perl \
  libparse-recdescent-perl libproc-processtable-perl libmodule-scandeps-perl libreadonly-perl \
  libregexp-common-perl libsys-meminfo-perl libterm-readkey-perl libunicode-string-perl \
  liburi-perl libwww-perl libencode-imaputf7-perl libdist-checkconflicts-perl libfile-slurper-perl
```

Install the matching imapsync executable from a trusted upstream distribution.
Do not silently substitute an older version. During this environment's cutover,
the existing 2.326 executable was extracted from the already-installed worker
image, with SHA-256
`d81180a612f69678d0fed5286ac4459559380df5fa5b5a8976e262a9066cb69d`.
No Docker calls are required afterward. Consult the
[upstream installation instructions](https://imapsync.lamiral.info/INSTALL.d/INSTALL.Ubuntu.txt)
for additional platform-specific dependencies.

Prepare a **new** checkout using the README. Preserve an existing `.env`, key,
database and worker configuration when migrating. Once dependencies and state
are ready, run as the checkout owner:

```sh
composer install
bash ops/install-native
php artisan migrate --force
sudo systemctl enable --now arcane-mail-php arcane-mail-web arcane-mail-queue
sudo systemctl enable --now arcane-imap-test.timer arcane-mail-notifications.timer
```

`ops/install-native` renders service paths and the runtime user for this checkout;
it does not replace `.env`, generate keys, import data, or start services. Review
existing host web services before starting it; do not run a package's default web
site in addition to the loopback-only service. This setup assumes a dedicated dev
host and trusted Tailscale ingress. Fresh native hosts must configure Tailscale
Serve and operator access as described in the deployment guide.

For an existing Docker installation, pause timers and wait for active copies to
finish before stopping the app. Use SQLite's backup API against its configured
volume database to create the native database, with matching ownership and private
permissions. Preserve sessions from the stopped container if needed. Keep `.env`
and the key unchanged. Verify table contents before and after the additive queue
migration, then start the native services and check health with the configured
Host. Keep the original stopped container/volume until recovery is no longer needed.

## Validation

```sh
composer test
python3 -m unittest discover -s tests -p 'test_*.py'
python3 tests/native_worker_smoke.py
```

The explicit native smoke check requires the host's worker runtime directory
and passwordless sudo for transient units. It takes the worker lock and connects
only to temporary local IMAP fixtures. It verifies certificate-checked logins
through both Unix relays, filesystem and network isolation, and cancellation of
the full process tree. It does not connect to real mailboxes or send email.
To exercise the optional Docker worker against the same local TLS login fixtures,
run `python3 tests/native_worker_smoke.py --runtime docker` with its image installed.

## Optional Docker packaging

`Dockerfile`, `compose.yaml` and `worker/Dockerfile` remain supported. For a
**separate installation**, build the web image without the development override:

```sh
sudo docker compose -f compose.yaml build app
sudo docker compose -f compose.yaml up -d app
sudo docker compose -f compose.yaml exec -u www-data app php artisan migrate --force
sudo docker build -f worker/Dockerfile -t arcane-imap-worker:2.326 .
```

Do not execute these on the current native host to preview edits. Docker uses its
own volume, and switching an existing installation requires a deliberate,
consistent state transfer with all writers stopped. Never use `down -v` to switch.
Using Compose without `-f compose.yaml` also loads the optional source mounts in
`compose.override.yaml`.

For native Laravel with Docker-isolated **imapsync only**, set
`Environment=ARCANE_WORKER_RUNTIME=docker` in an override for
`arcane-mail-queue.service`, build the worker image, and restart the listener only
when no migration is active. Laravel and the web app still run natively.

For the original fully Docker-packaged web app plus host dispatcher, install the
dispatch and notification units/timers and the drop-ins in
`worker/systemd/docker/`. Those set `ARCANE_RUNTIME=docker` so `bin/console`
invokes Artisan inside the web container and the runner uses Docker isolation.
The Docker dispatch timer runs the host runner directly; do not also enable the
native Laravel queue service for that installation. Its host needs Python, socat,
Docker and operator permission for noninteractive Docker commands. Adjust the
unit user and source paths for that installation before enabling the timers.

Docker test images remain available:

```sh
sudo docker build --target test -t arcane-mail-migrator-test .
sudo docker run --rm arcane-mail-migrator-test composer test
```
