# Arcane Tech Mail Migrator

A Laravel 13 app for Arcane Tech's operator-managed mailbox migration workflow.
Native PHP execution is the default; Docker remains an optional packaging method.
The recipient authorizes a Google or IMAP mailbox, then the operator reviews the
connection, destination and folders before starting a copy. Reconnecting requires
a new review. Workers retain attempt history and verify a duplicate-free rerun.
The current development environment is accessible only through Tailscale.

## Run locally

The existing environment is already configured: edit source and refresh the
browser. See [native setup and optional Docker](docs/native-development.md) for
host dependencies, services, worker isolation and migration of an existing install.

For a **new** local checkout with PHP 8.4+ and Composer installed:

```sh
umask 077
cp .env.example .env
composer install
mkdir -p bootstrap/cache storage/framework/views storage/framework/sessions storage/framework/cache/data storage/logs
touch database/database.sqlite
```

Set `DB_DATABASE` in the new `.env` to the absolute path of that SQLite file and
set `APP_URL=http://localhost:8080` and `SESSION_SECURE_COOKIE=false` for a local
HTTP preview. Generate a key only for a new installation; preserve existing keys.

```sh
php artisan key:generate
php artisan migrate
php artisan serve --host=127.0.0.1 --port=8080
```

In another terminal, run `php artisan migrator:invite`. The invitation grants
access to that request for seven days. Share it only with its intended recipient
and keep it out of logs and tickets. Real mailbox transfers require the native
worker setup, provider configuration and explicit operator approval.

`MIGRATOR_START_POLICY=manual` is the default. For mock requests, use
`php artisan migrator:start <request-id>`. Each request retains the policy it was
created with; real transfers retain their operator review and preflight checks.

Use `php artisan migrator:revoke <request-id>` to disable an invitation and its
existing status sessions.

## Live source editing

The native PHP-FPM service reads source directly and disables opcode caching.
Edit PHP, Blade, CSS or JavaScript and refresh. Laravel's queue listener loads
fresh application code for each job. Avoid caching configuration, routes or views
in development. Run `composer install` after dependency changes and
`php artisan migrate` after schema changes. No Docker rebuild is needed.

## Tests

```sh
composer test
python3 -m unittest discover -s tests -p 'test_*.py'
```

See [Deployment and SuiteDash](docs/deployment.md) and the [isolated worker integration plan](docs/worker.md).

State recovery and backups belong to the hosting platform; see [infrastructure responsibilities](docs/infrastructure.md).

See [admin email notifications](docs/notifications.md) to configure SMTP alerts.

See [production migration preflight](docs/production-preflight.md) and
[operator cancellation and recovery](docs/operator-cancellation.md).

See [recipient flow and connection reuse](docs/recipient-experience.md).

See [generic IMAP sources](docs/generic-imap-source.md) and the [remaining feature gaps](docs/roadmap.md).
