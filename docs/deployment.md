# Deployment and SuiteDash

The default development workflow is `composer dev`: Laravel manages the web
preview, queue listener and scheduler without host service units. See
[native development and Docker distribution](native-development.md) for setup,
controls and the optional four-service Compose package.

Backup and recovery scheduling are handled by the hosting platform. See
[infrastructure responsibilities](infrastructure.md) for the state and matching
key a platform snapshot must preserve.

1. Provision a Linux host with Docker Engine and the Compose plugin. Restrict beta access to designated operators and testers. Use a dedicated deployment account and keep credentials outside the checkout. Treat Docker access as administrator access on the host.
2. Clone the repository and check out a reviewed version. Copy `.env.example` to `.env` and set file permissions to `0600`. Set `APP_URL` to the exact HTTPS origin clients will visit and `SESSION_SECURE_COOKIE=true`. Keep `APP_DEBUG=false`. Generate a unique `APP_KEY` for this environment.
3. Build with `docker compose build`, migrate with `docker compose run --rm --no-deps --user www-data app php artisan migrate --force`, then start all services with `docker compose up -d`. The app publishes only on VM loopback and uses named volumes for SQLite and shared Laravel storage. For a tailnet-only environment, enable MagicDNS and HTTPS and run `sudo tailscale serve --bg http://127.0.0.1:8080` on the VM. Check `tailscale serve status` and use the reported HTTPS hostname for `APP_URL`. If you edit `.env`, apply the change with `docker compose up -d`. [Tailscale Serve documentation](https://tailscale.com/docs/reference/tailscale-cli/serve)
4. From a permitted device, check `/up` at your HTTPS origin. Open a test invitation and confirm the browser lands on a status URL without the invitation token. Exercise manual approval and preflight auto-start with separate requests. Verify the cookie is Secure and HttpOnly. Test revoked and expired links and confirm your access boundary blocks unauthorized browsers. If the app rejects the host, check that the proxy preserves `Host` and that it matches `APP_URL`.
5. For updates, pause dispatch and let active transfers finish. Follow the infrastructure's snapshot policy, stop ingress during schema changes and run migrations as `www-data`. Smoke test before restoring ingress and dispatch. Restore only a matching database, app key and app version. Use `docker compose down` without the volume removal flag.

Compose stores session files in the shared `migrator-storage` volume. Use `/up`
for web liveness and `/ready` to monitor whether the migration runtime is ready.
`/ready` responds with HTTP 503 if the database check fails, either runtime
heartbeat is more than three minutes old, or a migration queue failure awaits
review. Its response contains a single status field. Investigate with
`php artisan migrator:runtime-health` and `php artisan queue:failed`.

## SuiteDash

Use a client-restricted portal page with a per-client external link to the invitation. Open it as a top-level page in the current tab. Verify access as the assigned test client and as an unrelated client before sharing it. SuiteDash visibility and the invitation itself are separate access checks. While Serve is tailnet-only, each test browser must have access to that tailnet.

The built-in read-only iframe is restricted to the Arcane Tech portal. For other
portal origins, use the direct invitation link. In the iframe, the invitation
opens the full flow in the top-level tab so Google authorization and its callback
stay outside frames. Keep the direct link available for browsers or portal
settings that block the iframe. [SuiteDash iframe documentation](https://help.suitedash.com/article/641-blocks-iframe-block)

## Operator access

Provision the first local administrator and sign in at `/operator/login`.
In Compose, run this from the deployment directory and enter the password when
prompted.

```sh
docker compose exec --user www-data app php artisan migrator:operator admin@example.com --role=admin
```

Tailscale access restricts network reachability. The app checks the signed-in
operator account separately. [Operator authentication and roles](operator-authentication.md)

The operator can create invitations and approve copies after preflight or opt
into auto-start. Laravel's scheduler enqueues dispatch checks and runs notification
scans. Laravel's queue worker processes those checks. Native development starts both
with `composer dev`; Compose distribution supplies dedicated `queue`, `scheduler`
and isolated `transfer` services. Do not install the retired host polling timers.
See the runtime guide for saved credentials, transfer isolation and shutdown.

## HTTPS reverse proxy

Keep the app on loopback behind an HTTPS reverse proxy that preserves `Host`.
Configure the proxy to replace incoming `X-Forwarded-Proto` and
`X-Forwarded-For` headers with the original scheme and client address it has
verified. If Laravel sees a non-loopback peer, such as the local Docker
gateway, set `MIGRATOR_TRUSTED_PROXIES` to the exact IP address Laravel sees for
that peer. Supply multiple exact addresses separated by commas if needed.
Verify HTTPS redirects and client IP handling on the actual ingress.

For an operator-managed pilot, restrict `/operator` and its subpaths at ingress
to the Arcane Tech operator access boundary. Recipients need public access to
`/invite/*`, `/migration/*`, the enabled provider callbacks under `/oauth/*`,
and the app's public assets. Include `/embed/*` only when the portal uses it.
Give the external monitor access to `/up` and `/ready`.
Disable request URL logging at ingress or redact invitation and OAuth callback
URLs, including in tracing and error collection. Reissue invitations if the
public hostname changes.

## Managed pilot acceptance

1. Provision the production administrator and verify sign-in through the
   operator ingress. From an external recipient browser, confirm direct access
   to operator routes is blocked and the invitation opens without retaining the
   token in the status URL. Check Secure and HttpOnly cookies, expired and
   revoked invitations, and the actual OAuth callbacks for the enabled providers.
2. Configure only providers cleared for use in the pilot. Use disposable
   mailboxes to test consent or password login, folder discovery, a manual
   preflight and copy, and the opt-in auto-start path. For OAuth connections,
   confirm that renewal works during a transfer that outlasts the initial token.
3. Pilot representative mailbox sizes within the reviewed transfer limits.
   Compare folder counts and sample message dates, flags and attachments.
   Rerun the same scope to check for duplicates. In a disposable migration,
   interrupt a copy, reconcile the destination and verify recovery with the
   original approved scope. Record the supported providers, sizes and expected
   turnaround before promising them to customers.
4. From a monitor outside the application host, verify HTTPS liveness and
   readiness. In a disposable environment, stop the scheduler for more than
   three minutes and confirm that readiness alerts while web liveness still
   passes. Restore a platform backup with its matching application key and
   reconcile pending work with dispatch paused before resuming.
5. Document who receives alerts, how customers reach support, which mailbox
   access is retained for follow-up, and when saved connections and migration
   records are removed. Verify credential cleanup using a disposable request.
