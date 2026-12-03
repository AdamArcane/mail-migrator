# Isolated IMAP worker integration plan

The current development runtime uses Laravel queue dispatch and native
unprivileged Bubblewrap process isolation, with Docker optional. See
[native development](native-development.md) for the implemented architecture,
startup and validation commands. The container-focused plan below describes the
original backend and its isolation requirements.

## First test

- Use two disposable test mailboxes with synthetic messages and a uniquely named folder. Pin a reviewed imapsync release and verify its current CLI, license and image provenance before packaging it.
- Run the tool in an ephemeral, non-root container with a read-only root filesystem, a temporary work mount, dropped capabilities, resource limits and a wall-clock deadline. Give it no Docker socket, application database mount or inbound port. Restrict egress to DNS and the approved test IMAP endpoints. Validate the IMAP server's certificate and hostname on each side. Keep endpoint selection on a server-side allowlist and verify resolved addresses to prevent access to internal services.
- Run a connection-only check first, then copy the test folder from source to destination. Keep all source data and destination data intact. Supply credentials through per-run private files on tmpfs or an equivalent secret channel supported by the reviewed CLI. Avoid secrets in arguments, environment dumps and logs. Pass arguments as an array, disable verbose/raw IMAP traces and retain only sanitized counts and exit categories.
- Compare folder and message counts, sample flags, dates and attachments, rerun to verify duplicate handling, and check that interruption and bad credentials produce a visible, sanitized failure. Revoke the test credentials after validation. [imapsync documentation](https://imapsync.lamiral.info/)

## IMAP batching

Set `ARCANE_IMAP_BATCHING=true` to test batching on future copy attempts.
The isolated worker builds a copy-engine variant from the checksum-verified
imapsync source. It retains the normal preflight, folder selection, duplicate
comparison and verification phases.

The worker can fetch and append up to 16 messages, bounded to 4 MiB per batch.
The destination must advertise MULTIAPPEND, LITERAL+ and UIDPLUS. The worker
uses individual transfers for unsupported capabilities or messages outside the
batch limits. A tagged rejection also falls back to individual copies. When a
batch write loses its confirmation, the job stops and a fresh destination
comparison is required before retrying the original scope.

The worker log records the total count of messages committed in batches. Test
with disposable mailboxes before enabling the option on a production worker.

## Queue contract

- Introduce a separate transfer record with validated source and destination references, authorization type and credential reference. Keep mock requests outside the real queue. Require authorization on each endpoint and freeze the selected endpoints before queuing.
- Use a durable queue or transactional outbox so saving a queued transfer and making it claimable happen together. The worker claims by ID with an expiring lease and unique attempt identifier. Fence progress and terminal writes with that identifier. Persist checkpoints and make retries bounded, with a single active attempt per transfer and idempotent copies verified against the test fixtures.
- A dedicated runner hands an ephemeral worker the validated job specification and short-lived secrets for that attempt. Persist only sanitized progress, timestamps and a limited set of failure categories. Cancellation revokes future claims and stops the current process, with process cleanup and a terminal status recorded. Test failures during handoff, retries and cancellation before enabling automatic real starts.

## Provider gates

- Register separate test OAuth apps with exact HTTPS callback URLs. Implement one-use state bound to the session, provider, request and intended endpoint, PKCE with S256, and server-side code exchange. Verify the consented mailbox identity and require operator review before starting. Encrypt stored refresh tokens, scope access to the runner, and implement expiry, revocation and deletion. Test cross-request state substitution, replay, denial, expired tokens and revoked consent.
- Google IMAP uses SASL XOAUTH2 with the full Gmail mail scope. Confirm applicable Google verification and security assessment requirements before enabling external users. [Google IMAP OAuth documentation](https://developers.google.com/workspace/gmail/imap/xoauth2-protocol)
- Microsoft delegated IMAP uses `https://outlook.office.com/IMAP.AccessAsUser.All`. Validate supported account types, tenant consent, mailbox IMAP settings and refresh behavior using dedicated test accounts. [Microsoft IMAP OAuth documentation](https://learn.microsoft.com/en-us/exchange/client-developer/legacy-protocols/how-to-authenticate-an-imap-pop-smtp-application-by-using-oauth)

## Legacy manual test workflow

The legacy runner supports one explicit test request at a time. Install `socat`
on the host, then build the pinned worker image and create the private temporary
directory for the account that runs the worker.

```sh
sudo install -d -m 700 -o "$(id -un)" -g "$(id -gn)" /run/arcane-imap-secrets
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

Renewable Google jobs have a six-hour hard deadline by default, configured with
`MIGRATOR_WORKER_MAX_RUN_SECONDS` (300..21600). The transfer cap defaults to
50 MiB (`MIGRATOR_WORKER_MAX_BYTES`). Limits are saved with each attempt.
Access-only jobs are limited to 15 minutes or the remaining token lifetime.
Login checks have a 180-second limit. The worker renews a 180-second lease every
30 seconds and records its current phase. Heartbeats cannot revive an expired
lease or extend the hard deadline. The dispatcher also enforces a wall-clock limit.
When selecting the next eligible job,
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

## Browser Google consent

Create a Google OAuth **Web application** client with the exact callback `/oauth/google/callback` at your application's origin. Configure `MIGRATOR_GOOGLE_CLIENT_ID` and `MIGRATOR_GOOGLE_CLIENT_SECRET` in the private environment, then recreate the app container. If the Google project is in Testing or Internal mode, configure the audience in Google Cloud. The legacy `worker/configure-google-web` helper can still load downloaded client settings. The recipient chooses which mailbox to authorize.

Issue an invitation with `sudo docker compose exec -u www-data app php artisan migrator:invite --google`, or use **Create invitation** in the operator UI. Supply a name only. The recipient chooses a supported provider (currently Google), selects an account in Google's chooser, and grants mail access. The app obtains the verified mailbox address from Google's user-info response using the access token. It does not trust a browser-posted email address. Authorization returns to **Waiting for operator approval**; it never queues a copy. Laravel stores access and refresh tokens encrypted. New authorization requests use
`access_type=offline` and `prompt=select_account consent`; existing access-only
connections need one reconnect to obtain a refresh grant. Grants that return no
refresh token retain the bounded legacy behavior. Google audience and grant
expiry rules still apply. [Google offline access documentation](https://developers.google.com/identity/protocols/oauth2/web-server#offline)

Enter the destination password with `bash worker/enter-credentials`, then start the copy with `bash worker/run-test REQUEST_ID DESTINATION_DIR`. The runner writes only the short-lived access token into a private temporary file
and removes it during cleanup. Refresh tokens stay in the application database.
The supervisor requests renewal before access expires and atomically replaces the
access-token file in a read-only mounted directory; imapsync rereads this path on
reconnect. Renewals verify the same mailbox identity, serialize with an expiring
claim, and cannot overwrite a later connection. Invalid grants require fresh
consent; temporary provider failures preserve the grant. Completion, explicit cancellation, revocation, expiry and permanent refresh
failures delete the stored grant. Ordinary failures and interrupted-attempt
recovery retain a usable encrypted refresh grant within the invitation lifetime
so the operator can review and retry without recipient reauthorization.
[imapsync token-file behavior](https://imapsync.lamiral.info/FAQ.d/FAQ.XOAUTH2.txt) The regular invitation and three-argument runner remain available for the existing Desktop test workflow. Google authorization never starts a copy automatically.

## Invitation workflow

Create a named invitation and share its direct URL or optional SuiteDash embed. The recipient chooses the provider and mailbox. Google and generic IMAP are enabled providers; unsupported providers are not offered and are rejected by the authorization dispatcher. Provider names and authorization handlers are registered together in `SupportedSourceProviders`.

After consent, open **Set up migration** and review the connected source. Choose
the destination and folders, then run preflight with manual approval or opt in to
auto-start. A connection-review token binds the form to the source connection.
Automatic token renewal preserves the review token. Before consuming credentials,
the worker checks that the connection snapshot and approved scope still agree.
The legacy `expected_source_email` column stores that snapshot. [Migration preflight and approval](production-preflight.md)

Every Google authorization uses `prompt=select_account consent` with no `login_hint`. Existing invitations, including those with an old preselected address, allow the recipient to choose a different account. `MIGRATOR_TEST_GOOGLE_SOURCES` and `MIGRATOR_GOOGLE_TEST_EMAIL` no longer restrict consent. They remain readable only for historical data-migration compatibility. The deprecated CLI `--source` option is rejected with instructions to let the recipient choose during authorization.

Reconnect is available on direct and embedded invitations until the worker claims the request, including while queued and while consent is fresh. Reconnecting clears the old connection, approval, selected source/folder scope, folder cache and per-attempt destination credential; saved destination accounts and prior attempt history remain intact. Fresh consent records the newly selected mailbox and requires a new operator review. A running or completed attempt cannot be reauthorized through the client endpoint.

Operators can enter a destination in the browser or choose a saved or VM-configured destination. For VM-configured accounts in `MIGRATOR_TEST_DESTINATIONS`, provision a private saved password before adding the account. The original host and login in `worker/mailboxes.local` use `~/.config/arcane-imap-worker/destination`. Other configured pairs use a filename beginning with `destination-` followed by the SHA-256 hex digest of the exact IMAP hostname, a newline, and the login (no trailing newline). Use mode `0600` and worker ownership. The web app never reads these files.

## Message totals and live progress

The successful dry-run summary supplies the estimated number of new messages to
copy across the selected folders. Existing destination messages are excluded.
During copying, the phase supervisor reads confirmed copy events from the private
worker log and publishes numeric counts at most every five seconds. The final
copy summary reconciles the count. Log text, folder names and message content are
never sent through the progress command.

The invitation, portal embed and operator detail page show the estimate, copied
count, progress bar and a separate verification step. They refresh automatically
while queued or running. Mail arriving after preview can change the actual count;
the bar is bounded at 100% while the actual copied count remains visible. Empty
runs avoid division by zero. Totals are unavailable for historical attempts run
before this feature. Progress writes require the current, live attempt and the
correct phase, cannot decrease a count or change a saved estimate, and never
extend the worker lease. Retrying starts a fresh progress record.

Exit 118 is recorded as `transfer_limit` and shown on all progress pages.

Recipient invitation and embedded pages show a simple automatically updating
status indicator. Message totals, copied counts, percentages and detailed failure
guidance are shown only on operator detail pages. Prior-attempt progress is hidden
while a recipient reconnects or a retry awaits approval; attempt history remains.

After any worker attempt, reconnecting is a retry of that same source mailbox.
The server validates the Google-verified email against the original saved attempt
scope (or the verified legacy connection snapshot). Another mailbox is rejected
without storing its credentials. Missing original identity requires operator
review. Account changes remain available before the first worker claim; a new
source after that requires a new invitation. Fresh consent still requires manual
operator review before any copy resumes.

Operator retries restore the destination and selected folders from the saved
attempt scope. After same-mailbox reconnect, setup shows a read-only summary and
Resume migration. Queueing revalidates those original folders and destination;
submitted replacement fields cannot alter the resumed scope. Saved destination
credentials are reused. A one-time destination password must be entered again
because attempt credentials are cleared after use. The copy checks the existing
destination and skips messages already present, then runs the normal verification.
