# Encrypted local backups and restore checks

## What is installed

- `arcane-mail-backup.timer`: daily at 08:00 UTC, with up to ten minutes of random delay. `Persistent=true` catches a missed run after startup.
- `arcane-mail-restore-check.timer`: Sundays at 09:00 UTC, with up to ten minutes of random delay. It decrypts and checks the latest completed backup in a network-disabled container.
- Both services run as `deploy`, stage plaintext in private tmpfs directories, and remove staging on exit. The live app and dispatch timer keep running during backups.
- Backups are in `/home/deploy/.local/share/arcane-mail-backups`, outside the repository. All completed backups are retained for now. No automatic pruning or off-VM replication is configured.

The database is captured using SQLite's online backup API, then integrity-checked.
Each completed backup contains `data.tar.gpg`, `secrets.tar.gpg`, `SHA256SUMS`, and a
`complete` marker. A partial or failed backup is not published as complete.

The encrypted data payload contains the consistent SQLite snapshot, table counts,
checksums, the running image ID, the deployed application source archive, and a
separate host operations/worker archive. App source comes from the running
container so checkout edits cannot make it inconsistent with the saved schema;
the operations archive includes current uncommitted host scripts.
The encrypted secrets payload separately contains the app's actual runtime key,
the private deployment environment, `worker/mailboxes.local`, and persistent
worker destination credentials if present. Expiring Google tokens in the
database should be reauthorized after recovery.

The recorded running image is also tagged `arcane-mail-backup:BACKUP_UUID` locally.
Keep these images for quick restores. The source archive and Composer lockfile
allow rebuilding if that image is unavailable; rebuilding needs access to base
images and package registries or their local caches.

## Recovery key

`/home/deploy/.config/arcane-mail-backup/recovery-key.asc` is the private exported
recovery key. It has mode 0600, inside an operator-owned 0700 directory. The
public-only encryption keyring is separate from the recovery keyring; scheduled
backups need only the public key. The weekly restore check uses the recovery
keyring to decrypt.

The recovery key currently has no passphrase so local checks can run unattended.
Copy it to an access-controlled off-VM location separately from the backup files.
Until both backups and this key have independent off-VM copies, this setup does
not protect against loss of the VM. Do not put the key or decrypted payloads in
Git, logs, tickets, or chat.

`bash ops/setup-backup` initializes a new installation. It refuses to replace an
existing configuration, to avoid losing access to older backups.

## Routine operations

```sh
sudo systemctl start arcane-mail-backup.service
sudo systemctl start arcane-mail-restore-check.service
systemctl list-timers arcane-mail-backup.timer arcane-mail-restore-check.timer
systemctl show arcane-mail-backup.service arcane-mail-restore-check.service -p Result -p ExecMainStatus
sudo journalctl -u arcane-mail-backup.service -u arcane-mail-restore-check.service
```

The same operations can be run manually:

```sh
bash ops/backup
bash ops/restore-check --latest
bash ops/restore-check /absolute/path/to/backup-directory --rebuild
```

Manual plaintext staging uses `/dev/shm/arcane-mail-backup-UID`, with mode 0700.
The services use their own private `/run` directories. `ARCANE_BACKUP_ROOT`,
`ARCANE_BACKUP_CONFIG`, and `ARCANE_BACKUP_STAGE` can override locations. Staging
must be tmpfs and owned by the invoking user with mode 0700.

An isolated check verifies bundle pairing, ciphertext checksums, the SQLite and
source checksums, every restored secret file, SQLite integrity and foreign keys,
all recorded table counts, and decryption of encrypted database fields. It also
loads the operator dashboard, destinations page, and a completed migration's
details. It never runs the worker or mounts the live database. The `--rebuild`
option rebuilds the backed-up source before performing these checks.

Successful restore drills write a receipt alongside the encrypted backup.
Service failures and backup/restore freshness can be reported through the
operator-configured [email notifications](notifications.md).

## Restoring onto a replacement VM

Do this with the migration dispatcher disabled. Keep public ingress closed until
the restored app is reviewed. An isolated check can be run first without changing
production data.

1. Install Docker, Compose, GnuPG, Python 3, Git, and this repository's operations
   scripts. Restore the encrypted backup directory and the private recovery key
   from their separate secure locations.
2. Create an operator-owned 0700 recovery keyring directory. Import the private
   key using `gpg --homedir DIRECTORY --import KEY_FILE`. Keep plaintext recovery
   files in a private tmpfs directory.
3. Verify the fixed `data.tar.gpg` and `secrets.tar.gpg` checksums from
   `SHA256SUMS`. Decrypt each with GnuPG to `data.tar` and `secrets.tar` in tmpfs.
   Extract with `python3 ops/archive.py ARCHIVE DESTINATION`; this rejects links,
   duplicate paths, and paths outside the destination.
4. Confirm `metadata.json` and `runtime.json` have the same `backup_id`. Use the
   saved image if available, or extract `source.tar`, make code readable by the
   app user, and build the saved source using its Dockerfile and Composer lock.
   `ops/restore-check BACKUP_DIRECTORY --rebuild` automates an isolated version
   of this operation and validates the result before touching production.
5. Restore `secrets/environment` as the new checkout's private `.env`, with mode
   0600. Set `APP_KEY` to the value saved in `runtime.json`, which came from the
   running app. Do **not** generate a new key. Adapt deployment URL and OAuth
   callbacks deliberately for the replacement environment.
6. With the app stopped, restore `data/database.sqlite` into the app's data
   volume at the configured `DB_DATABASE` path, owned by `www-data`. Use the
   matching backed-up app version first. Do not blindly migrate an old snapshot
   with a newer checkout.
7. Extract `operations.tar` for the matching host scripts and unit files (older
   backups may instead have them inside `source.tar`). Restore
   `worker/mailboxes.local` and `worker-credentials` to the documented
   worker locations with operator ownership, private directories, and 0600
   credential files. Install the backed-up worker units and reload systemd.
8. Start the app, confirm health and operator access, inspect migration and
   attempt history, and reauthorize expired Google access. Resolve interrupted
   attempts before enabling dispatch. Reopen ingress and enable timers only
   after these checks pass. Remove temporary plaintext recovery files.

## Validation on November 7, 2026

The first full round trip verified migration history, matching encryption key,
invitation tokens, restored VM credential-file checksums, and operator pages.
The current database had no browser-saved destination passwords; the persistent
VM destination password was included and verified as a restored secret file.
The exported recovery key worked in an independent temporary keyring. A rebuild
from the encrypted source archive passed the same checks. Corrupted artifacts,
mixed backup pairs, and archive path traversal were rejected. Archive extraction
also has tests for absolute paths, links, duplicate paths, and private file modes.
