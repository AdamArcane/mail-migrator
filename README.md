# ArcaneX Mail Migrator

A self-hosted Laravel app for operator-managed email migration. Recipients connect
their source mailbox, then an operator reviews the connection, destination and
folders before approving a copy. The worker records each attempt and checks for
duplicates during verification. Run it natively on Linux or use Docker Compose.

**Public beta.** Start with disposable mailboxes and a small folder of test
messages. Check the destination before using the app for a larger migration.

## Clone and run natively

Use a non-root Linux account with Git, internet access and sudo permission to
install packages. Automatic dependency installation supports **Debian 13+,
Ubuntu 26.04+ and current Arch Linux**. Keep Arch's system/package database up to
date before setup; the script does not perform a full system upgrade. Other Linux
distributions can use `--skip-system` after installing the dependencies below.

```sh
git clone https://github.com/AdamArcane/mail-migrator.git
cd mail-migrator
bash setup.sh
```

After cloning, **`bash setup.sh` is the only setup/start command**. Run it on the
machine that will execute the app, not through a mount of another server's
checkout. It requests sudo for package installation, installs the locked Composer
packages, validates the bundled imapsync and native isolation, creates missing
runtime directories, and prepares a fresh private `.env`, random application key
and SQLite database. It then starts the web server, Laravel queue listener and
scheduler in the background. No Docker, npm, SQL server or host service setup is
required for this native workflow.

Check [http://localhost:8080/up](http://localhost:8080/up) for application health.
The listener binds to loopback. Use SSH forwarding for remote development or
configure an HTTPS reverse proxy for access from other machines. Sign in at
`/operator/login` after creating the first administrator.

### Existing installations and reruns

Setup **does not overwrite existing `.env` files, application keys, databases or
worker credentials**. A running instance is left unchanged, including its
installed dependencies. Stop it before using setup for maintenance. Existing
stopped databases must have a current schema: pending migrations are reported
for explicit review rather than automatically applied to existing data. A missing
existing database or missing matching key/configuration causes setup to stop
instead of silently creating a replacement. Restore the correct files before
continuing. New empty databases are initialized automatically.

On Arch, missing PHP extensions may be enabled in a **new**
`/etc/php/conf.d/99-arcane-mail-migrator.ini`; existing PHP INI files are never
replaced. If that file already exists but configuration still needs changes,
setup stops for review. System package installation preserves locally modified
package configuration files.

Optional setup commands:

```sh
bash setup.sh --port=8081          # use another local port for a fresh install
bash setup.sh --no-start           # install and prepare only
bash setup.sh --skip-system        # use already-installed system dependencies
bash setup.sh --plan               # show required package names without changes
```

`--port` sets the initial URL only when creating a new `.env`; an existing
`APP_URL` is preserved. `--skip-system` still validates every required dependency
and installs locked Composer packages when the app is stopped.

## Required dependencies

The setup script installs the system packages and runs `composer install`.
The Markdown editor assets are bundled. Node.js and npm are only needed to
[rebuild those assets](third_party/milkdown/README.md).

| Dependency | Purpose |
| --- | --- |
| PHP **8.4+** CLI | Laravel, development web server, queue listener and scheduler |
| PHP extensions: ctype, curl, DOM, fileinfo, filter, hash, iconv, JSON, libxml, mbstring, OpenSSL, pcntl, PCRE, PDO/PDO SQLite, Phar, posix, session, sodium, sqlite3, tokenizer, XML/XMLReader/XMLWriter | Application, process control, encryption and SQLite access |
| Composer | Installs Laravel 13 and other PHP dependencies from `composer.lock` |
| SQLite library/PHP driver | A persistent database file; **no MySQL or PostgreSQL service is needed** |
| Python 3 | Transfer supervision, cancellation and detached startup |
| Perl and imapsync **2.326** | Mailbox copying; the reviewed imapsync source is [bundled](third_party/imapsync/README.md) and checksum-verified |
| Perl modules | IMAPClient, IO::Socket::SSL, Encode::IMAPUTF7, File::Copy::Recursive, File::Tail, IO::Tee, Readonly, Regexp::Common, Sys::MemInfo, Unicode::String, Term::ReadKey, Digest::HMAC_SHA1, JSON::WebToken, Crypt::OpenSSL::RSA, Authen::NTLM, CGI, HTML::Parser, LWP and URI, plus their package dependencies |
| socat | Private connections to approved IMAP endpoints |
| Bubblewrap + Linux unprivileged user namespaces | Isolated transfer execution; setup fails rather than disabling isolation |
| CA certificates and OpenSSL | Certificate-verified TLS connections |
| Standard Linux utilities | Bash, setsid/flock, timeout, checksum and file tools |

Git is needed for cloning. Apache, Nginx, PHP-FPM, cron and custom systemd units
are not needed by the development launcher. For machines where installing native
dependencies is inconvenient, the [optional Docker distribution](docs/native-development.md#docker-distribution)
packages the runtime dependencies in images.

## Configure your own installation

Setup installs and starts the runtime; it cannot supply your account credentials.

- **Operator console:** provision an administrator with
  `php artisan migrator:operator admin@example.com --role=admin`, then sign in at
  `/operator/login`. Passwords are prompted securely; no default account is created.
  Set `APP_URL` to your HTTPS origin. Production sessions require HTTPS.
  See [operator authentication and roles](docs/operator-authentication.md).
- **Source Providers:** set the Google and Microsoft 365 app credentials under **Settings → Source Providers**
  and register the callback URLs shown there. Saved client secrets are encrypted.
  Environment variables remain the fallback for providers without saved settings.
  Add named IMAP providers here to let recipients connect with just their username
  and password. Fresh installs include AOL Mail, Apple iCloud Mail, Fastmail, and
  Yahoo Mail presets. Use the provider’s app password for these services.
  Other email (IMAP) remains available for manual server entry. You can also
  [add custom OAuth providers](docs/custom-oauth-sources.md) that support OpenID
  Connect and IMAP XOAUTH2.
- **Notifications:** SMTP settings and alert recipients are optional and are
  configured through the operator console.

The fresh database lives at `database/database.sqlite`, and `.env` records its
absolute path. Keep `.env`, the matching application key and database together
when moving or recovering an installation. They are excluded from Git. Setup
never changes an existing installation's database path.

## Try a migration

1. In the operator console, choose **New migration**, then **Request access from
   the recipient**. Share the direct link only with its intended recipient.
   Invitation URLs grant access for seven days. Keep them out of logs and issues.
2. Connect the source mailbox from the invitation. Back in the operator console,
   review the connected mailbox and select the destination and folders.
3. Choose **Run preflight**. By default, the copy waits for you to review the
   results and choose **Start migration**. To approve the copy in advance, select
   **Start migration automatically after a successful preflight** before you
   submit setup. The worker checks that the preflight result is current before
   it starts copying.
4. Review the transfer and verification results. Compare the destination with
   the selected source folders before trying a larger migration.

Reconnecting the source requires a new review. Use
`php artisan migrator:revoke <request-id>` to revoke an invitation. See the
[preflight guide](docs/production-preflight.md) for result validity, transfer
limits and how to change auto-start while checks are running.

## Live source editing

The development command reads source directly and disables opcode caching.
Edit PHP, Blade, CSS or JavaScript and refresh. Laravel's queue listener loads
fresh application code for each job. Avoid caching configuration, routes or views
in development. Run `composer install` after dependency changes and
`php artisan migrate` after schema changes. No Docker rebuild is needed.

## Runtime controls

```sh
composer dev                            # foreground; Ctrl+C stops gracefully
composer dev -- --background            # detached
php artisan migrator:dev status
php artisan migrator:dev stop
php artisan migrator:dev restart --background
```

Laravel handles scheduling and queue execution. Stopping waits for an active
migration to finish. No host service installation is needed. Native workers need
Linux, PHP, Python, socat, Bubblewrap and imapsync; the optional Compose package
includes runtime dependencies in its images. See
[native development and Docker distribution](docs/native-development.md).

## Tests

```sh
composer test
python3 -m unittest discover -s tests -p 'test_*.py'
python3 tests/setup_smoke.py
```

The setup smoke test uses a disposable checkout/database and skips OS package
installation. It checks fresh startup, repeat runs, preservation of existing
configuration/data, and refusal of unsafe database/key replacement.

See [Deployment and SuiteDash](docs/deployment.md) and the [isolated worker integration plan](docs/worker.md).

State recovery and backups belong to the hosting platform; see [infrastructure responsibilities](docs/infrastructure.md).

See [admin email notifications](docs/notifications.md) to configure SMTP alerts.

See [production migration preflight](docs/production-preflight.md) and
[operator cancellation and recovery](docs/operator-cancellation.md).

See [recipient flow and connection reuse](docs/recipient-experience.md).

See [generic IMAP sources](docs/generic-imap-source.md) and the [remaining feature gaps](docs/roadmap.md).

## Editions and license

Run the self-hosted edition with the setup above. The [hosted pilot](docs/hosted-pilot.md)
adds workspace registration and prepaid mailbox credits to separately managed
installations.

Application source is available under the [MIT License](LICENSE). Bundled
third-party components retain their own license notices.
