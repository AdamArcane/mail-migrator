# Infrastructure-owned state and recovery

Backups and restore scheduling belong to the VM/storage platform. This app does
not run backup jobs, restore drills, or backup alerts.

The app stores no mailbox message bodies. Mail stays on the source and destination
servers. SQLite holds invitation access, approved migration scopes, active attempt
state, outcomes, SMTP settings, encrypted credentials, and notification history.
Historical results can be discarded if the operator accepts losing them; active
state helps avoid uncertain or overlapping runs after a failure.

If the infrastructure preserves application state, preserve these together:

- The active SQLite database at the configured `DB_DATABASE` path (currently
  `/var/lib/migrator/database.sqlite` for native execution; the `migrator-data`
  volume for a Docker installation), captured consistently by stopping writes or using SQLite's
  backup API.
- The matching `APP_KEY` and private deployment environment. Replacing the key
  makes saved credentials and invitation tokens unreadable.
- Persistent worker credentials in `~/.config/arcane-imap-worker` and the private
  `worker/mailboxes.local` configuration, if those are used.
- The matching deployed application and worker version. Source belongs in Git.

After a restore, leave dispatch disabled until the operator confirms that no old
worker is active, reviews queued/running attempts and their approved scopes,
and obtains fresh Google authorization where needed. Restoring the database does
not restore an interrupted IMAP session or renew an expired OAuth token.

The retired app-managed backup archives and recovery keys were left intact. They
are no longer maintained or inspected by application code; any retention or
removal is an infrastructure decision.
