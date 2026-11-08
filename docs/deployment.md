# Debian VM deployment

The default development workflow is `composer dev`: Laravel manages the web
preview, queue listener and scheduler without host service units. See
[native development and Docker distribution](native-development.md) for setup,
controls and the optional four-service Compose package. Do not start the retained
old Docker database against this host's newer native state.

Backup and recovery scheduling are handled by the hosting platform. See
[infrastructure responsibilities](infrastructure.md) for the state and matching
key a platform snapshot must preserve.

1. Create a dedicated Debian 13 VM on Proxmox. Install Docker Engine with the Compose plugin and enroll the VM in Tailscale. Restrict tailnet access to designated operators and testers. Use a dedicated deployment identity on the VM and a read-only GitHub deploy key kept outside the checkout. Treat Docker access as administrator access on the VM.
2. Clone the private repository, check out a reviewed commit, then copy `.env.example` as described in the README. Keep file permissions at `0600`. Set `APP_URL` to the exact HTTPS origin clients will visit and `SESSION_SECURE_COOKIE=true`. Keep `APP_DEBUG=false`. Generate a unique `APP_KEY` for this environment.
3. Build with `docker compose build`, migrate with `docker compose run --rm --no-deps app php artisan migrate --force`, then start all services with `docker compose up -d`. The app publishes only on VM loopback and uses a named volume for SQLite. Enable MagicDNS and HTTPS for the tailnet. Run `sudo tailscale serve --bg http://127.0.0.1:8080` on the VM, then check `tailscale serve status` and use the reported HTTPS hostname for `APP_URL`. If you edit `.env`, apply the change with `docker compose up -d`. [Tailscale Serve documentation](https://tailscale.com/docs/reference/tailscale-cli/serve)
4. From a permitted tailnet device, verify `https://<vm-name>.<tailnet>.ts.net/up`. Issue and open a new test invitation, confirm the browser lands on a clean status URL, and exercise manual and automatic start with separate requests. Verify the cookie is Secure and HttpOnly. Test the revoked and expired cases, and confirm a browser outside the tailnet cannot reach the service. If the app rejects the host, check that the proxy forwards the original Host and that it matches `APP_URL`.
5. For updates, follow the infrastructure's snapshot policy, build the new image, pause dispatch and stop ingress during schema changes, run migrations as `www-data`, then smoke test before restoring ingress and dispatch. Any infrastructure restore must use the matching database, app key, and app version. Keep secrets outside GitHub. Use `docker compose down` without the volume removal flag.

Session files live inside the app container. Recreating it signs out testers, who can reopen a still-valid invite. The health endpoint confirms Laravel can boot. The invitation smoke test also exercises storage and the database.

## SuiteDash

Use a client-restricted portal page with a per-client external link to the invitation. Open it as a top-level page in the current tab. Verify access as the assigned test client and as an unrelated client before sharing it. SuiteDash visibility and the invitation itself are separate access checks. While Serve is tailnet-only, each test browser must have access to that tailnet.

On staging, the operator page creates a read-only iframe URL and a direct invitation URL. Add the iframe URL to a client-restricted SuiteDash iFrame Block. Only `https://portal.arcanetechct.com` may frame that endpoint. It does not depend on a third-party cookie. The embedded invitation opens the full Laravel flow in the existing top-level tab, where Google authorization and its callback stay outside frames. If the portal sandboxes its iframe, permit top-level navigation on a user click; otherwise the user can open the direct link manually in a new tab. Keep the direct link available for browsers or portal settings that block the iframe. [SuiteDash iframe documentation](https://help.suitedash.com/article/641-blocks-iframe-block)

## Staging operator access

Set `MIGRATOR_OPERATOR_LOGIN` to the exact allowed Tailscale login and recreate the app. Visit `/operator` from that tailnet identity. The app trusts Tailscale Serve's verified identity header, so keep the backend bound to VM loopback and accessible only through Serve and trusted VM operators. Leave the variable empty if deploying behind another proxy until that deployment has its own operator authentication. [Tailscale Serve identity headers](https://tailscale.com/docs/features/tailscale-serve#identity-headers)

The operator can create invitations and explicitly approve preflights and
copies. Laravel's scheduler enqueues dispatch checks and runs notification scans;
Laravel's queue worker processes those checks. Native development starts both
with `composer dev`; Compose distribution supplies dedicated `queue`, `scheduler`
and isolated `transfer` services. Do not install the retired host polling timers.
See the runtime guide for saved credentials, transfer isolation and shutdown.

## Later VPS deployment

Reuse the app image and Compose layout, with separate environment configuration, key and database volume. Keep the app on loopback behind an HTTPS reverse proxy that preserves Host. Disable request URL logging at ingress or redact invitation and future OAuth callback paths, including in tracing and error collection. Reissue invitations for the new hostname. Keep the starter behind an access boundary until the OAuth, worker and client access checks in the integration plan are complete.
