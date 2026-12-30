# Page Head

Read this before building or redrawing a section or entity head, declaring its
catalog identity, changing breadcrumbs, page tabs or a live instance name, or
moving an owner from child cards to the shared head.

This is the approved rule for adoption. Markers name the parts that later leaves
still implement; the binding points below describe today's code separately. An
owner that has not been adopted keeps its existing head and child cards. Country
was the first carrier in HIL-1559; that leaf did not adopt the whole
Internationalization section. Country, Daemon Node and the Internationalization
section use the shared head across Vue, React and Angular. HIL-1728 adopts the
Language entity head and its Overview / Names / Locales row in all three kits;
its breadcrumb, shared heading and document title use the live native name. The
language Overview body with its three summary tiles, Main and State sections is
implemented in Vue, React and Angular, and all three Names editors show the
base/correction notes.
Maintenance uses the shared head there, with Circle, Words and, on a cluster,
Nodes served in Vue, React and Angular. Chat and
Binance opt the User Overview into the shared head in Vue; React and Angular
retain their legacy user card until their own redraws. Status is also opted in,
with all five tabs served by Vue Chat and Binance, React Tasks and Ecommerce
Shop, and Angular Polls and OnlineTesting. The context-bound Angular pages mount
through project wrappers. Integrations uses the shared section head in Vue
(`binance-btc-tracker`, `chat`, `pmd` and `roblox-game-server`), React (`tasks`,
`solar-system-model`, `ecommerce-shop` and `file-gallery-manager`) and Angular
(`polls`, `online-testing`, `concert-tickets` and `preferans`) through the
framework catalog's opt-in, with Overview and Service keys both served in the
tab row. Other unadopted owners move in their own redraws after HIL-1606 has
merged. Analytics Person is also opted into the shared head by Chat
and Binance in Vue, Tasks, ecommerce-shop and Solar System Model in React, and
Polls and OnlineTesting in Angular. The pages supply the permitted name and
avatar plus a blank circular loading visual. This is separate from the User Overview adoption
above.
Analytics now has a Browser sessions list as a non-entity child of the shared
Analytics owner, alongside Overview and People. Its browser-session detail page
is a child of the list in the catalog, so the list appears among the session's
ancestors whether the detail page is opened from the list, from Person, or
directly. Chat and Binance expose the list tab in Vue; Tasks, ecommerce-shop and
Solar System Model expose it in React; Polls and OnlineTesting expose it in
Angular, beside Overview and People. Each project's complete provider entry opts
its session page into the shared entity head. Its circular visual uses the frontend route declaration's
`bi-window` icon, and its description comes from the owner lead. The permitted
live `pageLabel` reaches the head, final breadcrumb entry and document title
through `bindPageInstanceName` in Vue and Angular and `usePageInstanceName()` in
React. Angular reads the permitted label from the current page scope; an
undefined label falls back to the catalog, an empty string is valid, and the URL
number is not reconstructed as a name. With only Overview eligible, the tab row
is hidden while the shared head remains; the existing two-line session header
and actions table stay in the body. The framework default and other providers
keep their legacy presentation.

Backups is opted into the shared section head by the Chat and Binance Vue
providers and the Tasks and ecommerce-shop React providers. The Angular SDK's
`HilosBackupPage`, exported by `@hilos/angular/admin/backup`, also renders this
section head. Polls and OnlineTesting do not mount the Backups page or opt its
catalog entry into `pageHead`; the framework catalog default remains unopted.
Backups has only its Overview page, so the shared tab row stays hidden and no
child cards are drawn.

Logs is opted in by the complete Chat and Binance project provider entries for
Vue. Its six pages share Hilos › Logs, the Logs section title, the icon resolved
in core and the catalog lead, and the Overview / By key / By worker / Rotations /
Settings / Viewer row.
The Tasks React provider opts the inherited Logs entry into `pageHead`; all six
React pages use the shared section head with a `Logs pages` tab label. React
Settings passes `headKind` and `tabsLabel` explicitly through
`HilosSettingPresetsPage` to `HilosAdminPage`. The framework default remains
legacy. The Polls and OnlineTesting Angular providers also opt the inherited
Logs entry into `pageHead`; all six Angular pages use the shared section head
with a `Logs pages` tab label. Angular Settings passes `headKind` and
`tabsLabel` through `HilosSettingPresetsPage` to `HilosAdminPage`, using its new
optional inputs with their existing defaults for other consumers.
Change Log uses the shared section head in Vue (Chat and Binance), React
(Tasks and ecommerce-shop) and Angular (Polls and OnlineTesting). Those complete
project provider entries opt in both the section and the table entity, while
the framework catalog stays unopted. Overview, Feed, Tracked tables and Noisy
columns share the section head in all three kits. The separately addressed
`hilos_change_log_table` entity has its own shared head and row.
Settings uses the shared section head across Vue, React and Angular through the
framework catalog's opt-in. Its only page is Overview, so the tab row stays
hidden and no child cards are drawn.
Legal is opted into the shared section head by the providers of Chat (Vue),
Tasks (React) and Polls (Angular). Its Overview / Documents / Acceptances /
Settings pages share the Legal row; the framework catalog default keeps its
existing composition.
Chat (Vue), Tasks (React), and Polls (Angular) opt Document into the shared
entity head. Document is an entity child of Documents; its Overview / Standard
set / Deviations / Revisions pages share one head and link row. Revision is a
framework-catalog entity child of Document Revisions. Chat (Vue), Tasks (React)
and Polls (Angular) opt Revision into the shared entity head: their Overview and
Text pages use the Dashboard → Legal → Documents → Document → Document Revisions
→ Revision chain, one head, and the Overview / Text row. The framework default
does not opt Revision in.

## Core Rule And Ownership

An adopted page renders, in order, **breadcrumb → section head or entity block
→ one row of page tabs → page body**. A section head has an icon, title and lead;
an entity block has an icon or avatar, instance name, badges and description.
The page module supplies the block's content. The shared component presents it
without a registry of concrete pages or their content, and without choosing the
page in place of the navigator. The head belongs to the page's answer, not to
the application shell. Vue's shared head is `HilosPageHead`, mounted by
`HilosAdminPage`; both country tabs use it. React's is a `HilosPageHead` of
its own, mounted by its `HilosAdminPage`, and both React country tabs use it
too. So is Angular's, the `hilos-page-head` component mounted by its
`HilosAdminPage`.

The **owner** is the section or entity whose pages share that head and row.
Each tab is a separate page with its own address. A non-entity child of a tab
stays in that owner's row; an entity opened from a list row starts its own head
and row. Do not give every tab an owner of its own. The catalog declares entities
and enables adoption at the owner, covering all its tabs.

Keep exactly one `h1` on the rendered page: the section title or entity name in
the head. Preserve the heading's connection to a table's accessible name; do
not add a second heading for the entity block. See
[accessibility.md](../frontend/accessibility.md). The shared Vue head preserves
this relationship: its `h1` carries the heading id `HilosAdminPage` provides,
under a section head and an entity block alike. React's and Angular's heads do
the same.

Rule 7 of the approved design puts entity management — edit, copy, delete — in
the body of **Overview**, with properties, summaries and aggregates. Each list
has its own tab, with one list table per page; Overview does not contain those
lists. A section whose page is itself the list, such as Users in the examples,
does not acquire a synthetic extra list page. Apply this content rule in that
owner's redraw; HIL-1598 specifies no country Overview tiles or their contents.

## Public Static Page Presentation

`HilosStaticPage` is also a consumer of the shared `HilosPageHead` in Vue,
React and Angular. It builds a local section presentation from its title, icon,
subtitle and optional `HilosStaticPageNavigation`: the breadcrumb and child
lists are empty, while the local owner and tabs come from those inputs. The
frame provides its heading id through each kit's heading-id context, and the
shared head renders the page's single `h1` with that id. The public components
and their body behavior remain their own; the frame supplies their shared
presentation.

This presentation needs no server catalog adoption or `page_response` identity.
Catalog adoption and the one-reply rule below continue to describe admin
owners. A project can use the frame for its own static pages,
but this does not activate those pages in a project's catalog or routes. The
frame API, its defaults, and the four footer pages' fixed presentation values
are described in [sdk-packaging.md](../frontend/sdk-packaging.md#tier-1-cross-cutting-components).

The built-in Terms and Privacy pages and their history pages use the same
presentation through `hilosPublicLegalNavigation()`. It gives each document
pair a Terms or Privacy tab and a Revision history tab, with addresses resolved
by the app's router. The history views use `HilosStaticPage` too; they do not
adopt the admin catalog, an admin page identity, or breadcrumbs.

## Copyright mark

A page that supplies its own dates declares `SUPPLIES_DATES` and puts
`PageDates` in `PagePayload::dates`. Terms, Privacy and About declare it in the
framework. Pages outside the page catalog can supply dates too. The copyright
object holds `holder`, `notice`, `createdOn`, and `modifiedOn`.

Terms and Privacy take their dates from the first published revision and the
revision shown on the page. About takes them from the project page's
`CREATED_ON` and `MODIFIED_ON` constants. License supplies no dates.
`createdOn` and `modifiedOn` are calendar days in `YYYY-MM-DD` format.
`PageDates::fromMoments()` finds those days in the project time zone.

The project mounts `CopyrightSettingsCatalog::entriesFor('<holder>')` in its
settings catalog. The framework reads the settings as it assembles each
response. The complete answer of a page that declares `SUPPLIES_DATES` always
carries `data.pageCopyright`. It sends the copyright object when it has dates
and a configured holder. Otherwise it sends `null` to clear an earlier mark
in the same scope, as when Terms loses the text of its revision. A page that
does not declare `SUPPLIES_DATES` omits the key. Complete answers reach a scope
only from the same page, and navigation opens a new scope. Dates from a page
that does not declare `SUPPLIES_DATES` refuse the subscription. A data-only
publication omits the key and leaves the mark as it is.

## Catalog And Breadcrumb

Follow the catalog's parent tree from the root of the branch through the owner
of the row. The current tab is not appended. A list contributes a link when it
is a separate tab on the path to an entity; when the section itself is the list,
the section link already serves that purpose. Keep repeated captions when two
different catalog entries on that path have the same caption.

Distinguish three values: the page's **title**, its catalog **Breadcrumb
caption**, and the **instance name** supplied by the page's data. The Breadcrumb
caption is separate from title and lead. It labels breadcrumb links and child
tabs; an empty caption omits that breadcrumb link. The owner's first tab is
Overview. These terms describe distinct concepts; their implementation names
are listed under Implementation Status And Binding Points.

For translation of catalog text and its relationship to the live instance name,
see [Interface Translations](language-and-region.md#interface-translations).

Do not draw a chain of one link. The last link is text, never a link to itself.
The application resolves addresses from page keys and route params. An
intermediate link without an address remains text: do not substitute another
address or discard the link. The shared Vue head draws the breadcrumb this way,
and so do React's and Angular's.

### Page Refusal Breadcrumbs

A page subscription refused with HTTP 404 uses the shared
`PageSubscriptionErrorSignalData::forStatus()` factory. When the refusal is
eligible for a trail, the factory reads `PageCatalogResolver::refusalBreadcrumb()`
from the in-memory page catalog; the refusal path does not query the database.
The trail follows catalog ancestors from the root and stops before the first
entity boundary. Addressable ancestors are links; an intermediate ancestor
without an address remains text under the rule above. The refused page is the
last item and is text, never a link to itself. Do not add an instance name.

An administrator `not_served` refusal does not open a catalog branch or carry a
trail. If the remaining entries resolve to no link, omit the whole breadcrumb.

`PAGE-404-FACTORY` checks how production PHP constructs and sends page refusals
at every HTTP status. The [automated checks](../code-style/automated-checks.md)
list the accepted sender forms.

### Manual Breadcrumbs

A page that draws its own breadcrumb markup still needs its own registered page
key in the catalog, including when a child component draws the trail or when
every crumb links to another page. Those destinations do not replace the
identity of the page whose view a 404 replaces.

Checked automatically: `PAGE-404-BREADCRUMB-CATALOG`.

## Tabs

Build the row in catalog order: the owner first as Overview, then its child
pages except entities. A non-entity child of a tab follows its parent in the
same row. The open page itself is current, including such a child; do not mark
its parent instead. Entity pages opened from lists are new owners, never tabs
in the containing owner's row.

Use the same eligibility decision as dashboard cards: omit pages that are
absent, disabled, not connected by the project, not built in the active view
layer, or inapplicable to this instance. For example, a letter-frame page is
applicable to Email, not SMS. The backend checks whether the project serves
each page and calls `AbstractPage::isTabApplicable()` with the owner's route
params; an absent or inapplicable page removes its branch. Filtering to pages
built in the active view layer remains part of each frontend adoption: Vue
drops every tab `HilosRouter.resolvePath` gives no address for, through
`hilosTabLinks`; React and Angular drop the same tabs through the same
function.

Draw at most one row. With only one eligible tab, hide the row but keep the
head. Do not put counts, badges, alarm dots or disabled tabs in it; counts and
alerts belong on Overview. A switch inside a page without its own address is
not this navigation row. Vue's shared row counts its tabs after that client-side
filter: fewer than two left hide the row and keep the head. React's and
Angular's rows do the same.

## One Reply And Live Name

For a catalog-adopted admin page, the server sends the owner, breadcrumb
skeleton and tab row in the **same `page_response`** as the page data. No second
catalog request, action on mount, or companion signal supplies the first
screen. This extends the existing
[one-reply rule](../signals/subscriptions.md#one-subscription-answers-everything-the-page-renders);
the owner-based identity in that reply is assembled by the backend catalog
resolver. For a full successful reply, the backend obtains one translation
reader from the recipient's connection when I18N and its required rows are
available, then uses that reader for the existing catalog identity,
breadcrumb, owner, tabs and child cards, and for catalog cards the page has
already selected. The reader changes text only; it does not add catalog
entries or change which links are eligible.

Each tab's page may supply the instance name from its own permitted data to the
breadcrumb entry with the **entity's page key**, never by position from the end.
The public API is
`bindPageInstanceName(scopes: ScopeManager, page: string, name: ReadonlySignal<string | undefined>): Unsubscribe`.
It stores read-only signal registrations in a `WeakMap` keyed by `ScopeManager`,
not name snapshots. Its reader reacts to registration and source changes, and
returns `undefined` when there is no current page scope; otherwise the current
source is projected onto matching existing breadcrumb entries and the optional
`pageHeadOwner` identity. It does not add a missing crumb, change the subscribing
page's own label or lead, or change its child cards. For a given scope manager
and owner key, the latest producer wins; its idempotent disposer removes only its
own registration, and an older producer is not restored. The caller-supplied
source must read the current page's permitted data, not another session's
identity. `undefined` keeps the catalog caption; every string, including `''`,
is a valid live name.

The client reads the existing wire `pageHeadOwner` as the optional
`{ page, label, lead }` identity. An absent or malformed owner is omitted,
preserving the legacy identity shape.
`HilosRouter` adds the model's `icon` from the merged frontend route declarations
using the owner's `page` key, not the current tab's; the SDK renders that model.
An undeclared icon remains `null`, and a raw snapshot's `icon` is ignored. Follow
the [frontend icon selection rule](../frontend/styling-rules.md#where-bootstrap-lives--the-sdk-ships-it)
for page heads, child cards, dashboard cards and profile channel rows.

`bootHilos` reads page identity inside its reactive title closure.
`resolvePageTitle` accepts `ownerLabel` as its optional sixth argument and uses
project page titles, framework footer labels, the live owner label, then the
subscribing page's catalog label. `appName` composition is unchanged, including
a bare label when it is empty; loading, error and route-miss behavior is
unchanged. No new `BootHilosConfig` field or `bindPageScope` option was added.
The shared Vue head draws the same name: its `h1` shows the owner label that
`pageIdentity()` has already renamed. A rename
updates the existing name consumers without reload; direct entry and F5 use the
same page data. Do not introduce a local name catalog, a static `document.title`,
or replace the name with a code.
The carrier's interview owns missing-name data and fallback policy, except for
the country display fallback specified below.

The binding API is exported from `@hilos/core/base`, with one implementation
and registration state. Its internal `pageInstanceName` reader is not a barrel
export. Both Vue country pages bind
under `HilosPages.I18N_COUNTRY` during setup, before rendering
`HilosAdminPage`. Their computed source reads the existing country card only
while the current page is Country or Country Names; no card yields `undefined`,
and unmount disposes that page's binding. This name binding and the Vue title
path are implemented; no extra mount action or name-catalog request is made.

React places the same binding through the hook
`usePageInstanceName(scopes, page, name)`, exported from `@hilos/react/base`.
The hook registers `bindPageInstanceName` in a layout effect and
returns its disposer as the effect's cleanup, so unmount, or a new `scopes`,
`page` or `name`, releases the registration. It never registers in render: an
interrupted or replayed render, as under StrictMode, would leave a producer
with no committed view to dispose it, and a server render would register for
a view nobody mounts. After registering, the hook re-renders its own subtree
before paint, so the head below it shows the name in its first paint instead
of waiting for its own subscription. The source must be one stable signal for
the view's lifetime; a source made anew in render rebinds on every pass and
never settles. Both React country pages bind under `HilosPages.I18N_COUNTRY`
from the keyed component that holds the card, with the same source as Vue's,
and draw `HilosAdminPage` inside it. The React browser title takes the old
path, with no new writer: `bootHilos` computes `router.currentTitle` from the
identity, and `HilosLayout` mirrors it into `document.title`.

Angular calls `bindPageInstanceName` directly, from an `effect` of the page
component that holds the card, and returns the disposer from the effect's
`onCleanup`: the end of the page, or a new binding for another context or
country, releases the registration. Both Angular country pages bind under
`HilosPages.I18N_COUNTRY`, with the same rule as Vue's and React's: the source
is a core `computedSignal` that reads the current page scope and the core card,
not the Angular mirror of the card, and yields `undefined` while the page is
neither Country nor Country Names or the card is absent. The Angular browser
title takes the old path too, with no new writer: `bootHilos` computes
`router.currentTitle`, and Angular's `HilosLayout` mirrors it into
`document.title`.

An admin-view-mode viewer gets the same row as an administrator. The name is
the one already permitted in that viewer's entity block; neither breadcrumb
nor browser title may recover a hidden real person's name. Actions remain
governed by the page's [view-mode rules](admin-view-mode.md). Vue's shared head
uses that permitted block: the name is the owner label the page binds from its
own data, the rest is the page's slot content, and `HilosAdminPage` provides the
admin view mode under the shared head as under the legacy one. React's head
takes the same block from its page's props, and its `HilosAdminPage` provides
the view mode and the heading id around either head too. Angular's head takes
it from the templates its page projects, and its `HilosAdminPage` provides the
view mode (`HILOS_ADMIN_VIEW_MODE`) and the heading id (`HILOS_PAGE_HEADING_ID`)
around either head as `providers`, not `viewProviders`: the table and the
controls that read them are content the page projects, which a view provider
does not reach.

React and Angular provide the same head, name binding and reactive browser
title.

## States And Accessibility

On a tab click, navigate and subscribe to its page normally. While the reply
is pending, the previous screen is inert and its previous tab remains current.
If the reply is delayed, replace it with the page skeleton, without breadcrumb
or tab row. On cold entry, show a head skeleton without a row. The reply brings
the complete head and marks the new tab; the breadcrumb skeleton and instance
name must not appear in separate flashes. The Vue head is drawn inside the page
view, so the existing
[page-loading behavior](../frontend/core-and-connection.md) covers it: the
departing page, its current tab included, stays an inert copy, and the delayed
page skeleton has no breadcrumb or row. React's and Angular's heads are drawn
inside the same page view, `HilosView`, and get the same behavior. A mounted
head whose answer has not arrived draws only an `aria-hidden` skeleton — by
default, a round picture for a section or a square picture for an entity, and
the two existing bars. The Vue head has an optional `skeleton-visual` slot, the
React head an optional `skeletonVisual` prop, and the Angular head an optional
`skeletonVisual` input of type `TemplateRef<unknown> | undefined`; each replaces
only the picture. Angular's `HilosAdminPage` passes an optional
`#headSkeletonVisual` template through that input. All three Analytics Person
pages, and the Vue and React Analytics Browser session pages, supply a blank
circular visual without identity data. There is no breadcrumb, row, name, real
block slot content or button.

Use link navigation semantics, not an in-page tab widget. The last column names
how the shared Vue, React and Angular presentations meet each rule:

| Surface | Required markup and behavior | Implementation |
|---|---|---|
| Breadcrumb | `nav` with a translatable accessible name, `ol`, and `aria-current="page"` only on the last, non-link entry; decorative separators are not read aloud | Vue, React and Angular: `HilosBreadcrumb` (in Vue/React `HilosPageHead`, in Angular `hilos-page-head`), named by `breadcrumbLabel` (`label`); the last entry is text with `aria-current="page"`. The `li` has no `breadcrumb-item` class, whose `::before` separator a screen reader may speak: Bootstrap utilities draw the same look, each separator is an `aria-hidden` slash span (`/`), and no CSS rule or exception is involved |
| Tab row | `nav` with a translatable accessible name for the owner, `ul` / `li` / `a`, and `aria-current="page"` only on the current tab; no `role="tablist"` or arrow-key tab-widget model | Vue: `HilosPageHead`'s `nav` named by `tabsLabel`, `ul` / `li` / `HilosLink`; `active` and `aria-current="page"` are set by page key, never by the link's own path match. React: the same `nav` named by `tabsLabel`, `ul` / `li` / `HilosLink`; `active` and an explicit `aria-current` are set by page key, and the explicit value keeps the link's own path match from marking another tab. Angular: the same `nav` named by `tabsLabel`, `ul` / `li` / `a[hilosLink]`; `active` and the `hilosLinkCurrent` input (`'page'` or `null`) are set by page key. The input exists because `HilosLink`'s dynamic host binding of `aria-current` wins over an `[attr.aria-current]` in the template; `'page'` and `null` win over the link's own path match, and the default `undefined` leaves the match in force |
| At 375 px | Breadcrumb wraps onto lines without truncation or horizontal scrolling; the row scrolls sideways without wrapping, centers the current tab within its scroll limits, and clips neighboring tabs at the edges; no fading or More menu | Vue: Bootstrap's wrapping breadcrumb with `text-break`; the row's `ul` is `flex-nowrap overflow-x-auto` over non-shrinking `text-nowrap` tabs, centered after mount, on a new current page or row, and on a resize of the row. React: the same classes and the same wrapping breadcrumb; the centering runs in a layout effect after mount and when the current page or the row's page keys change, and a `ResizeObserver` on the row covers a resize. Angular: the same classes and the same wrapping breadcrumb, with `text-break` on its `ol`; an effect on the current page and the row's page keys schedules the centering after the next render, a `ResizeObserver` on the row covers a resize, and only the row's `scrollLeft` changes |

The admin dashboard keeps its section cards, without breadcrumb or tab row.
A guest on an admin address gets no admin head or identity data. Error surfaces
have no page head, breadcrumb or row. The shared Vue head preserves these
boundaries: catalog-adopted admin owners draw it through `HilosAdminPage`, for
an answer that names `pageHeadOwner`; `HilosDashboardPage` directly uses
`HilosPageHead` with a local presentation from its answered label, lead and
fixed `bi-gear` icon, without breadcrumb or tab row, keeping its section
cards; and the routed outlet's error page or auth surface replaces the whole
page view — or, for a page that opts in to [Deleted While Open](#deleted-while-open),
the shell's own error page replaces its head and body. React's and Angular's
heads keep the same three.

## Deleted While Open

Country Overview and Names name their row through
`AbstractPage::resolvePageResource`, returning `PageResource::db` of the
countries collection and the row's primary id. That id is the primary key.
The country code and the display name are not the reference. The subscription
keeps the link in `SubscriptionRegistry`. The hook's default names no row, so
a page that does not override it is outside this path.

The person card names its row the same way:
`AbstractHilosUserPage::resolvePageResource` returns `PageResource::db` of the
users collection and the person's id, and both of its tabs, Overview and
Sessions, inherit it. The card does not pass `preserveModalDraftsOnDelete`, so
the outlet replaces the page whole (HIL-1957).

Whoever was already on the page stays there, and the initiator of the action
makes the transition. That is the owner's decision. The initiator of a
successful deletion is the connection whose accept key equals the change's
`origin` and whose `originRequestId` is non-empty. That connection is not sent
a 404. Its action acknowledgement stays, the resource link is dropped, and the
successful deletion takes it to the country list. Every other open window,
including another window of the same person, stays on the previous address and
becomes the ordinary 404 (`not_found`). Only that live transition carries
`transitionMessage`, the server phrase "It was deleted just now.", and the
phrase does not include the name. A fresh subscribe and F5 carry the ordinary
404 and omit the field. The catalog wording is HIL-1516's. The flush match is
in [browser-source-fanout.md](browser-source-fanout.md#a-deleted-row-before-grouping),
the release in
[page-access-control.md](page-access-control.md#a-refusal-releases-what-the-page-holds),
and the field on the wire in
[wire-protocol.md](../frontend/wire-protocol.md#page-subscriptions-01).

On all three frontends, that live 404 replaces the page and removes its head,
breadcrumb and row, while an already-open modal keeps its draft above the
error. The boundary is opt-in: a page passes `preserveModalDraftsOnDelete` to
`HilosAdminPage` (default off) and hands the shell its dialogs apart from its
body (Vue `#modals`, React `modals`, Angular `#pageModals` beside `#pageBody`).
The current error then replaces the head, breadcrumb, row, cards and body with
one `ErrorPage`. Its 404 breadcrumb comes from the refused page's catalog trail,
per [Page Refusal Breadcrumbs](#page-refusal-breadcrumbs), rather than the
previous head. Only the dialogs stay on the same mount; the routed outlet keeps
the same page instance instead of drawing its own error. Both country tabs opt
in with their edit window, the country window and the name window. Their delete
dialogs stay in the body and go with it. Without the opt-in the outlet replaces
the whole page, as before.

The server's one line is the existing `error.transitionMessage`, drawn by
`ErrorPage` as plain text under the description whenever the current error
carries it, and only then. Show it only on the live transition; a reload shows
the ordinary 404 without it. Only a 404 `not_found` is held. A loss of access
(a 401, 403 or 503) is another refusal, so the page and its dialogs are
destroyed as usual, as they are on a full answer, a navigation or a params
change. The outlet-to-shell hand-off is in
[multiframework-core.md](../frontend/multiframework-core.md#page-code-and-first-answer-state).

## Adoption Workflow

For redraws consuming the finished head, apply this sequence to one owner and
all its tabs. It does not adopt ancestors, neighbors or nested entities. Until
its own redraw, each other owner keeps the legacy head and child cards.
Country's initial implementation in HIL-1602, HIL-1604 and HIL-1605 builds the
prerequisite for those redraws; it does not wait for the downstream HIL-1606
gate or enable Internationalization as a whole.

1. Put the redraw behind **HIL-1606** with `blocked-after`, and wait for its
   merge: it is the shared component and navigation verification gate across
   Vue, React and Angular.
2. Identify the owner and its tabs from the catalog tree. Declare entity
   boundaries, Breadcrumb captions and adoption in the backend catalog:
   `entity: true`, `breadcrumb: '<caption>'`, and `pageHead: true` on the owner.
   `PageCatalogProviderInterface::pages()` accepts these optional fields, named
   by `PageCatalogConstants::CATALOG_ENTRY_ENTITY`,
   `CATALOG_ENTRY_BREADCRUMB`, and `CATALOG_ENTRY_PAGE_HEAD`.
   User is the current project-scoped adoption: the shared `hilos_user` entry
   has parent `hilos_users`, `entity: true`, and breadcrumb `User`, but no
   `pageHead: true`. Chat and Binance add `pageHead: true` in their complete
   provider entries for their Vue applications. React and Angular keep the
   legacy user card until their own redraws; this does not adopt neighboring
   owners. The `Users` section is a separate owner whose page is the list
   itself. Chat and Binance copy the complete `hilos_users` entry, add
   `breadcrumb: 'Users'` and `pageHead: true`, and mount the shared Vue
   `HilosUsersPage`. Its existing `page_response` identity supplies the
   catalog lead and Hilos › Users breadcrumb; core resolves the section head's
   `bi-people` icon from the frontend route declaration.
   The section has no served non-entity descendants, so its Overview-only tab
   row stays hidden; the framework default and React and Angular providers keep
   the legacy head.
   Appearance is opted in only by the Chat and Binance providers, with
   breadcrumb Appearance and pageHead true, for the Vue section head, whose
   sole Overview tab stays hidden, while the shared catalog entry and the
   React and Angular providers keep the legacy head until parity.
   Backups is opted in by the Chat and Binance Vue providers and the Tasks and
   ecommerce-shop React providers; each complete provider entry copies the
   framework entry and adds `pageHead: true`. The Angular SDK exports
   `HilosBackupPage` from `@hilos/angular/admin/backup` with the section head.
   Polls and OnlineTesting do not mount the Backups page or opt its catalog
   entry into `pageHead`; the framework default remains unopted. Backups has
   only Overview, so its tab row remains hidden and it has no child cards.
   The declared user page order is Overview, Roles, Access, Sessions. Overview
   has a served backend page and an SDK view. Sessions has the framework page
   and a Vue view, Chat and Binance serve it, and React and Angular keep it
   unbuilt (HIL-1662). Roles and Access have catalog and route metadata, but no served
   backend pages or views; both remain unbuilt in Vue, React and Angular and
   have no links. The shared tab row shows Overview and Sessions where Sessions
   is served and built, and is hidden where Overview is the only built page.
   `HilosUserPageShell` accepts the current page key for a later served tab to
   use the same shell; this describes the existing extension point, not a
   production tab switch.
3. Mount the shared head on every tab of this owner and supply its page-owned
   entity block content. In Vue, name the head's kind and labels on
   `HilosAdminPage` and fill its `head-*` slots; the name is not a slot. The
   first Vue carrier is the country, the same on both tabs (classes omitted):

   ```vue
   <HilosAdminPage
     :page="HilosPages.I18N_COUNTRY"
     head-kind="entity"
     tabs-label="Country pages"
   >
     <template v-if="card" #head-visual>
       <span aria-hidden="true" data-id="country-head-tile">{{ card.code }}</span>
     </template>
     <template v-if="card" #head-meta>
       <span data-id="country-head-code">{{ card.code }}</span>
     </template>
     <template v-if="card?.summary.isOwn" #head-badges>
       <span class="badge" data-id="country-head-own">…</span>
     </template>
     <template v-if="card" #head-description>
       <p data-id="country-head-description">Currency … · Default locale …</p>
     </template>
     <!-- the tab's body: Main and State on Overview, the names table on Names -->
   </HilosAdminPage>
   ```

   In React, `HilosAdminPage` takes the same inputs as props: `headKind`,
   `tabsLabel`, and the block's content as `headVisual`, `headMeta`,
   `headBadges` and `headDescription`. Each is a `ReactNode`: `undefined` keeps
   the head's default for it, `null` turns it off. The React country is the
   same on both tabs (classes omitted):

   ```tsx
   <HilosAdminPage
     page={HilosPages.I18N_COUNTRY}
     headKind="entity"
     tabsLabel="Country pages"
     headVisual={
       card ? (
         <span aria-hidden="true" data-id="country-head-tile">
           {card.code}
         </span>
       ) : undefined
     }
     headMeta={
       card ? <span data-id="country-head-code">{card.code}</span> : undefined
     }
     headBadges={
       card?.summary.isOwn ? (
         <span className="badge" data-id="country-head-own">…</span>
       ) : undefined
     }
     headDescription={
       card ? (
         <p data-id="country-head-description">
           Currency … · Default locale …
         </p>
       ) : undefined
     }
   >
     {/* the tab's body: Main and State on Overview, the names table on Names */}
   </HilosAdminPage>
   ```

   In Angular, `HilosAdminPage` takes `headKind` and `tabsLabel` as inputs, and
   the block's content as projected templates named `#headVisual`,
   `#headMeta`, `#headBadges` and `#headDescription`. It reads each with
   `contentChild` and hands it to `hilos-page-head` as `visual`, `meta`,
   `badges` and `description`, each a `TemplateRef<unknown> | undefined`. A
   template the page does not declare keeps the head's default for that part,
   and a template given in its place replaces the default. The Angular country
   is the same on both tabs (classes omitted). Its head templates stand beside
   the `#pageBody` and `#pageModals` of [Deleted While Open](#deleted-while-open),
   not inside them: the shell reads them from the page's content, and under the
   live 404 it draws neither head nor body.

   ```html
   <hilos-admin-page
     [page]="page"
     headKind="entity"
     tabsLabel="Country pages"
     [preserveModalDraftsOnDelete]="true"
   >
     @if (card(); as current) {
       <ng-template #headVisual>
         <span aria-hidden="true" data-id="country-head-tile">{{ current.code }}</span>
       </ng-template>
       <ng-template #headMeta>
         <span data-id="country-head-code">{{ current.code }}</span>
       </ng-template>
       @if (current.summary.isOwn) {
         <ng-template #headBadges>
           <span class="badge" data-id="country-head-own">…</span>
         </ng-template>
       }
       <ng-template #headDescription>
         <p data-id="country-head-description">Currency … · Default locale …</p>
       </ng-template>
     }
     <ng-template #pageBody>
       <!-- the tab's body: Main and State on Overview, the names table on Names -->
     </ng-template>
     <ng-template #pageModals>
       <!-- the tab's edit window: the country window or the name window -->
     </ng-template>
   </hilos-admin-page>
   ```
4. Bind each tab's live instance name to the owner's entry and browser title
   through `bindPageInstanceName(scopes, ownerPageKey, name)`. The Vue country
   pages use this binding from setup and dispose it on unmount; the shared Vue
   head draws that name as its `h1`. React calls
   `usePageInstanceName(scopes, ownerPageKey, name)` instead, from the
   component that also draws `HilosAdminPage`: the hook registers in a layout
   effect, not in render, so an interrupted or replayed render leaves no
   producer behind, and it releases the registration when the view unmounts.
   Angular calls `bindPageInstanceName` from an `effect` of the page component
   that also draws `HilosAdminPage`, with a core `computedSignal` as the source,
   and releases it in the effect's `onCleanup`.
5. Remove this owner's manual head, manual row and child-navigation cards as
   the shared head takes over. Preserve dashboard section cards and unchanged
   owners. The first Vue replacement is the country: its manual header and row
   are removed, and `HilosAdminPage` draws no child cards under the shared head.
   The React and Angular countries' manual headers are removed the same way.
6. Use the same shared head and name path in React: the `head*` props of step 3
   and the hook of step 4.
7. Use the same shared head and name path in Angular: the `#head*` templates of
   step 3 and the `bindPageInstanceName` effect of step 4.
8. Move this owner's navigation checks from child cards to tabs, using the
   shared coverage established by HIL-1606. That coverage is the shared check
   `expectCountryPageHead` in `framework/frontend/e2e/i18n.ts` and its three
   carriers. The check reads a country's head on either tab: one `h1`, the
   last crumb and the browser tab carry the shown name, the named Breadcrumb
   ends in a crumb that is text, the Overview · Names row keeps its code-based
   addresses with only the tab on screen current, and no child cards stand
   under the head. The carriers are the country specs of `binance-btc-tracker`
   (Vue), `file-gallery-manager` (React) and `preferans` (Angular): in
   `i18n-country.spec.ts`, `country.life` reads both tabs opened directly,
   switched in place and reloaded, and `country.live-deletion` reads the live
   404 through `expectDeletedCountryCard` and
   `expectDeletedCountryCardReloaded`; in `i18n-country-names.spec.ts`,
   `country-names.life` reads the live name in two windows and the head's title
   when names are deleted. The country's own block stays in each
   spec, with the fixture it describes.

After adoption, check both Overview and a child tab: same breadcrumb through
the owner, correct current tab, one head and row, no leftover child cards, and
the same live name in all three places. Check a rename in either window,
direct URL and F5; a neighbor not adopted must remain unchanged. Also cover
one-tab and filtered-tab cases, an addressless breadcrumb entry, loading, the
viewer, and deletion from another window with a modal draft open.
These are acceptance requirements for the redraw; this documentation change
adds no product tests or selectors.

## Examples

These are navigation scenarios, not declarations of page keys, routes or
activation. The backend owner, breadcrumb and tab calculations are implemented;
Country, Daemon Node, Maintenance, and Internationalization are the current owners opted in.
Their server replies carry the catalog head skeleton; `<name>` in the country
examples is data from the page, not a literal caption. The section has Overview,
Languages, and Countries tabs in all three SDKs. The core binding, title path and
shared heads for these owners are implemented in Vue, React and Angular. The
Language entity now uses its own shared head in all three kits: its breadcrumb
continues through Languages to the live native name, and its heading and
document title resolve to that name. Overview, Names and Locales share the
entity row. Vue, React and Angular have the updated language Overview body and
base/correction notes in their Names editors. Status is also opted in:
Vue Chat and Binance and React Tasks and Ecommerce Shop serve its pages;
Angular Polls and OnlineTesting serve all five pages through context-bound
wrappers. Maintenance's Circle, Words and Nodes views are
built in Vue, React and Angular. The User Overview has a shared
head only in the Vue Chat and Binance applications; React and Angular retain the
legacy user card. Roles and Access are declared user page metadata, but their
pages remain unbuilt in all three SDKs; Sessions is built in Vue and served by
Chat and Binance. Bold marks the current tab.
The Role example and the future user tabs describe catalog shapes, not served
pages or project adoption.

| Open page | Owner | Breadcrumb | Row |
|---|---|---|---|
| Internationalization Overview | Internationalization section | Hilos › Internationalization | **Overview** / Languages / Countries |
| Internationalization Languages | Same section | Hilos › Internationalization | Overview / **Languages** / Countries |
| Internationalization Countries | Same section | Hilos › Internationalization | Overview / Languages / **Countries** |
| Language Overview | Language instance | Hilos › Internationalization › Languages › `<nativeName>` | **Overview** / Names / Locales |
| Language Names | Same language instance | Hilos › Internationalization › Languages › `<nativeName>` | Overview / **Names** / Locales |
| Language Locales | Same language instance | Hilos › Internationalization › Languages › `<nativeName>` | Overview / Names / **Locales** |
| Country Overview | Country instance | Hilos › Internationalization › Countries › `<name>` | **Overview** / Names |
| Country Names | Same country instance | Hilos › Internationalization › Countries › `<name>` | Overview / **Names** |
| Maintenance Overview | Maintenance section | Hilos › Maintenance | **Overview** / Circle / Words / Nodes on a cluster |
| Maintenance Circle | Same Maintenance section | Hilos › Maintenance | Overview / **Circle** / Words / Nodes on a cluster |
| Maintenance Words | Same Maintenance section | Hilos › Maintenance | Overview / Circle / **Words** / Nodes on a cluster |
| Maintenance Nodes, on a cluster | Same Maintenance section | Hilos › Maintenance | Overview / Circle / Words / **Nodes** |
| Backups Overview (Vue: Chat and Binance; React: Tasks and ecommerce-shop) | Backups section | Hilos › Backups | No row: Overview is the only page |
| Status Overview | Status section | Hilos › Status | **Overview** / Scheduled maintenance / Components / Subscribers / History in Vue, React and Angular |
| Status Scheduled maintenance | Same Status section | Hilos › Status | Overview / **Scheduled maintenance** / Components / Subscribers / History in Vue, React and Angular |
| Status Components | Same Status section | Hilos › Status | Overview / Scheduled maintenance / **Components** / Subscribers / History in Vue, React and Angular |
| Status Subscribers | Same Status section | Hilos › Status | Overview / Scheduled maintenance / Components / **Subscribers** / History in Vue, React and Angular |
| Status History | Same Status section | Hilos › Status | Overview / Scheduled maintenance / Components / Subscribers / **History** in Vue, React and Angular |
| Role Overview, from a separate Roles list tab | Role instance | Hilos › Roles › Roles › `<name>` | **Overview** / Rights / Grants / History |
| Users, where the section itself is the list | Users section | Hilos › Users | No row: only the owner page |
| Person Overview in Vue Chat and Binance | Person instance | Hilos › Users › `<name>` | **Overview** / Sessions |
| Analytics Person in Vue Chat/Binance, React Tasks/ecommerce-shop, and Angular Polls/OnlineTesting | Analytics Person instance | Hilos › Analytics › People › `<permitted pageLabel>` | No row: Overview is the only built Person page |
| Analytics Browser session in Vue Chat/Binance and React Tasks/ecommerce-shop | Browser session instance | Hilos › Analytics › Browser sessions › `<permitted pageLabel>` | No row: Overview is the only eligible page |
| Machine, a non-entity child of Gaps | Internationalization section | Hilos › Internationalization | Overview / Languages / Countries / Entities / Pages / Groups / Actions / Messages / Gaps / **Machine** / Other findings |

The two country tabs share the chain ending at the country, not at Names. The
three language tabs share a chain ending at the language; its live native name
replaces the catalog's short `Language` caption, while Names and Locales appear
as child tabs in the shared row.
The Maintenance pages share their section owner and row; Vue, React and Angular
serve Circle and Words, and Nodes on a cluster. Vue, React and Angular serve the
Status row.
The User Overview resolves to the person instance. Its declared child order
remains Roles, Access, Sessions. Roles and Access have no backend page or SDK
view, so neither adds a link; Sessions adds one where the project serves it, as
Chat and Binance do, and elsewhere the single-tab row stays hidden. Roles repeats
because the section and its separate list are different entries. Users does not
repeat because its section is its list. Machine follows Gaps in the same row and
is itself current; it does not create another row. The other rows illustrate the
calculation without opting those owners in; the Users list adoption is recorded
in the implementation map below.
Analytics Person is a separate entity page from the User Overview above. Chat
and Binance in Vue, Tasks, ecommerce-shop and Solar System Model in React, and
Polls and OnlineTesting in Angular copy its complete framework catalog entry
and add `pageHead: true`; the framework entry remains unopted. The permitted
`pageLabel` supplies the last crumb as `Name (#N)` or `Deleted user #<id>`.
Person has only Overview, so its row stays hidden. All three kits draw the
custom avatar and description block and supply a blank circular visual while
the answer is pending.

## Implementation Status And Binding Points

The paths here locate implementation work; an author can follow the adoption
sequence without studying these files. They do not specify a future API.

| Area | Current binding point | Current state and remaining behavior |
|---|---|---|
| Backend catalog | `PageCatalogProviderInterface::pages()`, `PageCatalogConstants`, `HilosPageCatalog::CATALOG`, `TopologyValidator::validatePageCatalogEntry()` and `validatePageCatalogHead()` | Optional `breadcrumb`, `entity` and `pageHead` fields; validation checks their types, owner placement and non-empty captions for tabs of an adopted owner. Country instance, Daemon Node instance, the Maintenance section, the Internationalization section, the Language entity and Status are opted in. `hilos_i18n` has `pageHead=true` and breadcrumb `Internationalization`; `hilos_i18n_language` has `entity=true`, `pageHead=true` and breadcrumb `Language`, and its child captions are Names and Locales. Country's entity/head metadata is unchanged. `hilos_maintenance_circle` is a child of the Maintenance owner. The shared `hilos_user` entry has parent `hilos_users`, `entity=true` and breadcrumb `User`, with no `pageHead=true`; only the Chat and Binance provider entries opt that owner in. Appearance is opted in only by the Chat and Binance providers, with breadcrumb Appearance and pageHead true, for the Vue section head, whose sole Overview tab stays hidden, while the shared catalog entry and the React and Angular providers keep the legacy head until parity. |
| Communications Letter frame | `AbstractHilosCommunicationsChannelFramePage`, `MailLetterFrameData::wireFields()`, `CommunicationsChannelSummaryAudience`; `HilosCommunicationsChannelFramePage` in Vue, React and Angular | All six demos register and lazily mount the contextual Frame page. Email has Overview / Configuration / Deliveries / Letter frame; the server omits Frame for other channels and refuses a direct non-email subscription with 404. The existing channel head keeps its permitted live name and one h1. The same initial answer carries summary, frame and owner identity; live settings facts refresh both data objects through the guarded publisher. Preview HTML stays in a sandboxed iframe; the modal uses the shared frame editor and the existing Overview set/reset actions. |
| Status catalog | `HilosPageCatalog::CATALOG`, `HilosPageConstants::HILOS_STATUS`, `HILOS_STATUS_WORKS`, `HILOS_STATUS_COMPONENTS`, `HILOS_STATUS_SUBSCRIBERS` and `HILOS_STATUS_HISTORY` | Status is a section under Dashboard, in the Platform card, with `pageHead=true`, breadcrumb `Status` and its current lead. The frontend route declaration keeps the `bi-activity` icon. Scheduled maintenance, Components, Subscribers and History are its children, each with a breadcrumb equal to its label. The server row is Overview / Scheduled maintenance / Components / Subscribers / History. |
| Settings catalog | `framework/backend/Database/Pages/HilosPageCatalog.php`, `HilosPageCatalog::CATALOG[HILOS_SETTINGS]` | The framework entry has `CATALOG_ENTRY_BREADCRUMB='Settings'` and `CATALOG_ENTRY_PAGE_HEAD=true`, preserving label `Settings`, parent `HILOS_DASHBOARD` and lead `Application setting catalog: catalog defaults, overrides, and references.` The frontend route declaration keeps the `bi-sliders` icon. Adoption uses the shared catalog without a new project provider override. Settings is a section with no children; the server row contains only Overview. |
| Settings SDK head | `framework/frontend/vue/src/admin/settings/HilosSettingsPage.vue`, `framework/frontend/react/src/admin/settings/HilosSettingsPage.tsx`, `framework/frontend/angular/src/admin/settings/HilosSettingsPage.ts` | Vue passes `head-kind="section"`; React and Angular pass `headKind="section"`. Before the answer they draw the shared section skeleton. The SDK combines the existing `page_response` identity (`pageHeadOwner`, `pageBreadcrumb`, `pageTabs`, `pageChildren`) with the core-resolved icon to draw one `h1` named Settings, the `bi-sliders` icon in a circle, the catalog lead and Hilos › Settings with a final text-only current crumb. The table and cards use that heading's id for their accessible name. The sole Overview tab stays hidden and no child cards are drawn. This adoption changes no DB/RT shapes, DTOs, schemas, signals, routes or topology. |
| Settings head coverage | `framework/frontend/e2e/settings.ts::expectSettingsPageHead`, exported by `framework/frontend/e2e/index.ts`; `settings.spec.ts` in `demo/pmd` (Vue), `demo/ecommerce-shop` (React) and `demo/online-testing` (Angular); `lazy-pages.spec.ts` in all six demos | The shared helper checks the single heading, icon, lead, breadcrumb, absent tabs and child cards, and accessible table name. The three Settings carriers check direct entry and F5; all six lazy carriers check the head after Back and absence of both legacy and shared headings when the admin page is absent. The generic `lazyBundles.ts` heading union and absence checks were already present. |
| Backend owner and row calculation | `PageCatalogResolver::identity()`, `rowOwner()`, `rowOwnerOf()`, `breadcrumb()`, `head()`, `children()` and private `pageTabs()` | Resolves the nearest entity or top-level admin section, uses legacy page-label breadcrumbs for unadopted owners, and builds the adopted breadcrumb and depth-first row. The row filters pages the project serves and pages applicable to the owner's route params. |
| User child pages | `HilosPageConstants::HILOS_USER_ROLES`, `HILOS_USER_ACCESS`, `HILOS_USER_SESSIONS`; `HILOS_UNBUILT_PAGES`; `AbstractHilosUserSessionsPage`; `framework/frontend/vue/src/admin/users/HilosUserSessionsPage.vue`; the user page registrations in each app | The catalog and frontend routes declare Roles, Access and Sessions after Overview. Roles and Access have no served backend page or view in Vue, React or Angular; both are marked unbuilt in all three, so no child link is rendered for them. Sessions has the framework page `AbstractHilosUserSessionsPage` and the Vue view `HilosUserSessionsPage` over the existing shell, and stays marked unbuilt in React and Angular (HIL-1662). A tab reaches the row only where the project serves its page and the view layer builds it: Chat, Binance and PMD serve Sessions (`demo/chat/backend/Pages/Hilos/Users/UserSessionsPage.php`, `demo/binance-btc-tracker/backend/Pages/Hilos/Users/UserSessionsPage.php`, `demo/pmd/backend/Pages/Hilos/Users/UserSessionsPage.php`), so their Vue cards show Overview and Sessions; where Overview is the only served page, the shared tabs row is hidden. |
| Backend assembly | `AbstractPage::onSubscribe()`, `withPageIdentity()`, `servedPageCards()` and `PageHead::toArray()` | Adds `pageHeadOwner`, `pageBreadcrumb`, `pageTabs` and empty `pageChildren` to the same `page_response`. The Internationalization root carries Overview, Languages and Countries in its raw `pageTabs`; frontends resolve those against their built routes. The readonly `PageHead` is built for the subscription; `pageLabel` and `pageLead` remain the subscribing page's identity, with the existing admin/viewer payload precedence. |
| Status backend pages | `framework/backend/Pages/Status/AbstractHilosStatusPage.php`, `AbstractHilosStatusComponentsPage.php`, `StatusFeature.php`, `AbstractHilosStatusWorksPage.php`, `AbstractHilosStatusSubscribersPage.php`, `AbstractHilosStatusHistoryPage.php`; `framework/backend/Status/DTO/StatusOverviewData.php` | Overview carries its temporary `data.status` projection in `page_response`; Components carries its first `hilosStatusComponents` viewport in `windows`. Overview's committed sources use the existing whole-page resend path. Components uses its normal multi-row table deltas and pending/Apply behavior. Works carries its first window, the component catalog and the summary of upcoming work. Subscribers carries its first window and the counts of confirmed subscribers and subscribers awaiting confirmation. History carries its first window of the combined completed history and the component filter catalog. |
| Internationalization overview payload | `framework/backend/Pages/AbstractHilosI18nPage.php`, `framework/backend/I18n/DTO/I18nOverviewData.php`, `framework/backend/Core/Browser/Context/BrowserContext.php` | The section root reads languages and countries through `Hilos::$db` View collections and carries the complete `i18nOverview` in its `page_response` with the nonpersonal verdict. `BrowserContext` observes committed changes to those two sources for this page and resends through the existing `PageResender`, deduplicated within the flush by `publishedWholeThisFlush`. |
| Vue Security section head | `demo/chat/backend/Database/Pages/PageCatalog.php`, `demo/pmd/backend/Database/Pages/PageCatalog.php`, `framework/frontend/vue/src/admin/security/`, `framework/frontend/vue/src/HilosAdminPage.vue`; `framework/frontend/core/src/routing/hilosPages.ts` | The Chat and PMD catalogs opt the Security section owner into `pageHead`; the shared framework entry remains unopted. Overview and its five child pages (Two-factor, Operations that ask for confirmation, OAuth providers, Sign-in methods and Impersonation) use the internal section shell over `HilosAdminPage`, with one `h1` and one shared row. Step-up keeps the shared `/hilos/security/step-up` address and Security as parent in every kit. React and Angular retain their legacy Security heads. |
| Vue Security overview and fan-out | `framework/backend/Pages/Security/AbstractHilosSecurityPage.php`, `framework/backend/Pages/Security/DTO/HilosSecurityOverviewData.php`, `framework/backend/Core/Browser/Context/BrowserContext.php`; `framework/frontend/core/src/admin/security/hilosSecurityOverview.ts`; `framework/frontend/vue/src/admin/security/HilosSecurityPage.vue` | The first `page_response` carries `securityOverview`; Vue renders five read-only tiles with no table controller or `windows`. The strict active-page core reader accepts the declared hidden-value shape and returns no value for missing or malformed data, so the view uses its standard skeleton until valid data arrives. `AbstractHilosSecurityPage` reads the `settings` and `oauthProviders` sources and observes their committed changes; `BrowserContext` rechecks the current subscription after the normal page guard and resends through `PageResender`; `publishedWholeThisFlush` deduplicates whole answers by accept key within the flush. The page's `dataFields()` declaration and existing viewer bridge govern visibility. |
| Vue OAuth provider entity head | `demo/chat/backend/Database/Pages/PageCatalog.php`, `demo/pmd/backend/Database/Pages/PageCatalog.php`, `framework/backend/Database/Pages/HilosPageCatalog.php`, `framework/backend/Pages/Security/DTO/HilosOAuthProviderHeadData.php`; `framework/frontend/core/src/admin/security/hilosSecurityOauthHead.ts`; `framework/frontend/vue/src/admin/security/HilosSecurityOauthProviderPage.vue` | Chat and PMD opt this framework entity into the shared head; the base entry retains its OAuth providers parent and `entity` metadata without a global head opt-in. The first `oauthProviderHead` supplies provider key, label and readiness; internal `hilosAuthMethodIcon` supplies its icon, and the matching summary row supplies the live name, status and key. `bindPageInstanceName()` updates the heading, final crumb and document title. The breadcrumb preserves the list link: Hilos › Security Center › OAuth providers › `<live name>`; the provider has no tab row. An explicit `null` remains Provider not found; active-page, route-key and loading checks prevent stale snapshots or rows from painting. After the first payload, the head follows its matching summary row instead of adding a whole-page resend. |
| Security heads and overview coverage | `framework/tests/Unit/Pages/Security/HilosSecurityOverviewPageTest.php`, `framework/tests/Unit/Pages/Security/HilosSecurityOAuthProviderPageTest.php`; `framework/tests/Unit/SecurityOverviewFanoutTest.php`, `framework/tests/Unit/HilosPageCatalogTest.php`, `framework/tests/Unit/PageCatalogResolverTest.php`; `demo/chat/tests/Integration/SecurityOverviewTest.php`; `framework/frontend/core/test/admin/security/`; `framework/frontend/core/test/packaging/coreEntryPoints.test.ts`; `framework/frontend/vue/src/admin/security/`; `framework/frontend/e2e/security.ts`; `demo/pmd/tests/e2e/tests/security-center.spec.ts`, `demo/chat/tests/e2e/tests/a11y.spec.ts` | Framework unit/integration tests cover overview and provider replies, source fan-out and catalog resolution; core selector/packaging tests and Vue page/shell tests cover the readers and views. PMD's e2e and Chat's accessibility specs cover first answers, all six section links, direct entry, F5, browser history, known and unknown provider heads, and the two-window Step-up count update; Chat's accessibility spec covers accessible heads and keyboard navigation. The pre-transfer Chat e2e/a11y cycle passed 38/38 without retries. Viewer masking and the OAuth configured-count/warning transition are not covered by e2e. |
| Name and title | `framework/frontend/core/src/routing/hilosPageInstanceName.ts`, `framework/frontend/core/src/routing/hilosPageIdentity.ts`, `framework/frontend/core/src/routing/pageTitle.ts`, `framework/frontend/core/src/bootstrap/bootHilos.ts`; `framework/frontend/react/src/usePageInstanceName.ts`, `framework/frontend/react/src/HilosLayout.tsx`; `framework/frontend/angular/src/HilosLayout.ts` | `bindPageInstanceName()` keeps a live source per scope manager and owner page key; `pageIdentity()` applies it to matching crumbs and the optional `pageHeadOwner`; `bootHilos` reads identity inside the reactive title closure. `resolvePageTitle()` chooses project title, framework footer label, owner label, then catalog label. The language Vue, React and Angular detail pages bind the `languageCard.nativeName` to the language owner so it updates the matching breadcrumb and document title. The country Vue pages bind their page-scoped card name during setup, and the shared Vue head draws it. The country React pages bind the same name through `usePageInstanceName()` in a layout effect, the React head draws it, and `HilosLayout` mirrors `router.currentTitle` into `document.title`; React has no title writer of its own. The country Angular pages bind the same name through `bindPageInstanceName()` in an effect whose `onCleanup` releases it, the Angular head draws it, and Angular's `HilosLayout` mirrors `router.currentTitle` into `document.title` the same way. |
| Vue Logs head | `demo/chat/backend/Database/Pages/PageCatalog.php`, `demo/binance-btc-tracker/backend/Database/Pages/PageCatalog.php`; the six pages under `framework/frontend/vue/src/admin/logs/`; `framework/tests/Unit/PageCatalogResolverTest.php`, `HilosLogsPageHead.test.ts`, `framework/frontend/e2e/logs.ts::expectLogsPageHead` | The two project providers copy the complete framework Logs entry and add `pageHead: true`, preserving its label, lead and parent. The frontend route declaration keeps the `bi-journal-text` icon. Overview, By key, By worker, Rotations, Settings and Viewer mount the shared section head with `Logs pages` navigation and no child cards. Settings passes the head attributes through the single root of `HilosSettingPresetsPage` to `HilosAdminPage`. The breadcrumb ends at Logs; `state=due` and Viewer stream/anchor params keep their existing page keys and resolved addresses. Resolver tests cover both providers, the served-page filter and legacy default; real Vue DOM tests cover all six pages, loading and address filtering. Binance's admin, Logs and accessibility specs cover navigation, direct entry, F5, history, viewer mode and keyboard links. The framework default remains legacy; React adoption is in place. |
| React Logs head | `demo/tasks/backend/Database/Pages/PageCatalog.php`; the six pages under `framework/frontend/react/src/admin/logs/`; `framework/frontend/react/src/admin/settings/HilosSettingPresetsPage.tsx` | Tasks opts the inherited Logs entry into `pageHead`; the framework catalog default remains legacy. All six React pages use the shared section head with `Logs pages` navigation. Settings passes `headKind` and `tabsLabel` explicitly through `HilosSettingPresetsPage` to `HilosAdminPage`. |
| Angular Logs head | `demo/polls/backend/Database/Pages/PageCatalog.php`, `demo/online-testing/backend/Database/Pages/PageCatalog.php`; the six pages under `framework/frontend/angular/src/admin/logs/`; `framework/frontend/angular/src/admin/settings/HilosSettingPresetsPage.ts`; `framework/frontend/angular/test/HilosLogsPageHead.test.ts`, `HilosPageHead.test.ts`, `HilosAdminPage.test.ts`; `demo/polls/tests/Unit/PollsTopologyRegistryTest.php`, `demo/online-testing/tests/Unit/OnlineTestingTopologyRegistryTest.php`; `demo/online-testing/tests/e2e/tests/logs.spec.ts` | Both project providers copy the complete framework Logs entry and add `pageHead: true`; the framework default remains legacy. All six Angular pages use the shared section head with `Logs pages` navigation. Settings forwards `headKind` and `tabsLabel` through the optional `HilosSettingPresetsPage` inputs, preserving defaults for other consumers. `HilosLogsPageHead.test.ts` mounts the six pages and checks their navigation name; the shared head tests cover the common components. Each project topology test guards its catalog entry. OnlineTesting's existing Logs e2e follows all six pages, checks filters and preset behavior, verifies the due filter across reload and Back/Forward, and checks socket delivery. |
| Change Log heads in Vue, React and Angular | `demo/chat/backend/Database/Pages/PageCatalog.php`, `demo/binance-btc-tracker/backend/Database/Pages/PageCatalog.php`, `demo/tasks/backend/Database/Pages/PageCatalog.php`, `demo/ecommerce-shop/backend/Database/Pages/PageCatalog.php`, `demo/polls/backend/Database/Pages/PageCatalog.php`, `demo/online-testing/backend/Database/Pages/PageCatalog.php`; `framework/frontend/{vue,react,angular}/src/admin/changeLog/`; `framework/frontend/angular/src/HilosPageHead.ts`, `framework/frontend/angular/src/HilosAdminPage.ts`; `framework/frontend/core/src/routing/hilosPages.ts`; `framework/tests/Unit/PageCatalogResolverTest.php`, `demo/polls/tests/Unit/PollsTopologyRegistryTest.php`, `demo/online-testing/tests/Unit/OnlineTestingTopologyRegistryTest.php`; `framework/frontend/angular/test/HilosChangeLogTableShell.test.ts`; `framework/frontend/e2e/changeLog.ts::expectChangeLogSectionHead`; Chat's `change-log*.spec.ts` and `a11y.spec.ts`; Tasks' and Concert Tickets' `change-log*.spec.ts` | The six project providers opt both `HILOS_CHANGE_LOG` and `HILOS_CHANGE_LOG_TABLE` into `pageHead`; the framework defaults remain unopted. Overview, Feed, Tracked tables and Noisy columns use the shared section head with `Change Log pages` navigation and no child cards. Overview links come from the current `pageTabs`; Feed and Tables add no local title. The table shells supply a separate entity head and `Table pages` row: journaled tables show Overview / Columns / Triggers / History, and untracked tables show Overview / Triggers. React's shell serves all four entity pages, with History using `pageHeading: true` and a separate subtitle. In Angular, the internal `HilosChangeLogTableShell` wraps `HilosAdminPage` and renders each page's `#pageBody` through `NgTemplateOutlet` with the real admin-page injector, keeping the h1 available as the table's accessible name and the admin view-mode provider available to body controls. The matching table answer binds its permitted live name to the entity h1, last breadcrumb and browser title only while page key, scope, context, route and table address match; a mismatch or error clears the name, and teardown unbinds it. No separate name request is made. Chat covers Vue overview tiles, section links with Back, and direct Feed and Noisy columns entry through F5; Tasks checks the React head through the shared owner-page helper; Concert Tickets covers Angular section and table routes, history and receipts. |
| Vue Analytics Person | `framework/frontend/vue/src/admin/analytics/HilosAnalyticsPersonPage.vue`; `framework/frontend/core/src/admin/analytics/hilosAnalyticsPerson.ts`; `demo/chat/backend/Database/Pages/PageCatalog.php`; `demo/binance-btc-tracker/backend/Database/Pages/PageCatalog.php` | The two project catalogs copy the full framework Person entry and add `pageHead: true`; the framework catalog entry remains unopted. Core exports `hilosAnalyticsPerson(scopes)` and `HilosAnalyticsPerson` from `@hilos/core/admin/analytics`. The selector returns `ReadonlySignal<HilosAnalyticsPerson | undefined>` with hideable `string | null` name and photo; it reads the active Person scope, keeps null and empty values valid, normalizes hidden values, and returns `undefined` for missing or malformed data or another page. The `ANALYTICS_PERSON_ROUTE_PARAM` export is unchanged. The Vue page uses `HilosAdminPage` with an entity head and binds the permitted `pageLabel` through `bindPageInstanceName()` to the owner, last crumb and browser title. It draws `HilosAvatar` from the page-scoped name and published photo; its description reads the current catalog lead about browser sessions. The server supplies the four-part Analytics breadcrumb, only the Overview tab, and empty `pageChildren`, so no tab row is shown. The custom avatar and description use `analytics-person-head-avatar` and `analytics-person-head-description`; its optional loading visual is a blank circular span without data. React and Angular implementations are described below. |
| React Analytics Person | `framework/frontend/react/src/admin/analytics/HilosAnalyticsPersonPage.tsx`, `framework/frontend/react/src/HilosAdminPage.tsx`, `framework/frontend/react/src/HilosPageHead.tsx`, `framework/frontend/react/src/usePageInstanceName.ts`; `demo/tasks/backend/Database/Pages/PageCatalog.php`; `demo/ecommerce-shop/backend/Database/Pages/PageCatalog.php`; `demo/solar-system-model/backend/Database/Pages/PageCatalog.php` | The three React catalogs copy the full framework Person entry and add `pageHead: true`; the framework catalog entry remains unopted. The page uses the permitted `pageLabel` from the active Person scope with `usePageInstanceName()` for the owner, final crumb and browser title; the same response's `name` and `photo` snapshot feed `HilosAvatar`, and the owner lead supplies the description. A decorative wrapper carries `analytics-person-head-avatar`. `HilosAdminPage.headSkeletonVisual` passes a blank circle through to `HilosPageHead.skeletonVisual`; name and photo receive no live updates. |
| Angular Analytics Person | `framework/frontend/angular/src/admin/analytics/HilosAnalyticsPersonPage.ts`, `framework/frontend/angular/src/HilosAdminPage.ts`, `framework/frontend/angular/src/HilosPageHead.ts`, `framework/frontend/angular/src/HilosAvatar.ts`; `demo/polls/backend/Database/Pages/PageCatalog.php`; `demo/online-testing/backend/Database/Pages/PageCatalog.php`; `demo/preferans/backend/Database/Pages/PageCatalog.php` | All three providers copy the complete framework Person entry and add `pageHead: true`; the framework entry remains unopted. `HilosAnalyticsPersonPage` reads the page-scoped `hilosAnalyticsPerson` name/photo snapshot, not the current session, and binds the permitted `pageLabel` with `bindPageInstanceName()` to the owner, final crumb and browser title. It draws `HilosAvatar` at `md`; the catalog lead supplies its description. The optional `#headSkeletonVisual` template passes through `HilosAdminPage` as `TemplateRef<unknown>` to `HilosPageHead.skeletonVisual` and draws a blank circle. A null or Hidden name shows the `bi-person` icon; a Hidden photo is not an image source. An empty live name remains distinct from deletion, and name/photo receive no live updates. |
| React Analytics Browser session | `framework/frontend/react/src/admin/analytics/HilosAnalyticsBrowserSessionPage.tsx`, `framework/frontend/react/src/HilosAdminPage.tsx`, `framework/frontend/react/src/HilosPageHead.tsx`, `framework/frontend/react/src/usePageInstanceName.ts`; `demo/tasks/backend/Database/Pages/PageCatalog.php`; `demo/ecommerce-shop/backend/Database/Pages/PageCatalog.php`; `demo/solar-system-model/backend/Database/Pages/PageCatalog.php` | The three React catalogs copy the full framework session entry and add `pageHead: true`; the framework catalog entry remains unopted, and an answer without an adopted owner keeps the legacy shell. The page asks `HilosAdminPage` for an entity head. It reads the permitted `pageLabel` only while the active page scope is the session page and binds it with `usePageInstanceName()` to the owner, final crumb and browser title. The circular visual is the owner's `bi-` icon in a decorative wrapper (`analytics-browser-session-head-icon`), and the description is the owner lead (`analytics-browser-session-head-description`). While the answer is pending, `headSkeletonVisual` passes a blank circle (`analytics-browser-session-head-skeleton-icon`) to `HilosPageHead.skeletonVisual`. The two-line header and the actions table stay in the body; the table is made for the route's session number, and its cleanup waits one microtask so that the StrictMode replay keeps the one live binding. |
| Vue overview selector | `framework/frontend/core/src/admin/i18n/hilosI18nOverview.ts`, `framework/frontend/core/src/admin/i18n/index.ts`, `framework/frontend/vue/src/admin/i18n/HilosI18nPage.vue`, `framework/frontend/react/src/admin/i18n/HilosI18nPage.tsx`, `framework/frontend/angular/src/admin/i18n/HilosI18nPage.ts` | `I18N_OVERVIEW_DATA`, `i18nOverviewSchema`, `createHilosI18nOverview`, `HilosI18nOverview` and `HilosI18nOverviewContext` are exported from `@hilos/core/admin/i18n` and the compatibility root. `HilosI18nPage` requires the context, reads the live page data, and shows route-eligible Languages and Countries tiles or a skeleton. The React and Angular roots also read `createHilosI18nOverview`. |
| Vue section and entity heads | `framework/frontend/vue/src/HilosPageHead.vue`, `HilosBreadcrumb.vue`, `HilosAdminPage.vue`; `framework/frontend/core/src/routing/hilosAdmin.ts`; `framework/frontend/vue/src/admin/i18n/HilosI18nPage.vue`, `lists/HilosI18nLanguagesPage.vue`, `lists/HilosI18nCountriesPage.vue`, `details/HilosI18nLanguagePage.vue`, `details/HilosI18nLanguageNamesPage.vue`, `details/HilosI18nLanguageLocalesPage.vue`, `details/HilosI18nCountryPage.vue`, `details/HilosI18nCountryNamesPage.vue`; `framework/frontend/vue/src/admin/maintenance/HilosMaintenanceCirclePage.vue` | In the code: Internationalization Overview and both lists use the section head and `Internationalization pages` row; the overview requires `HilosI18nOverviewContext` with the current page scopes and draws the two live read-only tiles. The language Overview has Names, Locales and countryless-locale summary tiles plus Main and State; its Names and Locales pages share the live language head and Overview · Names · Locales row. The Binance BTC Tracker and Chat mount project wrappers for the overview and lists; `hilosAdminViews()` has no defaults for these three context-bound pages. Both country tabs use Overview · Names, and Maintenance Overview/Circle use the Overview · Circle row. |
| Vue Users list head | `demo/chat/backend/Database/Pages/PageCatalog.php`, `demo/binance-btc-tracker/backend/Database/Pages/PageCatalog.php`; `framework/frontend/vue/src/admin/users/HilosUsersPage.vue`; both projects' `frontend/src/views/Hilos/Users/Users.vue` mounts; `framework/frontend/vue/src/HilosPageHead.vue` | Chat and Binance copy the complete framework `hilos_users` entry and add breadcrumb `Users` and `pageHead: true`; the framework default remains unopted. The shared Vue list mounts `HilosAdminPage` with `head-kind="section"`. The existing `page_response` identity supplies the Users label and lead, and Hilos › Users breadcrumb; core resolves the `bi-people` icon from the frontend route declaration; no identity-specific fetch or action is added. Users is both the section and its list; with no served non-entity descendants, the Overview-only tab row stays hidden. React and Angular providers keep the legacy head. |
| Vue user shell and Overview | `framework/frontend/vue/src/admin/users/HilosUserPageShell.vue`, `HilosUserPage.vue`, `index.ts`; `framework/frontend/core/src/admin/users/hilosUsers.ts`; `demo/chat/frontend/src/views/Hilos/Users/User.vue`, `demo/binance-btc-tracker/frontend/src/views/Hilos/Users/User.vue` | `@hilos/vue/admin/users` exports `HilosUserPageShell(context: HilosUsersContext, page: string)` with optional default and `modals` slots; `HilosUserPage` uses it. `HilosAdminPage` provides admin view mode around the body and dialogs. The shell draws the one shared head and merged notice, binds the live name from the permitted current user page scope, and keeps hidden names hidden. The head shows `#id`, the current absolute `Last seen` value when present, three-state presence and standing, and an Analytics navigation link when enabled and served. Mutation controls remain in Overview; the shell exposes no header mutation slot. Overview shows `Sessions` with the person's session count, linked to the Sessions tab, where the page reads the sessions list (Chat and Binance), and `Open connections` from `onlineSessionCount` as the temporary D-264 measure elsewhere; roles and delegations are not implemented. The existing flag reads `Administrator` / `Not an administrator`, not `Superadmin`. Chat fills the optional `project-overview` slot with its existing participant route; Binance supplies no slot. |
| Status pages in Vue, React and Angular | `framework/frontend/vue/src/admin/status/HilosStatusPage.vue`, `HilosStatusWorksPage.vue`, `HilosStatusComponentsPage.vue`, `HilosStatusSubscribersPage.vue`, `HilosStatusHistoryPage.vue`; `framework/frontend/react/src/admin/status/HilosStatusPage.tsx`, `HilosStatusWorksPage.tsx`, `HilosStatusComponentsPage.tsx`, `HilosStatusSubscribersPage.tsx`, `HilosStatusHistoryPage.tsx`; `framework/frontend/angular/src/admin/status/`; `demo/chat/frontend/src/views/Hilos/Status/`, `demo/binance-btc-tracker/frontend/src/views/Hilos/Status/`; `demo/tasks/frontend/src/views/Hilos/Status/`, `demo/ecommerce-shop/frontend/src/views/Hilos/Status/`; `demo/polls/frontend/src/app/views/hilos/status/`, `demo/online-testing/frontend/src/app/views/hilos/status/` | All five page views use the shared `HilosAdminPage` head and Status context. Chat and Binance BTC Tracker mount thin Vue wrappers, Tasks and Ecommerce Shop mount thin React wrappers, and Polls and OnlineTesting mount lazy Angular wrappers that pass `HilosStatusContext`. |
| Backups section heads in Vue, React and the Angular SDK | `framework/backend/Database/Pages/HilosPageCatalog.php`; `demo/chat/backend/Database/Pages/PageCatalog.php`, `demo/binance-btc-tracker/backend/Database/Pages/PageCatalog.php`, `demo/tasks/backend/Database/Pages/PageCatalog.php`, `demo/ecommerce-shop/backend/Database/Pages/PageCatalog.php`; `demo/polls/backend/Hilos.php`, `demo/polls/backend/Database/Pages/PageCatalog.php`, `demo/polls/frontend/src/app/app.ts`; `demo/online-testing/backend/Hilos.php`, `demo/online-testing/backend/Database/Pages/PageCatalog.php`, `demo/online-testing/frontend/src/app/app.ts`; `framework/frontend/core/src/routing/hilosPages.ts`; `framework/frontend/vue/src/admin/backup/HilosBackupPage.vue`; `framework/frontend/react/src/admin/backup/HilosBackupPage.tsx`; `framework/frontend/angular/src/admin/backup/HilosBackupPage.ts`, `framework/frontend/angular/src/admin/backup/index.ts`, `framework/frontend/angular/admin/backup/ng-package.json`; `framework/tests/Unit/PageCatalogResolverTest.php`; the Vue and React mounts in Chat, Binance BTC Tracker, Tasks and Ecommerce Shop | The framework catalog entry remains unopted. Chat and Binance (Vue) and Tasks and ecommerce-shop (React) copy that complete entry and add `pageHead: true`; the framework label, lead and parent remain in force, with Backups as the breadcrumb fallback. The route declaration keeps the `bi-safe2` icon. The Vue and React pages and the Angular SDK's `HilosBackupPage` use the shared section head; its APF entry compiles the page for `@hilos/angular/admin/backup`. Polls and OnlineTesting do not mount or serve the Backups page and do not opt their catalog entries into `pageHead`. Overview is the only page, so the tab row stays hidden and no child cards are drawn. |
| React head, Internationalization lists, language and country, and Maintenance | `framework/frontend/react/src/HilosPageHead.tsx`, `HilosBreadcrumb.tsx`, `HilosAdminPage.tsx`, `usePageInstanceName.ts`; `framework/frontend/core/src/routing/hilosAdmin.ts`; `framework/frontend/react/src/admin/i18n/HilosI18nPage.tsx`, `lists/HilosI18nLanguagesPage.tsx`, `lists/HilosI18nCountriesPage.tsx`, `details/HilosI18nLanguagePage.tsx`, `details/HilosI18nLanguageNamesPage.tsx`, `details/HilosI18nLanguageLocalesPage.tsx`, `details/HilosI18nCountryPage.tsx`, `details/HilosI18nCountryNamesPage.tsx`; `framework/frontend/react/src/admin/maintenance/HilosMaintenancePage.tsx`, `HilosMaintenanceCirclePage.tsx`, `HilosMaintenanceWordsPage.tsx`, `HilosMaintenanceNodesPage.tsx` | In the code: the shared head and section row draw from server metadata on the Internationalization root and both lists; the language pages use their live entity head and Overview · Names · Locales row. The language Overview shows route-aware Names, Locales and locale-without-a-country summary tiles followed by Main and State; the Locales tile shows total and enabled counts, the Main section shows a disabled writing-direction checkbox, and the Names editor explains base names and locale corrections. Maintenance Overview, Circle, Words and Nodes use the Maintenance head, passing `headKind="section"` and the `Maintenance pages` row label, and both country tabs use Overview · Names. The React overview `framework/frontend/react/src/admin/i18n/HilosI18nPage.tsx` draws two live tiles and requires `HilosI18nOverviewContext`; `demo/tasks/frontend/src/views/Hilos/I18n/I18n.tsx` and `demo/ecommerce-shop/frontend/src/views/Hilos/I18n/I18n.tsx` mount thin wrappers, and `hilosAdminViews()` does not supply the React section-root key. Tasks and ecommerce-shop mount the Maintenance pages through thin wrappers under `views/Hilos/Maintenance/`, so the React layer no longer marks Circle, Words or Nodes unbuilt. |
| Angular head, Internationalization lists, language and country, and Maintenance | `framework/frontend/angular/src/HilosPageHead.ts`, `HilosBreadcrumb.ts`, `HilosLink.ts`, `HilosAdminPage.ts`; `framework/frontend/core/src/routing/hilosAdmin.ts`; `framework/frontend/angular/src/admin/i18n/HilosI18nPage.ts`, `lists/HilosI18nLanguagesPage.ts`, `lists/HilosI18nCountriesPage.ts`, `details/HilosI18nLanguagePage.ts`, `details/HilosI18nLanguageNamesPage.ts`, `details/HilosI18nLanguageLocalesPage.ts`, `details/HilosI18nCountryPage.ts`, `details/HilosI18nCountryNamesPage.ts`; `framework/frontend/angular/src/admin/maintenance/HilosMaintenancePage.ts`, `HilosMaintenanceCirclePage.ts`, `HilosMaintenanceWordsPage.ts`, `HilosMaintenanceNodesPage.ts`; the mounts `views/hilos/maintenance/{maintenance,circle,words,nodes}.ts` of `demo/polls` and `demo/online-testing` | In the code: the shared head and section row draw from server metadata on the Internationalization root and both lists; the language pages use their live entity head and Overview · Names · Locales row, and the language Overview body has Names, Locales and countryless-locale summary tiles plus Main and State. The language name window displays the base/correction note from the existing core copy and includes it in the input's accessible description, as Vue does. Maintenance Overview, Circle, Words and Nodes use the Maintenance head, each as a section head with the `Maintenance pages` tab row, and both country tabs use Overview · Names. The Angular overview `framework/frontend/angular/src/admin/i18n/HilosI18nPage.ts` draws two live tiles and requires `HilosI18nOverviewContext`; `demo/polls/frontend/src/app/views/hilos/i18n/overview.ts`, `demo/online-testing/frontend/src/app/views/hilos/i18n/overview.ts` and `demo/preferans/frontend/src/app/views/hilos/i18n/overview.ts` mount thin wrappers, and `hilosAdminViews()` does not supply the Angular section-root key. |
| Live 404, server | `AbstractPage::resolvePageResource`, `AbstractHilosUserPage::resolvePageResource`, `PageResource::db`, `BrowserContext::refuseDeletedPageResources`, `PageSignalRouter::refuseDeletedResource` | In the code: other open windows get `not_found` and `transitionMessage`; the initiator keeps its acknowledgement and goes to the country list |
| Live 404, clients | `framework/frontend/core/src/routing/pageViewState.ts`, `framework/frontend/core/src/dom/focusTrap.ts`; per kit under `framework/frontend/{vue,react,angular}/src/`: `ErrorPage`, `HilosView`, `HilosAdminPage` and the internal bridge `hilosPageErrorBoundaryKey.ts` (Vue), `hilosPageErrorBoundaryContext.ts` (React), `hilosPageErrorBoundaryToken.ts` (Angular); both country tabs in `admin/i18n/details/` (`HilosI18nCountryPage`, `HilosI18nCountryNamesPage`) | In the code: `ErrorPage` draws `error.transitionMessage` as a line; the outlet keeps a registered page through a live 404 `not_found`; `HilosAdminPage` with `preserveModalDraftsOnDelete` replaces head, row, cards and body with one `ErrorPage` and keeps its dialogs mounted, returning their focus to Back to home; both country tabs opt in with their edit window |
| Adoption coverage | `I18nOverviewTest.php`, `I18nOverviewFanoutTest.php`, `demo/chat/tests/Integration/I18nCountryCardTest.php`; `expectI18nPageHead` and `expectCountryPageHead` in `framework/frontend/e2e/i18n.ts`, `expectMaintenancePageCurrent` in `framework/frontend/e2e/maintenance.ts`; `framework/frontend/vue/src/admin/users/HilosUsersPage.test.ts`, `framework/frontend/vue/src/admin/users/HilosUserPageShell.test.ts`, `HilosUserPage.test.ts`, `framework/frontend/e2e/hilosUserOverview.ts`, `demo/chat/tests/e2e/tests/hilos-user-overview.spec.ts`, `demo/pmd/tests/e2e/tests/users.spec.ts`; `i18n-overview.spec.ts` in `demo/binance-btc-tracker`, `demo/file-gallery-manager` and `demo/preferans`; country e2e specs in `demo/binance-btc-tracker`, `demo/file-gallery-manager`, `demo/polls` and `demo/preferans`; Maintenance e2e consumers: Vue `demo/binance-btc-tracker/tests/e2e/tests/protected-mode.spec.ts`, `demo/roblox-game-server/tests/e2e/tests/maintenance-words.spec.ts`, `demo/binance-btc-tracker/tests/e2e/tests/a11y.spec.ts`, `demo/roblox-game-server/tests/e2e/tests/backup.spec.ts`, and `demo/roblox-game-server/tests/e2e/tests/backup-reopen.spec.ts`; Angular `demo/online-testing/tests/e2e/tests/maintenance.spec.ts`; React `demo/ecommerce-shop/tests/e2e/tests/maintenance.spec.ts`; Tasks `demo/tasks/tests/e2e/tests/a11y.spec.ts`; `framework/frontend/angular/test/HilosMaintenance{,Circle,Words,Nodes}Page.test.ts` | In the code: the framework unit tests cover the overview payload and source fan-out; the Chat integration covers the subscribed overview. `expectI18nPageHead` checks the section head, three links and current tab. Binance's Vue overview spec covers the first whole response, live updates, tile navigation with Back/page row/direct URLs and F5, and the viewer. HIL-1606 checks the country head and Overview · Names row across all three kits. `HilosUsersPage.test.ts` covers the list section head, icon, breadcrumb and accessible table name; the Vue user tests also cover the shared shell and User Overview. Chat's spec covers cold navigation, F5 and the participant slot; the shared user overview helper checks the head and absence of child links in Chat and PMD. PMD's users spec checks the Users heading on `/hilos/users` and live updates in an open list row, alongside presence, rename, conflict, keyboard rename and accessibility in its slotless User Overview. The Binance maintenance spec checks direct address, F5, Back/Forward, one h1 and current tab, and no table/controller traffic on Overview; Roblox Game Server's backup spec keeps its pointer on Overview before selecting Circle. Online-testing's Angular spec checks the same head by tab, Back and Forward, F5 and a direct address across Overview, Circle and Words. Each SDK's manual-window checks remain on Overview. |
| Language head coverage | `framework/frontend/e2e/i18n.ts::expectLanguagePageHead`; i18n e2e specs in `demo/binance-btc-tracker` (Vue), `demo/file-gallery-manager` (React) and `demo/preferans` (Angular) | The shared helper checks the live language name, document title and Overview / Names / Locales row on all three kits. The framework component tests also cover the language, Names and Locales pages in each kit. |
| Status head coverage | `framework/tests/Integration/StatusAdminPageIntegrationTest.php`; `framework/frontend/e2e/status.ts`; `demo/binance-btc-tracker/tests/e2e/tests/status.spec.ts` and `a11y.spec.ts`; `framework/frontend/angular/test/HilosStatusPage.test.ts`, `HilosStatusComponentsPage.test.ts`; `demo/online-testing/tests/e2e/tests/status.spec.ts`, `status-subscriptions.spec.ts`, `status-works.spec.ts` | In the code: the integration covers ADMIN gatekeeper forwarding, writer commit/refusal and initial/live viewer wire. The shared e2e checks the Status head, two addresses and current tab. Binance's real-socket specs cover the Vue pages and Overview action lifecycle. React and Angular component tests draw the shared head; OnlineTesting's Status specs cover the built Angular routes. |
| Analytics Person and People head coverage | `framework/frontend/core/test/admin/analytics/hilosAnalyticsPerson.test.ts`; `framework/frontend/core/test/routing/{hilosPages,appPageRouter,hilosUnbuiltPages}.test.ts`; `framework/frontend/angular/test/HilosAnalyticsPeoplePage.test.ts`, `HilosAnalyticsPersonPage.test.ts`, `HilosPageHead.test.ts`, `HilosAdminPage.test.ts`; `framework/frontend/vue/src/admin/analytics/HilosAnalyticsPersonPage.test.ts`, `HilosPageHead.test.ts`, `HilosAdminPage.test.ts`; `framework/frontend/react/test/HilosAnalyticsPersonPage.test.tsx`, `HilosAnalyticsPeoplePage.test.tsx`, `HilosPageHead.test.tsx`, `HilosAdminPage.test.tsx`; `framework/tests/Unit/PageCatalogResolverTest.php`; `demo/polls/tests/Unit/PollsTopologyRegistryTest.php`, `demo/online-testing/tests/Unit/OnlineTestingTopologyRegistryTest.php`, `demo/preferans/tests/Unit/PreferansTopologyRegistryTest.php`; `framework/frontend/e2e/analytics.ts::expectAnalyticsPersonNavigation`; `demo/pmd/tests/e2e/tests/analytics.spec.ts`; `demo/chat/tests/e2e/tests/a11y.spec.ts`; `demo/solar-system-model/tests/e2e/tests/analytics.spec.ts`, `analytics-browser-session.spec.ts`; `demo/tasks/tests/e2e/tests/a11y.spec.ts`; `demo/preferans/tests/e2e/tests/analytics.spec.ts`, `analytics-browser-session.spec.ts`; `demo/polls/tests/e2e/tests/a11y.spec.ts`; `demo/binance-btc-tracker/tests/e2e/tests/a11y.spec.ts` | Core tests cover the active Person scope, null and empty values, hidden normalization and malformed fields. Vue, React and Angular component tests cover their Analytics pages, avatar, shared head and skeleton; Angular also covers the optional skeleton template passthrough. Core routing, catalog resolver and all three project topology tests cover route and activation registration. PMD, Solar System Model and Preferans real-socket flows cover People-to-Person navigation and the first name/photo response; Solar System Model and Preferans also cover Period behavior, while Preferans checks Reset, direct entry, F5, Back and Forward. The separate browser-session specs preserve the User-to-Person-to-session privacy and action-order regression in Solar System Model and Preferans. Chat, Binance, Tasks and Polls accessibility specs cover their built Analytics surfaces; Tasks and Polls check People/Person keyboard navigation and table semantics. |
| React Browser sessions list, count links and session head coverage | `framework/frontend/react/test/HilosAnalyticsBrowserSessionPage.test.tsx`, `HilosAnalyticsBrowserSessionsPage.test.tsx`, `HilosAnalyticsPage.test.tsx`; `framework/tests/Unit/PageCatalogResolverTest.php`; `demo/tasks/tests/Unit/TasksTopologyRegistryTest.php`, `demo/ecommerce-shop/tests/Unit/EcommerceShopTopologyRegistryTest.php`; `framework/frontend/e2e/analytics.ts::expectAnalyticsBrowserSessionHead`; `demo/solar-system-model/tests/e2e/tests/analytics.spec.ts`, `analytics-browser-session.spec.ts`; `demo/tasks/tests/e2e/tests/a11y.spec.ts` | React component tests cover the session page's identity, breadcrumb, skeleton, hidden values and controller lifecycle under StrictMode, the list's cells and period address, and the overview count links, including zero counts and a project that does not serve the list. The catalog resolver covers the Overview-only session row and its four-part breadcrumb, and the Overview / Browser sessions / People row, using the Tasks and ecommerce-shop fixture catalogs; their two topology tests cover the list's page, route, table and binding. In Solar System Model, the real-socket flows follow tile to period to list to session and back by the crumb, and Signed in to Person to session, with a viewer's Hidden values; the separate session spec checks the head, F5 and the return by crumb. In Tasks, the accessibility group checks the count links' names and Enter, and the keyboard path from the list to the session and back. |

`PageCatalogConstants` names the optional catalog fields `breadcrumb`, `entity`
and `pageHead`, separately from wire keys. `PageCatalogResolver::rowOwner()`
finds the nearest entity even when its head is not enabled, or the top-level
admin section; it returns null for the dashboard and pages outside the admin
tree. `breadcrumb()` keeps the legacy label chain through the subscribing page
unless its owner opted in. For an adopted owner it walks through that owner,
uses `breadcrumb` with `label` as fallback, and omits empty captions. `children()`
continues to build legacy child cards. `head()` returns a fresh readonly
`PageHead` only for an adopted owner; its `pageHeadOwner` is that owner's
catalog identity, `pageBreadcrumb` ends at the owner, and `pageTabs` starts with
Overview followed by served non-entity descendants in depth-first catalog
order. A missing or inapplicable page removes its branch. `TopologyValidator`
checks the metadata types and owner/caption constraints after catalog shape,
parents and cycles validate.

When a translation reader is available, the resolver uses it for the same
catalog lookups. Each declared page uses one heading-bearing record from one
source and tag for its title, breadcrumb caption and lead; a missing field is
not filled from another candidate. No reader or no declaration keeps the
catalog's static text. If declarations exist but no candidate has a nonempty
heading, the page key supplies the title and the lead is empty. On an adopted
breadcrumb a missing caption falls back to that selected title, while an
explicitly empty caption omits the crumb. A child tab uses the selected title
when its breadcrumb caption is absent, empty, or whitespace-only. For the
first tab contributed by a served owner, the reader selects `layout.tab_overview`
in the normal lookup order, including project overrides. The static `Overview`
label is used when the reader is absent or the lookup yields no translation.
Catalog traversal, service and applicability checks, and frontend route filtering
remain unchanged.

### Moderation Kind owner, Overview and Rules

The `HILOS_MODERATION_KIND` entry in `HilosPageCatalog::CATALOG` has parent
`HILOS_MODERATION`, breadcrumb `Kind`, `entity=true` and `pageHead=true`.
`AbstractHilosModerationKindPage` is registered through Chat's thin
`ModerationKindPage`, which binds it to `HILOS_INDEX`. The Vue
`HilosModerationKindPage.vue` renders the shared entity head and binds the
selected row's `title` with `bindPageInstanceName()`, so the heading, breadcrumb
and document title use the live kind name. Overview shows the owner badge and
key, model and profile, refusal reasons, and rules in force. The catalog's Rules
entry is a child of this owner with label and breadcrumb `Rules` and lead
`Your own rules for this kind.` Chat serves both Overview and Rules, so the
shared owner row is `Overview · Rules` with the current page selected; the Rules
view binds the live kind name to the same `HILOS_MODERATION_KIND` owner and does
not declare a separate entity or head. A fixture that leaves Rules unserved
still hides the singleton Overview row, and the root Moderation page has no kind
tabs.

`AbstractPage::onSubscribe()` passes the route params to `withPageIdentity()`,
which obtains the connection's translation context once and adds
`pageHeadOwner`, `pageBreadcrumb`, `pageTabs` and an empty
`pageChildren` to the existing shell in the same `page_response`. The resolver
does not filter by modules built in the active frontend; that part remains with
the Vue, React and Angular leaves above. `pageLabel` and `pageLead` continue to
describe the subscribing page, including Analytics' existing use of
`pageLabel`. The same context translates already selected catalog cards before
the existing viewer mask. The page payload still wins over catalog identity for
an administrator (`$payload->data + $shell`); the shell wins for an admin-view-mode
viewer (`$shell + $payload->data`) after the page's own data is hidden. Both
country tabs draw the shared head described below, in Vue, in React and in
Angular. The
country's display name comes from `hilosI18nCountryDisplayName(card)`: `null`
and `''` produce `Unnamed country`, and any other name is returned unchanged,
without trimming or translation. The country code stays separate from the name,
in the block's tile and the mark beside the title. Country addresses use the
unique, unchanging `countryId` in `/hilos/i18n/country/{countryId}` and
`/hilos/i18n/country/{countryId}/names`; renaming a country does not change
its URL, and equal display names do not share an address. Do not turn the legacy
chain into the owner's chain on pages whose owner has not opted in.

Core reads the wire `pageTabs` into the optional `HilosPageIdentity.pageTabs`
only beside a valid `pageHeadOwner`, in the order it arrived, skipping an entry
without a string page and label. Tab captions stay the catalog's: the live name
renames the owner and its crumb, never a tab. `hilosTabLinks(tabs, params,
resolvePath)` resolves the row to `HilosPageTabLink`s in that order and drops a
tab `HilosRouter.resolvePath` gives no address for — a page not built in this
view layer, or one whose route needs a param the current route lacks.
`hilosCrumbLinks` still keeps an addressless crumb as text. `hilosTabLinks` and
the `HilosPageTabLink` and `HilosPageHeadAction` types are exported from
`@hilos/core/base`.

Vue's `HilosPageHead`, exported from `@hilos/vue/base`, draws the
breadcrumb, the owner's block and its row from the identity it is given, and
names no concrete page. Its props are `identity`, `page` (the rendered page
key: the tab with that key is current, a child of a tab included), `params`,
`resolvePath`, `headingId`, `kind` (`section` by default, or `entity`),
`breadcrumbLabel` (`Breadcrumb` by default), `tabsLabel` (`Page sections` by
default) and `action`. The slots `visual`, `meta`, `badges` and `description`
fill the block only; the title is not a slot. The optional `skeleton-visual`
slot replaces only the picture in the existing `aria-hidden` skeleton; without
it, the picture remains round for a section and square for an entity, and the
two bars remain. The one `h1` shows
`pageHeadOwner.label` and carries `headingId`, or a local id when none is
given, for a section head and an entity block alike. A section defaults
`visual` to its icon resolved in core in a circle and `description` to its lead;
an entity draws only what its page supplies. The breadcrumb is drawn from two
links up and the row from two tabs left after `hilosTabLinks`. The only button
is `action`, a `HilosPageHeadAction` `{ page, label, params? }`: it opens
`resolvePath(page, params ?? currentParams)`, explicit params being the whole
target context, and is not drawn without an address. There is no slot for free
buttons.

React's `HilosPageHead`, exported from `@hilos/react/base`, draws
the same head from the same identity and takes the same props — `identity`,
`page`, `params`, `resolvePath`, `headingId`, `titleClass`, `kind`,
`breadcrumbLabel`,
`tabsLabel` and `action` — with the same defaults; `identity` is optional, as
the answer may not have arrived. The block's content comes as `ReactNode`
props `visual`, `meta`, `badges` and `description` in place of slots: omitted
(`undefined`) keeps a section's icon and lead, and `null` turns that default
off; an entity has no default to keep. Without a valid `pageHeadOwner` the
head draws only its `aria-hidden` skeleton. Its optional
`skeletonVisual?: ReactNode` prop replaces only the picture in that skeleton;
omitting it keeps the kind's default picture and the two bars. The row is
centered by `useLayoutEffect`; a `ResizeObserver` on the row's list attaches
when the row is drawn and releases when it goes or the head unmounts. Its
`HilosBreadcrumb` takes an optional `label` and `className`, shows only the
last crumb as current, and draws each separator as an `aria-hidden` slash span.

Angular's `HilosPageHead` is the standalone `hilos-page-head` component with
`OnPush` change detection, exported from `@hilos/angular/base`. It
draws the same head from the same identity and takes the same inputs —
`identity`, `page`, `params`, `resolvePath`, `headingId`, `kind`,
`breadcrumbLabel`, `tabsLabel` and `action`, plus optional `titleClass`; `identity`
is optional, as the answer may not have arrived. `titleClass` adds classes to
the one h1 while preserving its default `h4 mb-0 text-break` classes and its
heading id. The block's content comes as
inputs `visual`, `meta`, `badges` and `description`, each a
`TemplateRef<unknown> | undefined` drawn through `NgTemplateOutlet`: omitted
keeps a section's icon and lead, a template given in its place replaces the
default, and an entity has no default to keep. Without a valid `pageHeadOwner`
the head draws only its `aria-hidden` skeleton, and none of the templates is
created. The row is centered by an `effect` on the rendered page key and the
row's page keys, which schedules the work with `afterNextRender` and drops a
callback still waiting when a newer change comes or the head is destroyed; a
second `effect` attaches a `ResizeObserver` to the row's list when the row is
drawn and disconnects it in `onCleanup`. Only the row's `scrollLeft` changes.
Its `HilosBreadcrumb` takes an optional `label` input (`breadcrumb` by default;
the head passes `breadcrumbLabel`), shows only the last crumb as current, and
draws each separator as an `aria-hidden` slash span.

Angular's `HilosLink` takes an optional input `hilosLinkCurrent`, of type
`'page' | null | undefined`. `'page'` and `null` win over the mark the
directive would set by matching its path; `undefined`, the default, leaves that
mark in force. The input exists because the directive's dynamic host binding of
`aria-current` wins over an `[attr.aria-current]` the template puts on the same
anchor, whereas in Vue and React the caller's own attribute overrides the mark.
The breadcrumb passes `null` to every intermediate link, and the tab row passes
`'page'` or `null` by the key of the rendered page.

`HilosAdminPage` draws `HilosPageHead` when the answer names `pageHeadOwner`,
with no heading, lead or child cards of its own; an answer without an owner
keeps the legacy head, cards and stub. It provides its heading id and the admin
view mode under either head. Its optional props `headKind`, `headAction`,
`breadcrumbLabel` and `tabsLabel` pass through to the head, whose defaults stand
for those not given. Its slots `head-visual`, `head-meta`, `head-badges` and
`head-description` reach the head only when given, so a section keeps the
head's own icon and lead. The optional `head-skeleton-visual` slot reaches
`skeleton-visual` only when supplied. `headKind` never opts a page in;
before the answer it only puts the page on the head's skeleton instead of the
legacy one.

React's `HilosAdminPage` does the same with the props `headKind`,
`headAction`, `breadcrumbLabel`, `tabsLabel` and `headTitleClass`, which it
passes to `HilosPageHead` as `titleClass`, and the `ReactNode` props
`headVisual`, `headMeta`, `headBadges` and `headDescription`, which reach the
head as `visual`, `meta`, `badges` and `description`: omitted keeps the
head's default, `null` turns it off. Its optional
`headSkeletonVisual?: ReactNode` reaches the head as `skeletonVisual` and
replaces only the picture while the existing skeleton is shown. With a valid
`pageHeadOwner` it draws only
the shared head, with no heading, lead or child cards of its own. Its heading
id and the admin view mode are provided by context around either head, and
`headKind` before the answer picks the head's skeleton instead of the legacy
one, as in Vue.

Angular's `HilosAdminPage` does the same with the inputs `headKind`,
`headAction`, `headTitleClass`, `breadcrumbLabel` and `tabsLabel`, and the projected templates
`#headVisual`, `#headMeta`, `#headBadges` and `#headDescription`, which it reads
with `contentChild` and passes to the head as `visual`, `meta`, `badges` and
`description`; `headTitleClass` passes through as `titleClass`, and omitting it
keeps the head's default h1 classes. A template the page does not declare keeps
the head's default.
With a valid `pageHeadOwner` it draws only the shared head, with no heading,
lead or child cards of its own; an answer without an owner keeps the legacy
branch, and the head inputs and templates are ignored there. Its heading id and
the admin view mode are provided as `providers` of the shell around either
head, and `headKind` before the answer picks the head's skeleton instead of the
legacy one, as in Vue.

The head's `data-id`s are `hilos-page-head`, `hilos-page-head-block`,
`hilos-page-head-title`, `hilos-page-head-action`, `hilos-page-head-skeleton`,
`hilos-page-tabs` and `hilos-page-tab-<page>`, beside the breadcrumb's
`hilos-breadcrumb` and `hilos-breadcrumb-<page>`. The country block adds
`country-head-tile`, `country-head-code`, `country-head-own` and
`country-head-description`. The React and Angular heads and countries draw the
same `data-id`s. Each kit reads them in the same country specs of its demo —
`binance-btc-tracker` (Vue), `file-gallery-manager` (React) and `preferans`
(Angular): `country.life` in `i18n-country.spec.ts` and `country-names.life` in
`i18n-country-names.spec.ts` check the head, trail and row through
`expectCountryPageHead` in `framework/frontend/e2e/i18n.ts`, and
`country-names.life` also covers the live name in two windows and the head's
title when names are deleted. All four country-block `data-id`s are read by the
country page unit tests of all three kits
(`framework/frontend/vue/src/admin/i18n/details/HilosI18nCountryPage.test.ts`
and `HilosI18nCountryNamesPage.test.ts`,
`framework/frontend/react/test/HilosI18nCountryPage.test.tsx` and
`HilosI18nCountryNamesPage.test.tsx`,
`framework/frontend/angular/test/HilosI18nCountryPage.test.ts` and
`HilosI18nCountryNamesPage.test.ts`).

The implementing leaf clears only the markers for behavior it lands, in the
same commit, following [rule-authoring.md](../rule-authoring.md#a-rule-written-ahead-of-its-code).
Landing Vue alone does not clear the React or Angular markers. Future API
exports, catalog and wire keys, constants, component props/slots and `data-id`
values belong to the owning code leaves' interviews. Implementing a gated
contract still follows [agents.md](../../../agents.md).

### Profile owner and row

The framework catalog declares `hilos_profile` as an entity owner with
`pageHead=true`, breadcrumb `Profile`, and no Dashboard parent. It is the only
outside-admin root the shared resolver treats as a row owner; `TopologyValidator`
uses that same `rowOwnerOf()` boundary, so another outside-admin root cannot
opt into a head. The profile row follows the merged catalog depth first:
Overview, Ways to sign in, Notifications, Sessions, Devices, Security,
Agreements, Revision history, Your data. Revision history is a non-entity
descendant of Agreements and stays in the same row; a nested entity starts its
own row. The backend includes only pages the project serves and that apply to
the current owner's route params; the clients also drop tabs without a route.
`AbstractPage::withPageIdentity()` adds the profile owner, breadcrumb and row to
that page's existing `page_response`. Direct project children follow the
framework entries in merged catalog order.
When a project serves Notifications without the Profile root, the reply still
names Profile as owner, omits the unavailable Overview tab, and hides the row
because Notifications is the only link.

### Profile subscription and head API

Every framework profile page extends `AbstractHilosProfileSectionPage`, which
holds its address: the agent of the person behind the connection
([What a subscription reads](instance-owners.md#what-a-subscription-reads)).
Its final `buildPagePayload()` resolves the authenticated acting user and
combines the common `profilePhoto` feature flag and `secondFactor` snapshot with
the page's `buildProfilePagePayload()` contribution through
`PagePayload::over()`. The required `HilosProfileIdentitiesBrowserList` supplies
`profileIdentities` in that same initial `page_response`. The socket master
binds the existing `SecondFactorGroup` to the opening of a section served by its
person; the final `onSubscribeAfterResponse()` joins that group only for a
section at a shared agent, and no demo registers such a section. For both it
then calls the protected `onProfileSubscribeAfterResponse()` hook, so project
overrides keep the common snapshot and membership. The Security page does not
build a second copy of the second-factor state. These hooks add no action
request, signal, DTO, or response envelope.

The Overview keeps its own account-deletion state, `AccountDeletionGroup`, and
`HilosProfileTimeZones` list. Its body retains Account, the name and verified
email rows, Theme, Time zone, and the deletion danger zone. Sessions, devices,
notifications, agreements, and data export keep their own lists, payloads and
actions. The Overview no longer builds Sections or summary listeners, reads
session/device counts or summary lists, or joins notification, agreement, and
export sources for summaries.

`@hilos/core/base` exports
`createHilosProfileHeadStore(context, name?)` and `HilosProfileHeadStore` from
one implementation. The required `HilosProfilePageContext` carries the
connection, scopes, and tracked actions. The store's readonly signals expose
the session name, photo and feature flag, verified email, passkey-only state,
hidden sections, and current page identity. Its default name is
`sessionUserName(scopes)`; the Overview passes the project's `binding.name`.
The store binds that name to `HilosPages.PROFILE`, owns the existing
second-factor listener, and has restartable `start()` / `dispose()` lifecycle.
`claimNameBinding(): void` rebinds the live name while the store is started; it
changes only that binding, leaves its disposer with the same store, and does not
restart the second-factor listener. It is a no-op before `start()` and after
`dispose()`, which releases the current binding. `start()` and `dispose()` remain
restartable and idempotent. Like `bindPageInstanceName`, the binding is
latest-producer-wins and does not automatically restore an earlier name.
Identity is absent until the current page answer arrives, and its tabs filter
the Security page only while second-factor verification is disabled with no
authenticator or pending reset.

Each SDK exports `HilosProfileHead` from its `/base` entry;
React also exports `HilosProfileHeadProps`. The component requires
`context: HilosProfilePageContext` and accepts an optional borrowed
`HilosProfileHeadStore`. Without a store it creates and owns the store's
lifecycle; with the Overview's store it leaves that lifecycle to the root. Each
mount owns its existing profile-photo flow, and React creates a fresh flow for
each StrictMode effect setup. The component presents the existing
`HilosPageHead` as an entity: the name is its only `h1`, the `lg` avatar opens
the existing `HilosProfilePhoto` flow when enabled, and the description shows
the passkey-only warning or verified email. It uses the server's current page
identity and the exact current page key for the `Profile pages` row, then lets
the router omit pages without a client route.

`HilosProfileNotificationsPage` also receives the actions in its required page
context for the shared head. The standalone core
`HilosProfileNotificationsContext` and
`startHilosNotificationPreferences()` remain connection-and-scopes APIs. The
project extension is exercised with the test-only
`project_profile_example` page at `/profile/example`; it is not a product route
or a new business section.

## Not In This Phase

HIL-1598 changes documentation only. HIL-1599 through HIL-1605 own the product
implementation; HIL-1606 owns the epic's e2e work. Other owners' redraws, country
Overview tiles and their contents, and catalog translations are separate work.
React and Angular's User redraws are also separate work.
The local public-page presentation through `HilosStaticPage` is implemented
across the three kits; it does not add server catalog adoption. The Terms and
Privacy history pages are separate ordinary public routes.
The Profile owner and its served pages now use the shared head in Vue, React,
and Angular. Other project-page redraws, including their server adoption,
remain Phase 2. The public Terms and Privacy history page keys, route declarations and
history views are implemented. Those routes do not expand the footer
prerender set. LICENSE content remains HIL-1610; its Dependencies view is a
separate public page and does not expand the footer prerender set.
Mockup examples do not activate those changes. Own deletion and redirect
behavior are not decided by this document.
