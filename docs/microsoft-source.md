# Microsoft 365 / Exchange Online sources

The adapter copies email folders from Exchange Online mailboxes in one configured
Microsoft Entra tenant. Recipients choose **Microsoft 365 / Exchange Online** on
the invitation and sign in with their work account. The Entra sign-in name must
be accepted as the Exchange IMAP login for that mailbox.

1. Register a confidential web application for accounts in the Entra tenant.
2. Add the web redirect URI using the exact HTTPS application origin followed
   by `/oauth/microsoft/callback`.
3. Configure delegated Exchange Online IMAP access and grant consent as required
   by the tenant. The app requests `https://outlook.office.com/IMAP.AccessAsUser.All`
   and `offline_access`, along with OpenID Connect identity scopes.
   [Microsoft OAuth setup](https://learn.microsoft.com/en-us/exchange/client-developer/legacy-protocols/how-to-authenticate-an-imap-pop-smtp-application-by-using-oauth/)
4. In **Settings → Source Providers**, enter the tenant ID, client ID, and client secret
   value. The app encrypts the saved secret. Server-managed installations can
   instead use `MICROSOFT_OAUTH_TENANT_ID`, `MICROSOFT_OAUTH_CLIENT_ID`, and
   `MICROSOFT_OAUTH_CLIENT_SECRET`. Saved settings take precedence.
   The provider appears once these settings and an HTTPS application URL are set.
5. Enable IMAP for the source test mailbox. Send a test invitation and confirm
   that consent returns to the status page with the correct source identity.
   Review discovered folders, run preflight, and approve a bounded copy to a
   separate test destination.

Folder discovery and copy use XOAUTH2 over TLS on `outlook.office365.com:993`.
The existing isolated worker stages only the access token. Laravel stores and
renews the encrypted refresh token, and preflight and copy approval remain
separate. Exchange Online uses the existing source connection schema. Earlier
columns and worker command names retain their historical Google names.

This adapter covers Exchange Online email folders. On-premises Exchange, shared
mailboxes, calendars, contacts, and Microsoft OAuth destinations are outside
this scope. Consent, token renewal, and worker claims have fixture coverage.
Live validation requires the tenant registration and test mailbox above.
