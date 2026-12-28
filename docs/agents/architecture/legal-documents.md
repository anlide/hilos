# Legal Documents

Read this before declaring a legal revision, reading a person's coverage or
recording what they accepted. The framework's model lives in
[`Legal/`](../../../framework/backend/Legal/LegalCatalogResolver.php); the
installation binds its `LEGAL_CATALOG` provider on its Hilos facade.

A document (`terms` or `privacy`) declares revisions in order. Each revision
adopts one version of that document's Hilos standard set and may replace its
clauses with project deviations. Composition preserves the adopted set's order
and keeps the standard beside each deviation. Published revisions and their
text files remain available: a stored acceptance names exactly one of them. A
new project starts each document with one revision dated the day it is
launched, carrying every deviation that holds from that day. It does not copy
the revisions of the project it was modeled on: a history older than the
project publishes promises it never kept. `LegalCatalogResolver` validates the
entire catalog on first access; an absent catalog publishes no documents.

A deviation is also a switch of the framework's own recording: a current privacy
revision deviating from `standard.access_log` or `standard.session_data` turns
off the access log or the address a session keeps ([access-log.md](access-log.md)).
An installation declaring `HilosFeature::ANALYTICS` must also have a current
Privacy revision with an explicit deviation from `standard.deletion`. Startup
and collector initialization refuse analytics without it. This deviation is the
project's declaration of collection, retention and what remains after account
deletion; the framework checks that it exists, not the meaning of its prose.
Do not use `standard.access_log` for this declaration: that clause switches off
the separate access log. A project that also disables that log, like chat,
declares both deviations and keeps its older revisions available to people who
accepted them.

## Current text and deadlines

The last declared revision is current as soon as it is published. Its
`effectiveOn` is a deadline for people holding earlier revisions, not a switch
that postpones the current text. An editorial revision takes effect on its
publication date and preserves existing coverage. A substantial revision opens
a new acceptance requirement with its own deadline.

Declarations refuse an effective date before publication, an editorial revision
whose effective date differs from publication, and publication dates that move
backward in declaration order. The earlier structural checks still hold,
including the significance floor when adopting a newer standard set.

`LegalStandingResolver::standingOf()` takes the server calendar date explicitly.
Its held revision is the latest declared revision among the person's recorded
acceptances; an unknown revision id is ignored. Declaration order, not the
acceptance timestamp, decides which revision is held.

| State | Meaning |
|---|---|
| `none` | No acceptance names a currently declared revision. |
| `covered` | No substantial revision follows the held revision. Editorial changes preserve coverage. |
| `window` | Substantial revisions follow it, and today precedes the nearest of their effective dates. |
| `lapsed` | Today is on or after that nearest date. |

The deadline is the minimum outstanding substantial effective date. Publishing
another revision does not extend an earlier deadline. This calculation reports
coverage only; enforcement, re-consent, and the treatment of accounts without
acceptances belong to their consuming flows. The enforcement — the freeze of a
person past a deadline — is [account-standing.md](account-standing.md); the
screen that asks the person to decide is [Re-consent](#re-consent) below.

## Recording an acceptance

Use the users library's public `legalAcceptanceCommands()` factory. Its
[`LegalAcceptanceCommands`](../../../framework/backend/Auth/Library/Command/LegalAcceptanceCommands.php)
is the single orchestration entry for registration and re-consent:

- `record($userId, $revisionIdsByDocument)` participates in the caller's
  transaction. It neither starts nor commits one, and publishes no state.
- `accept($userId, $revisionIdsByDocument)` owns a transaction for the entire
  document-to-revision map, rolls back on a Hilos failure, then publishes state.
- `acceptCurrent($acceptKey, $revisionIdsByDocument)` is re-consent's entry: it
  checks that the named revisions are the ones in force and calls `accept()`
  ([Re-consent](#re-consent)).
- `publishState($userId)` sends the committed projection to
  `hilos_legal_agreements:<userId>`. A caller of `record()` publishes only after
  its outer transaction commits.

The framework never nests a transaction
([../orm/transactions.md](../orm/transactions.md)). Registration uses `record()`
inside its existing transaction; it must not call `accept()` there. Both paths record the exact
named declared revisions, never silently substitute the newest ones. An
undeclared document or revision is a programming error at this internal entry.

`hilos_legal_acceptance` stores `user_id`, `document`, `revision_id` and the
server's `accepted_at`, with an auto-increment `id` and a unique key over the
person/document/revision. Repeating a recorded acceptance returns its original
row and timestamp. There are no item actions: a stored acceptance is immutable.
The users library claims `Add` only and creates these acceptances. The person's
agent removes the person's acceptances in its owner-local erasure part. HIL-1952
retired the sessions library's borrowed erasure `Remove`.
The only other removal is test-only: `test:legal:hold <userId> <document> <revisionId>` (HIL-324)
first records the named acceptance if missing, in the users library's own
transaction without publishing state, then asks the personal owner to remove
acceptances declared after it. The held acceptance is present throughout the
removal, so a hold to an earlier revision cannot briefly lift an existing freeze. On the
owner's success the library rereads the document's rows: if the named acceptance
is missing or a later declared one remains, another hold crossed this one and
the command asks for a retry without publishing. This check, the fresh freeze
verdict, standing and the complete legal-state projection use one local read
transaction on the acceptance rows' connection. It prepares every result before
commit, then publishes that prepared projection and answers the command; window,
lapse, and freeze follow by calculation from the same acceptance snapshot.
An owner's refusal or a failed finish leaves the prepared acceptance in place
without explicit publication; a new attempt starts from those rows. Merging
accounts leaves those rows with the account that gave the acceptance.

A person's [data copy](data-export.md) carries every acceptance, including
revisions the catalog no longer declares. The profile projection omits those
old revisions.

## Consent at registration

The public `hilos_legal_consent` action on the users library accepts `{}` and
replies with `{form, documents, unpublishedMessage, revisedMessage}`. Both
messages are required server-authored words for the consent surface and its
admin preview; a failed action's own message is preserved through legal catches
([the refusal-copy rule](../frontend/wire-protocol.md#a-failure-reason-is-a-domain-sentence-never-an-engine-message)).
`form` is `checkbox` or `line`, read from `legal.consent_form`. Each document
supplies its `document` key, current `revision` and composed `clauses` in the
shared `LegalWire` shapes. The last declared revision is current even when its
acceptance deadline is in the future. The action is declared reading
(`AbstractUsersLibraryAgent::READING_ACTIONS`), open in every look-only state,
and is not an authentication or secret-guessing door.

The first email, phone or magic-link send carries `acceptedRevisions`, a map
from each declared document to the exact revision shown. Both actions of the
addressless passkey door carry it too. An unknown address is checked before
it is reserved or a code is minted; an existing account needs no consent to
sign in. An installation with registration but no documents refuses registration.

A provider's first sign-in (HIL-1235) stops before account creation and ends its
OAuth trip with `consent_required` and an `accountToken`. This signed, session-bound
token carries the provider, subject, optional address, and name for 30 minutes;
the server stores no pending account. The tab submits
`hilos_oauth_create_account` with `{accountToken, acceptedRevisions}` and an
optional `provider` string as a catalog-label hint for an invalid proof's
message. The signed `accountToken` remains the authority. The server
checks the token, whether the provider is open, whether the provider identity
already belongs to an account, whether its address became somebody else's, and
then the current revisions, in that order. A known provider identity signs in
without new acceptances. For a new identity, the user, OAuth and optional
magic-link identities, and both acceptance records land in one transaction,
without an address hold. A failed landing rolls them all back.

| Refusal | Surface behavior |
|---|---|
| `consent_required` | Return to consent, without an error sentence |
| `consent_revised` | Reload current documents, clear the checkbox and explain that the terms changed |
| `terms_unpublished` | Explain that the project has not published terms; creating an account stays unavailable |
| `oauth_sign_in_expired` | Return to the identifier field and show the server message asking for another provider sign-in, with its provider name |

The phone owner reports these same codes on the closing send-progress row and
finishes the operation before minting or delivering a code.

`hilos_registration_reservation.accepted_revisions` stores the map while the
address is held. A re-send at a live hold omits the map and reuses that hold's
acceptance. A renewal after the hold died is the tab's first send again and
carries the map the tab holds: from its own consent step, or from
`acceptedRevisions` on the pending registration step in the handshake or
session-state frame, read off the live hold. A renewal without a map returns
to consent. Another browser's map cannot authorize
a first send. A proof landing without its own live hold can use the newest
live hold carrying acceptance on that address, ordered by `created_at DESC,
id DESC`, before any other hold is removed. Without acceptance, landing
returns to consent and creates no account.

Immediately after `createUser()`, the landing calls `record()` in that same
transaction. A failure rolls back both account and acceptances. A revision
published after the first send does not replace what the person accepted;
re-consent owns the subsequent gap. Registration publishes no personal
agreement state because the new person has no profile subscribers yet.

All three SDK shells use `HilosLegalConsent` for the live step and the admin
preview on `/hilos/legal/document/{documentKey}`. They fold the standard across
both documents and show the deviations with their standard statements. Full text
comes from the same answer and opens inside the card. Each entry loads again;
a reconnect refreshes the revisions while keeping the form choice of this
visit. Replies from an abandoned step or closed preview are ignored. The
checkbox is never preselected and is not rendered before its text arrives.

## Re-consent

A person holding a revision a substantial one has followed decides on it on
one screen (HIL-500): a document whose standing is `window` or `lapsed`. A
person with no acceptance (`none`) is never asked; an editorial revision keeps
coverage and so never raises the screen. Both documents that moved share one
screen, a section each, and one acceptance takes them all.

**What a tab knows without asking.** The account standing carries `window` —
`[{document, deadline}]`, the documents whose deadline is still ahead, whatever
the refusal setting says — beside `lapsed` of the same shape
([account-standing.md](account-standing.md)). The shell decides the rest from
those two lists and the freeze flag: something is due while a document is in
its window or lapsed and the person is not frozen, not blocked and not under a
takeover; lapsed and not frozen is the `remind` setting at work.

**When the screen stands.**

- The window rises by itself on a sign-in in this tab only: the session moving
  from nobody to a person after the tab's first frame. The first frame of a tab
  opened on a live sign-in is where counting starts, a takeover starting or
  stopping is no entrance, and nothing that changes mid-work raises it. A
  registration accepts the revisions in force and so never has anything due.
- A yellow document icon sits right after the shell's user region while
  something is due; it names the days left to the nearest deadline ("The terms
  have changed — 9 days left to decide", whole days rounded up and never below
  one) or asks to review when only lapsed documents wait, and opens the window.
- Frozen, the same screen stands in the content's place on every page but those
  the freeze leaves open (`HILOS_FROZEN_OPEN_PAGES`), after the "Access closed"
  card and before the content.

**The three buttons.** Accept records the revisions in force of every document
shown; an acceptance refused after the window closed reaches the person as a
toast in the words of its plate, and the next opening starts clean. Later
closes the window and records nothing — the icon stays. A page change
([rules-and-violations.md](../frontend/rules-and-violations.md), section E),
the tab leaving the page among them, closes it as Later does; the window a
sign-in raises is a new opening and stands. "I do not
accept" records nothing either: it opens a step saying what follows (under
`freeze` the day the product closes, under `remind` that nothing changes) with
the ways to the data copy and to account deletion. A refusal is recorded
nowhere, and silence is never acceptance. The freeze screen offers Accept only,
with the exits as actions: the data copy, "Keep my account" while a deletion is
scheduled, and sign-out. Under a takeover the window and the icon are absent,
the freeze screen stands without Accept and "Keep my account", and says that
only the person can accept. A plaque above the header names the signed-in
person — name from the session immediately, below it the confirmed address
from the content reply (so while content is loading or failed, only the name
shows), and "Not you? Sign out". Under a takeover the plaque shows only the
name without "Not you?", and the server provides no address. The address
resolution follows the same rule as the "Access closed" card.

**The three actions** — all users-library `AGENT_ACTIONS`:

| Action | Payload → reply | Reach |
|---|---|---|
| `hilos_legal_reconsent` | `{}` → `{refusal, documents: [{document, standing, deadline, held, current, changes, clauses}], identifier}` — every document in its window or lapsed, in declaration order; identifier is the account's confirmed address (email, else phone) or null, null under impersonation | signed in (`AUTH_ACTIONS`), reading (`READING_ACTIONS`) |
| `hilos_legal_accept` | `{acceptedRevisions: {document: revisionId}}` → tracked reply without a body | signed in, open while frozen |
| `hilos_legal_reconsent_preview` | `{document}` → `{document, standing, deadline, held, current, changes, clauses}` | public, reading (`READING_ACTIONS`), like the consent read |

`LegalReconsentProjector` builds both replies: `held`, `current` and `changes`
are the `LegalWire` revision and change shapes, `clauses` the composed clauses
of the revision in force. A faulty catalog answers with no documents, the verdict
the standing gives it.

`LegalAcceptanceCommands::acceptCurrent()` refuses under impersonation
(`StepUpMessages::IMPERSONATED` — an acceptance in someone else's hands is a
forged record of consent), for an empty set, for a document the installation
does not declare, and for a revision that is no longer the one in force
(`AuthMessages::CONSENT_REVISED`: the screen reads its content again and asks
once more). Nothing is written until every document passes. No signal of its
own follows: the acceptance's write drops the remembered verdict in every
process, and the sessions library's tick sends the new frame and re-decides the
open pages when the freeze moved ([account-standing.md](account-standing.md)).

**The preview.** The document page of the admin section opens the same screen
read-only, as a holder of the previous revision sees it today: the standing
(`window`, `lapsed`, or `covered` when the revision in force is editorial) and
the changes previous → in force. The first revision has nothing before it: the
standing and `held` are null, and the preview shows a line instead of the
screen.

## Comparison and provenance

`LegalRevisionComparison::between()` compares an earlier declaration with a
later declaration of the same document. Reversed or equal revisions are
refused. It compares effective text, statement, source and deviation direction;
a standard changing under an unchanged deviation does not change the effective
clause. Results are changed, added or removed clauses only, in the newer set's
order, followed by removed clauses in the older set's order. Each result keeps
both effective sides and the standard statement that names the clause.

Revision provenance is `first`, `standard` when its adopted set version rose,
or `project` otherwise. `LegalWire` serializes revision metadata, composed
clauses and differences consistently for all consumers.

## Profile delivery

The authenticated agreements page supplies lightweight `legalAgreements` and
its `legalAgreementTexts` in the subscription response. The text section holds
the current text, a distinct held text when needed, and their differences.
The authenticated revision-history page supplies `legalAgreements` plus
`legalRevisions`; its text and predecessor comparison are read-only action
replies when a person opens a dialog. All three SDK layers use the same core
schemas and reader; a closed or superseded dialog ignores a late reply.

Wherever `/profile/agreements` and `/profile/agreements/history` name the
person's address, the person's own agent serves them (`hilos_user` /
`SESSION_USER`, with `hilos_users_library` as the guest fallback). Today that is
every demo that registers them: Agreements in chat (HIL-2707), pmd,
concert-tickets and polls (HIL-2713), Revision history in chat (HIL-2708) and
polls (HIL-2713). Each reply reads the complete acceptance set once through
`AbstractUserAgent::profileLegalAcceptances()` and projects `legalAgreements`
against the current catalog and one `LegalStandingResolver::today()` date.
An admission refusal fails the whole reply. Agreements uses the same rows
and date to build `legalAgreementTexts`. Revision history pairs the person's
marks with the shared `legalRevisions` catalog. The history tab's live
subscription routes its text and comparison requests to the serving agent.

Both pages then leave `LegalAgreementsGroup` unjoined while still inheriting
the common `secondFactor` snapshot from `AbstractHilosProfileSectionPage`,
with `SecondFactorGroup` bound to the admitted page opening on the socket
master. Their `observesPersonChange()` names `legalAcceptances`, and
`BrowserContext::observesPersonPageChange()` picks the facts of the current
subscribed owner, including facts naming that owner in the previous row,
collection clears and facts with no named owner. `BrowserContext` re-sends one
complete `page_response` per affected active tab in the flush. The owner reloads
the acceptances when the change invalidates their completeness in memory.

A page without the person's address stays at its project's shared agent; no
demo registers such a legal profile page today. There `/profile/agreements` keeps
`LegalAgreementsProjector::stateFor()` and `textsFor()` and joins
`LegalAgreementsGroup` after the answer so its state signal updates the open
view. On such a shared-agent agreements page, a changed held or current
revision asks for a fresh answer of that same page subscription; the previous
state/text pair stays together until that complete answer arrives, so a
lightweight group frame cannot relabel old clauses as the text of a newly
accepted revision. A shared-agent `/profile/agreements/history` also uses
`stateFor()` alongside the shared `revisions()` catalog and updates the
marks through the group. The public `/terms`, `/privacy` and their history
pages keep their collection-backed reads and group updates.
Records naming undeclared revisions are omitted from the public projection.
A project with no catalog receives `documents: []`.

The two profile routes are `/profile/agreements` and
`/profile/agreements/history`. The profile supplies no browser action to
accept a revision; registration and re-consent call the command entry above.

## Public Terms and Privacy pages

The bodies of `/terms` (`AbstractHilosTermsPage`, the SDK's `HilosTermsPage`)
and `/privacy` (`AbstractHilosPrivacyPage`, the SDK's `HilosPrivacyPage`) use the
current revision composed from the project's legal catalog. The project supplies
an optional introduction; the legal reader comes first, the introduction follows
it, and the catalog text follows the introduction. The Terms revision history
has its own page at `/terms/history`. Privacy's history has its own page at
`/privacy/history`; the browser erase block remains after the policy
text on `/privacy`. A project that declares no document, or whose catalog is
faulty, gets a null document section and the page's unpublished line.

The copyright mark uses the first revision's `publishedOn` as the creation day
and the displayed revision's `publishedOn` as the modification day. An
unpublished page supplies no copyright dates.

The history pages use ordinary page subscriptions and the existing public
document projection. Their `page_response` carries `legalTerms` or
`legalPrivacy`, the first native viewport window for `hilosTermsHistory` or
`hilosPrivacyHistory`, and the signed-in reader's existing `legalAgreements`
projection when that document is available. Guests, signed-in readers, frozen
readers and readers in an impersonated session can open either history. Each
table row carries public revision metadata in the `slots.revision` wire slot,
with no personal acceptance rows or aggregate counts. Core derives each row's
in-force and accepted marks from the document and agreement projections for the
current reader.

The `/terms` and `/privacy` document routes are public and use their own page
subscriptions. Privacy declares
`HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_PRIVACY`
(`subscription_page_hilos_privacy`) in `BROWSER[BrowserConfigKey::SIGNAL]` and
answers in the existing `page_response` with `page: 'hilos_privacy'`,
`params: {}`, and `data`. It has no companion subscription signal or first-render
request. The acting reader comes from the server's
`resolveActionUserId($acceptKey)`, not a client-supplied id.

The Terms page and its history page send `legalTerms` to everyone: `current`,
its composed `clauses`, all declared `revisions` in declaration order, and
`changes` — the comparison of the held revision with the revision in force when
they differ, otherwise `null`. The whole section is `null` without Terms.
Privacy and its history page likewise always include `data.legalPrivacy`: it is
`null` without a published, readable Privacy policy; otherwise it has `current`,
`clauses`, `revisions`, and `changes` in the same `LegalWire` shapes. `current`
carries `revisionId`, `publishedOn`, `effectiveOn`, `significance`, `setVersion`,
and `deviationCount`; `publishedOn` and `effectiveOn` are `YYYY-MM-DD` dates.
Clause rows carry
`clauseKey`, `standardStatement`, `source`, `statement`, `text`, and `direction`.
Privacy revisions add `origin` (`first`, `project`, or `standard`) and nullable
`previousSetVersion` to the revision metadata and stay in declaration order. Its
`changes` is `null` unless the signed-in reader's held revision differs from the
one in force; then it carries `fromRevisionId`, `toRevisionId`, and changed,
added or removed rows `{clauseKey, title, kind, before, after}`. Each non-null
side carries `source`, `statement`, `text`, and `direction`.

With a signed-in reader and a non-null document section, the page answer also
includes the existing `legalAgreements` projection:
`{documents: [{document, current, held, acceptedAt, accepted, standing, deadline}]}`.
Each `accepted` row is `{revisionId, acceptedAt}`. `acceptedAt` values are epoch
milliseconds; `deadline` is a `YYYY-MM-DD` date. The signed-in reader joins
`LegalAgreementsGroup` after the answer on each of the four page subscriptions.
Guests and readers without a published document do not receive this section.

A history revision opens through the existing public read for its document,
`hilos_terms_revision_text` (`{document: 'terms', revisionId}`), replying in the
shape of `hilos_legal_revision_text`. Privacy has its own public read,
`hilos_privacy_revision_text`, declared in `READING_ACTIONS` and available to a
guest. `PrivacyRevisionTextActionDTO` accepts
`{document: 'privacy', revisionId}`; the reply is the existing
`LegalRevisionTextReplyDTO` shape `{document, revisionId, clauses}` in the
action ACK. An unsupported document or unknown revision raises
`ValidationException` with `Unknown legal document` or `Unknown legal revision`.
The history pages declare no actions or reading actions; their view uses these
existing public reads to fill a read-only revision dialog. The history pages do
not offer acceptance or comparison.

On `/terms` and `/privacy`, acceptance uses the existing `hilos_legal_accept`
action with only the current revision shown on that page: Terms sends
`{acceptedRevisions: {terms: revisionId}}`, and Privacy sends
`{acceptedRevisions: {privacy: revisionId}}`. Under a takeover each page shows
the reader's state and offers no acceptance; the history pages remain read-only.
A person with no acceptance on record is shown the revision in force and asked
nothing.

Each of the four page subscriptions asks for its whole answer again when a group
frame moves that document's held or current revision, the acting person in the
tab changes (sign-in, sign-out, or a takeover starting or ending), or its
acceptance lands or is refused. A frame about the other document alone does not
make this page request a new page answer. Until its own answer arrives, each
page keeps the coherent document answer it already showed. A change of rights
does not answer a public page again
([page-access-control.md](page-access-control.md), "Pages a rights change cannot
move are skipped").

The prerendered `/terms` and `/privacy` footer files carry their legal loading
states, not catalog text: the catalog lives on the server and the frontend build
does not read it ([build-and-docker.md](../frontend/build-and-docker.md), *SSG
and the public surface*). This note describes those footer files, not the
separate history routes.

## Admin section

The `Legal` section under People is closed by `ADMIN`. Activate it by
registering the project's Legal pages and table bindings, providing a subclass
of `AbstractHilosLegalAgent`, registering the `legal_export` directory
(`FsContext::LEGAL_EXPORT`, `DirectoryScope::CLUSTER`) and the
`hilos_legal_acceptance_export` table, and listing the agent in the project's
system bootstrap; there is no `HilosFeature` case for this section.
The start refuses a project that registers the agent and no `legal_export`
directory. The project also hands `/_hilos/legal-acceptances-export` to the
daemon wherever its page is served: nginx in test and production (a
`location =` for the address and the internal location over the
`legal_export` volume), and the dev server's proxy on the local stand, as for
`/_hilos/data-export` (`vite.config.ts` in chat and tasks, `proxy.conf.json` in
polls). Chat, tasks and polls provide these export bindings. The framework owns
the pages, projections, settings rules and SDK views. The Document redraw and
its three new tabs are connected in Chat/Vue, Tasks/React, and Polls/Angular.
The project also supplies person names and name searches to
`AbstractHilosLegalAcceptancesTable`.

The shared route registry declares `hilos_legal_documents` at
`/hilos/legal/documents` (`admin=true`, no params), `hilos_legal_document` at
`/hilos/legal/document/{documentKey}` (`admin=true`, `documentKey: string`),
and its three tabs `hilos_legal_document_set` at
`/hilos/legal/document/{documentKey}/set`, `hilos_legal_document_deviations` at
`/hilos/legal/document/{documentKey}/deviations`, and
`hilos_legal_document_revisions` at
`/hilos/legal/document/{documentKey}/revisions` (each `admin=true`,
`documentKey: string`). `hilos_legal_revision` remains at
`/hilos/legal/document/{documentKey}/revision/{revisionId}` (`admin=true`,
`documentKey: string`, `revisionId: string`), and `hilos_legal_revision_text`
is at `/hilos/legal/document/{documentKey}/revision/{revisionId}/text` (also
`admin=true` with those two string params). Text uses its own
`subscription_page_hilos_legal_revision_text` browser signal; the existing
profile-history `hilos_legal_revision_text` read action and
`LegalRevisionTextActionDTO` are unchanged. The former entity paths
`/hilos/legal/{documentKey}` and
`/hilos/legal/{documentKey}/{revisionId}` are unsupported and have no alias or
redirect. The `documentKey` space remains open to historical keys, including
`documents`, `acceptances`, and `settings` when explicitly prefixed; the static
pages keep their own routes.

| Route | Contents |
|---|---|
| `/hilos/legal` | Overview, declared-document summary and four catalog checks |
| `/hilos/legal/documents` | Searchable document coverage table |
| `/hilos/legal/document/{documentKey}` | Overview: sources, coverage counts, newer-set warning and two read-only previews |
| `/hilos/legal/document/{documentKey}/set` | Adopted standard clauses |
| `/hilos/legal/document/{documentKey}/deviations` | Project deviations of the last declared revision |
| `/hilos/legal/document/{documentKey}/revisions` | Searchable and sortable revision history |
| `/hilos/legal/document/{documentKey}/revision/{revisionId}` | Revision Overview: predecessor comparison and exact acceptance count |
| `/hilos/legal/document/{documentKey}/revision/{revisionId}/text` | Assembled text of the requested declared revision |
| `/hilos/legal/acceptances` | Immutable acceptance records, document/revision filters, person search and the export of what they show |
| `/hilos/legal/settings` | The two legal settings, edited in modals |

Chat connects ten backend Legal pages: the root Overview, Documents, Document
Overview, Standard set, Deviations, Revisions, Revision Overview, Revision
Text, Acceptances and Settings. The root binds Checks and Settings; Documents
binds the Documents and Settings tables. Document Overview binds only
`hilosLegalSettings`. On Documents and Document Overview, Settings is a hidden
carrier for the refusal-policy label of lapsed counts; no settings table is
drawn. Standard set binds `hilosLegalDocumentSet`, Deviations binds
`hilosLegalDocumentDeviations`, and Revisions binds `hilosLegalRevisions`.
Revision Overview reuses the last table with both document and revision filters
and alone draws the accepted-count summary. Revision Text has an empty
`PAGE_TABLES` binding.

Tasks (React) connects ten backend Legal pages: the root Overview, Documents,
Document Overview, Standard set, Deviations, Revisions, Revision Overview,
Revision Text, Acceptances and Settings. Its root binds Checks and Settings;
Documents binds the Documents and Settings tables. Document Overview binds only
`hilosLegalSettings`. On Documents and Document Overview, Settings is a hidden
carrier for the refusal-policy label of lapsed counts; no settings table is
drawn. Standard set binds `hilosLegalDocumentSet`, Deviations binds
`hilosLegalDocumentDeviations`, and Revisions binds `hilosLegalRevisions`. The
Revision Overview page reuses the last table with both document and revision
filters and alone draws the exact acceptance-count summary. Revision Text has
an empty `PAGE_TABLES` binding. Acceptances and Settings bind their own tables.

Polls (Angular) connects ten backend Legal pages: the root Overview, Documents,
Document Overview, Standard set, Deviations, Revisions, Revision Overview,
Revision Text, Acceptances and Settings. Its root binds Checks and Settings;
Documents binds the Documents and Settings tables. Document Overview binds only
`hilosLegalSettings`; on Documents and Document Overview, Settings is a hidden
carrier for the refusal-policy label of lapsed counts, and no settings table is
drawn. Standard set, Deviations and Revisions each bind their own table:
`hilosLegalDocumentSet`, `hilosLegalDocumentDeviations` and
`hilosLegalRevisions`. Revision Overview reuses the revisions table with both
document and revision filters and alone draws the exact acceptance-count
summary. Revision Text's `PAGE_TABLES` entry is `[]`; Acceptances and Settings
bind their own tables.
The React and Angular roots are the Overview: the declared-document
summary and the four checks without a document window, while the document
coverage table lives on its own Documents page.
Chat/Vue, Tasks/React and Polls/Angular connect Revision Text and opt Revision
into the shared entity head. All three SDKs export `HilosLegalRevisionTextPage`
through their public `/admin/legal` entries, and Text is built in all three
view layers.

Each of the four Document pages receives the common `legalDocument` projection,
page identity and its bound windows in the first ordinary `page_response`.
The list tables' `defaultFilter(PageRouteParams)` supplies the document scope,
plus the revision scope on the exact Revision route. The matching Legal
controllers consume that first window without an extra mount viewport request (see
[table-subscription.md](../frontend/table-subscription.md#the-first-window-reports-its-applied-filter)).
Chat/Vue's `HilosLegalDocumentPageShell` shares the entity head across the four
pages; `bindPageInstanceName` uses `hilosLegalDocumentLabel` and releases its
binding on unmount. The head's single `h1`, breadcrumb and document title use
that one name.

The first ordinary `page_response` for Revision Overview and Revision Text
carries page identity and the existing `legalRevision` field. For a declared
revision it holds the full projection; on catalog refusal it is null and the
refusal is carried in `legalCatalogRefusal`. Revision Overview also receives
its first exact `hilosLegalRevisions` window in that response; Text has no
table. The owner is Revision, with the Dashboard →
Legal → Documents → Document → Document
Revisions → Revision chain and the Overview / Text row. Chat/Vue, Tasks/React
and Polls/Angular use shared `HilosLegalRevisionPageShell` components, with
`bindPageInstanceName` in Vue and Angular and `usePageInstanceName()` in React.
They bind the Document name through
`hilosLegalDocumentLabel` and the Revision name as `Revision of <publishedOn>`
or, for a recorded-only revision, `Revision <revisionId>`. Those bindings are
active only for the current answered page with valid data and no catalog
refusal; the head, final breadcrumb and browser title use the same Revision
name, while the Document breadcrumb uses the shared Document name. The shells
release both bindings on departure or when the data is absent or malformed. No
extra action fetches the name, catalog or revision text. Both pages keep the
existing full `legalRevision` payload, including `clauses`, while only Text
renders the assembled text.

Document Overview shows `covered`, `window` and `lapsed`, the `newerSet` warning,
and read-only registration-consent and re-consent previews. Its source labels
are class strings from `StandardSetCatalog::class` and
`Hilos::legalCatalogClass()`, without filesystem paths or a catalog dump.
The three list tables live on their own tabs. Revisions searches revision ids
and publication dates and sorts by publication date, effective date or
`heldCount`, opening with newest publications first and undated recorded-only
rows last. Publication and effective dates remain `YYYY-MM-DD` calendar values.

The section writes no document or acceptance; the one thing it writes is an
administrator's export of acceptance records ("Export of acceptances" below).
Texts stay in code and a revision is published by deployment. Revision Overview
uses `HilosLegalChanges`; Revision Text uses `HilosLegalRevisionText`. Overview
keeps `clauses` in the shared payload for compatibility but does not display the
full text. Text composes the clauses of the requested declared revision,
including project deviations, rather than substituting the latest revision.

A recorded revision missing from the catalog still opens on Revision Overview
with a warning and its acceptance count, without invented revision dates or
set metadata. Its Text tab is hidden, and direct access to the Text route is
404 / `not_found` even when acceptance records exist. If the catalog itself
refuses, both pages carry the ordinary `legalCatalogRefusal`; the Text tab stays
available so a catalog failure is not mistaken for an undeclared revision.
An Overview request for a revision with neither a declaration nor acceptance
records is refused with `PageResourceNotFoundException` (404 / `not_found`).
A historical document with records opens without invented revision or set
metadata; its Standard set and Deviations windows are empty. Revision Overview
narrows `hilosLegalRevisions` by both `document` and `revision`: its count must
not depend on whether its row fits in the first history window. Its existing
`onSubscribeBeforeResponse()` preserves a reported descriptor only for that
document/revision scope, including its own reconnect; a list or another entity's
descriptor is discarded so the first window follows the exact route.
The four Document pages likewise discard list reports for another document
or an exact revision. A new mount reports the table's opening preset,
including when an active link opens the same page again; its rows, search,
order and paging then agree from the first answer. A reconnect with the same
controller keeps its live descriptor.
The existing server tick updates the Overview count without a reload. An
already-open historical revision reports zero when its last record is erased,
and distinguishes a refused count window from a loading one.

A `LegalException` from the catalog becomes `legalCatalogRefusal` on the root,
Documents, all four Document pages, Revision Overview and Revision Text. Bound
declaration tables answer empty windows; each affected page shows the refusal
rather than zero counts.
Acceptance history and settings remain usable.
A project without a catalog has no declared documents and no checks to show.

### Counts and checks

`LegalTally` folds two SQL histograms per document: distinct people by their
latest accepted **declared** revision, and acceptance records by revision.
`heldCounts()` selects declaration rank, not the timestamp of acceptance.
`LegalStandingResolver::standingOf()` depends on that held revision alone, so
PHP needs one entry per revision rather than one per person or acceptance.

- `covered` includes the current revision and editorially equivalent holdings.
- `window` counts holdings with an outstanding substantial revision whose
  nearest deadline is still ahead.
- `lapsed` counts holdings whose deadline has arrived. Its label is `Frozen`
  for `legal.refusal_after_deadline=freeze`, or `Past deadline` for `remind`.
  Above zero it links to the people list narrowed to that document,
  `/hilos/users/{documentKey}`; zero is plain text.
- A revision's `heldCount` counts people whose latest declared acceptance is
  that revision. For an undeclared revision it counts its records; the unique
  person/document/revision key makes that a count of people too.
- `acceptedCount` is the number of records for the exact revision, regardless
  of later acceptances. People with no recorded acceptance are outside these
  tallies, and the freeze does not reach them either (proposal P-448;
  [account-standing.md](account-standing.md)).

The four checks identify accepted revisions missing from code, substantial
non-first revisions with zero-length windows, newer framework standard sets,
and declared project deviations. A document with no deviations carries the
reminder that consent will say there are no differences. A deviation pointing
at a missing standard clause is a catalog refusal, not a fifth check.

The root's first ordinary `page_response` carries the compact `legalOverview`:
`documentCount` for declared documents, `documents` rows with separate `window`
and `lapsed` counts, and `newerSetCount` for documents with a newer framework
set. It contains no total of people across documents and does not
depend on the Documents table's search or viewport. Recorded-only keys appear
in the Documents table, not in this catalog-only summary. Settings, including
values hidden in admin view mode, are not part of `legalOverview`.

The standalone Documents table adds scalar `documentLabel` and nullable
`publishedOn` fields. Search matches the label or document key. Its five
single-field sort keys are label, publication date, covered, window and lapsed
counts. The default is `publishedOn DESC`, with null dates last and the row key
as the tie-breaker. A changed value in a shown row arrives live; a move or
removal follows the ordinary Apply gate. The table includes keys with recorded
acceptances even when they are no longer declared.

The section runs on its own cluster singleton, `hilos_legal`, started with the
node from the project's system bootstrap: an export's day must not wait for
somebody to open the section, and an order left preparing by a restart is built
again only by a running agent. Its daemon proxy requires a monopolistic worker:
whole-history SQL must not occupy the shared administration worker's tick.
The agent reads acceptance records; it is no writer of their content or
deletion. The users library creates them, and the personal-owner transition
for their test removal is specified above. The legal agent creates and writes
its own export orders in `legalAcceptanceExports`; moving acceptance deletion
does not give those executor rows to the personal agent.

`LegalAcceptanceChangeSubscriber` invalidates `LegalAdminAudience` on local and
remote acceptance changes. That process-local audience shares histograms and
projections across windows and coalesces changes until its next tick. On that
tick, each root or Document Overview subscriber gets one guarded
`resendPageWhole()` after coalesced acceptance changes or a date change, without
a duplicate window. Documents publishes its full set of row updates and removals
through `publishTableMutations()` and `aggregateMutations()`, within the ordinary
recovery, guard and masking path. Document Revisions uses the same mutation path
over its document scope, with ordinary pending/Apply behavior; it does not resend
the whole page for coverage counts that its body does not show. Standard set and
Deviations are not resent for those count changes.
When `LegalStandingResolver::today()` changes, the audience folds cached
histograms again without SQL. An acceptance-only audience does not read the
coverage histograms; a section with no viewers does no work. Settings rows use
the ordinary source-change fan-out, including the refusal-policy label on the
root, Documents and Document Overview. These deliveries reuse the existing
histogram cache and browser-delivery APIs, with no new SQL query, RT source,
agent or process.

### Acceptance windows and filter vocabulary

Acceptance windows come from SQL in `accepted_at DESC, id DESC` order. Only
the timestamp is sortable; reversing it also reverses the primary-key tie.
Keep both indexes with this declaration: `idx_legal_acceptance_accepted_at`
on `(accepted_at)`, and `idx_legal_acceptance_document_revision` on
`(document, revision_id, accepted_at)` for an exact document/revision window.
InnoDB supplies the primary-key suffix. The latter index also serves the
prefix read of distinct recorded document/revision pairs.

Do not build the filters from the current window: its 25 rows cannot name
all historical revisions. `revisionsOnRecord()` supplies the complete recorded
pairs independently of catalog validity. The catalog adds declared documents
with no records and orders their recorded revisions newest first; unknown
revisions follow in descending id order. Undeclared document keys follow the
catalog's documents in key order.

The page sends `HilosLegalAcceptanceFiltersSignalData` on
`subscription_page_hilos_legal_acceptances` before its `page_response`, through
the same subscription, without a client catalog request. The connection retains
that early frame for a view mounted later. The audience sends the vocabulary
again after an acceptance change only when its fingerprint differs. Answering
a new subscriber does not consume a broadcast owed to existing viewers. A date
change does not reread or resend filter options. Every vocabulary push rechecks
the current page access level and browser guards; a past subscription is not
authority to keep receiving data after rights are revoked.

Both a history row and an option carry `declared`: `true` for a declaration,
`false` for a record missing from code, `null` when the catalog refused and the
answer is unknown. Only `false` draws the missing-code mark. Changing the
document filter clears the revision filter in the same viewport request.
Rows, facet counts and pending changes otherwise follow the shared viewport
protocol; there is no legal-specific mutation path.

### Export of acceptances

An administrator takes the records the acceptances table shows away as a file
(HIL-1234): the records under the document filter, the revision filter and the
search of the moment of the order, all of them rather than the window, the whole
journal when nothing is filtered. It is an audit artefact - a table on a screen
is not something to hand to an auditor.

**The file.** One CSV, UTF-8 after a byte order mark (without it Excel reads the
file in the machine's code page and breaks every Cyrillic name), RFC 4180 with a
comma and CRLF, the header line in English:
`user_id,name,email,document,revision,in_code,accepted_at`. A line is a row of
the table: the project's name, the verified email (empty when there is none),
`in_code` `yes` / `no` / empty when the catalog refused, the moment in ISO 8601
with its offset, in the zone the server-text mode selects, with the
administrator who ordered the file as its recipient, not the people on the rows
([time-zones.md](time-zones.md)); the order is the table's, newest first. A
cell that starts with `=`, `+`, `-`, `@`, a tab or a carriage return gets an
apostrophe in front: a name is written by its person, and the administrator
opening the file must not run it.
Nothing under the filter makes a file of the header alone. The file is named
`legal-acceptances-<YYYY-MM-DD>.csv`, the date of readiness in the zone of
the file (`LegalAcceptancesCsv`).

**The order.** The page action `legal_acceptances_export` on
`hilos_legal_acceptances` carries `{document, revisionId, search}`, each a
string or null, held to 16, 32 and 200 characters. It is a page action, not an
agent action, so a viewer of the admin view mode is refused by the mode itself
(`view_mode`). The handler's first line is
`AskingAdministrator::confirmed($acceptKey, 'export_legal_acceptances')`: an
active administrator, not inside a takeover, with a live confirmation of the
operation ([step-up.md](step-up.md)). An administrator has one export: a new
order replaces a ready or failed one together with its file; an order while
one is preparing answers silently. A window standing on the confirmation step
closes without ordering once another tab of the same browser confirms the
operation, or Send again finds it confirmed: that tab orders (HIL-1330).

**The build.** `LegalAcceptancesExports` keeps the queue in
`hilos_legal_acceptance_export` (one row per administrator, `_pii` PURGE) and
builds one order at a time, in request order, in the agent's tick: the first
tick resolves the filters and the search once - names are searched by the
project once, through `exportScope()` - selects the zone by the server-text
mode for the administrator as recipient
(`TimeHelper::serverTextTimeZone($export->userId)`) and keeps it in the build,
so every part is written in it whatever changes meanwhile, and opens the file
with the mark and the header; every next tick appends at most 500 records read
by `exportChunk()` after the last record of the previous part, by
`(accepted_at, id)`, so records written after the build started do not enter. A part shorter than 500 finishes
the file: it is renamed from `.building.csv` to its random stored name, the row
turns `ready` with its size, record count and the IANA name of the zone in
`time_zone`, and expires a day later. Any failure removes what was written, records the reason in the agent's journal and
turns the row `failed` for the same day; the agent does not try again. A
restart builds a preparing order again from its first line and selects the zone again.

**Who learns.** The state of the administrator's own export - `{state,
document, revisionId, search, requestedAt, finishedAt, expiresAt, sizeBytes,
records}`, moments in server epoch milliseconds, or null - rides the page
response of the acceptances page as `legalAcceptancesExport`, and every change
is sent as `hilos_legal_acceptances_export_state` to each connection of that
administrator on the page. The signal is not prefixed `subscription_page_`: a
connection keeps frames of that prefix by type, and this one would replace the
filter vocabulary. A viewer gets neither. Ready and failed are also told as a
toast to the browser that ordered ([toasts.md](../frontend/toasts.md)), source
`Legal`, leading to `/hilos/legal/acceptances`; an order rebuilt after a
restart has no browser to tell.

**The download.** `GET /_hilos/legal-acceptances-export`, an address of the
legal agent ([agent-http-routes.md](agent-http-routes.md)), answers the file of
the administrator whose browser asks, by the session cookie or header and never
by a key in the address: no session or an expired one 401, a takeover or a
person who is not an active administrator 403, no ready export or an expired
one 404. The name is dated by `finishedAt` in the zone stored with the file; a
ready row with a null `time_zone` predates the column and is named in UTC, as
its bytes are. The body travels as `PrivateDownloadResponse` sends any private
attachment: through nginx when `HILOS_LEGAL_EXPORT_XACCEL_LOCATION` names the
internal location of the `legal_export` volume, otherwise as the daemon's own
body up to 4 MiB to a browser this node holds.

**The day and the erasure.** Ready and failed exports are kept a day after they
finish; the sweep runs at the agent's start and every hour, and removes the
files of the directory no ready export names. An erased account removes every
ready and failed export with its file and starts the export being built again
([account-deletion.md](account-deletion.md#the-erasure)): which person is in
which file is not known, and no copy on the server may outlive the records of an
erased account. The legal agent's participant step,
`LegalAcceptancesExports::eraseAccountPart()`, deletes the account's order and
every ready and failed export and records the counts
([account-operations.md](account-operations.md), *The legal export part*).
After commit, its existing build, sweep, state and file cleanup run in order;
the old holder forget frame is retired. Disk cleanup keeps its existing limits.
An administrator whose erasure has begun orders no new export. A file already
downloaded is out of reach.

### Settings

| Key | Values | Default |
|---|---|---|
| `legal.consent_form` | `checkbox`, `line` | `checkbox` |
| `legal.refusal_after_deadline` | `freeze`, `remind` | `freeze` |

Merge `LegalSettingsCatalog::getCatalog()` into the project's setting catalog.
A stored row is needed only when a value is edited; `LegalSettings` reads the
catalog default otherwise. `legal_setting_set` stays on the admin page and
hands the write to the settings library; the library validates the value and
returns `hilos_legal_setting_write_done`. The page refuses unrelated keys.

Every view uses `createHilosLegalSettingEdit` — the Legal factory over the core
row-edit session ([conflict-resolution.md](../frontend/conflict-resolution.md),
"The row-edit session") — on the focused setting row. A save stays unavailable
while unchanged, in flight, conflicting or deleted. Incoming changes update a
pristine draft, and a refused write keeps the modal and draft with its inline
error. Closing follows the tracked settings-owner reply; the table value
follows the DB source.

The Chat (Vue), Tasks (React) and Polls (Angular) Settings pages draw each of
the two setting rows as its own section, with the existing modal editor behind
it and no previews.

The consent-form value is consumed by registration. The refusal policy is
consumed by access enforcement, which freezes a person past a deadline under
`freeze` ([account-standing.md](account-standing.md)), and by this section, which
names the lapsed count with it. Re-consent — the freeze screen and its
acceptance — consumes it too ([Re-consent](#re-consent)). Neither setting
changes a revision's text or effective date.
