# Project working instructions

## Development environment

This checkout on `ats-mm` is the active development environment. Make changes
directly in `/home/deploy/arcane-mail-migrator` so the user can see and review
them in their editor. Use this checkout rather than a separate copy or Git
worktree unless the user explicitly asks otherwise.

Leave all changes uncommitted for the user to review and commit. Do not commit,
push, or create a pull request unless the user explicitly requests it. Inspect
Git status before editing and preserve existing user changes.

## Laravel-managed development runtime

Native execution is the default. Fresh clones can run
`bash setup.sh` to install dependencies, initialize new configuration/data and
start the runtime. Setup preserves existing configuration/keys/data, leaves a
running instance alone and refuses unreviewed migrations on existing databases.
The reviewed imapsync source is bundled under `third_party/imapsync` and mounted
read-only into the native sandbox; do not substitute an unpinned download.

`composer dev` starts the web server, Laravel
queue listener and Laravel scheduler together. Use `composer dev -- --background`
for a detached session, `php artisan migrator:dev status` to inspect it,
`php artisan migrator:dev stop` to stop gracefully, and
`php artisan migrator:dev restart --background` to restart. No systemd units,
cron entries, sudo commands or Docker daemon are required by the native runtime.
The old host services and timers are disabled; do not re-enable them.

Edit PHP, Blade, CSS and JavaScript directly and refresh. Opcode caching is
explicitly disabled for the dev web server, and `queue:listen` reloads application
code for each job. Do not cache Laravel configuration, routes or views here.
A graceful stop halts scheduling and waits for any active transfer to finish.
Never interrupt or blindly retry an uncertain mailbox copy to pick up an edit.

Schedules live in `routes/console.php`. They enqueue unique Laravel migration
jobs every 15 seconds and check notifications every minute. The transfer engine
retains approval, preflight, leases, progress, token renewal and cancellation
checks. Native Linux workers use unprivileged Bubblewrap and process supervision;
Docker distribution uses a separate network-disabled transfer container with no
application database, keys, public ports or Docker socket. Preserve isolation.

The active database remains `/var/lib/migrator/database.sqlite`, with the same
`.env`, application key and credentials. Dependencies and Laravel runtime files
live in `vendor/`, `storage/` and `bootstrap/cache/`. Private transfer files live
under `storage/framework/worker` by default; Laravel creates this directory.
Preserve existing `worker/mailboxes.local` and saved credentials in the user's
config directory. The old Docker data volume is a retained cutover snapshot,
not a live replica. Never replace active state with it or run duplicate runtimes.

Use `php artisan` for native commands, `composer install` for dependency changes,
and migrations for schema changes. Coordinate schema or worker updates with any
active transfers. Docker is optional distribution packaging: `compose.yaml`
contains web, queue, scheduler and transfer services, with no required host
service setup. See `docs/native-development.md` for setup and validation.

Run runtime commands on `ats-mm`, not on the user's local SSHFS/SFTP mount.
Their editor's Git view may need a manual refresh after remote changes.
Older handoff sections describe superseded host services and Docker deployments;
follow these instructions and the user's latest directions for current work.
