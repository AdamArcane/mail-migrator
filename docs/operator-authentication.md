# Operator authentication and roles

The operator workspace requires an enabled local account and a signed-in session.
Tailscale identity headers no longer grant application access. There is no public
registration or email password reset. Administrators manage accounts under
**Settings → Users**. Settings uses left-hand Notifications and Users categories. Recipient invitation, consent, callback and
status routes remain independent of operator sign-in.

## Provisioning

Apply the reviewed operators migration while the runtime is stopped, then create
the first administrator on the application host:

```sh
php artisan migrate --force
php artisan migrator:operator admin@example.com --role=admin
```

The command prompts for a password twice without echoing it. Use a unique password
of 15–72 bytes. Passwords are hashed with Laravel's configured hasher. Do not put
passwords in command arguments, environment files, source control or chat.

Open `/operator/login` to sign in. No accounts or default passwords are seeded.

## Permissions

| Capability | Operator | Administrator |
| --- | --- | --- |
| Review migrations and invitation links | Yes | Yes |
| Create invitations, configure destinations, approve, start, retry and cancel | Yes | Yes |
| Read or change notification settings and send test notifications | No | Yes |

All accounts have workspace-wide migration access. Application administrators can
create accounts with an initial password, reset passwords, change roles, and disable or re-enable
users under **Settings → Users**. Share initial passwords securely; they are never
displayed after creation. Changing your own access signs you out immediately.
Use **Reset password** on an account to set and confirm a new password. Resets
revoke all sessions, preserve the role and enabled status, and sign you out when
resetting your own password. First-administrator provisioning and optional
server-side password resets use the commands below.
Server administrators can create either application role.

```sh
php artisan migrator:operator
php artisan migrator:operator colleague@example.com --role=operator
php artisan migrator:operator colleague@example.com --password
php artisan migrator:operator colleague@example.com --disable
php artisan migrator:operator colleague@example.com --role=admin
```

Updating an existing account without `--disable` enables it. Every account update
revokes all previous sessions for that account. Disabled users cannot sign in.
The last enabled administrator cannot be disabled or demoted.

## Session and ingress requirements

Successful sign-in regenerates the session ID. Sign-out is a CSRF-protected POST
and invalidates the session. Sessions expire after the configured idle lifetime
(default 60 minutes); there is no remember-me option. Password reset, role changes
and disabling invalidate access on the next request. Authentication and operator
responses are not cached. Login limits apply per account/IP and per IP.

Production (`APP_ENV=production`) requires HTTPS and always uses Secure session
cookies, even if a development environment set `SESSION_SECURE_COOKIE=false`.
Cookies are HttpOnly by default. Keep a persistent shared session/cache backend
when running multiple web instances so authentication and throttling agree.
The app trusts the forwarded HTTPS scheme and client IP from loopback and the
exact proxy addresses configured in `MIGRATOR_TRUSTED_PROXIES`. The proxy must
replace incoming values for both headers. Laravel checks the host against
`APP_URL` and uses the operator session to authorize access. See the
[HTTPS reverse proxy instructions](deployment.md#https-reverse-proxy).
