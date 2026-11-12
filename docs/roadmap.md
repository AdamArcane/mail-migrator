# Migration product roadmap

## Implemented

- Generic IMAP source: recipient-provided server, secure connection settings,
  username and encrypted password; operator review, preflight and isolated copy
  integration. [Generic IMAP sources](generic-imap-source.md)

- Local operator sign-in and administrator/operator roles are implemented; first-account
  provisioning is required. See operator-authentication.md.

- Exchange Online source adapter is implemented for a configured Microsoft Entra
  tenant. Live validation requires an app registration and test mailbox.
  See [Exchange Online sources](microsoft-source.md).

## Remaining capabilities

- Scheduled pre-stage and operator-triggered cutover passes.
- CSV imports, mailbox mapping, batches, scheduling and controlled parallel workers.
- Downloadable completion reports, per-folder reconciliation and item failures.
- Additional message exclusions.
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
- Preflight with manual approval or opt-in auto-start, progress and duplicate
  verification.
- Queued/running cancellation and recovery to the original attempted scope.
- Pause and resume, date filters, folder mapping and Gmail label handling.
- Opt-in post-migration monitoring with an immediate catch-up pass, periodic copies and a final check.
- OAuth destination connections for configured Google and Microsoft 365 providers.
- Same-tab recipient flow and reuse of valid saved connections for ordinary retries.
