# Admin email notifications

Open **Migrations → Admin settings → Set up notifications**, or visit
`/operator/settings/notifications`. Settings use the same configured Tailscale
operator identity as migration administration. Other visitors cannot read or
change them.

## Setup

1. Enter the SMTP host and port. Choose STARTTLS (normally 587), TLS from
   connection (normally 465), or an unencrypted trusted relay. TLS modes require
   a valid certificate and do not fall back to plaintext.
2. Enter the SMTP username and password/app password if the relay requires
   authentication. Passwords are encrypted using the application key. The saved
   password is never returned to the browser or flashed into a session after a
   validation error. Leave it blank to preserve it for the same connection;
   changing connection details requires re-entering or explicitly clearing it.
3. Set the sender address, optional sender name, and up to ten recipient email
   addresses, separated by commas or new lines.
4. Save the settings and use **Send test email**. This uses the saved settings
   and recipients, and works while automatic alerts are disabled. Tests are
   limited to one per minute. "Accepted by mail server" is SMTP acceptance,
   not proof of inbox delivery; check the recipients' inboxes and spam folders.
5. Select the desired alert types and enable email alerts. Nothing is sent
   automatically until configured and enabled by the operator.

## Alerts

- Migration failures and expired/stalled attempts: one alert per attempt, with
  sanitized guidance and an operator detail link. Old failures from before
  notifications were enabled are not replayed. Invitation bearer links, access
  tokens, mailbox passwords, and raw worker output are never included.
- Operations: dispatcher, backup, and restore service failures; inactive
  dispatch/backup/restore timers; no completed encrypted backup in 36 hours;
  and no successful isolated restore verification in eight days.

`arcane-mail-notifications.timer` checks every minute. The host reports fixed
health flags to the app; the web container receives no Docker socket or general
host access. Migration execution never waits for email delivery. Persistent
notification records prevent repeated checks of the same migration or active
incident from generating new alerts. If an operations problem resolves and
later returns, it creates a new alert.

SMTP failures get up to three delivery attempts, with one-minute and five-minute
backoff after failures. Recent delivery status is visible on the settings page.
Saving corrected settings re-arms unsent failed automatic alerts; already-sent
alerts are not replayed. Test failures are not automatically retried. Disabling
alerts cancels queued automatic emails; an email already being sent can finish.

Email sends have expiring claims and stable message IDs. A process crash after
the mail server accepts a message but before the app records success can cause
a duplicate on retry. SMTP server errors and transcripts are not persisted or
displayed, because they can contain credentials.

The same app and VM run the monitor and send email. A full VM outage, a stopped
notification timer, or unavailable Docker/app prevents it from sending an
alert. Independent external uptime monitoring is still needed for those cases.
An SMTP outage appears as failed deliveries on the admin page; it cannot be
reported through that same broken email connection.

## Operations

```sh
sudo systemctl start arcane-mail-notifications.service
systemctl status arcane-mail-notifications.timer
sudo journalctl -u arcane-mail-notifications.service
```

The notification settings, encrypted SMTP password, incident state, and delivery
records live in SQLite and are included in encrypted backups. Restore checks
decrypt any saved SMTP password with the restored app key, and render the admin
settings pages without network access or sending email. Successful restore
checks write a persistent receipt so their freshness survives VM reboots.

Initial delivery was tested against a loopback-only SMTP fixture, including
password authentication and rejection of a STARTTLS downgrade. Those protocol checks used synthetic credentials and sent no external email.
After deployment, the operator configured SMTP through the admin page and its
explicit test email was accepted by the configured mail server.
