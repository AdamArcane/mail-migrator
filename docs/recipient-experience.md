# Recipient flow and connection reuse

Direct invitations and Google sign-in use the current browser tab. The portal
embed is read-only; its link uses the top-level tab so the invitation and Google
consent run outside the iframe without opening a new tab. A portal that sandboxes
iframes must permit top-level navigation on a user click; otherwise the user can
open the link manually in a new tab.

A connected recipient sees the mailbox and a clear no-action-needed status.
Account replacement is a secondary Change connected mailbox disclosure before a
copy claim. It explains that changing accounts withdraws approval. Once a copy
has been attempted, retries remain restricted to the original source mailbox,
destination and folders. The provider registry lists Google and Other email (IMAP) when enabled. If only
one provider is enabled, it is shown directly instead of a redundant dropdown.

The direct and embedded views share RecipientStatus labels and guidance for
connection needed, operator approval, checks, copying, stopping, cancellation,
review and completion. Waiting pages continue polling for operator actions.
Polling preserves an open account-change disclosure or focused form while the
state is unchanged. Expired-link and session pages explain how to return through
the original invitation; losing a browser session does not delete a saved grant.

## Reuse boundaries

A usable Google connection is reused within its existing migration invitation.
Ordinary copy/preflight failures and interrupted-attempt recovery now retain a
valid encrypted refresh grant and verified identity until the invitation expires.
Short-lived access tokens and one-time destination passwords are still cleared.
Previously deleted grants cannot be restored by this change.

The operator chooses Review and retry. The app obtains fresh access when needed,
verifies the same mailbox, restores setup and requires a new preflight and copy
approval. It never queues a transfer just because a connection can be reused.
Temporary provider failures preserve the grant and tell the operator to retry;
invalid/revoked grants require the recipient to reconnect. New grants are never
borrowed from another invitation or another recipient.

Explicit cancellation remains a disconnect: it clears access and refresh grants,
stops work, and requires fresh consent before resuming. Completion, invitation
revocation/expiry and permanent refresh failures also delete grants. Cancellation
controls explain this before the operator submits. An explicit account change
continues to withdraw approval and clear the prior grant.

Google OAuth continues to request offline access and uses account selection and
consent when an actual new connection is needed. Routine retries no longer send
the recipient through Google just to obtain a token again. See Google's
[offline access documentation](https://developers.google.com/identity/protocols/oauth2/web-server#offline).
