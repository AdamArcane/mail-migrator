# Arcane Tech Mail Migrator handoff

Updated November 8, 2026.

## Native setup for fresh clones

`bash setup.sh` installs Debian/Ubuntu or Arch system dependencies, installs
locked Composer packages, creates configuration/key/database only for a fresh
installation, then starts the Laravel-managed runtime in the background. It
leaves a running instance alone, preserves existing configuration and records,
and refuses missing existing databases/keys and unreviewed migrations. See the
README for the dependency table, supported OS versions and access configuration.

The reviewed imapsync 2.326 Perl source and license are bundled under
`third_party/imapsync`, verified by checksum during setup and exposed read-only
inside the native sandbox. No Docker download is needed for native installation.
The setup preflight checks the tool inside a private namespace including `/proc`;
hosts that disallow that isolation fail before configuration/database creation.
Fresh Debian package installation and app startup were exercised in a disposable
image; its nested container policy blocked the later native `/proc` probe, which
is now part of the earlier preflight. Native isolation passed on the host.

`python3 tests/setup_smoke.py` verifies fresh bootstrap/start, safe repeat runs,
existing config/key/credential/data preservation, refusal of pending migrations,
missing database/key safety and bundled-tool checksum enforcement. The current
running instance was also verified to remain unchanged on setup rerun. The 119
Laravel and 27 Python regression tests passed. Changes remain uncommitted.

## Current runtime — Laravel-managed development

Run `composer dev` for web + Laravel queue listener + Laravel scheduler, or
`composer dev -- --background` for a detached session. Controls are
`php artisan migrator:dev status`, `stop`, and `restart --background`. Native
execution needs no systemd units, cron entries, sudo rights or Docker daemon.
The old web/PHP/queue services and both polling timers are disabled. Native dev
starts manually after reboot. Tailscale Serve and loopback port 8080 are unchanged.

Schedules now live in `routes/console.php`. They enqueue a unique migration job
every 15 seconds and check notifications each minute. Runtime health uses Laravel
heartbeats and failed jobs. The development listener reloads code for each job.
The transfer engine retains approval, preflight, attempt fencing, progress, token
renewal and cancellation. Native imapsync uses unprivileged Bubblewrap and direct
process supervision with PID identity checks; no `systemd-run` calls remain.

Docker distribution packages web, queue, scheduler and a separate network-disabled
transfer service, with no host worker scripts/services or Docker socket mount.
Only the transfer runtime volume is shared with imapsync; app keys and database
are excluded. See `docs/native-development.md` and `AGENTS.md` for current commands.

The active database remains `/var/lib/migrator/database.sqlite`. `.env`, keys,
OAuth/SMTP settings and all existing application table fingerprints were checked
unchanged before cutover. No schema migration was needed. The old stopped Docker
volume remains a snapshot, not a live replica. Changes remain uncommitted.

Validation: 119 Laravel tests / 1,737 assertions and 27 Python tests passed.
Native TLS/isolation/cancellation fixtures and development start/duplicate-start/
schedule/queue/restart/stop checks passed. The built Compose package passed web,
scheduler, queue, sidecar TLS, confirmed cancellation and graceful shutdown checks
using disposable configuration and volumes. Existing HTTPS/operator access and
live source edits passed. Final preservation checks matched every original record
and `.env`; only expected notification scan timestamps advanced. No real mailbox
copy or manual external test email was initiated.

The earlier sections below describe superseded deployment arrangements.

## Previous transition — native host services

The active app now runs directly from `/home/deploy/arcane-mail-migrator` through
`arcane-mail-web.service` (Nginx) and `arcane-mail-php.service` (PHP-FPM 8.5).
Tailscale Serve and the loopback HTTP port remain unchanged. Source edits apply
on refresh; opcode caching is disabled. Leave edits uncommitted for user review.
See `AGENTS.md` and `docs/native-development.md` for the current workflow.

Laravel's `arcane-mail-queue.service` uses `queue:listen`, and the dispatch timer
enqueues unique `DispatchMigration` jobs. Approval, preflight, attempt leases,
progress, token renewal and cancellation checks are retained. imapsync 2.326 runs
in native systemd/Bubblewrap isolation, with the Docker worker backend optional.
Notification health checks cover both dispatch and the Laravel queue.

The original `.env` and keys are unchanged. All pre-existing application table
fingerprints matched after copying the database with SQLite's backup API and
adding the Laravel queue tables. The active database is now the host file
`/var/lib/migrator/database.sqlite`. The old Docker app is stopped and its original
volume retained as a cutover snapshot, not a live replica. Never start it alongside
native services or replace current state with that old volume without review.

Validation: 118 Laravel tests / 1,734 assertions; 29 Python tests; native local
IMAP fixture checks for verified TLS login, filesystem/network isolation and
complete worker cancellation; optional Docker worker TLS fixture login; operator,
asset and Tailscale HTTPS checks. No real mailbox copy or manual test email was
initiated. Native web/queue services and both existing timers are enabled.

Earlier sections describe the previous Docker-based operation.

## Product UI — deployed

The approved Arcane Mail Migrator redesign is deployed. See docs/ui-design.md.
Operator pages share responsive navigation; `/operator/overview` summarizes
migration records, and `/operator` supports search, grouped status filters and
pagination. Details show stages, scope before approval, cancellation and history.
Recipient, IMAP, embed and error pages share matching branding. Follow-ups deployed
white primary button text, removal of redundant back links, collapsed mobile
hamburger navigation, and source-folder collapse/cascading selection with
All/None/Invert controls. Folder DOM tests pass against deployed synthetic markup.

116 Laravel tests / 1,722 assertions passed. Deployed with dispatch/notification
pollers paused and no active migration under the worker lock, then restored both
timers. Authenticated operator-page smoke checks and HTTPS health passed;
notification settings and app-key fingerprints were unchanged. No schema changes,
manual mailbox copies, recipient authorizations, test emails or Git push. Browser
visual verification remains outstanding. App recreation clears browser sessions;
recipients can reopen valid invitation links.

## Generic IMAP source — deployed

The remaining comparison gaps are saved in [docs/roadmap.md](docs/roadmap.md).
Generic IMAP is implemented; see [docs/generic-imap-source.md](docs/generic-imap-source.md).
Recipients choose Other email (IMAP), then enter server, username and password/app
password in the same tab. TLS/993 and STARTTLS/143 are supported with required
certificate/hostname verification and public IPv4 endpoint validation. No
plaintext, certificate bypass, private/shared/reserved endpoints or IP literals.

Login and folder discovery complete before the encrypted connection is saved.
Passwords preserve whitespace, are never flashed/rendered, and reach workers only
through private password files. Usernames need not be email addresses and remain
case-sensitive. Source provider/server/port/transport/login and credential version
are bound to review, preflight and immutable copy retry scope. Google credentials
cannot be redirected to another host or switched to IMAP after a copy claim.
Cancellation/completion/revocation/expiry clear IMAP passwords; ordinary failures
can reuse them inside the invitation lifetime. Source cannot equal destination.

Deployed November 8 with polling paused and no active worker under the host lock.
Applied 2026_11_08_000003_add_imap_source and recreated the app. Deploy
worker/source-connection with the existing runner/helper set. config/cache.php
provides file-backed per-invitation connection rate limits; no dependency changes.
Historical Google-named DB fields and claim command names remain compatible;
SourceConnection and source_provider now define the actual source semantics.

Validation: final isolated Docker image passes 109 Laravel tests / 1,621
assertions; all 24 Python worker tests pass, along with shell syntax and
git diff --check. Security tests cover TLS-before-password, quote escaping,
private/mixed DNS, password flashing, form replay, rate limits, source replacement
races, non-email usernames, provider/endpoint retry locks and self-copy rejection.
Live recipient-form checks authenticated to the existing VM IMAP test account on
both TLS/993 and STARTTLS/143, discovered Arcane-IMAP-Test, verified encryption,
rendered source details for operator review and confirmed no copy was queued.
Both temporary invitations and encrypted credentials were removed. No mailbox
messages were copied or changed, and no SMTP test was sent. Cross-mailbox live
preflight/copy remains pending a separate destination credential. Health returns
200, SMTP settings/preferences match the prior fingerprint, and both pollers are
restored. No Git push was performed.

## Recipient experience and saved connections — deployed

See [docs/recipient-experience.md](docs/recipient-experience.md). Direct invitation
and Google connection forms now stay in the current tab. Portal links navigate
the existing top-level tab, keeping Google outside the iframe. Healthy connected
mailboxes show no-action-needed guidance; account replacement is secondary and
explicitly withdraws approval. Google is shown directly when it is the only
implemented provider. Direct and embedded pages share status wording, waiting
pages continue polling, and expired-link/session pages give recovery guidance.

Ordinary failures and interrupted-attempt recovery now retain a valid encrypted
Google refresh grant within the original invitation lifetime. They clear the
short-lived access token and one-time destination credential. Review and retry
renews access and verifies the same mailbox, then returns to setup for fresh
preflight and approval; no recipient sign-in is needed while the grant works.
Temporary provider failures preserve it. Completion, explicit cancellation,
revocation/expiry, permanent refresh failure and explicit account replacement
still clear grants. Grants are not reused across invitations; already deleted
credentials are not recoverable. Cancellation controls explain disconnection.

Deployed to staging November 8 with polling paused and no active copy; no schema
change was required. The built test image passes 93 Laravel tests / 1,396
assertions; 21 Python tests also pass. Live HTTP fixture checks covered same-tab
Google redirect, top-level portal link, no unnecessary reconnect for healthy
connections, real CSRF/session-expiry messages, saved-grant retry and expired-link
recovery. Provider refresh was stubbed only for this disposable fixture; it was
removed before polling resumed. No real Google consent, mailbox copy or test
email was initiated for this UX change. SMTP settings are preserved.

## Operator cancellation and recovery — deployed and validated

See [docs/operator-cancellation.md](docs/operator-cancellation.md). Queued work
cancels immediately. Active work moves through cancel_requested/cancelling and
becomes cancelled only after host container, relay and staged-secret cleanup.
Late writes, token renewals and claims are fenced. Partial counts remain explicitly
lower bounds in current results and attempt history. Intentional cancellation
exits the dispatcher successfully and does not enqueue migration-failure email.
Recovery after explicit cancellation requires fresh same-mailbox consent, a new
preflight and explicit approval of the original attempted destination/folders.

Deployed November 8, 2026 with both pollers paused and no active copy. Applied
2026_11_08_000002_add_operator_cancellation as www-data and recreated the app.
Install worker/cleanup-run and worker/cleanup-relays.py with the dispatcher,
supervisor and runner. The host lock protects orphan cleanup and the
migrator:cancel-cleanup acknowledgement; lease expiry alone does not finalize a
pending cancellation. No app backup jobs or SMTP-setting changes were made.

Validation: the final isolated Docker test image passes 84 Laravel tests / 1,324
assertions; all 21 Python tests pass, including actual child termination, exact
relay selection, forced relay termination and incomplete-cleanup handling. Shell
syntax and git diff --check pass. Live authenticated/CSRF-protected HTTP checks
covered queued cancellation, Stopping versus Cancelled, cleared credentials,
partial history and fresh-consent recovery using a disposable fixture that was
removed before polling resumed.

The user explicitly selected the existing Arcane-IMAP-Test folder for new synthetic
fixtures and connected request 4f6b8146-50a0-469c-baab-fbc440409f14 (Cancellation
recovery validation). Prepared 64 uniquely tagged synthetic messages with 128 KiB
attachments (8 MiB total attachment payload), preserving the original 8 messages.
No email was sent: fixtures were appended only to the selected source test folder.

Live copy attempt d0ba745c-9849-42b4-8ac1-40f246132afc exercised a real Google token
renewal during execution, then operator cancellation after a confirmed progress
count of 4/64. Cancellation was confirmed about 6 seconds later and dispatcher
exit was 0. Destination inspection found 12 synthetic messages already delivered,
illustrating why the reported progress remains a lower bound. Grants and staged
credentials were cleared, and no worker or relay directory remained.

After the user reconnected the same mailbox, a new preflight preserved the exact
original scope and estimated 52 remaining messages, skipping the 20 present.
Resume attempt d225d18e-1bcf-4454-841c-a974e97ddd07 copied 52 and skipped 20;
verification copied 0, skipped 72, reported 0 duplicates on both sides, 0 deletions
and a 0-message/byte final difference. A separate read-only check verified all 64
synthetic Message-IDs, attachment SHA-256 hashes/sizes/names, flags, Date headers
and INTERNALDATE against the preparation manifest. Destination total is 72.
Synthetic fixtures remain in the source and destination test folders; no message
cleanup was requested or performed.

The request is test_succeeded. Current access/refresh/destination credentials are
cleared, cancelled partial history remains visible, SMTP settings/preferences match
the prior fingerprint, health and operator completion pages return 200, and both
pollers are restored. No Git push was performed.

## Production migration preflight — completed

Implementation and rollout notes are in
[docs/production-preflight.md](docs/production-preflight.md). Operator setup now
queues non-copying login/dry-run checks, then requires separate approval of a
current result before a copy can claim. Results expire after 30 minutes and bind
the connection, scope, limits and destination credential version. Preflight
records do not determine copy retry identity. The default policy requires checks;
existing legacy-policy tests remain alongside new preflight tests.

Deployed to tailnet staging November 8, 2026 with dispatch and notification
polling paused and no active copy. Built the app image, applied the additive
preflight migration as www-data, recreated Compose, and restored both timers.
The dispatcher, runner, supervisor and worker/transfer-phases are deployed together.

Validation: the isolated Docker test image passes 75 Laravel tests / 1,237
assertions. All 17 Python monitor/supervisor/phase-sequence tests pass; shell syntax
and git diff --check pass. Live HTTP checks exercised operator authentication,
CSRF-protected setup, check completion, separate approval, expired approval and
duplicate approval using a disposable synthetic fixture. That fixture and its
credentials were removed before polling resumed; no synthetic copy was launched.

The user reconnected request 6a1779b1-b865-4882-a035-fe36762b4dad (name: test).
Its real preflight used the existing VM-configured test destination and only
Arcane-IMAP-Test. Login and preview both exited 0: 8 existing messages skipped,
0 new messages estimated, 0 copied and 0 deleted. The user then approved the
result and authorized the bounded copy test. The timer claimed exactly one copy
attempt (90ec4150-4820-44c9-a94e-bd9faf5a5238), restricted to Arcane-IMAP-Test,
with the existing 1 GiB and six-hour hard caps. It completed in 28 seconds
(November 8, 9:50:43–9:51:11 a.m. America/New_York). Login, preview, copy and rerun
all exited 0. Copy: 0 transferred / 8 skipped. Verification: 0 transferred,
0 duplicates on either side, no deletions and 0 final message/byte difference.
This validates skipping existing messages and a duplicate-free rerun; no new
message transfer was needed for this fixture.

The request is now test_succeeded. Access/refresh tokens and per-attempt destination
credentials were cleared, and private run files and worker containers were cleaned.
SMTP settings/preferences matched the predeployment fingerprint; no SMTP test was
sent. HTTPS health and the real operator completion page return 200. Dispatch and
notification timers remain active, and the dispatcher exited successfully. No Git
push was performed.

The current code and worker documentation already include encrypted Google
refresh grants, longer bounded renewable runs, lease heartbeats, live message
progress and same-mailbox resume with immutable attempted scope. Older sections
below that describe these as unimplemented are historical and superseded by the
current code and docs/worker.md. Preflight review now precedes copy approval;
operator cancellation/recovery is also implemented and validated as above.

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
show read-only status and open Google consent in a top-level tab. Microsoft OAuth remains deferred; generic IMAP source passwords are implemented.

## Recipient-selected source provider and mailbox

The operator creates a named invitation without choosing the source provider or
account. The recipient selects from implemented provider adapters and authorizes
the mailbox they want to migrate. Google and Other email (IMAP) are implemented; Microsoft remains unavailable. SupportedSourceProviders keeps labels and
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

Recipient-selected source identity, durable Google token renewal, bounded longer
runs, progress, preflight review and operator cancellation/recovery are implemented
and validated on staging. Remaining launch work includes production operator
authentication and public ingress, Google OAuth audience rollout, infrastructure
monitoring/recovery validation and a representative larger-mailbox pilot. Google
OAuth project rollout remains separately managed. Retain configured transfer and
runtime caps until the pilot provides evidence to change them.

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
