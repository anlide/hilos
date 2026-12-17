# Architecture: Contacts

Read this before touching contact blocks, contacts or contact types, serving
the public `/contacts` page, building or changing the `/hilos/contacts` admin
section and its actions, or switching Contacts on in a project.

This is the target architecture of epic HIL-2476, written ahead of its code.
Every sentence describing behavior not yet built ends with the literal marker
of the leaf that implements it; that leaf clears its markers in the same commit
under [A Rule Written Ahead Of Its Code](../rule-authoring.md#a-rule-written-ahead-of-its-code).
Concrete table and column names, PHP and TypeScript class names, list and
setting keys, signal names and DTOs belong to the contracts of the owning
leaves and must not be invented ahead of their interviews.

## Core Rule

Contacts is a Mode-1 framework-owned feature ([admin-features.md](admin-features.md))
enabled by declaring `HilosFeature::CONTACTS` in `Hilos::FEATURES`
([../app-topology.md](../app-topology.md#feature-declaration)). `ContactsFeature`
and `FeatureActivationValidator::validateContacts()` enforce its requirements:
`HilosFeature::SETTINGS`, `HilosAgentType::HILOS_CONTACTS_LIBRARY`
(`ContactsLibraryAgent` / `ContactsLibraryAgentDaemon`), the shared
`HilosAgentType::HILOS_SETTINGS_LIBRARY`, `ContactsSettingsCatalog`, both
tables (`hilos_contact_block` and `hilos_contact`), and both required pages
declared in `ContactsFeature::requirements()->requiredPages`
(`AbstractHilosPublicContactsPage::class` and
`AbstractHilosContactsPage::class`). It exposes two surfaces:

- **The public `/contacts` page** (`PageAccessLevel::PUBLIC`), served as an
  ordinary WebSocket-connected page backed by live framework lists rather than
  a socketless static file projection like `/status`.
- **The `/hilos/contacts` admin section**
  (`HilosPageConstants::HILOS_CONTACTS`, signal
  `HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CONTACTS`,
  `AbstractHilosContactsPage`, `PageAccessLevel::ADMIN`), a standalone admin
  section rather than a CMS tab, built as one single page with no child tabs
  and no separate per-block page, backed by `HilosContactBlocksBrowserList`
  (`hilosContactBlocks`) and `HilosAdminContactsBrowserList`
  (`hilosAdminContacts`).

Edit text and membership through modal dialogs only: adding blocks
(`HilosContactsBlockAdd.vue` over `createHilosContactsBlockAdd`), editing
blocks (`HilosContactsBlockEdit.vue` over `createHilosContactsBlockEdit`),
deleting blocks (`HilosContactsBlockDelete.vue` over
`createHilosContactsBlockDelete`), adding contacts (`HilosContactModal.vue`
over `createHilosContactAdd`), editing contacts (`HilosContactModal.vue` over
`createHilosContactEdit`), and deleting contacts (`HilosContactDelete` over
`createHilosContactDelete`) are live. The `Edit` button in the Intro line
section opens `HilosContactsIntroLineEdit.vue` over
`createHilosContactsIntroLineEdit`. Reorder blocks and contacts with
inline `↑` and `↓` row buttons without a modal and without drag-and-drop
(`HilosContactsOrderButtons.vue` over `dispatchHilosContactsMove`, live).
Hide or show a contact with an inline row switch without a modal. Contacts
carries neither a feedback form nor multilingual labels.

## Blocks, Contacts And The Intro Line

- **Contact block:** Stored in `hilos_contact_block` (`ContactBlock`), keeping a
  required non-empty single-line heading (`title`, up to 255 characters; an
  empty value after trimming is refused with `ValidationException`), an optional
  single-line text line (`description`, nullable, up to 500 characters), and its
  display position on the page (`position`, `>= 1`). Block creation
  (`HilosContactsBlockAdd.vue`) enforces the non-empty heading rule and
  displays the server's refusal words inside the open dialog, and block editing
  follows the same rule.
- **Contact:** Stored in `hilos_contact` (`Contact`), keeping a contact type
  from `Hilos\Contacts\ContactType` (`type`), an optional single-line label
  (`label`, nullable, up to 255 characters), the normalized contact value
  (`value`), its owning block (`block_id`, `fk_contact_block` `ON DELETE RESTRICT`
  to `hilos_contact_block`), its display position among siblings inside that
  block (`position`, `>= 1`), and a visibility flag (`visible`: shown or hidden).
  When a label is set, a guest on `/contacts` sees the type icon and the label as
  the link; when the label is empty, the contact value itself is rendered as
  the link alongside the icon. Both creation and editing allow an empty label
  and send it as `null`.
- **Intro line:** A single section-level string with no table of its own,
  stored under `ContactsSettingsCatalog::INTRO_LINE_KEY` (`contacts.intro_line`,
  default `''`, `CATALOG_ENTRY_ADMIN_VIEW_VISIBLE => true`) in the settings
  catalog fragment `ContactsSettingsCatalog::getCatalog()` and validated by
  `ContactsIntroLineRule` (single-line UTF-8 string up to 500 characters
  without `\r`/`\n` or other control characters). The intro-line modal on
  `/hilos/contacts` writes it through `SettingsLibraryAgent`. Both pages read
  the effective value through live page data. An open `/contacts` page shows
  the saved text and removes the paragraph when the setting is cleared.

## Contact Types

The contact-type list is closed in `Hilos\Contacts\ContactType` (resolved via
`ContactType::fromKey()`, labeled via `label()`, with format hints via
`ContactType::valueHint()` and the ordered form catalog via
`ContactType::catalog()`, delivered to `/hilos/contacts` under
`AbstractHilosContactsPage::DATA_CONTACT_TYPES` (`contactTypes`)); a project
does not define contact types of its own. Six types ship from birth: `email`,
`phone`, `website` (accepts any `https` URL under a generic website icon),
`telegram` (`Telegram`), `linkedin` (`LinkedIn`) and `github` (`GitHub`).

Each `ContactType` case owns three responsibilities:

1. **Decorative icon:** `ContactType::icon()` supplies its `bootstrap-icons`
   class (`bi-envelope`, `bi-telephone`, `bi-globe`, `bi-telegram`,
   `bi-linkedin`, `bi-github`). Render the icon as purely decorative with no
   accessible name of its own so the accessible name belongs to the link.
2. **Server-side `href` assembly:** `ContactType::buildHref()` re-validates the
   value and assembles the target `href` (`mailto:`, `tel:`, `https://...`) on
   the server from the contact type and value so an arbitrary or foreign URI
   scheme never passes through the value.
3. **Server-side value validation:** `ContactType::normalizeValue()` validates
   and normalizes the value on the server against the rules of its type,
   throwing `ValidationException` with server refusal words. The admin surface
   displays those words inside the open Add contact or Edit contact modal.

## Storage, Single Writer, Journal And Classification

Two `hilos_`-prefixed framework tables
([../code-style/table-names.md](../code-style/table-names.md)) enter a project
through `HilosFeature::CONTACTS` requirements and `db:framework:pull`:

- `hilos_contact_block` (schema unit `contact_block`, migration stubs
  `create_hilos_contact_block.sql` / `create_hilos_contact_block_down.sql`),
  mounted conditionally under `HilosFeature::CONTACTS` as
  `HilosDbContext::contactBlocks` (`ContactBlock` / `ContactBlocks`,
  `Objects::LAZY_STRATEGY_NONE`, outside `processWideReadCollections()`);
- `hilos_contact` (schema unit `contact`, depending on `contact_block`, with
  `ON DELETE RESTRICT` on `fk_contact_block`, migration stubs
  `create_hilos_contact.sql` / `create_hilos_contact_down.sql`), mounted
  conditionally under `HilosFeature::CONTACTS` as `HilosDbContext::contacts`
  (`Contact` / `Contacts`, `Objects::LAZY_STRATEGY_NONE`, outside
  `processWideReadCollections()`).

One monopolistic framework library pair — `ContactsLibraryAgent` /
`ContactsLibraryAgentDaemon` (`HilosAgentType::HILOS_CONTACTS_LIBRARY`, value
`'hilos_contacts_library'`, `AgentScope::CLUSTER`, `AgentPlacement::POLICY`,
non-indexed, permanent without `IDLE_TIMEOUT`, with no project subclass and
`MAX_IDLE_SLEEP_SECONDS = 600`) — is the sole writer of both tables, holding the
full `OWNS_DB` claim (`TruthSourceOperation::ALL` on `HilosDbContext::contactBlocks`
and `HilosDbContext::contacts`) under [entity-libraries.md](entity-libraries.md)
and [truth-source.md](truth-source.md). The one write past it is the populating
migration of `demo/hilos-website`
([Switching It On](#switching-it-on-front-rollout-and-carriers)).

The `/hilos/contacts` page (`AbstractHilosContactsPage extends AbstractHilosPage`,
`PageAccessLevel::ADMIN`) keeps browser action names on the page, checks
permissions, and forwards block and contact mutations to the Contacts library —
and intro-line writes to `SettingsLibraryAgent` — through gatekeeper handover
([The Lock Does Not Travel With The Name](entity-libraries.md#the-lock-does-not-travel-with-the-name-hil-771)),
answering the client after the owning library replies on the shared
reply signal `HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE`
(`hilos_contacts_write_done`, `HandoverAnswerSignalData`): block add
(`hilos_contacts_block_add` / `HilosSignalConstants::HILOS_CONTACTS_BLOCK_ADD`,
`HilosContactsBlockAddActionDTO` → `contacts_block_add` /
`HilosSignalConstants::CONTACTS_BLOCK_ADD`, `ContactsBlockAddSignalData`),
block edit (`hilos_contacts_block_update` /
`HilosSignalConstants::HILOS_CONTACTS_BLOCK_UPDATE`,
`HilosContactsBlockUpdateActionDTO` → `contacts_block_update` /
`HilosSignalConstants::CONTACTS_BLOCK_UPDATE`,
`ContactsBlockUpdateSignalData`),
block delete (`hilos_contacts_block_delete` /
`HilosSignalConstants::HILOS_CONTACTS_BLOCK_DELETE`,
`HilosContactsBlockDeleteActionDTO` → `contacts_block_delete` /
`HilosSignalConstants::CONTACTS_BLOCK_DELETE`,
`ContactsBlockDeleteSignalData`), contact add (`hilos_contact_add` /
`HilosSignalConstants::HILOS_CONTACT_ADD`, `HilosContactAddActionDTO` →
`contacts_contact_add` / `HilosSignalConstants::CONTACTS_CONTACT_ADD`,
`ContactsContactAddSignalData`), contact edit
(`hilos_contacts_contact_update` /
`HilosSignalConstants::HILOS_CONTACTS_CONTACT_UPDATE`,
`HilosContactsContactUpdateActionDTO` → `contacts_contact_update` /
`HilosSignalConstants::CONTACTS_CONTACT_UPDATE`, `ContactsContactUpdateSignalData`,
answering `'Contact saved.'` on success), and contact delete
(`hilos_contacts_contact_delete` /
`HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE`,
`HilosContactsContactDeleteActionDTO` → `contacts_contact_delete` /
`HilosSignalConstants::CONTACTS_CONTACT_DELETE`,
`ContactsContactDeleteSignalData`, answering `'Contact deleted.'` on success
or refusing with `'This contact no longer exists.'` when the row is gone),
block order step (`hilos_contacts_block_move` /
`HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE`,
`HilosContactsBlockMoveActionDTO` → `contacts_block_move` /
`HilosSignalConstants::CONTACTS_BLOCK_MOVE`, `ContactsBlockMoveSignalData`,
refusing with `'The contact block no longer exists.'` when the block is gone),
and contact order step (`hilos_contacts_contact_move` /
`HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE`,
`HilosContactsContactMoveActionDTO` → `contacts_contact_move` /
`HilosSignalConstants::CONTACTS_CONTACT_MOVE`, `ContactsContactMoveSignalData`,
refusing with `'This contact no longer exists.'` when the contact is gone) —
both carrying `{id, direction}` with `direction` `up` or `down` and answering
a success without words — are live. The intro-line action
(`hilos_contacts_intro_line_update` /
`HilosSignalConstants::HILOS_CONTACTS_INTRO_LINE_UPDATE`,
`HilosContactsIntroLineUpdateActionDTO`) forwards `introLine` and
`expectedIntroLine` as a `SettingWriteSignalData` request over
`HilosSignalConstants::HILOS_SETTING_WRITE`. The settings library checks the
expected text against the effective value in the write transaction, including
the catalog default when there is no override. A mismatch refuses the write.
The page returns the owner's success or refusal to the originating action
request through `HILOS_CONTACTS_WRITE_DONE`.

The visibility action `hilos_contacts_contact_visibility_set`
(`HilosContactsContactVisibilitySetActionDTO`) hands the contact ID and
desired `visible` value to `ContactsLibraryAgent` as
`contacts_contact_visibility_set` (`ContactsContactVisibilitySetSignalData`).
The library changes only `visible`. It succeeds without a write when the
contact already has the requested value and refuses with
`This contact no longer exists.` when the contact is gone. The page returns
the outcome to the originating action through `HILOS_CONTACTS_WRITE_DONE`.

Neither the page nor ordinary demo migration seeds write either table directly.
The populating migration of hilos-dev.org (`demo/hilos-website`,
`006_populate_site_contacts.sql`) is the only write to them past the library: it
runs once, while no block exists, with the daemon stopped — migrations are
applied before the daemon starts — and from then on only the library writes.

Both entities (`ContactBlock` and `Contact`) are journaled from birth
(`_journaled = true`, `_journalSecrets = []`, `_journalNoise = []`,
[change-log.md](change-log.md#what-an-entity-declares)): projects with
`HilosFeature::CHANGE_LOG` generate service triggers and expose edits in the
shared Change Log section, and Contacts carries no change-history screen or
"who changed it" attribution of its own.

Both tables hold public contacts of the installation itself rather than
personal data of application users: both entities declare `_pii = []` and
`_piiNotPersonal = self::_columns`
([backup-anonymization.md](backup-anonymization.md)), and both collections
(`HilosDbContext::contactBlocks` and `HilosDbContext::contacts`) sit in
`AccountErasureParticipantCatalog::EXEMPT` as
`AccountErasureExemption::NotPersonal`.

## Public Delivery (/contacts) And What A Guest Receives

Place `/contacts` (`PageAccessLevel::PUBLIC`) alongside `About`, `Terms`,
`Privacy` and `License`, and register it in `HILOS_SITE_MAP` under the `About`
group immediately after `About` and before `Status`, without adding a direct
link to the footer bar.

Deliver `/contacts` as an ordinary socket-backed page fed by live framework
lists (`REQUIRED_LISTS` / `BROWSER_LISTS` / `PAGE_LISTS`), not as a socketless
static file like `/status`: every edit in `/hilos/contacts` updates an open
`/contacts` tab live without a reload, including on cluster replicas via
standard DB sync.

Filter guest payloads on the server: send only shown contacts and only blocks
that contain at least one shown contact. When a contact is hidden, the
ordinary `hilosPublicContacts` list delta carries its ID in `deleted` and
omits the contact's fields. Each list item includes its block through a
visible contact. When the last visible contact is hidden, the delta carries
no fields from that block and the open guest page removes the block. Showing
the contact again returns it with its block in `items` of the same list. The
page restores both to their `(position, id)` order without a reload.

When nothing is shown, render the page heading, the intro line (if non-empty),
and the explicit empty-state line `No contacts yet.`.

During prerender builds (`demo/hilos-website`), prerender `/contacts` as a
static frame without reading the database (heading and loading state, matching
`Terms` and `Privacy`); blocks and contacts arrive over the page subscription
after mount. The site's `demo/hilos-website/frontend/scripts/prerenderSite.ts`
renders it through its own wrapper and adds it to `sitemap.xml`, without a
`prerender` flag in `HILOS_SITE_MAP`; with no line under the heading, the page
carries no description tags.

## The Admin Section (/hilos/contacts), Actions And View Mode

Place the `Contacts` card (`HilosPageConstants::HILOS_CONTACTS`) on the admin
home in the `Product` group after `Integrations` and before
`Internationalization`, with the exact caption
`The public contacts page: blocks, contacts and their order.`.

Keep the section on one page `/hilos/contacts` (`AbstractHilosContactsPage`,
subscription signal `HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CONTACTS`,
page data `AbstractHilosContactsPage::DATA_CONTACT_TYPES` (`contactTypes`),
lists `HilosContactBlocksBrowserList` and `HilosAdminContactsBrowserList`,
core selectors and `HilosContactsAdminContext` (`{ scopes, actions }`) in
`@hilos/core/admin/contacts`, Vue page `@hilos/vue/admin/contacts` /
`HilosContactsPage`) with no child tabs and no
separate block page: render the section head, the intro line, all blocks from
top to bottom (including empty blocks), and inside each block all of its
contacts in display order with hidden contacts visible and marked; when no
blocks exist, render an explicit empty-section state saying there are no blocks.

The section provides nine actions in Vue.

1. **Add block:** Modal (`HilosContactsBlockAdd.vue` over
   `createHilosContactsBlockAdd` and `HILOS_CONTACTS_BLOCK_ADD_ACTION` /
   `hilos_contacts_block_add`) taking the required heading and optional text
   line; places the new block last.
2. **Edit block:** Modal (`HilosContactsBlockEdit.vue` over
   `createHilosContactsBlockEdit` and `HILOS_CONTACTS_BLOCK_UPDATE_ACTION` /
   `hilos_contacts_block_update`), opened from the Edit button on the block
   card between Add contact and deletion, editing the block with three-way
   `rowEditSession` merge; `ContactBlockActions::update` saves the row and
   leaves its position unchanged. On success the words are
   `'Contact block saved.'`.
3. **Delete block:** `ContactBlockActions::delete()` removes all contacts in
   the block and then the block itself inside a transaction (`fk_contact_block`
   uses `ON DELETE RESTRICT`). `HilosContactsPage.vue` exposes a trash button
   per block card (`@hilos/core/admin/contacts` extends
   `HilosContactsAdminContext` with `actions: ActionLifecycle` and exports
   `createHilosContactsBlockDelete`, mounted in Vue by
   `HilosContactsBlockDelete` / `HilosContactsBlockDelete.vue`) that opens a
   confirmation modal naming the block and the total count of all its contacts
   (visible and hidden) and dispatches
   `HilosSignalConstants::HILOS_CONTACTS_BLOCK_DELETE`
   (`'hilos_contacts_block_delete'`, `HilosContactsBlockDeleteActionDTO`),
   which `AbstractHilosContactsPage` forwards through gatekeeper handover as
   `HilosSignalConstants::CONTACTS_BLOCK_DELETE` (`'contacts_block_delete'`,
   `ContactsBlockDeleteSignalData`) to `ContactsLibraryAgent` and completes on
   `HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE`
   (`'hilos_contacts_write_done'`).
4. **Add contact:** Modal taking the type, optional label, value and owning
   block; places the contact last in that block in the shown state. Driven by
   `createHilosContactAdd` from `@hilos/core/admin/contacts` and the internal
   `HilosContactModal` component under `@hilos/vue/admin/contacts` (not
   exported from `admin/contacts/index.ts`), opened from each block's header
   button and sending `HilosSignalConstants::HILOS_CONTACT_ADD`.
5. **Edit contact:** The row's Edit button opens the internal
   `HilosContactModal` with `createHilosContactEdit` from
   `@hilos/core/admin/contacts`. It follows the contact by id across all blocks
   in the current page scope. The form opens with the saved Type, Value,
   Label and Block. Changing Type updates the hint and icon and preserves
   the value for server validation.

   The standard [three-way merge](../frontend/conflict-resolution.md)
   treats Type and Value as one address, with Label and Block as separate
   fields. An untouched field takes the incoming value, independent edits
   combine, and equal changes converge. A conflict shows both versions,
   using type and value for the address and the block title when available.
   **Keep mine** and **Take theirs** advance the baseline to the live row
   for that field. If the selected block disappears, the form retains the
   draft, shows **Deleted block**, and requires an existing block. If the
   contact disappears, the draft remains available to copy, conflict choices
   disappear, and the disabled primary button reads **Deleted**. Closing a
   changed draft asks for the standard unsaved-changes confirmation.

   Save and Enter share one verdict. The draft must have changes, a
   non-empty value, an available type and block, and write permission.
   Unresolved conflicts and a pending request block both. The action sends
   the id, the four draft values and the four expected live values. The
   library compares all four expected values before writing and refuses a
   stale or missing row. A refusal stays in the modal with the draft and
   the server's message. The normal live merge takes over as updates arrive.
   Any retry requires a new submission.

   Saving in the same block preserves its position. A move keeps the same id
   and visibility and puts the contact last in its destination block. A
   successful reply closes the current edit and shows **Contact saved.**
   A late reply applies only to its own opening and page scope. Live lists
   update open admin and guest pages without reload. A block disappears from
   the guest page when its last visible contact leaves.
6. **Delete contact:** Confirmation modal (`HilosContactDelete` driven by
   `createHilosContactDelete` in `@hilos/core/admin/contacts`) sending
   `hilos_contacts_contact_delete` (`HilosContactsContactDeleteActionDTO`) to
   `AbstractHilosContactsPage`, which forwards `contacts_contact_delete`
   (`ContactsContactDeleteSignalData`) to `ContactsLibraryAgent` and answers
   on `hilos_contacts_write_done` (`HandoverAnswerSignalData`) with
   `'Contact deleted.'` or refuses with `'This contact no longer exists.'` if
   the contact is already gone.
7. **Reorder blocks and contacts** with the internal `HilosContactsOrderButtons`
   in Vue and React. It puts two inline `LoadingButton`s between Add contact
   and Edit in the block head and between the visibility switch and Edit in
   the contact row, over `dispatchHilosContactsMove`, `HILOS_CONTACTS_MOVE_COPY` and
   `hilosContactsMoveFocusTarget` in `@hilos/core/admin/contacts`. A press
   sends `hilos_contacts_block_move` (`HilosContactsBlockMoveActionDTO`) or
   `hilos_contacts_contact_move` (`HilosContactsContactMoveActionDTO`) with
   `{id, direction}` to `AbstractHilosContactsPage`, which forwards
   `contacts_block_move` (`ContactsBlockMoveSignalData`) or
   `contacts_contact_move` (`ContactsContactMoveSignalData`) to
   `ContactsLibraryAgent` and answers on `hilos_contacts_write_done`. Each
   press is one step from the order the server holds now, and a press at the
   edge is a success with nothing written. The row moves live for every
   reader and a successful step is silent. Vue shows a refusal in the
   action's error toast. React shows it beside the affected row with
   `HilosActionError`. A press while the row's step is in flight is swallowed.
   The first row disables `↑` and the last row disables `↓`. After a move,
   keyboard focus stays on the pressed button or moves to the other arrow on
   that row if it reached an edge and disabled the pressed button. If the
   reader has already taken focus elsewhere, it stays there.
8. **Hide / show:** The contact row's `HilosSwitch` sends the desired visibility
   on click or keyboard activation. The switch disables while that row's
   request is in flight. Its checked state and the `Hidden` badge follow the
   latest admin list update, even when the action reply arrives first. The
   updated row shows success. A refusal appears in the row's
   `HilosActionError`, which clears on retry or on leaving the page.
9. **Edit intro line:** The single-line modal opens on the saved value. An
   untouched draft follows live changes. A change that conflicts with the
   draft shows the incoming value in a notice.
   `Keep mine` keeps the draft and accepts the incoming value as the basis
   for the next save. `Take theirs` uses that value as both the draft and its
   basis. A refusal appears in the open modal. On success the modal closes,
   focus returns to `Edit`, and the toast says `Intro line saved.`

Hold up the [admin view mode](admin-view-mode.md): because every field is
non-personal, a viewer in `/hilos/contacts` sees the intro line, every block
and every contact (including hidden ones), while view-mode controls block
browser submission and the server `ADMIN` gate refuses every mutation before
forwarding it to the owner: block creation
(`HilosSignalConstants::HILOS_CONTACTS_BLOCK_ADD` /
`hilos_contacts_block_add`), block edit
(`HilosSignalConstants::HILOS_CONTACTS_BLOCK_UPDATE` /
`hilos_contacts_block_update`), block deletion
(`HilosSignalConstants::HILOS_CONTACTS_BLOCK_DELETE` /
`hilos_contacts_block_delete`), contact creation
(`HilosSignalConstants::HILOS_CONTACT_ADD` / `hilos_contact_add`), contact editing
(`HilosSignalConstants::HILOS_CONTACTS_CONTACT_UPDATE` /
`hilos_contacts_contact_update`), contact
deletion (`HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE` /
`hilos_contacts_contact_delete`), contact visibility
(`HilosSignalConstants::HILOS_CONTACTS_CONTACT_VISIBILITY_SET` /
`hilos_contacts_contact_visibility_set`), block ordering
(`HilosSignalConstants::HILOS_CONTACTS_BLOCK_MOVE` /
`hilos_contacts_block_move`), contact ordering
(`HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE` /
`hilos_contacts_contact_move`), and intro-line editing
(`HilosSignalConstants::HILOS_CONTACTS_INTRO_LINE_UPDATE` /
`hilos_contacts_intro_line_update`) are gated in the code; the order arrows are
`LoadingButton`s, so the view mode turns them off in the browser as well.
Viewers can open the intro-line modal and copy its read-only field, with `Save`
disabled. The visibility switch is disabled in view mode.

## Switching It On, Front Rollout And Carriers

Activate Contacts as a Mode-1 feature following the step-by-step recipe in
[admin-feature-scaffold.md](admin-feature-scaffold.md#contacts--the-contacts-section):
declare `HilosFeature::CONTACTS` in `Hilos::FEATURES`, merge
`ContactsSettingsCatalog::getCatalog()` into `SETTINGS_CATALOG`, pull the
`contact_block` and `contact` migrations via `db:framework:pull`, and register
`ContactsLibraryAgent` / `ContactsLibraryAgentDaemon` under
`ContactsLibraryAgent::AGENT_TYPE` (`AgentPlacement::POLICY`) alongside the
shared `SettingsLibraryAgent` pair in `Hilos::AGENTS`; register thin `/contacts`
(`PUBLIC`) and `/hilos/contacts` (`ADMIN`) pages on the project's index agent
in `Hilos::PAGES`, bind their live lists in `Hilos::BROWSER_LISTS` and
`Hilos::PAGE_LISTS`, and mount the SDK views for Vue (both `/contacts` and
`/hilos/contacts` via `@hilos/vue/admin/contacts` / `HilosContactsPage` over
`@hilos/core/admin/contacts` are live), React (`/contacts` via
`HilosContactsPage` from `@hilos/react/base` and `/hilos/contacts`
via `HilosContactsPage` from `@hilos/react/admin/contacts` over
`@hilos/core/admin/contacts`, including the admin actions), and Angular
(`/contacts` via `HilosContactsPage` from `@hilos/angular/base` and
`/hilos/contacts` with its actions via `HilosContactsPage` from
`@hilos/angular/admin/contacts` over `@hilos/core/admin/contacts`).

Roll the frontend out layer by layer under `SHELL-PARITY`:

- **Vue first** across the four Vue demos (`chat`, `binance-btc-tracker`,
  `pmd`, `roblox-game-server`), listing Contacts in `HILOS_UNBUILT_PAGES` for
  the view layers that had not built it (`HilosPages.CONTACTS` and
  `HilosPages.PUBLIC_CONTACTS`; the React and Angular steps each struck their
  layer, and both entries are gone):
  both `/contacts` and `/hilos/contacts` with `Add block`
  (`HilosContactsBlockAdd.vue` over `createHilosContactsBlockAdd`), block
  edit (`HilosContactsBlockEdit.vue` over `createHilosContactsBlockEdit`),
  block deletion (`HilosContactsBlockDelete.vue` over
  `createHilosContactsBlockDelete`), `Add contact` (`HilosContactModal.vue`
  over `createHilosContactAdd`), `Edit contact` (the same internal modal over
  `createHilosContactEdit`), contact deletion (`HilosContactDelete` over
  `createHilosContactDelete`), the inline visibility switch (`HilosContactRow.vue`
  over `dispatchHilosContactVisibility`), the order arrows
  (`HilosContactsOrderButtons.vue` over `dispatchHilosContactsMove`), and
  `Edit intro line` (`HilosContactsIntroLineEdit.vue` over
  `createHilosContactsIntroLineEdit`) are live. The contact modal and the order
  arrows are internal to the admin page.
- **React parity** across the four React demos (`tasks`, `solar-system-model`,
  `ecommerce-shop`, `file-gallery-manager`), removing React from
  `HILOS_UNBUILT_PAGES`: the public `/contacts` and the admin
  `/hilos/contacts` are live. The admin section supports adding, editing,
  deleting and ordering blocks and contacts, changing contact visibility
  inline, and editing the intro line.
- **Angular parity** across the four Angular demos (`polls`, `online-testing`,
  `concert-tickets`, `preferans`): both pages are mounted. The admin view uses
  the shared Contacts action controllers for block and contact add, edit and
  delete and for editing the intro line. `HilosContactRow` hosts the inline
  visibility switch and the internal `HilosContactsOrderButtons` view. The
  same view draws the block arrows. The page restores keyboard focus to an
  available arrow of the moved row after the live list changes.

Prepare end-to-end test preconditions through the four test-only CLI commands
(`test:contacts:block:create`, `test:contacts:block:clear`,
`test:contacts:contact:create`, `test:contacts:contact:clear`; see
[Contacts fixture commands](../cli/commands.md#contacts-fixture-commands)) and
the shared Playwright fixture in `framework/frontend/scripts/contactsFixtures.mjs`
over `framework/frontend/scripts/contacts.mjs`, which cleans up only the rows it
created or explicitly reserved and restores `contacts.intro_line` to its
captured snapshot.

<a id="contacts-e2e-coverage"></a>

**End-to-end coverage.** [Chat (Vue)](../../../demo/chat/tests/e2e/tests/contacts.spec.ts),
[Tasks (React)](../../../demo/tasks/tests/e2e/tests/contacts.spec.ts), and
[Polls (Angular)](../../../demo/polls/tests/e2e/tests/contacts.spec.ts) each call
[`registerContactsScenarios`](../../../framework/frontend/e2e/contactsScenarios.ts)
with their local Playwright `test` and `expect`. Cases A–G exercise each SDK's
mounted pages, forms, and live updates. The carrier specs also own the local
cases listed below.

| Scenario | Carriers | What the case catches |
|---|---|---|
| A. Public entry and list | Chat, Tasks, Polls | The footer opens the Site map, which leads to empty Contacts. A direct visit reads the populated page. The guest sees labelled links and value-derived names for unlabelled links and reads the fixture blocks and contacts in order. On the open guest page, hiding the last visible row removes its block. Restoring the row returns the block to its original position among the other blocks. This catches broken navigation, cold loading, live rendering failures, and incorrect block order after restoration. The footer has no direct Contacts link. |
| B. Admin entry and list | Chat, Tasks, Polls | Opening Contacts from the dashboard shows the empty section. Fixture writes deliver the intro line, blocks, and contacts, including a hidden contact. Reload reads the saved values again. This catches broken mounting, delivery of either admin list, and stale initial data. |
| C. Block lifecycle | Chat, Tasks, Polls | An overlong title is refused with the draft intact. The admin corrects it, creates and edits the block with its optional description, then cancels and confirms deletion. Its contacts disappear from both open pages, neighbouring data survives, and focus has an accessible destination. This catches unavailable actions, lost drafts, and incomplete or overbroad deletion. |
| D. Contact lifecycle | Chat, Tasks, Polls | An invalid email receives a clear refusal. The admin corrects it, creates the contact, edits its label and moves it. The open guest sees creation and the move, and a fresh guest reads the moved contact. Cancelling leaves the contact in place. Confirming removes it and its now-empty guest block, keeps the admin block, and restores focus to an accessible destination. This catches stale live or initial lists and incorrect deletion. |
| E. Visibility switch | Chat, Tasks, Polls | Hiding a contact removes its link from the open guest page while a neighbouring contact stays visible in the same block. Showing it again restores the original link order. Both actions update the switch and hidden indicator on the same admin row. This catches stale switch state, missing live visibility updates, and incorrect link order after restoration in any SDK. |
| E. Intro line | Chat, Tasks, Polls | Changing and clearing the intro line updates the open guest page. This catches a stale intro or an empty line that stays visible after clearing. |
| E. Keyboard ordering | Chat, Tasks, Polls | Keyboard moves reorder blocks and contacts on both pages. The next valid direction is available and receives focus on the same row. This catches divergent order, stale arrow availability, and lost focus after the admin's move. |
| E. Pending block move | Tasks | `holdSocketAction` holds one outgoing move while the arrow shows its busy state. When the admin moves focus away, completing the move leaves focus where the admin put it. This catches focus being pulled back and duplicate dispatch. |
| E. Incoming block move | Tasks | A second admin moves the focused block. The first page focuses the available arrow on the same row without sending a move of its own. This catches lost focus or an unintended write when applying a live reorder. |
| F. Concurrent block drafts | Chat, Tasks, Polls | One admin drafts a title while the other clears the description. The open draft takes the cleared description and holds the title. Saving publishes both changes to the open guest page. This catches a draft reset or the save bringing back the old description. |
| F. Concurrent contact drafts | Chat, Tasks, Polls | One admin drafts a move while the other edits the label. The open draft takes the new label and holds the destination. Saving moves the same contact with that label on the open guest page. This catches a lost destination or a stale label overwriting the other admin's edit. |
| G. Viewer | Chat, Tasks, Polls | The viewer can read the section and see why Save is disabled. A normal Enter press cannot save an edit. The test exits view mode and reads the original values again with scoped fixture cleanup. This catches unusable read access and accidental writes through the viewer form. |
| H. Public delivery | Chat | A normal guest receives visible rows in the initial response. A hide produces a removal delta and a restore returns the visible row. The observed frames omit hidden fields, a hidden-only block, and an empty block. This catches data sent to the browser even when the page would omit it from the screen. |

Chat covers the shared server-side guest filtering via the initial response
and live deltas. This case takes over the duplicate frame inspection from
Tasks. Guest screen visibility stays in the shared suite because each SDK
must render those responses and deltas correctly.

The unit tests cover the [contact type matrix](../../../framework/tests/Unit/Contacts/ContactTypeTest.php)
for normalization and link targets and the [public list's label fallback](../../../framework/frontend/core/test/public/publicContacts.test.ts).
Decorative type icons and text-only link names are covered by the public page
component tests for [Vue](../../../framework/frontend/vue/src/public/HilosContactsPage.test.ts),
[React](../../../framework/frontend/react/test/HilosPublicContactsPage.test.tsx),
and [Angular](../../../framework/frontend/angular/test/HilosPublicContactsPage.test.ts).

All four Vue demos (`demo/chat`, `demo/binance-btc-tracker`, `demo/pmd`, and
`demo/roblox-game-server`) activate `HilosFeature::CONTACTS`, mount public
`/contacts` and admin `/hilos/contacts`, and start empty without contact seeds
(in `demo/chat`, migrations `184_framework_install_contact_block.sql` and
`185_framework_install_contact.sql`, plus the six Change Log service triggers);
the four React demos (`demo/tasks`,
`demo/ecommerce-shop`, `demo/file-gallery-manager` and `demo/solar-system-model`)
do the same and also start empty without contact seeds, with the Change Log
service triggers in the three that declare `CHANGE_LOG`;
`demo/solar-system-model` keeps no journal. The four Angular demos
(`demo/polls`, `demo/online-testing`, `demo/concert-tickets` and
`demo/preferans`) do the same, with the Change Log service triggers in the three
that declare `CHANGE_LOG`; `demo/preferans` keeps no journal.
`demo/hilos-website` activates `HilosFeature::CONTACTS`, mounts `/contacts` (in
prerender and sitemap, and fifth in its header menu) and `/hilos/contacts`, and
populates its contacts once on deploy only while no blocks exist, leaving
non-empty databases untouched. The mechanism is the framework's install pair
(`004_framework_install_contact_block.sql`, `005_framework_install_contact.sql`)
followed by the site's own populating migration
`006_populate_site_contacts.sql`, which writes the `Author` and `Project`
blocks with their contacts; the intro line
`Questions, ideas or work together — write to the author.` is the default of
`contacts.intro_line` in the site's settings catalog
(`HilosWebsiteSettingsCatalog`), not a row. The site's frontend code holds no
contacts: Home and About carry only the line
`To write to the author, see Contacts.` linking to `/contacts`.
Residual dead-code cleanup across the epic belongs to HIL-2507.

## Anti-Patterns

- **Do not serve `/contacts` as a socketless static file projection like `/status`.**
  Serve `/contacts` as an ordinary WebSocket page backed by live framework
  lists so edits in `/hilos/contacts` update open guest tabs live without a
  reload.
- **Do not send hidden contacts or blocks without shown contacts to a guest socket.**
  Filter out hidden contacts and blocks that contain zero shown contacts (even
  when a block has a text line) on the server before guest list delivery.
- **Do not write the block or contact tables from `/hilos/contacts` directly or seed them in ordinary demo migrations.**
  Forward every block and contact mutation from the `ADMIN` page through
  gatekeeper handover to the single Contacts library agent, keep the twelve
  ordinary demos empty without seeds, and populate `demo/hilos-website` only
  once on deploy while no blocks exist. Its populating migration is the only
  write to the tables past the library, made with the daemon stopped; from then
  on only the library writes.
- **Do not create a dedicated table for the intro line.**
  Store the intro line under its setting key in the `HilosFeature::CONTACTS`
  settings catalog fragment and write it through `SettingsLibraryAgent`.
- **Do not build a section-local change-history screen, project-specific contact types, drag-and-drop ordering, multilingual labels, or a feedback form.**
  Use `Entity::_journaled = true` and the shared Change Log section for audit
  history, keep the framework's closed six-type list, reorder items with inline
  `↑` and `↓` buttons, and keep `/contacts` a directory of contact links.
