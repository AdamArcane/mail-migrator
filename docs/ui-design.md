# UI design and delivery

## Completed UI delivery

All operator pages now use `operator-layout`, including the overview, migration
list, invitation forms, details, destinations and settings. Recipient pages,
IMAP connection forms, errors and embeds use the shared recipient layout. The
core visual direction was approved before the remaining screens were updated.
Deployed to tailnet staging on November 8, 2026.

The product identity is Arcane Mail Migrator. The workspace uses light surfaces,
burgundy accents, system fonts, a desktop sidebar and a collapsible mobile menu.
Brand tokens live in the product workspace section of `public/migration.css`.
Keep operator styles scoped to `.workspace-ui` and recipient styles to
`.recipient-ui`. Embedded pages have separate compact overrides. Environment labels are hidden in
production. Operator navigation and recipient navigation must remain separate.

Overview counts describe records, not worker health. Attention includes setup,
preflight review and failures; active includes queued/running checks and copies,
and stopping. Nonterminal expired requests have their own filter. Completed and
cancelled records keep their final status after invitation expiry. The overview
is refreshed manually. Shared list status wording is in MigrationPresentation.

The migration list supports name/connected-mailbox search, grouped status filters,
and 20-record pages. Polling refreshes the results and pagination together using
the current URL; search inputs are outside that region. Polling skips hidden
pages and results with keyboard focus. No invitation or credential values are
selected into the list except credential-presence booleans used for eligibility.

## Migration details and recipient pages

Migration details use Connection, Setup, Preflight, and Transfer & Results stages
on one page, with state-specific actions and attempt history below. Scope is
shown before preflight approval. Cancellation is a separate secondary action;
stopping/cancelled wording, partial-count caveats and retry invariants remain.
Stopped preflight checks do not imply that transfer or preflight completed.
Completed requests retain their results after invitation expiry.

Polling updates stages and history alongside progress. Focused controls are not
replaced; edited forms and expanded reconnect controls are preserved while the
state remains unchanged. Search and filter inputs remain outside list polling.
Recipient and embedded pages have no operator navigation. Embeds retain compact
status and top-level invitation navigation without a standalone header/footer.
Editable branding, tenancy, billing and new authentication remain out of scope.

## Validation

116 Laravel tests / 1,722 assertions passed in the existing isolated IMAP test
image with current source mounted read-only. Coverage includes overview counts,
filtering/pagination, all operator form layouts, current stages, completed results
after expiry, recipient branding and embed isolation. Existing workflow tests
cover approval, cancellation, retry, IMAP credentials and error recovery.
Browser visual verification is still required; the environment has no browser.
Standalone HTML previews can be rendered with synthetic data outside the app;
these are presentation previews and do not provide working migration controls.
Seven rendered previews passed unique-ID and non-nested-form checks.

## Staging deployment

Built with Docker Compose and recreated only the app; no schema, environment,
worker, or notification-setting changes were required. Dispatch and notification
timers were paused, with no active migrations confirmed under the host worker
lock. Both timers were restored after deployment.

Authenticated HTTP checks passed for overview, migrations, status filtering,
destinations, invitation creation, settings, and notification settings. The
branded missing-link response returned 404 as expected. UI asset contents were
verified, HTTPS health returned 200, and notification configuration/application
key fingerprints matched before and after deployment. No manual mailbox copy,
recipient authorization or test email was initiated. Browser visual checks remain
outstanding. Recreating the app clears browser sessions; existing valid invitation
links can be reopened.

## UI follow-up

Deployed explicit white text for primary buttons (including links styled as
buttons), removed redundant operator back links in favor of breadcrumbs and
navigation, and replaced the mobile menu with an initially collapsed hamburger
toggle. The toggle exposes its expanded state, supports Escape to close, and
resets closed when crossing the mobile breakpoint. Desktop navigation remains
visible. All 116 tests / 1,722 assertions pass; staging page and asset checks,
HTTPS health, restored timers and unchanged notification/key fingerprints were
verified again after deployment.

## Source folder selection

Folder branches can collapse independently from selection. Toggling a folder or
virtual group selects/clears all descendants, including hidden branches. Virtual
group checkboxes have no submitted name; only real selectable mailbox paths reach
the existing scope validation. Partial selections display mixed checkboxes.
Loading saved scope never cascades or changes its explicit selection. All/None/
Invert operate on every real mailbox, including collapsed folders; Invert changes
each actual checkbox independently. The existing 500-folder server limit remains.

DOM interaction coverage is in `tests/source-folder-picker.cjs`, using a fixture
rendered by `tests/render-folder-picker.php`. Render the fixture in the existing
PHP test image with current app/resources/tests mounted, then run the CJS script
with Node and jsdom 26, passing the fixture path as its first argument. Install
jsdom only in a temporary directory/container; no application dependency is added.

Deployed the folder controls to staging with no active migration under the worker
lock. Both timers were restored; authenticated page checks and HTTPS health passed.
DOM tests also passed against synthetic markup rendered by the deployed app.
Notification settings and app-key fingerprints were unchanged. No copy, source
connection or notification test was initiated by verification.

Folder branches now initialize collapsed without changing saved selections. Native
checkboxes use the brand burgundy accent. Updated DOM interaction tests pass; the
follow-up was deployed with passing page/asset checks and unchanged settings.
