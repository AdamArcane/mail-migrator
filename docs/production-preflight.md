# Production migration preflight

Deployed and validated on tailnet staging November 8, 2026. A real preflight
passed login and dry-run checks for Arcane-IMAP-Test: 8 existing messages skipped,
0 new messages estimated, 0 copied and 0 deleted. The subsequently approved
bounded copy also passed: 0 copied / 8 skipped; verification copied 0, found no
duplicates on either side, and reported matching counts. No new transfer was
needed for this fixture. The request is complete and per-run credentials cleared. This milestone covers checks before each mailbox
migration. Public hosting, external operator authentication, and Google OAuth
public rollout remain separate work.

## Operator flow

1. Review the connected source, destination and folders, then choose **Run
   preflight**. Consent and preflight do not authorize a copy.
2. The dispatcher checks both logins and runs the selected-folder dry run using
   the existing isolated worker. Preflight is capped at 15 minutes, with the
   existing 180-second renewable lease and shorter access-token bound where needed.
3. Review the estimated new-message total, transfer cap, effective copy runtime
   cap, token renewal availability, checked scope and validity deadline.
4. Choose **Start migration** (or **Resume migration**) to approve that result.
   The copy claim rechecks approval eligibility. Normal login, preview, copy and
   duplicate-verification phases still run after approval.

Results remain valid for 30 minutes, bounded by invitation expiry. Authorization
must still be usable at approval and claim. Source reconnect, scope changes,
configured limits changes and destination credential replacement invalidate the
result. Access-token renewal on the same connection preserves it. A missing,
failed, expired or another request's result cannot authorize a copy.

Preflight records use the attempt ledger with `kind=preflight`. Copy records use
`kind=copy`, including all historical attempts. Only copy records determine the
original mailbox and immutable scope for a retry; a first preflight does not pin
the invitation to that source. Unique claims, lease deadlines and active-attempt
fencing prevent duplicate claims and late completion. Preflight cannot enter the
copy or rerun phase, including through the supervisor or worker heartbeat API.

## Credentials and limitations

Browser-managed destination passwords remain encrypted between preflight and
approval. A binding covers the connection ID, source, scope, configured caps,
renewal availability, per-request encrypted credential and saved credential
version. The dispatcher clears retained one-time credentials after result expiry,
failure, recovery or invitation expiry. Reconnect and setup reset also clear them.
Saved destination accounts retain their existing lifecycle.

For VM-held destinations, the runner sends the privately staged password on the
claim's standard input. The app derives an APP_KEY HMAC version and retains only
that version on the preflight record. Copy claim requires the same version; a
changed credential expires the check. Passwords and their versions are never CLI
arguments or rendered in the UI. The app does not mount or read the VM's files.

Counts are estimates; mail can arrive after preview. Destination storage quota is
not checked. Access-only Google connections remain supported with the existing
short runtime cap; reconnect for offline consent is recommended for larger jobs.
Detailed counts and failure guidance remain operator-only. Recipients see checks
and operator review as distinct from copying, with automatic status updates.

## Rollout and verification

`MIGRATOR_PREFLIGHT_REQUIRED` defaults to true for operator-created Google jobs.
Setting it false is a rollback policy that restores the previous immediate-queue
setup flow; it must not be used for production migration approval. Legacy unscoped
CLI test invitations retain their existing bounded workflow. Existing regression
tests explicitly exercise the old rollout policy; the preflight tests enable the
new policy and test both the approval and worker claim gates.

Deploy schema, app and host runner together. Pause dispatch and notification
polling and let active work finish first. Apply migrations as www-data, recreate
the app image, smoke test and resume polling. The new dispatcher requires
`migrator:queued-mode`; it fails closed if that command is unavailable. Its new
`worker/transfer-phases` helper must be installed with `run-test`, `run-phase.py`
and `dispatch-test`. Do not deploy only the host scripts. Previously queued
operator jobs without a current approved preflight return to setup for checks.

Validation includes isolated Laravel lifecycle/authorization/renewal tests,
Python supervisor tests, behavioral shell phase tests, shell syntax checks and a
Docker test-image build. No real consent, mailbox copy or SMTP test is part of
implementation validation. Before enabling real production jobs, arrange a
preflight against disposable mailboxes and compare destination contents before
and after; then explicitly approve the disposable copy and verify its rerun.
Infrastructure owns snapshots and recovery; no app backup jobs are added.
