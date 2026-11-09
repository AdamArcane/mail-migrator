# Custom OAuth source providers

Open **Settings → Source Providers → Add OAuth provider**. Enter the provider’s
OpenID Connect issuer, authorization, token and UserInfo URLs, the client ID and
secret, the mail and renewal scopes, and the IMAP hostname. Save the provider to
get its unique callback URL. Register that URL with the provider, then enable the
profile in Settings.

The adapter requires authorization code flow with S256 PKCE, a confidential
client that sends its secret in the token request body, and a verified mailbox
email from UserInfo that matches the IMAP login. The access token must work for
both UserInfo and IMAP XOAUTH2. IMAP uses TLS on port 993. For long migrations,
configure the provider to return a refresh token, typically by requesting an
offline access scope. The app adds the OpenID Connect `openid` and `email` scopes.

Recipients select the provider and follow the sign-in link. The operator reviews
the mailbox and folders, runs preflight, and approves the copy separately.
Client secrets and mailbox tokens are encrypted at rest. The app restricts
token and UserInfo requests to public HTTPS endpoints and pins the DNS result
for each request. Each provider has a distinct callback URL.
[OAuth security guidance](https://www.rfc-editor.org/rfc/rfc9700.html#name-mix-up-defense-via-distinct)

Disabling a provider hides it from new connections. Existing connections and
retries keep the original provider, mailbox identity, and endpoint. You can
rename a provider and rotate its secret. To change its issuer, endpoints, scopes,
client ID, or IMAP host, create a new provider.

The adapter has fixture coverage for consent, refresh, scope checks, and worker
claims. Validate the first real provider with a test mailbox and a separate
destination before offering it to recipients.
