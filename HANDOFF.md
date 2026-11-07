# Arcane Tech Mail Migrator handoff

Updated November 7, 2026.

## Goal and current product flow

Build a production-ready, operator-managed mail migration app. The copy engine has already transferred real messages between the approved test mailboxes. The current milestone is the application around that engine, with clear invitation, authorization, operator review, execution, and recovery steps.

1. In **Migrations**, choose **Create invitation**. Enter a migration name and select the source provider. Google is the only enabled provider for new invitations.
2. Share the direct invitation URL or copy the optional SuiteDash iframe URL from **Invitation links**. Active named requests expose both links again under **View links**.
3. The recipient accepts by authorizing Google in a top-level tab. The status shows **Google mailbox connected** and **Waiting for operator approval**. Consent alone never starts a copy.
4. The operator clicks **Start migration**. The staging worker takes the manually requested job and reports status and results back to Laravel.

The invitation is independent of SuiteDash. SuiteDash can display the read-only embed. There is no SuiteDash target field in the creation form and no API integration yet. Microsoft OAuth is deferred. General IMAP source username/password support is on hold until its credential and endpoint design is agreed.

## Environment and source of truth

- Private GitHub repository: [AdamArcane/arcane-mail-migrator](https://github.com/AdamArcane/arcane-mail-migrator).
- Staging VM: `ats-mm`, Ubuntu 26.04.1 on Proxmox, Tailscale IP `100.101.95.22`. Use the authorized `deploy` account. Verify the host identity before using SSH from a new environment.
- VM checkout: `/home/deploy/arcane-mail-migrator`. On the original workstation, the SFTP mount is `/run/user/1000/gvfs/sftp:host=ats-mm,user=deploy/home/deploy/arcane-mail-migrator`.
- Operator UI: [staging migrations](https://ats-mm.shark-tegu.ts.net/operator). [Health check](https://ats-mm.shark-tegu.ts.net/up). The app is tailnet-only. Operator access depends on the configured Tailscale Serve identity, and the Compose backend is bound to VM loopback.
- The VM has a repository-specific read-only GitHub deploy key. Work in the mounted checkout, test before committing, and rebuild staging from the checkout when needed. A GitHub push is not required to test a change.
- At handoff, VM `main` was at `3cdd7e8`, three commits ahead of its `origin/main` tracking ref at `f54be6b`. The local commits are `0e56ad1` (live operator status), `74b1d70` (named invitations and link recovery), and `3cdd7e8` (invitation and migration workflow updates). The failure-guidance and reauthorization changes described below are deployed and uncommitted. Check `git status` before editing or pulling. No push was made for these local changes.

## What works

- Laravel 13, Apache/PHP, Docker Compose, and SQLite migrations. The operator UI has a migration dashboard, a separate creation form, and a links page with copy buttons. Dashboard rows update automatically while the tab is visible.
- Private expiring invitations, revocation support, and operator-only recovery of links for active named requests. Older hash-only links cannot be recovered from Laravel.
- Real Google Web OAuth on staging. The callback checks state, PKCE, the granted mail scope, and the expected verified account. A short-lived access token is encrypted in Laravel, consumed once by the worker, and not refreshed. The Google Web client is already configured in the private VM environment. The callback path is `/oauth/google/callback`.
- Isolated imapsync 2.326 worker. It runs non-root with a read-only filesystem and no general network access. Private Unix-socket relays restrict the worker to the selected IMAP endpoints. It logs in, previews the approved folder scope, copies, and reruns to verify duplicates. Deletions and expunges are disabled. Laravel receives sanitized status, first-pass copied/skipped counts, and rerun results.
- `arcane-imap-test.timer` is active on the VM. It dispatches only requests an operator explicitly started. The destination password is already saved in a private operator-owned file on the VM. The worker stages a temporary copy and cleans it up. The web container does not have the password file or Docker socket.
- Adam Test’s SuiteDash dashboard uses a native iframe block with a per-company URL field. Set the field to the **iframe** URL (`/embed/…`), not the direct invitation URL (`/invite/…`). The compact embed shows current status and opens authorization in a separate tab. Visibility is controlled manually using the **Needs Mail Migration** circle. Add the target when a migration is requested and remove it when done. The dashboard height is configured in SuiteDash.
- The creation form was deliberately simplified to **name + provider** after a per-request scope experiment. New invitations still use the configured staging mailbox pair and `Arcane-IMAP-Test`. The two earlier scoped requests retain their saved scopes.

## Most recent staging verification

| Request | Outcome |
| --- | --- |
| Scope check · `Arcane-IMAP-Test` (`845c4085`) | Complete. The first pass copied 0 and skipped all 8 existing messages. The rerun copied 0 and verified matching folders. |
| Scope check · `Arcane-IMAP-Test-2` (`68473154`) | Needs review. Both logins succeeded, but the preview saw zero matching source folders over IMAP and stopped before copying. |

The failed row now shows a sanitized reason and **Request fresh authorization**. The known diagnosis was recorded on that request. Check that the Google source has the exact label `Arcane-IMAP-Test-2` and that the label is available over IMAP. Then request fresh authorization, use the same invite, and manually start the job after consent. The retry has not been run. The recovery action resets the request for consent and does not queue a copy. The last automated run passed **12 tests with 216 assertions**. The live operator page was checked for both the completed result and failed-request recovery action.

## Current milestone and next work

- Completed: the operator confirmed the failed-folder recovery test and a migration to another IMAP account both succeeded.
- Completed: migration setup, destination selection, folder discovery, and per-attempt scope review are implemented.
- Deployed: transactional worker attempts, deadline recovery, fenced results, retained attempt history, orphan-container cleanup, and runtime-directory recreation after boot. Dispatch is active.
- Verified: 16 Laravel tests with 371 assertions; HTTPS health and operator dashboard/details return 200. An isolated sleeping-container check confirmed that the host lock protects active workers and that orphan containers are removed after lock release. No live mailbox transfer or VM reboot was performed during this update.
- Completed below: live interruption, manual retry, and full VM reboot validation. Completed below: encrypted local backups and isolated restoration. Next: operational monitoring, off-VM backup copies and a retention policy before widening beyond staging. Public deployment and Google OAuth rollout remain separate work. Cancellation and automatic retries are not implemented; interrupted copies require fresh authorization and manual approval.
- Later: Microsoft OAuth, general IMAP source support, and optional SuiteDash API automation after their designs are agreed.

## Working conventions

- Run Laravel tests in Docker: `docker build --target test -t arcane-mail-migrator-test .` and `docker run --rm arcane-mail-migrator-test composer test`.
- For staging changes, build from the VM checkout. Pause the worker timer and allow an active copy to finish before recreating the app. Apply any schema migration, recreate Compose, verify HTTPS and the affected UI, then resume the timer. See [deployment](docs/deployment.md) and [worker operations](docs/worker.md).
- Worker results and sanitized failure information can be checked with `sudo journalctl -u arcane-imap-test.service`. Filter to the request and relevant result lines.
- Keep `.env`, OAuth client files, mailbox credentials, SSH private keys, and bearer invitation URLs out of Git and handoffs. A resumed session may need its own authorized SSH access. Keep starts manual and runs restricted to approved staging mailboxes and folders.

## Worker durability milestone (November 7)

The two-destination staging checks were confirmed successful by the operator. The deployed implementation adds transactional attempt records, immutable per-attempt scope, attempt-fenced results, a 20-minute execution deadline, automatic interruption recovery, and visible attempt history. The dispatcher bounds execution to 15 minutes and removes labeled orphan containers under the host worker lock. The systemd service recreates its private runtime directory after reboot. Retries remain manual and require fresh authorization. See docs/worker.md for operations. Older completed migrations are not backfilled into attempt history.

## Additional recovery validation (November 7)

Validated an isolated persistent SQLite database in a network-disabled test container using synthetic Google credentials. A committed queued Google claim consumed its one-use token and recorded an attempt; the container was killed with SIGKILL and restarted. The running state and attempt survived. Before expiry, recovery left the attempt active. With the test clock advanced 21 minutes, late success was rejected and `migrator:next-test` recorded an interrupted failure. Automatic retry was refused. A synthetic fresh authorization and manual approval allowed a new attempt; both old success and old failure were rejected, while the new attempt completed with verified counts. Both attempts remained in history.

A transient systemd service created a private runtime directory owned by deploy with mode 0700. After automatic cleanup, a second service recreated the same directory successfully. The installed worker unit passed systemd verification. The test container and transient runtime directory were removed. The Laravel suite passed 16 tests / 371 assertions; staging HTTPS health returned 200 and the dispatcher timer remained active.

These were isolated crash/restart and runtime-directory tests, not a real mailbox interruption or a full VM reboot. No eligible real migration was queued with fresh consent at validation time; those two live operational checks remain pending.

## Live interruption validation completed (November 7)

The operator supplied fresh Google authorization for Test migration 2. The normal operator controller validated and queued the configured staging destination and Arcane-IMAP-Test folder. The systemd worker passed mailbox login and folder preview; the entire service was SIGKILLed during the live copy phase. Attempt bd5d016c-5887-4c2f-b384-d98817c9b5f7 started at 15:33:43 UTC with its original deadline 15:53:43 UTC. The timer resumed and removed the orphan container. A wrong attempt ID was rejected.

The live kill exposed a leftover temporary credential directory. The dispatcher now removes abandoned private, operator-owned relay directories while holding the worker lock, after stopping orphan containers. Verified active-lock protection and abandoned-credential removal. The updated suite passed 16 tests / 371 assertions. The real deadline has not been shortened or edited.

At the operator's request, the interrupted attempt's deadline was subsequently changed to one minute from the update (15:43:44 UTC). No other attempt deadline was changed. The normal timer recovered it at 15:43:50 UTC: request status test_failed / interrupted, attempt status failed / interrupted, finished timestamp retained, credentials consumed. A late success using the actual killed worker attempt ID was rejected. No automatic retry was queued. The operator detail page returned 200 and displayed Migration needs review, retained Attempt history, and Request fresh authorization.

This validates an actual service SIGKILL during a real mailbox copy and automatic recovery with a deliberately shortened deadline. It does not validate waiting the full original 20-minute deadline or a full VM reboot. A retry requires fresh Google authorization and operator approval. Dispatch remains active.

## Successful live retry after interruption (November 7)

After the operator supplied fresh Google authorization, the same source, configured destination, and Arcane-IMAP-Test folder were reapproved through the normal operator controller. New attempt b3205eaf-cfea-45b9-ae2a-09fd6cdf1bf4 started at 15:47:07 UTC and succeeded at 15:47:36 UTC: 0 messages copied, 8 skipped, verification rerun copied 0. The interrupted attempt remains failed in history. A late failure using the old attempt ID was rejected after the retry succeeded. The operator detail page returned 200 and displayed Migration complete plus both Failed and Succeeded attempt entries. The worker finished and the dispatch timer remains active. This completes the live interruption/recovery/manual-retry validation; the full VM reboot check was subsequently completed below.

## Full VM reboot validation completed (November 7)

The operator authorized a reboot after confirming no active or queued real copies. The VM rebooted at 15:52:15 UTC (10:52:15 a.m. Eastern), with a changed boot ID. Docker, the existing app container, and the enabled dispatcher timer started automatically. HTTPS health returned 200; the worker runtime directory was recreated with mode 0700 and deploy ownership; the dispatcher service reported success with exit status 0. The completed migration result (0 copied, 8 skipped, 0 copied on verification) and both interrupted and successful attempt records survived. The operator detail page returned 200 and showed Migration complete. No real copies were queued or running after startup. Full reboot validation is complete.

## Encrypted local backups and restoration milestone (November 7)

Implemented ops/setup-backup, ops/backup, ops/restore-check, an online SQLite snapshot helper, safe archive extraction, and restore verification. A daily encrypted backup service and weekly isolated restore-check service are installed, enabled, and both completed successfully. Dispatch remains active and HTTPS health returned 200. See docs/backups.md for paths, schedules, recovery-key handling, and replacement-VM recovery steps.

Backups include a consistent SQLite snapshot, the running app key, private deployment environment, persistent worker credentials, source including uncommitted work, image identity, integrity hashes, and table counts. Database/source and secrets are encrypted separately. Plaintext staging is private tmpfs and normal-run cleanup was verified. The existing app image is tagged for each backup; the source rebuild path was also tested successfully.

Validation passed: restoration using the exported recovery key in a fresh keyring; SQLite integrity, foreign keys and row counts; secret-file checksums; app-key decryption of invitation tokens; operator dashboard, destinations and completed migration details; source-image rebuild; rejection of corrupt artifacts and mismatched backup sets; five archive safety tests. There were no browser-saved encrypted destination-password rows in the snapshot; the persistent VM destination credential file was backed up and verified by checksum.

The operator explicitly chose local backups first. Backups are in ~/.local/share/arcane-mail-backups, and the private recovery-key export is in ~/.config/arcane-mail-backup/recovery-key.asc (0600 inside 0700 directories). No secret values were logged or added to Git. Backups and key remain on this VM; off-VM copies, retention/pruning, external alert delivery and backup-freshness monitoring were subsequently implemented through the admin notification settings below. Existing plaintext manual deployment snapshots were left unchanged.

## Admin settings and email alerts (November 7)

Deployed an operator-only Admin settings area at /operator/settings with email notification setup at /operator/settings/notifications. The page supports SMTP host/port, required STARTTLS or implicit TLS (with verified certificates), an explicit trusted-relay mode, username, encrypted password, sender identity, up to ten recipients, and migration/operational alert preferences. Saved passwords are not rendered, flashed on errors, or included in SMTP error output. Passwords are preserved for unchanged connections and must be reentered or cleared when changing connection details. Saved-settings test delivery is available while alerts are disabled, with a one-minute cooldown and recent delivery status.

Installed/enabled arcane-mail-notifications.timer to check every minute. It monitors new failed or expired current migration attempts, dispatcher/backup/restore service failures, inactive operational timers, backup age over 36 hours, and restore verification age over eight days. Migration alerts deduplicate by attempt; operational alerts deduplicate until an incident resolves and recurs. Persistent send claims are fenced, retries are bounded to three with backoff, and delivery does not block migrations. SMTP transcripts are discarded; recovery links go to operator pages, never bearer invitations. This monitor cannot send during a complete VM/app/Docker outage; independent external uptime monitoring remains separate work.

The operator configured and enabled email on the live page during deployment verification. An explicit test email was accepted on its first attempt. No additional real test email was sent by the implementation checks, and those live settings were preserved. The saved SMTP credential was verified decryptable in both the isolated backup restore and the source-rebuilt restore. Notification settings, incident state and delivery history are included in SQLite backups. Restore success receipts are now persisted for freshness checks across reboots.

Also corrected backup source capture to archive deployed application code from the running image, rather than potentially newer checkout code, so source and database versions remain consistent during development. Host operations/worker code is archived separately as operations.tar.

Validation: 29 Laravel tests / 473 assertions, seven Python archive/health-report tests, and a loopback SMTP fixture covering actual delivery, encrypted-password authentication, and STARTTLS downgrade rejection. Settings pages return 200 to the operator and 403 without the operator identity. All four timers are active; backup, restore, and notification services report success; all operational health flags are clear and HTTPS health is 200. See docs/notifications.md.
