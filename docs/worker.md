# Isolated IMAP worker integration plan

## First test

- Use two disposable test mailboxes with synthetic messages and a uniquely named folder. Pin a reviewed imapsync release and verify its current CLI, license and image provenance before packaging it.
- Run the tool in an ephemeral, non-root container with a read-only root filesystem, a temporary work mount, dropped capabilities, resource limits and a wall-clock deadline. Give it no Docker socket, application database mount or inbound port. Restrict egress to DNS and the approved test IMAP endpoints. Validate the IMAP server's certificate and hostname on each side. Keep endpoint selection on a server-side allowlist and verify resolved addresses to prevent access to internal services.
- Run a connection-only check first, then copy the test folder from source to destination. Keep all source data and destination data intact. Supply credentials through per-run private files on tmpfs or an equivalent secret channel supported by the reviewed CLI. Avoid secrets in arguments, environment dumps and logs. Pass arguments as an array, disable verbose/raw IMAP traces and retain only sanitized counts and exit categories.
- Compare folder and message counts, sample flags, dates and attachments, rerun to verify duplicate handling, and check that interruption and bad credentials produce a visible, sanitized failure. Revoke the test credentials after validation. [imapsync documentation](https://imapsync.lamiral.info/)

## Queue contract

- Introduce a separate transfer record with validated source and destination references, authorization type and credential reference. Keep mock requests outside the real queue. Require authorization on each endpoint and freeze the selected endpoints before queuing.
- Use a durable queue or transactional outbox so saving a queued transfer and making it claimable happen together. The worker claims by ID with an expiring lease and unique attempt identifier. Fence progress and terminal writes with that identifier. Persist checkpoints and make retries bounded, with a single active attempt per transfer and idempotent copies verified against the test fixtures.
- A dedicated runner hands an ephemeral worker the validated job specification and short-lived secrets for that attempt. Persist only sanitized progress, timestamps and a limited set of failure categories. Cancellation revokes future claims and stops the current process, with process cleanup and a terminal status recorded. Test failures during handoff, retries and cancellation before enabling automatic real starts.

## Provider gates

- Register separate test OAuth apps with exact HTTPS callback URLs. Implement one-use state bound to the session, provider, request and intended endpoint, PKCE with S256, and server-side code exchange. Verify the consented account against the expected test mailbox. Encrypt stored refresh tokens, scope access to the runner, and implement expiry, revocation and deletion. Test cross-request state substitution, replay, denial, expired tokens and revoked consent.
- Google IMAP uses SASL XOAUTH2 with the full Gmail mail scope. Confirm applicable Google verification and security assessment requirements before enabling external users. [Google IMAP OAuth documentation](https://developers.google.com/workspace/gmail/imap/xoauth2-protocol)
- Microsoft delegated IMAP uses `https://outlook.office.com/IMAP.AccessAsUser.All`. Validate supported account types, tenant consent, mailbox IMAP settings and refresh behavior using dedicated test accounts. [Microsoft IMAP OAuth documentation](https://learn.microsoft.com/en-us/exchange/client-developer/legacy-protocols/how-to-authenticate-an-imap-pop-smtp-application-by-using-oauth)

## Manual staging operator workflow

The staging runner supports one explicit test request at a time. Install `socat` on the VM, then build the pinned worker image and create the private temporary directory as the operator. Substitute the operator account if it differs from `deploy`.

```sh
sudo install -d -m 700 -o deploy -g deploy /run/arcane-imap-secrets
sudo docker build -t arcane-imap-worker:2.326 worker
```

Create `worker/mailboxes.local` with permissions `0600`, owned by the operator. Use three lines in this order: the disposable Google login, the destination TLS IMAP hostname, and the disposable destination login. The runner uses port 993 for both servers, accepts public IPv4 endpoints, and only copies `Arcane-IMAP-Test`. Keep the local configuration and all credentials out of Git. The web image excludes the entire worker directory.

Use the Desktop client and the SSH loopback tunnel to run `python3 worker/google-consent CLIENT_JSON SOURCE_EMAIL` on the VM. The uploaded JSON must be mode `0600` in a private `/run/arcane-imap-secrets/arcane-google-<uid>.*` directory. Forward local TCP 18765 to VM loopback TCP 18765 in the same SSH connection. Run `bash worker/enter-credentials` interactively as the operator to enter the disposable destination password. These commands print directories, never tokens or passwords. The temporary directory must be recreated after a VM reboot.

Issue an invitation with `sudo docker compose exec -u www-data app php artisan migrator:invite` while the app is configured for manual mode. Open the invitation and finish simulated consent so the status says “Waiting for operator approval.” This client interaction is independent of the real test credentials entered on the VM. Then start the test from the checkout as the operator:

```sh
bash worker/run-test REQUEST_ID GOOGLE_DIR DESTINATION_DIR
```

Refresh the client status page during the run. The runner claims the request once, checks both logins, previews the single-folder operation, copies it and reruns the copy. A successful result requires zero messages transferred on the rerun and matching folder counts. It removes the supplied temporary credential files after success. The worker runs as a non-root process in a read-only container with networking disabled, reaching the two validated endpoints through private Unix-socket relays on the host. Laravel receives only status transitions through Artisan. Failed runs preserve the credentials for investigation until the operator removes them or the VM reboots. Interrupted tracked attempts recover automatically after their deadline; see Worker interruption recovery below.

## Worker interruption recovery

Each claim now requires a fresh `--attempt=UUID`. The claim, consumed credentials,
saved scope, and attempt record commit in one database transaction. Results and
phase checks require the same active attempt ID and an unexpired deadline.
Migration details retain attempt history, scope, timestamps, sanitized failure
guidance, and copy counts across reauthorization and retries.

The dispatcher limits a run to 15 minutes; each IMAP phase remains limited to
180 seconds. Attempts expire after 20 minutes. On each timer tick,
`migrator:next-test` marks expired attempts interrupted. Operators may also run
`php artisan migrator:recover-tests`. Recovery never queues a retry: request
fresh authorization and review the scope before manually starting again.
Old attempt IDs cannot update newer results or be reused for a claim.

The dispatcher acquires the runner's exclusive host lock before removing any
orphan containers carrying the `arcane.mail-migrator.worker=true` label. It
stops these before selecting another job, then removes abandoned operator-owned
private `relay.*` directories so a SIGKILL cannot leave staged credentials behind.
The same host lock protects active runs from this cleanup. The systemd unit recreates the private
runtime directory after boot. Install the updated unit and run
`sudo systemctl daemon-reload` when deploying this change.

Deploy the app schema and runner together with dispatch paused and no active
copy. Pre-existing running requests have no attempt record: confirm no worker
is active and close them before deploying. For tracked attempts, use automatic
deadline recovery rather than an unfenced manual result update.

## Browser Google consent for staging

Create a Google OAuth **Web application** client in the test project. Register the staging HTTPS origin followed by `/oauth/google/callback` as the authorized redirect URI. For External Testing, add only the intended disposable Google mailbox as a test user. Configure `MIGRATOR_GOOGLE_CLIENT_ID`, `MIGRATOR_GOOGLE_CLIENT_SECRET` and `MIGRATOR_GOOGLE_TEST_EMAIL` in the VM's private `.env`, then recreate the app container. To configure from downloaded JSON, stream it over SSH into `python3 worker/configure-google-web` from the VM checkout. The helper uses the existing source mailbox allowlist and verifies the registered redirect. Keep the email in sync with the source login in `worker/mailboxes.local`. Use a separate client from the Desktop test helper.

Issue an invitation with `sudo docker compose exec -u www-data app php artisan migrator:invite --google`. The invitee opens Google in a top-level tab and returns to the status page. Google must report the configured verified identity and grant the Gmail IMAP scope. Laravel stores only an encrypted, short-lived access token. Consent can be repeated before a claim if the token expires. No refresh token is used.

Enter the destination password with `bash worker/enter-credentials`, then start the copy with `bash worker/run-test REQUEST_ID DESTINATION_DIR`. The runner consumes the source token once into a private temporary file and removes it during cleanup. The regular invitation and three-argument runner remain available for the existing Desktop test workflow. Google authorization never starts a copy automatically.

## Invitation workflow

Create an invitation with a name and source provider. Share the direct URL, or put the optional iframe URL in the client’s SuiteDash embed. After the invitee authorizes the staging Google mailbox, open **Set up migration**, check the connected source, choose a destination and select folders from the Google IMAP hierarchy, then click **Start migration**. Select each subfolder you want to include. The worker uses the saved scope for that queued attempt and checks folder visibility before copying.

Operators can enter a destination in the browser or choose a saved or VM-configured destination. For VM-configured accounts in `MIGRATOR_TEST_DESTINATIONS`, provision a private saved password before adding the account. The original host and login in `worker/mailboxes.local` use `~/.config/arcane-imap-worker/destination`. Other configured pairs use a filename beginning with `destination-` followed by the SHA-256 hex digest of the exact IMAP hostname, a newline, and the login (no trailing newline). Use mode `0600` and worker ownership. The web app never reads these files.
