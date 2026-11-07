# Arcane Tech Mail Migrator handoff

Updated November 7, 2026.

## Current product and deployment

Laravel 13 and Docker Compose on the tailnet-only staging VM `ats-mm`.
Checkout: `/home/deploy/arcane-mail-migrator`. Operator UI:
https://ats-mm.shark-tegu.ts.net/operator. The backend is loopback-only and the
operator/admin identity is checked against Tailscale Serve's verified login.

The operator creates a named invitation. The recipient opens it, chooses a
supported source provider, and authorizes the mailbox they want to migrate. Consent does not start a copy. After acceptance, the operator
reviews the source, chooses the destination and folders, then starts manually.
The worker performs login, folder preview, copy, and duplicate-verification
passes. Results and approved scope are retained per attempt.

Direct invitations work independently of SuiteDash. Optional SuiteDash embeds
show read-only status and open Google consent in a top-level tab. Microsoft
OAuth and general IMAP source passwords remain deferred.

## Recipient-selected source provider and mailbox

The operator creates a named invitation without choosing the source provider or
account. The recipient selects from implemented provider adapters and authorizes
the mailbox they want to migrate. Only Google is listed/enabled today; Microsoft
and generic IMAP are not available. SupportedSourceProviders keeps labels and
real authorization handlers together.

Google always requests account selection with no login hint. The app accepts any
valid Google-verified email returned for the granted access token and full mail
scope. It does not compare against a preset invitation address or an app allowlist.
Old invitations work with the new behavior without recreating them. Google Cloud
OAuth audience/testing restrictions remain separate platform configuration.

The connected account is shown to the recipient and operator after consent.
Consent never starts a copy. The operator setup form carries a connection-review
MAC, so stale setup pages cannot approve a different or renewed mailbox connection.
Starting reconnect withdraws approval and clears the old account, access token,
folder cache, selected scope and per-attempt destination credential. Prior attempt
history and saved destination accounts are preserved. A new connection requires
fresh review. Reconnect is available while waiting or queued, but blocked after
worker claim. Claims remain fenced against the operator-approved scope/account.

The legacy expected_source_email column is now a verified connection snapshot,
set from Google's response and used for worker guards, not a preselection rule.
Legacy test-email/source-list config remains only for historical migration
fallback; it does not restrict new consent. CLI --source is deprecated/rejected.

## Worker and recovery

- `arcane-imap-test.timer` dispatches only explicitly approved jobs.
- A host lock limits work to one active copy. Workers use private endpoint relays,
  a non-root container, a read-only filesystem, and no general network access.
- Transactional claims create unique attempt IDs and consume short-lived tokens
  once. Scope and result writes are fenced to that attempt.
- Runs remain bounded: 180 seconds per IMAP phase, 15 minutes for a dispatched run,
  and a 20-minute attempt deadline. Long production mailbox runs and token renewal
  have not been implemented yet.
- Expired attempts become interrupted failures. Retries need fresh authorization
  and manual approval. Late results cannot overwrite another attempt.
- Dispatcher cleanup removes orphan worker containers and abandoned private run
  directories under the same lock. Systemd recreates runtime storage after boot.

Real staging checks covered two destinations, folder selections, an actual
SIGKILL during copy, automatic interruption recovery using an operator-shortened
one-minute deadline, a successful manual retry (0 copied, 8 skipped, 0 copied on
verification), and a full VM reboot preserving results and attempt history.

## Email notifications

Admin settings: `/operator/settings/notifications`. SMTP host/port, TLS mode,
username, encrypted password, sender, recipients, test delivery and recent email
status are available. Passwords are not rendered, flashed or logged in SMTP
transcripts. `arcane-mail-notifications.timer` checks every minute.

Notifications cover new migration failures/stalled attempts and migration
dispatcher problems. They deduplicate by attempt or active incident, retry failed
mail up to three times, and do not block copying. Independent external uptime
monitoring is needed for a full VM/app/Docker outage. See docs/notifications.md.

The operator's configured SMTP connection, recipients, encrypted credential and
alert preferences were verified unchanged during this update. No extra real test
email was sent. The previously operator-triggered test was accepted by SMTP.

## Backup ownership — explicit product decision

The user requested removal of all app-managed backups, restore scheduling and
backup alerts. Those scripts, units and health checks are removed; both backup
and restore-check timers were disabled and their installed unit files deleted.
Pending legacy backup/restore alerts are cancelled and excluded from delivery.
SMTP, migration alerts, dispatcher alerts and sent email history are retained.

Existing archives in `~/.local/share/arcane-mail-backups`, old manual snapshots,
and recovery keys in `~/.config/arcane-mail-backup` were preserved. No application
code maintains or reads them. Do not restart retired jobs or reintroduce backup
features. Recovery belongs to the VM/storage platform. Preserve matching SQLite,
APP_KEY/environment and persistent worker credentials if infrastructure snapshots
are used; see docs/infrastructure.md. The app stores no mailbox message bodies.

## Latest verification

- 43 Laravel tests / 761 assertions and three dispatcher-report Python tests pass.
- Operator dashboard, invitation form and notification settings return 200.
- Provider choice is visible to the recipient, account preselection is removed,
  stale operator reviews are blocked, and no unsent legacy backup alerts remain.
- SMTP settings and notification preferences match the pre-update fingerprint.
- Only dispatch and notification timers remain active; dispatcher health is clear.
- Staging HTTPS health returns 200. No active/queued mailbox was copied for these
  implementation tests; two-account authorization checks used isolated fixtures.

## Next production work

Recipient-selected source identity with explicit operator review is implemented. Next: durable Google token renewal
and longer bounded runs for larger mailboxes, cancellation/progress controls,
and then public deployment/operator authentication and Google OAuth rollout.
Google OAuth project audience/public rollout remains separately managed. Existing
short worker deadlines and the lack of refresh tokens still limit production-sized runs.

## Working conventions

There is substantial existing uncommitted work; inspect status and preserve it.
No Git push was made by this work. Test in Docker:
`sudo docker build --target test -t arcane-mail-migrator-test .` and
`sudo docker run --rm arcane-mail-migrator-test composer test`.
Python monitor tests: `python3 -m unittest discover -s tests -p 'test_*.py'`.

Pause dispatch and notification polling for coordinated app/schema/worker changes,
let an active copy finish, apply migrations as www-data, recreate Compose, smoke
test, then resume both timers. Follow infrastructure snapshot policy rather than
adding application backup jobs. Keep `.env`, credentials, OAuth files, app keys
and bearer invitation URLs out of Git, logs and handoffs.

## Google account chooser and end-user reconnect

Every authorization explicitly requests account selection and provides no login
hint. Reconnect is visible on direct and embedded invitations while waiting or
queued, including fresh consent. It can change the selected account. The old
connection, approval, folder choices/cache and per-attempt destination credential
are cleared; a new operator review is required. The worker claim/reconnect status
race prevents a running job from being overwritten. All connection identity comes
from Google's verified user-info response, never a user-posted email field.

Build note: clean test-image builds encountered GitHub HTTP 504 package-download
errors. Tests passed with checkout code/views/tests mounted onto the existing
test image's dependencies. composer.lock matched the running app. The production
patch was built without network using the existing app image plus the four
changed runtime files; no dependencies or repository Dockerfile were changed.
Normal clean builds can be retried when package downloads recover.

## Flow correction (November 7)

The user clarified that recipients choose their own provider/account, then the
operator reviews the actual connected mailbox. Removed operator source fields,
app source allowlisting, and expected-account checks from Google authorization.
New invitations have no source address. Verified callbacks record the chosen
account; reconnection can switch accounts on the same invitation and clears old
approval/scope. Added recipient provider selection (Google only), adapter dispatch,
and a connection-review MAC that rejects stale operator forms even after the same
account reconnects. Existing SMTP settings and migration notifications are unchanged.

The previous chronological account-pinning statements describe superseded behavior.
Current behavior is documented in the recipient-selected source section above.
Validation: 43 tests / 761 assertions, using installed dependencies with current
app/routes/views/tests mounted. No real mailbox copy or external test email was
started by these implementation checks.

Live deployment checks: the name-only operator invitation form and notification
settings return 200; an existing pending invitation renders provider choice
without exposing its old preselected address; an unlisted valid email is accepted
by address validation; dispatch and notification timers are active with clear
dispatcher health; HTTPS health is 200. The updated image uses the existing locked
dependencies and copies the current app/config/routes/views. No new dependencies,
schema changes, real authorizations, transfers, or test emails were initiated.
Users should reopen their existing invitation link after deployment.
