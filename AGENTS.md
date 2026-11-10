# Project working instructions

## Development environment

Make changes in the active development checkout so the user can review them in
their editor. Use this checkout unless the user asks for a separate copy or Git
worktree.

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
Keep any retired host services and timers disabled.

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

Preserve the active database at its configured `DB_DATABASE` path, along with
its `.env`, application key and credentials. Dependencies and Laravel runtime
files live in `vendor/`, `storage/` and `bootstrap/cache/`. Laravel creates
`storage/framework/worker` for private transfer files by default. Preserve any
existing `worker/mailboxes.local` and saved credentials in the user's config
directory. Keep retained snapshots separate from active data and run only one
runtime per installation.

Use `php artisan` for native commands, `composer install` for dependency changes,
and migrations for schema changes. Coordinate schema or worker updates with any
active transfers. Docker is optional distribution packaging: `compose.yaml`
contains web, queue, scheduler and transfer services, with no required host
service setup. See `docs/native-development.md` for setup and validation.

Run runtime commands on the machine that executes the application. Remote editor
mounts are for source editing.
