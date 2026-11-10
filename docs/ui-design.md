# UI design and delivery

## Completed UI delivery

All operator pages now use `operator-layout`, including the overview, migration
list, invitation forms, details, destinations and settings. Recipient pages,
IMAP connection forms, errors and embeds use the shared recipient layout. The
core visual direction was approved before the remaining screens were updated.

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
Render standalone HTML previews with synthetic data to check presentation and
use a browser against a test installation to check migration controls.

## UI follow-up

Deployed explicit white text for primary buttons (including links styled as
buttons), removed redundant operator back links in favor of breadcrumbs and
navigation, and replaced the mobile menu with an initially collapsed hamburger
toggle. The toggle exposes its expanded state, supports Escape to close, and
resets closed when crossing the mobile breakpoint. Desktop navigation remains
visible.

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

Folder branches now initialize collapsed without changing saved selections. Native
checkboxes use the brand burgundy accent.
