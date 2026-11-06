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
