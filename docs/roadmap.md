# Migration product roadmap

Recorded November 8, 2026. This is a gap list, not a promise that all features
belong in the initial production release.

## Implemented (deployment status noted below)

- Generic IMAP source: recipient-provided server, secure connection settings,
  username and encrypted password; operator review, preflight and isolated copy
  integration. See generic-imap-source.md. A cross-mailbox live pilot remains
  pending a separate destination credential.

- Local operator sign-in and administrator/operator roles are implemented; first-account
  provisioning is required. See operator-authentication.md.

- Exchange Online source adapter is implemented for a configured Microsoft Entra
  tenant. Live validation requires an app registration and test mailbox.
  See [Exchange Online sources](microsoft-source.md).

## Remaining capabilities

- Provider-specific OAuth destination connections for Microsoft 365 and Google.
- Scheduled pre-stage, delta and final cutover passes.
- CSV imports, mailbox mapping, batches, scheduling and controlled parallel workers.
- Downloadable completion reports, per-folder reconciliation and item failures.
- Date filters, exclusions, folder mapping and explicit Gmail label handling.
- Pause/resume that retains a connection, separate from cancel/disconnect.
- Contacts, calendars, tasks, rules, shared mailboxes and permissions if the product
  expands beyond email-folder migration.

## Production launch gates

- Public recipient ingress.
- Provision the first production administrator and validate sign-in at the production origin.
- Google OAuth project/audience rollout, managed separately.
- Infrastructure monitoring and recovery validation; backups remain platform-owned.
- A representative larger-mailbox pilot before changing runtime or transfer caps.

## Completed foundation

- Recipient-selected Google source, verified identity and explicit operator review.
- Encrypted credentials, renewal, bounded isolated workers and attempt fencing.
- Preflight before separate approval, progress and duplicate-verification passes.
- Queued/running cancellation and recovery to the original attempted scope.
- Same-tab recipient flow and reuse of valid saved connections for ordinary retries.
