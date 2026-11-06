# Debian VM deployment

1. Create a dedicated Debian 13 VM on Proxmox. Install Docker Engine with the Compose plugin and enroll the VM in Tailscale. Restrict tailnet access to designated operators and testers. Use a dedicated deployment identity on the VM and a read-only GitHub deploy key kept outside the checkout. Treat Docker access as administrator access on the VM.
2. Clone the private repository, check out a reviewed commit, then copy `.env.example` as described in the README. Keep file permissions at `0600`. Set `APP_URL` to the exact HTTPS origin clients will visit and `SESSION_SECURE_COOKIE=true`. Keep `APP_DEBUG=false`. Generate a unique `APP_KEY` for this environment.
3. Build, start and migrate using the README commands. The app publishes only on VM loopback and uses a named volume for SQLite. Enable MagicDNS and HTTPS for the tailnet. Run `sudo tailscale serve --bg http://127.0.0.1:8080` on the VM, then check `tailscale serve status` and use the reported HTTPS hostname for `APP_URL`. If you edit `.env`, apply the change with `docker compose up -d`. [Tailscale Serve documentation](https://tailscale.com/docs/reference/tailscale-cli/serve)
4. From a permitted tailnet device, verify `https://<vm-name>.<tailnet>.ts.net/up`. Issue and open a new test invitation, confirm the browser lands on a clean status URL, and exercise manual and automatic start with separate requests. Verify the cookie is Secure and HttpOnly. Test the revoked and expired cases, and confirm a browser outside the tailnet cannot reach the service. If the app rejects the host, check that the proxy forwards the original Host and that it matches `APP_URL`.
5. For updates, back up the database and key separately, build the new image, stop ingress during schema changes, run migrations as `www-data`, then smoke test before restoring ingress. Take a consistent SQLite backup using SQLite's backup API or by stopping the app before copying the volume data. Restore the matching database and previous image together if the schema change requires rollback. Keep backups and the key outside GitHub. Use `docker compose down` without the volume removal flag.

Session files live inside the app container. Recreating it signs out testers, who can reopen a still-valid invite. The health endpoint confirms Laravel can boot. The invitation smoke test also exercises storage and the database.

## SuiteDash

Use a client-restricted portal page with a per-client external link to the invitation. Open it as a top-level page, ideally in a new tab. Verify access as the assigned test client and as an unrelated client before sharing it. SuiteDash visibility and the invitation itself are separate access checks. While Serve is tailnet-only, each test browser must have access to that tailnet.

This starter uses link-out and blocks iframe embedding. If status embedding is later needed, design a dedicated read-only view, explicitly allow the verified SuiteDash origin via CSP, and validate access under modern third-party cookie restrictions. Keep invitation and OAuth flows outside frames. Use a top-level navigation for both provider authorization and its callback. [SuiteDash iframe documentation](https://help.suitedash.com/article/641-blocks-iframe-block)

## Later VPS deployment

Reuse the app image and Compose layout, with separate environment configuration, key and database volume. Keep the app on loopback behind an HTTPS reverse proxy that preserves Host. Disable request URL logging at ingress or redact invitation and future OAuth callback paths, including in tracing and error collection. Reissue invitations for the new hostname. Keep the starter behind an access boundary until the OAuth, worker and client access checks in the integration plan are complete.
