# Generic IMAP source

Recipients can select Other email (IMAP) on a named invitation and enter their
current provider's server, username and password/app password. The username may
be a non-email account name and is preserved exactly, including case. Google
browser consent remains a separate provider option.

Supported connections are TLS on port 993 and STARTTLS on port 143, with valid
server certificates required. Plaintext, certificate bypasses, private/shared/
reserved addresses, IP-literal server fields and IPv6-only servers are not
supported. This adapter uses password authentication; a service that requires
provider OAuth needs its own adapter, such as the planned Microsoft 365 support.

## Connection and review

The recipient stays in the same tab. A one-use, session/invitation-bound form
checks the secure login and lists folders before saving a connection. Every DNS A
answer must be public; the app pins its socket to the validated address while
verifying the original hostname and TLS SNI. STARTTLS must succeed before any
password is sent. Connection checks are limited to six per minute per invitation,
and folder-response parsing is bounded. Errors do not include provider transcripts.

Passwords are encrypted in the application database, never flashed back after
validation errors, and never rendered in operator or recipient pages. The operator
reviews the actual server, port, transport, login and selectable folders. Connecting
does not approve or queue a copy. The source account cannot be selected as its own
destination.

Preflight and copy use the existing isolated worker and validated private endpoint
relays. The source password is staged in a private run directory and supplied via
`--passfile1`; it is never a command-line value or environment variable. TLS and
STARTTLS retain hostname/certificate checks through the relay. IMAP passwords do
not require OAuth renewal, so configured long-run caps apply with `renewable=false`.
All existing runtime/byte caps, lease fencing and verification still apply.

## Reconnect, retry and cleanup

A new source connection withdraws approval and invalidates stale setup pages.
After any copy claim, retries are restricted to the original provider, server,
port, connection type, username, destination and folders. Replacing a password is
allowed; switching between Google and IMAP after a copy claim is rejected.
Ordinary failures can reuse the encrypted password within the invitation lifetime,
with a new preflight and approval. Completion, cancellation, revocation and
invitation expiry clear it. Staged files and relays follow the existing confirmed
cleanup path.

The additive source schema and app/host runner must deploy together. Include the
new `worker/source-connection` helper. File-backed per-invitation rate limiting
uses the app's private writable framework-cache directory. No new package or
external service is required.

Some database/CLI names retain historical Google terminology for compatibility:
`google_oauth` marks a real rather than simulated invitation, the verified login
snapshot uses `google_authorized_email`/`expected_source_email`, and the shared
connection ID uses `google_connection_id`. For IMAP these snapshots are an
authenticated username, not a Google-verified email. `source_provider` and the
SourceConnection adapter determine their meaning. Worker claim command names
also remain compatible; source scope controls authentication and transport.

## Validation

The isolated image passes 109 Laravel tests / 1,621 assertions. All 24 Python
worker tests pass. Coverage includes password whitespace/privacy, source claims,
preflight/copy cleanup, stale forms, TLS-before-password, mixed DNS answers,
private ranges, rate limiting and provider/endpoint immutability.

Live staging validation used the existing VM test account through the actual
recipient form and verified real TLS/993 and STARTTLS/143 logins, folder discovery, encrypted storage,
operator review and no automatic queueing. The temporary invitation and encrypted
credential were removed. A cross-mailbox live preflight/copy requires a second
destination credential, which was not available for this validation. No messages
were copied or changed by the connection checks.
