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
([../app-topology.md](../app-topology.md#feature-declaration))
(not in the code yet — HIL-2488). It exposes two surfaces:

- **The public `/contacts` page** (`PageAccessLevel::PUBLIC`), served as an
  ordinary WebSocket-connected page backed by live framework lists rather than
  a socketless static file projection like `/status`
  (not in the code yet — HIL-2490).
- **The `/hilos/contacts` admin section** (`PageAccessLevel::ADMIN`), a
  standalone admin section rather than a CMS tab, built as one single page with
  no child tabs and no separate per-block page
  (not in the code yet — HIL-2491).

Edit text and membership through modal dialogs only: adding, editing and
deleting blocks (not in the code yet — HIL-2492)
(not in the code yet — HIL-2493) (not in the code yet — HIL-2494), adding,
editing and deleting contacts (not in the code yet — HIL-2495)
(not in the code yet — HIL-2496) (not in the code yet — HIL-2497), and editing
the intro line (not in the code yet — HIL-2500). Reorder blocks and contacts
with inline `↑` and `↓` row buttons without a modal and without drag-and-drop
(not in the code yet — HIL-2498). Hide or show a contact with an inline row
toggle without a modal (not in the code yet — HIL-2499). Contacts carries
neither a feedback form nor multilingual labels.

## Blocks, Contacts And The Intro Line

- **Contact block:** Stores a required non-empty heading (an empty value after
  trimming is refused with the server's refusal words), an optional text line,
  and its display position on the page (not in the code yet — HIL-2488). Block
  creation and block editing enforce the non-empty heading rule and display the
  server's refusal words inside the open dialog
  (not in the code yet — HIL-2492) (not in the code yet — HIL-2493).
- **Contact:** Stores a contact type from the framework's closed list, an
  optional label (the column permits an empty value), the contact value, its
  owning block, its display position among siblings inside that block, and a
  visibility flag ("shown" or "hidden") (not in the code yet — HIL-2488). When
  a label is set, a guest on `/contacts` sees the type icon and the label as
  the link; when the label is empty, the contact value itself is rendered as
  the link alongside the icon (not in the code yet — HIL-2490). Contact
  creation and contact editing both allow an empty label under that rule
  (not in the code yet — HIL-2495) (not in the code yet — HIL-2496).
- **Intro line:** A single section-level string with no table of its own,
  stored under a setting key from the settings catalog fragment contributed by
  `HilosFeature::CONTACTS` (not in the code yet — HIL-2488). Write it through
  `SettingsLibraryAgent` from the intro-line modal on `/hilos/contacts`
  (not in the code yet — HIL-2500). When the setting is empty, render no intro
  line on `/contacts` (not in the code yet — HIL-2490)
  (not in the code yet — HIL-2500).

## Contact Types

The contact-type list is closed and owned by the framework; a project does not
define contact types of its own (not in the code yet — HIL-2488). Six types
ship from birth: `email`, `phone`, `website` (accepts any `https` URL under a
generic website icon), `Telegram`, `LinkedIn` and `GitHub`
(not in the code yet — HIL-2488).

Each contact type owns three responsibilities:

1. **Decorative icon:** Supplies a `bootstrap-icons` icon that is purely
   decorative and carries no accessible name of its own; the accessible name
   belongs to the link (not in the code yet — HIL-2488)
   (not in the code yet — HIL-2490).
2. **Server-side `href` assembly:** Assembles the target `href` (`mailto:`,
   `tel:`, `https://...`) on the server from the contact type and value so an
   arbitrary or foreign URI scheme never passes through the value
   (not in the code yet — HIL-2488).
3. **Server-side value validation:** Validates the value on the server against
   the rules of its type (not in the code yet — HIL-2488) and returns server
   refusal words shown inside the open add or edit modal
   (not in the code yet — HIL-2495) (not in the code yet — HIL-2496).

## Storage, Single Writer, Journal And Classification

Two `hilos_`-prefixed framework tables — blocks and contacts
([../code-style/table-names.md](../code-style/table-names.md)) — enter a
project through `HilosFeature::CONTACTS` requirements and `db:framework:pull`
(not in the code yet — HIL-2488).

One monopolistic framework Contacts library agent (`SCOPE = CLUSTER`,
`PLACEMENT = POLICY`) is the sole writer of both tables, holding the full
`OWNS_DB` claim (`create`, `update`, `delete`) under
[entity-libraries.md](entity-libraries.md) and [truth-source.md](truth-source.md)
(not in the code yet — HIL-2488).

The `/hilos/contacts` page (`AbstractHilosPage`, `PageAccessLevel::ADMIN`)
keeps browser action names on the page, checks permissions, and forwards block
and contact mutations to the Contacts library — and intro-line writes to
`SettingsLibraryAgent` — through gatekeeper handover
([The Lock Does Not Travel With The Name](entity-libraries.md#the-lock-does-not-travel-with-the-name-hil-771)),
answering the client only after the owning library confirms: block add, edit
and delete (not in the code yet — HIL-2492) (not in the code yet — HIL-2493)
(not in the code yet — HIL-2494), contact add, edit and delete
(not in the code yet — HIL-2495) (not in the code yet — HIL-2496)
(not in the code yet — HIL-2497), inline ordering and visibility toggles
(not in the code yet — HIL-2498) (not in the code yet — HIL-2499), and
intro-line editing (not in the code yet — HIL-2500). Neither the page nor
ordinary demo migration seeds write either table directly.

Both tables are journaled from birth (`Entity::_journaled = true`,
[change-log.md](change-log.md#what-an-entity-declares)): projects with
`HilosFeature::CHANGE_LOG` generate service triggers and expose edits in the
shared Change Log section, and Contacts carries no change-history screen or
"who changed it" attribution of its own (not in the code yet — HIL-2488).

Both tables hold public contacts of the installation itself rather than
personal data of application users: declare `_pii = []` with every live column
in `_piiNotPersonal` ([backup-anonymization.md](backup-anonymization.md)), and
declare both collections as `AccountErasureExemption::NotPersonal` in
`AccountErasureParticipantCatalog` (not in the code yet — HIL-2488).

## Public Delivery (/contacts) And What A Guest Receives

Place `/contacts` (`PageAccessLevel::PUBLIC`) alongside `About`, `Terms`,
`Privacy` and `License`, and register it in `HILOS_SITE_MAP` under the `About`
group immediately after `About` and before `Status`, without adding a direct
link to the footer bar (not in the code yet — HIL-2490).

Deliver `/contacts` as an ordinary socket-backed page fed by live framework
lists (`REQUIRED_LISTS` / `BROWSER_LISTS` / `PAGE_LISTS`), not as a socketless
static file like `/status`: every edit in `/hilos/contacts` updates an open
`/contacts` tab live without a reload, including on cluster replicas via
standard DB sync (not in the code yet — HIL-2490).

Filter guest payloads on the server: send only shown contacts and only blocks
that contain at least one shown contact (not in the code yet — HIL-2490). Strip
hidden contacts and blocks with zero shown contacts (even when a block carries
a text line) on the server so they never reach a guest socket
(not in the code yet — HIL-2490) (not in the code yet — HIL-2499).

When nothing is shown, render the page heading, the intro line (if non-empty),
and the explicit empty-state line `No contacts yet.`
(not in the code yet — HIL-2490).

During prerender builds (`demo/hilos-website`), prerender `/contacts` as a
static frame without reading the database (heading and loading state, matching
`Terms` and `Privacy`); blocks and contacts arrive over the page subscription
after mount (not in the code yet — HIL-2490) (not in the code yet — HIL-2505).

## The Admin Section (/hilos/contacts), Actions And View Mode

Place the `Contacts` card on the admin home in the `Product` group after
`Integrations` and before `Internationalization`, with the exact caption
`The public contacts page: blocks, contacts and their order.`
(not in the code yet — HIL-2491).

Keep the section on one page `/hilos/contacts` with no child tabs and no
separate block page: render the section head, the intro line, all blocks from
top to bottom (including empty blocks), and inside each block all of its
contacts in display order with hidden contacts visible and marked; when no
blocks exist, render an explicit empty-section state saying there are no blocks
(not in the code yet — HIL-2491).

The section provides nine actions:

1. **Add block:** Modal taking the required heading and optional text line;
   places the new block last (not in the code yet — HIL-2492).
2. **Edit block:** Modal editing the block with three-way `rowEditSession`
   merge (not in the code yet — HIL-2493).
3. **Delete block:** Confirmation modal naming the block and the count of its
   contacts; deletes the block together with all of its contacts
   (not in the code yet — HIL-2488) (not in the code yet — HIL-2494).
4. **Add contact:** Modal taking the type, optional label, value and owning
   block; places the contact last in that block in the shown state
   (not in the code yet — HIL-2495).
5. **Edit contact:** Modal editing all fields with three-way `rowEditSession`
   merge; changing the block moves the contact to the end of the target block
   (not in the code yet — HIL-2496).
6. **Delete contact:** Confirmation modal deleting the contact
   (not in the code yet — HIL-2497).
7. **Order `↑` / `↓`:** Inline row buttons on blocks and contacts with no modal
   and no drag-and-drop; `↑` is disabled on the first row and `↓` on the last,
   and keyboard focus after a move stays on the pressed button unless that row
   became first or last and disabled it, in which case focus moves to the
   adjacent arrow button on the same row (not in the code yet — HIL-2498).
8. **Hide / show:** Inline row toggle on a contact with no modal
   (not in the code yet — HIL-2499).
9. **Edit intro line:** Single-line modal updating the intro-line setting
   (not in the code yet — HIL-2500).

Hold up the [admin view mode](admin-view-mode.md): because every field is
non-personal, a viewer in `/hilos/contacts` sees the intro line, every block
and every contact (including hidden ones) (not in the code yet — HIL-2491),
while view-mode controls block browser submission and the server `ADMIN` gate
refuses every mutation before forwarding it to the owner: block mutations
(not in the code yet — HIL-2492) (not in the code yet — HIL-2493)
(not in the code yet — HIL-2494), contact mutations
(not in the code yet — HIL-2495) (not in the code yet — HIL-2496)
(not in the code yet — HIL-2497), inline ordering and visibility toggles
(not in the code yet — HIL-2498) (not in the code yet — HIL-2499), and
intro-line writes (not in the code yet — HIL-2500).

## Switching It On, Front Rollout And Carriers

Activate Contacts as a Mode-1 feature following the step-by-step recipe in
[admin-feature-scaffold.md](admin-feature-scaffold.md#contacts--the-contacts-section):
declare `HilosFeature::CONTACTS` in `Hilos::FEATURES`, merge the Contacts
settings catalog fragment into `SETTINGS_CATALOG`, pull the two migrations via
`db:framework:pull`, and register the Contacts library agent pair
(`PLACEMENT = POLICY`) alongside the shared `SettingsLibraryAgent` pair in
`Hilos::AGENTS` (not in the code yet — HIL-2488); register thin `/contacts`
(`PUBLIC`) and `/hilos/contacts` (`ADMIN`) pages on the project's index agent
in `Hilos::PAGES`, bind their live lists in `Hilos::BROWSER_LISTS` and
`Hilos::PAGE_LISTS`, and mount the SDK views for Vue
(not in the code yet — HIL-2490) (not in the code yet — HIL-2491), React
(not in the code yet — HIL-2501) (not in the code yet — HIL-2502), and Angular
(not in the code yet — HIL-2503) (not in the code yet — HIL-2504).

Roll the frontend out layer by layer under `SHELL-PARITY`:

- **Vue first** across the four Vue demos (`chat`, `binance-btc-tracker`,
  `pmd`, `roblox-game-server`), listing Contacts in `HILOS_UNBUILT_PAGES` for
  React and Angular: `/contacts` (not in the code yet — HIL-2490),
  `/hilos/contacts` (not in the code yet — HIL-2491), and the nine admin
  actions (not in the code yet — HIL-2492) (not in the code yet — HIL-2493)
  (not in the code yet — HIL-2494) (not in the code yet — HIL-2495)
  (not in the code yet — HIL-2496) (not in the code yet — HIL-2497)
  (not in the code yet — HIL-2498) (not in the code yet — HIL-2499)
  (not in the code yet — HIL-2500).
- **React parity** across the four React demos (`tasks`, `solar-system-model`,
  `ecommerce-shop`, `file-gallery-manager`), removing React from
  `HILOS_UNBUILT_PAGES` (not in the code yet — HIL-2501)
  (not in the code yet — HIL-2502).
- **Angular parity** across the four Angular demos (`polls`, `online-testing`,
  `concert-tickets`, `preferans`), removing Angular from `HILOS_UNBUILT_PAGES`
  (not in the code yet — HIL-2503) (not in the code yet — HIL-2504).

Prepare end-to-end test preconditions through `test:contacts:*` CLI commands
and a shared fixture that cleans up only the rows it created
(not in the code yet — HIL-2489); distributing end-to-end scenarios across the
carrier demos of the three view layers belongs to HIL-2506.

All twelve ordinary demos activate `HilosFeature::CONTACTS` and start empty
without contact seeds (not in the code yet — HIL-2488)
(not in the code yet — HIL-2490) (not in the code yet — HIL-2491)
(not in the code yet — HIL-2501) (not in the code yet — HIL-2503).
`demo/hilos-website` activates `HilosFeature::CONTACTS`, mounts `/contacts` (in
prerender and sitemap) and `/hilos/contacts`, populates initial contacts once
on deploy only while no blocks exist (leaving non-empty databases untouched:
intro line `Questions, ideas or work together — write to the author.`, plus the
`Author` and `Project` blocks), removes the old hardcoded author-contacts block
from Home and About (leaving `To write to the author, see Contacts` on About),
and deletes the old static contacts module (not in the code yet — HIL-2505).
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
  once on deploy while no blocks exist.
- **Do not create a dedicated table for the intro line.**
  Store the intro line under its setting key in the `HilosFeature::CONTACTS`
  settings catalog fragment and write it through `SettingsLibraryAgent`.
- **Do not build a section-local change-history screen, project-specific contact types, drag-and-drop ordering, multilingual labels, or a feedback form.**
  Use `Entity::_journaled = true` and the shared Change Log section for audit
  history, keep the framework's closed six-type list, reorder items with inline
  `↑` and `↓` buttons, and keep `/contacts` a directory of contact links.
