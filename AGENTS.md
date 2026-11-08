# Project working instructions

## Development environment

This checkout on `ats-mm` is the active development environment. Make changes
directly in `/home/deploy/arcane-mail-migrator` so the user can see and review
them in their editor. Use this checkout rather than a separate copy or Git
worktree unless the user explicitly asks otherwise.

Leave all changes uncommitted for the user to review and commit. Do not commit,
push, or create a pull request unless the user explicitly requests it. Inspect
Git status before editing and preserve existing user changes.

## Live application updates

Native execution is the default. Nginx and PHP-FPM serve this checkout through
`arcane-mail-web.service` and `arcane-mail-php.service`. PHP opcode caching is
disabled. Normal PHP, Blade, CSS, and JavaScript edits take effect on the next
request; edit and refresh. Do not cache Laravel configuration, routes, or views.

Laravel's `arcane-mail-queue.service` uses `queue:listen` to reload application
code for each job. The dispatch timer queues unique `DispatchMigration` jobs;
the existing approval, lease, token renewal and cancellation checks still govern
actual transfers. Native imapsync runs in a systemd/Bubblewrap sandbox with
private relays. Do not bypass isolation or retry uncertain mailbox copies.

Dependencies (`vendor/`) and Laravel runtime files (`storage/`, `bootstrap/cache/`)
now live in this checkout. The active database is `/var/lib/migrator/database.sqlite`
as configured in the unchanged `.env`. The stopped Docker app and its original
`migrator-data` volume were retained for recovery; that volume is no longer the
active database. Preserve both, the application key and all credentials. Never
start the old Docker app alongside the native web app or assume its old database
contains changes made since the native cutover.

Use `php artisan` or `bash bin/console` for native commands. Dependency changes
require `composer install`; schema changes require migrations. Coordinate schema
or worker changes with active jobs. See `docs/native-development.md` for services,
setup, validation and the optional Docker method. Do not rebuild Docker or
deploy for routine source edits.

Run service and runtime commands on `ats-mm`, not on the user's local SSHFS/SFTP
mount. Their editor's Git view may need a manual refresh after remote changes.

Older documentation may call this environment staging or describe image-based
deployment. For the current editing and review workflow, follow these
instructions and the user's latest directions.
