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
3. Build with `docker compose build`, migrate with `docker compose run --rm --no-deps app php artisan migrate --force`, then start all services with `docker compose up -d`. The app publishes only on VM loopback and uses a named volume for SQLite. Enable MagicDNS and HTTPS for the tailnet. Run `sudo tailscale serve --bg http://127.0.0.1:8080` on the VM, then check `tailscale serve status` and use the reported HTTPS hostname for `APP_URL`. If you edit `.env`, apply the change with `docker compose up -d`. [Tailscale Serve documentation](https://tailscale.com/docs/reference/tailscale-cli/serve)
4. From a permitted device, check `/up` at your HTTPS origin. Open a test invitation and confirm the browser lands on a status URL without the invitation token. Exercise manual approval and preflight auto-start with separate requests. Verify the cookie is Secure and HttpOnly. Test revoked and expired links and confirm your access boundary blocks unauthorized browsers. If the app rejects the host, check that the proxy preserves `Host` and that it matches `APP_URL`.
5. For updates, pause dispatch and let active transfers finish. Follow the infrastructure's snapshot policy, stop ingress during schema changes and run migrations as `www-data`. Smoke test before restoring ingress and dispatch. Restore only a matching database, app key and app version. Use `docker compose down` without the volume removal flag.

Session files live inside the app container. Recreating it signs out testers, who can reopen a still-valid invite. The health endpoint confirms Laravel can boot. The invitation smoke test also exercises storage and the database.

## SuiteDash

Use a client-restricted portal page with a per-client external link to the invitation. Open it as a top-level page in the current tab. Verify access as the assigned test client and as an unrelated client before sharing it. SuiteDash visibility and the invitation itself are separate access checks. While Serve is tailnet-only, each test browser must have access to that tailnet.

The built-in read-only iframe is restricted to the Arcane Tech portal. For other
portal origins, use the direct invitation link. In the iframe, the invitation
opens the full flow in the top-level tab so Google authorization and its callback
stay outside frames. Keep the direct link available for browsers or portal
settings that block the iframe. [SuiteDash iframe documentation](https://help.suitedash.com/article/641-blocks-iframe-block)

## Operator access

Provision the first local administrator and sign in at `/operator/login`.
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
Disable request URL logging at ingress or redact invitation and OAuth callback
URLs, including in tracing and error collection. Reissue invitations if the
public hostname changes. Keep beta access restricted while validating OAuth,
worker isolation and recipient access.
