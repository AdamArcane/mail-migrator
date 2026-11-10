# Migration preflight and approval

Preflight checks both mailbox logins and runs a dry run for the selected folders.
It estimates how many new messages will be copied and resolves destination folder
paths. The copy runs as a separate worker attempt.

## Operator flow

Review the connected source, destination and folders in setup, then choose an
approval path.

- **Manual approval (default).** Choose **Run preflight** or **Run preflight to
  resume**. Review the estimated new-message total, resolved folders, transfer
  and runtime limits, token renewal and validity deadline. Choose **Start
  migration** or **Resume migration** to approve the copy.
- **Auto-start.** Select **Start migration automatically after a successful
  preflight** before running the checks. A successful, current result queues the
  copy. While preflight is queued or running, you can use **Turn on auto-start**
  or **Turn off auto-start**. If the copy has already queued, use **Pause
  migration** or **Cancel migration** on the details page.

Failed checks return the migration to the operator for review.

Both approval paths use the same checks at copy claim. The worker then runs its
normal login, preview, copy and verification phases. Preflight itself is capped
at 15 minutes, with a 180-second renewable lease and a shorter access-token bound
where applicable.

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

For host-managed destinations, the runner sends the privately staged password on
the claim's standard input. The app derives an `APP_KEY` HMAC version and retains
only that version on the preflight record. A changed credential expires the check.
The runner reads the private files separately from the web application.

Counts are estimates because mail can arrive after preview. The default transfer
cap is 50 MiB, set by `MIGRATOR_WORKER_MAX_BYTES`. Preflight checks folder paths.
The copy checks write permissions, and destination quota can still limit delivery.
Access-only Google connections have a shorter runtime cap. Reconnect for offline
consent before a larger job.
Detailed counts and failure guidance remain operator-only. Recipients see checks
and operator review as distinct from copying, with automatic status updates.

## Upgrading and testing

Keep `MIGRATOR_PREFLIGHT_REQUIRED` enabled for real migrations. It defaults to
`true`. Folder-tree selections always require preflight. Legacy unscoped CLI
test invitations use their existing bounded workflow.

Auto-start adds a database field that defaults to off for existing requests.
Update the app, schema and worker together. Let active work finish and stop the
runtime before applying the migration. Follow the instructions for your
installation. [Native development and Docker distribution](native-development.md)

For a beta trial, use two disposable mailboxes and a folder of test messages.
Run preflight with auto-start off and verify that the destination is unchanged
while the result awaits approval. Approve the copy and check the destination
contents and verification result. Use a separate invitation to test auto-start
and confirm that a successful preflight queues the copy. [Worker validation](worker.md#first-test)
