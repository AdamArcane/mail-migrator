# Arcane Tech Mail Migrator

A Laravel 13 and Docker Compose app for Arcane Tech's operator-managed mailbox migration workflow. The operator creates an invitation; the recipient chooses a supported source provider and authorizes the mailbox they want to migrate. Google and password-based IMAP sources are supported. The operator reviews the verified connected mailbox, destination and folders before starting the copy. Reconnecting withdraws any approval and requires a new review. Copy workers retain attempt history and verify a duplicate-free rerun. The current deployment remains tailnet-only staging.

## Run locally

Use Docker Engine and the Docker Compose plugin.

```sh
umask 077
cp .env.example .env
docker compose build
docker compose run --rm --no-deps app php artisan key:generate --show
```

Paste the generated value into `APP_KEY` in the local `.env` and keep it private. Then run:

```sh
docker compose up -d
docker compose exec -u www-data app php artisan migrate --force
docker compose exec -u www-data app php artisan migrator:invite
```

Open the printed URL in a browser and simulate consent using either provider. The link grants access to that request for seven days. Treat the URL as a bearer secret. Share it only with the intended tester, and keep it out of logs, tickets, and shared portal content. After opening it, the browser uses a session cookie on the status page. Opening another invitation in the same browser switches the active request.

`MIGRATOR_START_POLICY=manual` is the default. After mock consent, run `docker compose exec -u www-data app php artisan migrator:start <request-id>`. To test automatic queuing, set the policy to `automatic`, run `docker compose up -d` to apply the environment change, then issue a fresh invitation. Each request keeps the policy it was created with. Queued status is simulated in both modes.

Use `docker compose exec -u www-data app php artisan migrator:revoke <request-id>` to disable an invitation and its existing status sessions.

## Live source editing

This checkout includes `compose.override.yaml`, which Docker Compose loads
automatically. It mounts the application source into the container and disables
PHP opcode caching. After the initial build, edit PHP, Blade, CSS or JavaScript
in this checkout and refresh the browser; no rebuild is needed. Dependencies and
writable Laravel runtime files stay inside the container, and the database stays
in the existing named volume.

Apply the development mounts once with `sudo docker compose up -d --no-deps app`.
Dependency or Dockerfile changes still require a rebuild. After editing `.env`,
run `sudo docker compose up -d --no-deps app`; database schema changes still need
`sudo docker compose exec -u www-data app php artisan migrate --force`.
Avoid caching Laravel configuration, routes or views during development.

For an image-only deployment without these development mounts, explicitly use
`docker compose -f compose.yaml up -d --build app`.

## Tests

```sh
docker build --target test -t arcane-mail-migrator-test .
docker run --rm arcane-mail-migrator-test composer test
```

See [Deployment and SuiteDash](docs/deployment.md) and the [isolated worker integration plan](docs/worker.md).

State recovery and backups belong to the hosting platform; see [infrastructure responsibilities](docs/infrastructure.md).

See [admin email notifications](docs/notifications.md) to configure SMTP alerts.

See [production migration preflight](docs/production-preflight.md) and
[operator cancellation and recovery](docs/operator-cancellation.md).

See [recipient flow and connection reuse](docs/recipient-experience.md).

See [generic IMAP sources](docs/generic-imap-source.md) and the [remaining feature gaps](docs/roadmap.md).
