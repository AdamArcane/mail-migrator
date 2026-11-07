# Arcane Tech Mail Migrator

A Laravel 13 and Docker Compose staging app for Arcane Tech's mailbox migration workflow. The client can open a private invitation, simulate Google or Microsoft consent in a separate tab, and view request status. The app supports opt-in Google browser consent for one configured test mailbox. Other consent remains simulated. Operators can launch the isolated single-folder IMAP test on the VM and report its status to Laravel.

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

## Tests

```sh
docker build --target test -t arcane-mail-migrator-test .
docker run --rm arcane-mail-migrator-test composer test
```

See [Deployment and SuiteDash](docs/deployment.md) and the [isolated worker integration plan](docs/worker.md).

See [encrypted backups and restore checks](docs/backups.md) for operational recovery.

See [admin email notifications](docs/notifications.md) to configure SMTP alerts.
