# Operator cancellation and recovery

The operator can cancel queued preflights, completed preflights awaiting approval,
queued copies, and running preflights/copies. Cancellation is a CSRF-protected,
operator-authorized POST. Completed or already failed runs remain unchanged;
duplicate cancellation requests are harmless.

Queued work becomes `cancelled` in the same transaction that removes its approval
and access/refresh/destination credentials. It cannot be claimed afterward.
Running work becomes `cancel_requested` and its attempt becomes `cancelling`.
Lease renewal, progress writes, token renewal and terminal copy writes are fenced
immediately. The UI says Stopping, with no recovery action yet.

The phase supervisor checks the existing live-attempt API at most every five
seconds, separately from its 30-second lease pulse, including before reporting a
phase's completion. A rejected check terminates the Docker client process group
and removes its container. API timeouts can delay detection. The parent runner
confirms the container is absent, stops the exact private-directory socat relays,
and removes staged credentials before acknowledging cancellation. Only then does
the request/attempt become `cancelled`, with a stop timestamp.

If Docker or relay cleanup fails, cancellation stays pending. If the parent is
killed or the host reboots, the dispatcher acquires the existing host lock,
removes orphan containers, stops relays belonging to their exact run directories,
removes private run files, and confirms the pending cancellations before selecting
new work. `migrator:next-test` emits `cancel_cleanup` while this host cleanup is
needed. Only the dispatcher under that lock should call `migrator:cancel-cleanup`.
An expired lease alone never claims that a cancelling container has stopped.

## Partial results and recovery

Already-copied messages remain on the destination. The last confirmed numeric
progress, selected scope, timestamps and phase remain on the cancelled attempt.
The displayed count is a lower bound; additional messages may have arrived
between the last report and the actual stop. Cancellation does not manufacture a
successful final count or send a migration-failure email.

After confirmed cancellation, choose Request fresh authorization. Cancellation
explicitly disconnects Google; ordinary failures now offer Review and retry using
a valid saved connection without recipient consent (see recipient-experience.md). Following any
copy claim, Google must verify the original source mailbox again. Setup restores
the original destination and folders and rejects submitted replacements. Resume
requires a new preflight and [operator approval](production-preflight.md). The worker checks existing
messages and skips them, then performs its normal duplicate-verification rerun.
Cancelling a preflight before any copy claim does not lock the source into the
copy retry rules. Saved destination accounts retain their normal lifecycle;
one-time credentials must be supplied again.

Deploy the app, additive timestamp migration and host worker files together with
polling paused and no active copy. New host helpers `worker/cleanup-run` and
`worker/cleanup-relays.py` must be installed alongside the dispatcher, supervisor
and runner. Existing notification settings and infrastructure backup ownership
are unchanged.

## Validation

Isolated tests cover queued and active cancellation, stale writes and claims,
wrong-attempt acknowledgements, expired leases, cleanup failures, exact-directory
relay termination, token-refresh races, notification suppression and fresh-consent
recovery to immutable scope. In a beta trial with disposable mailboxes, cancel
an active copy, confirm cleanup, then reconnect and resume. Compare the copied
messages, attachments, flags and dates after verification.
