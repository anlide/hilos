# Instance Owners

Read this before adding an entity whose content several surfaces or people edit,
writing an edit into one person's content (or any instance with an owner), or
giving a library another write into one instance.

Three figures stand beside each other: the [library](entity-libraries.md) answers
for the entity's set, the instance owner writes one instance's content, and the
[table agent](table-agents.md) holds the surface a viewer reads over either one.
This document specifies the approach, not a description of code already built.
An unbuilt part carries the leaf that lands it; the ownership mechanism itself
is in [truth-source.md](truth-source.md).

## Core Rule

A top-level entity around which many interactions gather gets an agent per
instance. That agent is the sole writer of ordinary content edits made by the
person or an administrator: its own row and every row whose set tree ends at
that instance. For a person, the indexed agent, its row and set claims, and
its idle lifetime are built (HIL-630). The name, the administrator flag and the
block are written by it (HIL-1404), and so are the edits of the person's sign-in
methods and passkey credentials, sign-in included (HIL-1405), of the person's
second factor, a removal whose delay elapsed included (HIL-1406), the
person's step-up confirmations and the trust taken from the person's browsers
(HIL-1407), the notification marks, channel preferences and push unsubscribe
(HIL-1408), and calling off a deletion request and the profile photo
(HIL-1409).

Choose both the creator and the single writer after creation before adding a
DB write path. A library may create an entity with its children when it owns
that creation; ordinary second-factor enrollments, backup-code sets and reset
requests are created by the personal owner (HIL-1989). Later `Update` and
`Remove` belong to the row's owner, including a sweep's write. An executor
keeps its working rows as described below. A partial claim gives no second
writer permission. Until each named move lands, the current writers and their
required grants remain; a marker makes no future door callable.

## Does A New Entity Need One

Ask both questions; both answers must be yes:

1. **Is it the root of a set tree, itself in nobody's set?** Its Entity declares
   `_setVia = Entity::SET_STANDALONE` and `_setRoot = true`. See
   [Whose set the table is part of](../orm/entity.md#whose-set-the-table-is-part-of).
2. **Does more than one surface or actor edit its content?** The person, an
   administrator and background work may all reach the same instance. Count
   independent content edits, not every internal step of the one writer.

The current roots give these answers:

| Root | Decision | Why |
|---|---|---|
| Person — `framework/backend/Database/Entity/Item/User.php` | Yes (agent figure built in HIL-630) | The person's own and administrative edits converge on the same row and child sets. |
| File — `framework/backend/Database/Entity/Item/File.php` | No | The [files registry](files-registry.md) has one owner of the table. |
| Chat bot — `demo/chat/backend/Database/Entity/Item/Bot.php` | No | One screen edits it through the library. `BotAgent` is indexed by bot but owns only its own RT status row (`BotAgent::OWNS_RT_ROWS`); it reads the bot's DB row. |
| Chat room — `demo/chat/backend/Database/Entity/Item/Event.php` | Candidate, not decided | Apply the same test. There is no leaf assigning it an instance owner; `ChatAgent` holds the room tables whole today. |

An indexed agent is not by that fact an instance owner: the bot is the worked
counterexample. This decision needs judgment and has no guard. A source scan
can find the two Entity constants, but cannot decide the second question.

## What The Owner Writes, And What It Does Not

The owner writes ordinary edits of one instance's content, whether the person
or an administrator requested them. For the person the name, the administrator
flag and the block have moved (HIL-1404), and so have the sign-in methods and
passkey credentials (HIL-1405), the second factor (HIL-1406), the step-up
confirmations and the trust taken from the person's browsers (HIL-1407), the
notification marks, channel preferences and push unsubscribe (HIL-1408), calling
off a deletion request and the profile photo (HIL-1409), and the theme choice
(HIL-1427).

The library reads the set, creates members where it owns creation, and
coordinates work on members it does not own. Ordinary enrollment, backup-code
replacement and reset creation stay at the personal owner; the library carries
the request and consumes the committed done answer. Finding an expired row does
not make it the writer of that row. A library with no personal owner beside it
may itself be the only writer, as with `settings`; see
[entity-libraries.md](entity-libraries.md).

The ordinary set guard grants a cross-set move only to a whole-table claimant,
because one set claim cannot cover both origin and destination. This is the
mechanism today, not a license to add such a claimant. Each owner deletes its
own rows in its own transaction, and the loser gives rows away under a narrow
[operation right](account-operations.md#the-transfer-right), judged against
the operation and both preparations without a new claim width or `_setVia`
change. The transfer door and the
[prepared loser give](account-operations.md#the-prepared-loser-give) are built:
`AccountMergeGiving::run()` commits the own-row transfer, tombstone, block,
nonsecret result and separate private copy together; `copy()` reads only that
saved carrier. The owner entry and assignment match are sent by the live merge
coordinator, connected to the administrator and CLI paths in HIL-1999. The
owner-local erasure path is live from HIL-1952.

**Executors keep their working rows.** A delivery status, a personal data export
and an administrator's export of acceptances stay with the executor that writes
them. These are their own writing responsibilities, with one writer for the
work; belonging to a person's data does not assign the same row two owners:

- `AbstractDeliveryChannelAgent` edits the delivery attempt it is running and
  deletes its rows of an erased recipient as its erasure part
  (`framework/backend/Notification/Delivery/AbstractDeliveryChannelAgent.php`).
- `AbstractDataExportAgent` owns personal data copies
  (`framework/backend/DataExport/AbstractDataExportAgent.php`).
- `AbstractHilosLegalAgent` owns administrators' exports of acceptance records
  (`framework/backend/Core/Agent/Hilos/AbstractHilosLegalAgent.php`).

Do not raise the recipient's agent for each delivery-status change. Belonging
to a person's data does not turn an executor's bookkeeping into a content edit.
Erasing that data with the account is a separate set operation, described below.

A sweeper may find what is due itself; an ordinary content edit still goes to
the instance owner. In particular, the second-factor reset sweeper
(`framework/backend/Auth/SecondFactor/SecondFactorResetSweeper.php`) only finds:
it hands a reset whose delay has elapsed, and one owing its daily reminder, to the
person's agent as a frame (HIL-1406). The agent writes both by conditional writes
- the reset marked carried out and the factor taken out in one transaction, the
reminder marked only once a day - so a frame sent again by the next tick does
nothing, and the library mails on the agent's answer.

The sessions holder's responsibility is authorization. The person's other
ordinary content edits go to the person's own agent, with erasure and merge
remaining the declared set operations below (owner's decision, 2026-10-04). It
judges the administrator flag and the block and the person's agent writes them
(HIL-1404). One person's step-up confirmation and one person's browser trust
taken away are the person's agent's too (HIL-1407): the holder hands the data-copy
credit of a refused blocked sign-in and the trust of the sessions it ended to the
agent by frame, and the agent takes the trust away itself with the second factor,
a changed or recovered password and the block. The personal owner now creates or
renews every ordinary browser trust through one atomic grant-or-renew write
(HIL-1989); the holder has no insert or re-grant fallback. The grant remains
optional after successful sign-in. A saved policy is retained for application as
a trust restriction (HIL-1900), which the personal owner applies on a service
frame; missed work is found by the sessions holder's sweep, which sends that
frame, and by the owner's own start, which applies the saved restrictions
without one (HIL-1901). The personal owner applies the cap
or the zero term on the sweep's frame (HIL-1908) and, when the second factor is
turned off with the forget switch on, removes its trusts on that frame
(HIL-1909); the holder waits for them and answers the administrator by the result.
HIL-1952 retired the erasure debt, and HIL-1999 retired the merge debt below.
Notification marks, channel preferences and push unsubscribe are the
person's agent's too (HIL-1408).
A session has no instance owner today: it stays standalone and the sessions
holder, whose responsibility is authorization, stays its writer; an agent per
session keyed by the stable `session.id` is an acceptable later design and
not a ruled-out one (owner's decision, 2026-10-11, HIL-1403). The decision
neither puts the session in the person's set nor changes the Entity
declaration; the two shapes, the reason and the price of each are in
[Session Ownership](entity-libraries.md#session-ownership).

## How It Is Declared

The person's agent declares the index, idle window, row claim and child-set
claims (HIL-630), and takes the frames of the edits that have moved to it
(HIL-1404). The shop's `CheckoutPage` and every registered
[profile page](#what-a-subscription-reads) address the person's agent.

- The agent index is the instance id. The first frame addressed to it raises
  it, and `AgentRegistryKey::IDLE_TIMEOUT` lets it stop when idle. Follow
  [Idle stop](agent-lifecycle.md#idle-stop-an-agent-that-lives-as-long-as-it-is-spoken-to):
  the idle window, no live subscriber and no work in flight all matter.
- Address signals by that index using
  [Indexed agent signals](../signals/routing.md#indexed-agent-signals).
- A page served by the owner names `SUBSCRIPTION_AGENT_INDEX`; see
  [Per-instance page subscriptions](../signals/routing.md#per-instance-page-subscriptions).
- Claim the person's own row by key in `OWNS_DB_ROWS`. `hilos_user` declares
  `SET_STANDALONE`, so it offers no set by which to claim that row.
- Claim the child set in `OWNS_DB_SET`, with its key returned by
  `ownedDbSetKey()`, **without `Add`**. That is a borrowed claim beside the
  libraries that create the rows. The exact widths, operations, reads and
  startup refusals belong to [A Claim Over A Set](truth-source.md#a-claim-over-a-set).
  The one exception is a row the owner writes in the same transaction as its
  own row: the person's rename journal row is added with the name, so the agent
  claims that set with `Add`; it also claims `Update` to link the live chat feed
  event on a project frame (HIL-1404, HIL-1896). Clearing chat history obtains
  that owner's confirmed unlink before deleting the events.
  The person's one row of second-factor settings (`hilos_second_factor_setting`,
  keyed by the person) is born by the owner's first edit of it — a wait chosen, a
  wrong code counted — so the agent claims that set with `Add` and `Update`
  (owner's decision, 2026-10-09, HIL-1406), and with `Remove` for its erasure
  part (HIL-1941). It is a one-to-one extension of the
  person's own row, not a new member of the set; where a set holds many rows, the
  library still creates them - with two exceptions. A step-up confirmation is the
  mark of the person's own proof in one browser: the owner inserts or extends it
  and clears the person's expired ones in one write, so it claims that set whole
  (owner's decision, 2026-10-09, HIL-1407). A row that says a channel is off is
  born only by the person's own choice, so the notification preferences are
  claimed whole, creation included (owner's decision, 2026-10-10, HIL-1408).
  The person's one photo row (`hilos_user_photo`, keyed by the person) is born
  the same way, by the first photo the person sets, so the agent claims that set
  whole (owner's decision, 2026-10-10, HIL-1409). A deletion request is a member
  of a set of many — the history of a person's requests — so the users library
  still creates it.
- A project keeps a set of its own on the person's agent through its subclass of
  that agent: the subclass extends the parent's maps, `OWNS_DB_SET` and
  `READS_DB`, through `...parent::OWNS_DB_SET` and `...parent::READS_DB`, the
  project's `AccountDataOwnerDirectory` names the collection in `personal()`, and
  the subclass deletes it in `eraseProjectChildren()` inside the person's part of
  the erasure ([account-operations.md](account-operations.md#current-implementation),
  *The person's agent's claims*). In a merge the same subclass joins the loser's
  rows of it into the survivor's through `AccountMergePersonalJoin`, and no
  agent writes into another person's set
  ([account-operations.md](account-operations.md#merge), step 6). A set whose
  rows are born only by the person's own choice is claimed whole, creation
  included, as the notification preferences are. The first such set is the
  shop's account cart.

Raising the instance owner is cheap enough to use as the write path. Do not
bypass the hop by writing one person's content from the library to avoid
starting an agent (owner's decision, 2026-10-04): a sign-in after an idle spell
waits for the person's agent to rise when it has something to write (HIL-1405).

An edit that moved travels in one shape, and the next ones follow it (HIL-1404):

- **The coordinator judges, the owner writes, the coordinator finishes.** The
  coordinator is whoever judged the edit before it moved — the users library
  for the name, the sessions holder for the administrator flag and the block. It
  checks exactly what it checked before and refuses at once, without raising the
  agent. A check that reads what the hop writes is the owner's, made in the turn
  that writes: proving a second-factor code takes a step, burns a code or counts
  a miss, and "is this the last app" is asked where the app is deleted (HIL-1406). What passes becomes a frame to the agent; the agent writes and answers;
  the coordinator does what follows the write — tells the tabs, ends the
  sessions, tells the renamed person, runs the project's hook, binds the session
  of `admin:create` — and answers whoever waits. What follows reads the written
  row, so it can only come after the answer.
- **The frame carries everything the coordinator needs to finish**, and the
  agent sends it back untouched inside its answer, so the coordinator holds no
  state between the hops and a restart in between loses no addressee. The
  frames to the agent are `hilos_user_rename`, `hilos_user_admin_write`,
  `hilos_user_admin_command` and `hilos_user_block_write` (HIL-1404), and for the
  sign-in methods and passkeys `hilos_user_password_rehash`,
  `hilos_user_address_verify`, `hilos_user_passkey_use`,
  `hilos_user_password_reset`, `hilos_user_password_change`,
  `hilos_user_email_change` and `hilos_user_identity_unlink` (HIL-1405), and for
  the second factor `hilos_user_second_factor_prove`,
  `hilos_user_second_factor_enroll_confirm`, `hilos_user_second_factor_remove`,
  `hilos_user_second_factor_reset_cancel`, `hilos_user_second_factor_wait_write`,
  `hilos_user_second_factor_reset_due`, `hilos_user_second_factor_reset_remind`
  and `hilos_user_second_factor_unlock` (HIL-1406), and for the step-up
  confirmations and the browser trust `hilos_user_step_up_record` from the users
  library, `hilos_user_step_up_credit` and `hilos_user_browser_trust_revoke` from
  the sessions holder (HIL-1407), and from the users library
  `hilos_user_account_deletion_cancel`, `hilos_user_photo_put` and
  `hilos_user_photo_remove` (HIL-1409), each indexed by `userId`; each has a
  `_done` answer declared on its coordinator. A proof that is itself the owner's
  write carries the confirmation in the same frame: `hilos_user_passkey_use` and
  `hilos_user_second_factor_prove` name the operation and the browser's token
  hash, and the agent records the confirmation in the turn that writes the proof
  (HIL-1407). A frame the coordinator does not wait on - the credit, the trust of
  ended sessions - is a plain one: its answer is only logged on a refusal.
- **A browser action that ends after the agent's answer is resumed by the
  coordinator** (HIL-1405). The coordinator defers the action's answer when it
  sends the ask; on the answer it takes the action name and the request id back
  out of the ask, puts the asking connection back on the execution frame, runs
  its continuation, and answers the browser as the dispatcher would — nothing
  when the continuation handed the answer on (a sign-in hands it to the
  sessions holder), the success ack otherwise - carrying the reply the
  continuation returned, such as new backup codes (HIL-1406) - a failure for a
  refusal. The continuation reads the session again off the connection; no token
  rides in the ask. Setting a photo does not resume a browser action:
  `hilos_profile_photo_set` is answered when the upload is submitted (HIL-1409).
- **A secret travels as its hash.** A new password is hashed in the process the
  browser sent it to, and the frame carries the hash; the password itself never
  crosses a process (HIL-1405).
- **A frame born of a press in a browser is a handover ask**
  (`HandoverAskInterface`), so the agent's write is stamped with whoever pressed
  the button. An operator's command has no connection to stamp, and its frame is
  a plain one carrying the command's correlation id.
- **The agent always answers**, a refusal and a wiring refusal included: the
  coordinator continues only on the answer, and a card or a parked command is
  waiting on it.
- **Before the hop, `AddressablePerson::require`.** A missing person and a
  folded account are refused in the words they were refused in before, and the
  agent is not raised. The agent repeats the same check for the race in which
  the hop left before the erasure or the merge arrived.
- **The test-only legal hold is the only exception to that gate.** Its frame
  lets the personal owner remove retained acceptance rows for a folded account
  without `AddressablePerson::require`; the agent stops after answering that
  folded account's frame. This is no general bypass for folded accounts.
- **A check the hop splits is held across it.** The sessions holder counts a
  removal of rights, or a block of an administrator, that it has sent and the
  agent has not yet answered as done, so two removals crossing each other cannot
  both pass "the last active administrator". The mark lives in the holder's
  memory and is conservative when lost: it can only refuse a removal that would
  have left one. A passkey's counter is the same case (HIL-1405): the users
  library checks the assertion and the counter, and the agent checks the counter
  again against the stored one as it writes, so of two assertions a cloned key
  sends with one counter only the first is recorded.
- **Creation writes the row whole.** A library that may only create writes a new
  row with everything it is born with — a password's secret and its verified
  mark, a passkey's first counter — and edits nothing afterwards: the secret,
  which no insert can carry, is written right after the insert and judged as the
  creation it completes (HIL-1405). It does not cover deleting an earlier
  enrollment or backup-code set, extending an existing trust pair, or
  upserting a known push endpoint. Those are changes to already-owned rows,
  with the [ordinary moves](account-operations.md#ordinary-transitions)
  addressed separately.

## Memory

**A write claim proves neither that the set is loaded nor that it is
complete.** The agent indexed by person id already owns its row and child
sets for the [declared operations](truth-source.md#a-claim-over-a-set).
The first internal profile read that passes the
[admission](#who-may-be-read) retains the person's row in that agent instance.
The memory loads sign-in methods, passkey credentials, authenticator
enrolments, backup code rows, the optional second-factor settings row, reset
requests, account-deletion requests, notification preferences, push
subscriptions and legal acceptances independently on first use.
The agent remains eligible for ordinary idle stop. A process may have seen only
some rows of a [lazy collection](entity-libraries.md#reading-without-the-owner).
Keep durable facts in `Hilos::$db` and live connection state in
[`Hilos::$rt`](../runtime/rt-context.md#rtcontext-vs-dbcontext).
Serving a profile confers no write rights. Creation, ordinary edits,
executors' working rows and [merge and erasure](#operations-over-many-instances)
keep their existing writers.

### Reading one person's profile

- Defer reading the person's row until the first call to the agent's internal
  profile accessor. Construction, startup, commands, and idle checks leave
  that accessor untouched.
- Use `Hilos::$db` to read the required row by the person id in the agent's
  address. A missing row raises `ItemNotFoundException` before the admission
  and any dependent reads.
- Read sign-in methods and passkey credentials independently with the typed
  `Hilos::$db` column selection for the person id in the agent's address.
- Read authenticators and backup code rows with their respective `listByUser()`
  methods. Keep enrolment and issue order, including unfinished enrolments and
  spent codes.
- Read the second-factor settings row through its `user_id` key. A missing row
  completes the read with `null`.
- Read second-factor reset requests and account-deletion requests independently
  with `whereColumnIs()` for the person id in the agent's address. Each list
  includes standing and closed requests and has no guaranteed order. Keep the
  choice of standing request with its existing readers.
- Read notification preferences and push subscriptions with separate
  `whereColumnIs()` selections for the same person id. Retain all matching
  rows, including expired devices. These reads touch their respective tables
  on demand, so the person row and legal acceptances can be read in projects
  without those tables.
- Read the full legal acceptance history with `ofUser()`. Keep its ascending
  `accepted_at`, then `id` order, and leave revision text, catalog and
  coverage calculations with their existing readers.
- Track each list as **unread**, **loaded and empty** or **loaded with rows**.
  Track completion of the settings read separately from its nullable result.
  Retain a list of typed View items after the read succeeds and all returned rows
  pass the ownership check. A lookup failure, including a missing table, or an
  ownership mismatch raises an error and leaves that read unfinished for the
  next attempt. Independently loaded results remain available.
- Return retained results on repeat reads in the same instance, including an
  empty list or a missing settings row, without another query, until a
  [fact or a reset](#what-keeps-the-memory-true) puts them in doubt. Keep this
  [rebuildable state](../framework-first.md) private to the owner instance.

### What keeps the memory true

A fact about a row reaches the memory by two entries, and both call
`UserProfileMemory::noteChange()`:

- **The bus of its own process.** `UserProfileMemoryChangeSubscriber` is a
  [mirror](../orm/transactions.md#what-waits-for-the-commit-and-what-does-not):
  it hears a write when it is made, inside an open transaction too, and a
  rollback as a fact of its own.
- **The DB sync handlers of its agent.** A lazy copy takes in no row created on
  another node and no change of a row it does not hold, so the bus says nothing
  about them; the worker hands every accepted fact to the agent all the same. A
  project that overrides `onSignalDbSyncCreated()`, `onSignalDbSyncUpdated()` or
  `onSignalDbSyncDeleted()` calls parent.

One rule decides for a set, by the rows the read set holds, so a fact heard
twice does nothing the second time. A set becomes unread when this person gets a
new row it lacks, when a creation does not say whose the row is, when a row it
holds is deleted, when a row enters or leaves it by a change of owner, or when
the collection is cleared. The next request for that set reads it again; the
other sets stay. An edit that keeps the owner costs no read, because the ORM
changes the retained row in place. The person's row becomes unread when it is
deleted, which a rollback does to a row its transaction was the first to read,
or when the people are cleared.

- **A missed change is found by the count.** Before answering, the memory
  compares the collection's
  [`holdingEpoch()`](entity-libraries.md#reading-without-the-owner) with the
  value taken before the read. A moved count makes it read the set, or the
  person's row, again before the answer.
- **A new instance starts empty.** After a sleep, a relocation or a restart the
  agent reads the person's row, the admission and every requested set anew.
- **An uncertain set is never served.** A failed read raises its error and
  leaves the set unread for the next request: no partial list, no empty list in
  its place, no earlier rows.

### Who may be read

The profile accessor asks the admission every edit of the person passes:
`AddressablePerson::require()` and the agent's own merge finishing. A folded
account and one whose erasure has begun are refused in the same words as an edit.

- A passed admission is remembered with the memory. It is asked again after the
  deletion of the person's row, after a fact about a merge or a deletion request
  that is this person's or does not say whose it is, and after a clear or a
  moved `holdingEpoch()` of any of those three collections.
- While the agent finishes a merge, or could not tell whether it does, the
  remembered admission does not count: an agent woken to finish an operation
  reads no profile.
- A refusal drops the memory, and so does a database failure while asking,
  because the agent lets go of the memory before it asks. The next call starts
  from the person's row.

### What a subscription reads

The person's own agent serves every registered profile page.
`AbstractHilosProfileSectionPage` holds the address as its
`SUBSCRIPTION_AGENT_TYPE` and `SUBSCRIPTION_AGENT_INDEX`: the person behind the
connection, with the users library refusing a guest. A project's page inherits
both and names neither. Such a section answers 409 at any other agent before it
reads anything of the person.

A page kept at its project's shared agent names both its own agent type and an
empty `SUBSCRIPTION_AGENT_INDEX`. Naming the type alone leaves the inherited
index beside an agent without one, and startup refuses the pair. No demo
registers such a page. Its branch is still in the code, and that branch is what
this document means by a section or a page at a shared agent.

The address is the only switch. `AbstractHilosProfileSectionPage::servedByPerson()`
reads it, and a project adds no flag, router override or browser context hook of
its own. Besides that refusal, three things follow for a section served by its
person:

- **Second factor.** The socket master binds `SecondFactorGroup` to the page
  opening; at a shared agent the worker joins the group.
- **Live full answers.** A committed fact the section names in
  `observesPersonChange()` re-sends the whole page to that person's open tabs:
  `legalAcceptances` for Agreements and Revision history, addresses and push
  devices for Notifications, nothing by default. Whose fact it is, the private
  `BrowserContext::observesPersonPageChange()` settles. It is asked beside
  `observesOwnPageChange()`, so a project that overrides that hook without its
  parent loses no profile update.
- **Legal group.** Agreements and Revision history stay out of
  `LegalAgreementsGroup`; only a section at a shared agent joins it.

[`AbstractHilosProfileSectionPage`](page-head.md#profile-subscription-and-head-api)
holds the address, requires `AUTHENTICATED` and adds the project's
`profilePhoto` flag and `secondFactor` to the section's own data.
`AbstractPage` combines these with the separately built browser snapshot in
[one `page_response`](../signals/subscriptions.md#one-subscription-answers-everything-the-page-renders).
The first render needs no second request.

Every section requires `profileIdentities`. The browser list starts at the
RT connection selected by accept key and joins DB identities and passkey
credentials by user id. The credential's `identityId` links it to its sign-in
method. Some projects also join the DB name to `selfConnection` on Overview
and Sessions. Keep the same fields, joins and connection scope on changes
and full resends.

`SecondFactorStateProjector` computes `secondFactor` from the person's facts,
the current policy and the time of the build, and keeps nothing between two
builds. Its two entries differ only in where the facts come from: `stateFor()`
reads the collections, `fromProfile()` takes them from the memory of the
person's agent. An update published to `SecondFactorGroup` is built by
`stateFor()`, while `PROFILE_SECOND_FACTOR_*` commands remain on the users
library, so an answer and an update share one computation.

Membership in `SecondFactorGroup` follows the section's address. For a section
at a shared agent `AbstractHilosProfileSectionPage::onSubscribeAfterResponse()`
issues the worker-side `SecondFactorGroup::join()` after the answer. For a
section served by its person it skips that worker-side join while still calling
`onProfileSubscribeAfterResponse()` (so the Overview joins
`AccountDeletionGroup` and Your data joins `DataExportGroup` as before).
Instead, the socket master, which recognizes such a page by
`SignalRouter::isPersonProfilePage()`, binds
`SecondFactorGroup::forUser($userId)` in its local `SubscriptionRegistry` to
that exact page opening after the socket admits a complete `page_response` for
such a section carrying the `secondFactor` array, with a matching
opening token (`DELIVERY_ID`), live page-delivery identity, and a confirmed RT
connection row and `membershipGeneration` (`readConfirmedLocalGroupIdentity()`).
A partial response without `secondFactor`, a missing opening token or an
unconfirmed identity does not activate membership; a duplicate full answer for
the same opening, group, socket and generation keeps the live membership
intact, and an ordinary `page_update_subscription` leaves it bound.

That page-scoped membership ends on page replacement (`subscribeToPage()`),
explicit `page_unsubscribe` (`unsubscribeFromPage()`), connection close or
local group release (`unsubscribeFromAll()` / `releaseLocalGroups()`), or on an
admitted refusal (`subscription_page_error`), an admitted move (`page_moved`),
or handoff expiry for that exact `(page, openingId)`
(`leavePageScopedLocalGroup()`, including a failed `page_update_subscription`,
whose refusal or move carries the opening's `socketDeliveryId`). Release is
idempotent on repeat and leaves a newer opening, other tabs and other group
families untouched; a later complete `page_response` for a live opening binds
membership again, while a change of person still retires older memberships
through the `membershipGeneration` cutoff. Before the first byte of a queued
`WS_GROUP` frame (`hilos_second_factor_state`), the socket master checks both
the exact current page opening and the live membership and generation
(`isCurrentGroupDelivery()` and `isCurrentGroupSubscription()`).

- On a page the person's agent serves, the name where bound, the sign-in
  methods, the passkeys and their labels and, on Devices, the push devices with
  expired ones included come from the owner's memory: on the first answer, on a
  change and on a full resend. The browser context
  [asks the serving agent](browser-source-fanout.md#rows-the-serving-agent-owns)
  before it reads a DB source of a row, and `AbstractUserAgent::ownedSourceItems()`
  answers for `identities`, `passkeyCredentials` and `pushSubscriptions` by the
  person's id and for the person's own row of `users`. Another person's id,
  another collection and a page at the shared agent keep the read of the
  collections. A person the [admission](#who-may-be-read) refuses fails the page
  whole.
- On a page the person's agent serves, `secondFactor` of every section comes
  from the same memory. `AbstractHilosProfileSectionPage` asks the serving
  agent through `AbstractUserAgent::profileSecondFactorState()`, which answers
  for its own person alone. For another person's id and for a page at the shared
  agent the facts are read from the collections. The settings, the time and,
  where only administrators must use a second factor, their circle are asked
  anew on every build. A person the [admission](#who-may-be-read) refuses fails
  the page whole here too.
- On an Overview the person's agent serves, `accountDeletion` comes from the
  same memory. `AbstractHilosProfilePage` asks the serving agent through
  `AbstractUserAgent::profileAccountDeletionState()`, which answers for its own
  person alone, and an Overview at the shared agent reads the collection.
  `AccountDeletionStateProjector::fromDeletions()` chooses the standing request
  for both, so an answer and an update published to `AccountDeletionGroup`
  share one computation. A refused person fails the page whole here too.
- On an Agreements page the person's agent serves, `legalAgreements` and
  `legalAgreementTexts` come from the same memory.
  `AbstractHilosProfileAgreementsPage` asks the serving agent through
  `AbstractUserAgent::profileLegalAcceptances()`, which answers for its own
  person alone, and projects both sections from that single acceptance list
  against the current catalog and one `LegalStandingResolver::today()` date
  through `LegalAgreementsProjector::stateFromAcceptances()` and
  `textsFromAcceptances()`. A person the [admission](#who-may-be-read)
  refuses fails the page whole, with no fallback read of the collection. For
  another person's id and for a page at the shared agent, the page keeps
  `stateFor()` and `textsFor()` and joins `LegalAgreementsGroup`.
- On a Revision history page the person's agent serves, the same
  `profileLegalAcceptances()` call supplies the complete set of marks for
  `legalAgreements`. `legalRevisions` comes from the shared catalog. A history
  page at the shared agent takes its marks through `stateFor()` and joins
  `LegalAgreementsGroup`.
- Agreements and Revision history the person's agent serves leave
  `LegalAgreementsGroup` unjoined in `onProfileSubscribeAfterResponse()`.
  Their `observesPersonChange()` names `legalAcceptances`, and
  `BrowserContext::observesPersonPageChange()` picks the changes naming the
  subscribed owner in the new or previous row, as well as a clear or a fact
  without a named owner. The worker applies any acceptance-memory invalidation
  before `BrowserContext::resendPageWhole()` produces one complete
  `page_response` per affected active subscription in the flush.
- On a Notifications page the person's agent serves, the first answer and each
  full resend take notification preferences and addresses from that person's
  memory. The projector builds the available channels and their settings.
  `AbstractHilosProfileNotificationsPage::addressSectionCard()` supplies the
  sign-in link when the project serves that section. The page's
  `observesPersonChange()` names the facts that re-send it whole: committed
  identity creation, deletion or transfer, changes to identity type, verification
  or identifier, and push-subscription creation, deletion or transfer or a change
  to `goneAt`. `BrowserContext::observesPersonPageChange()` matches the row and
  previous row to the current subscription's person
  with `UserProfileMemory::peopleNamed()` (`user_id` or `userId`). Both named owners
  qualify on a transfer. For an update that omits ownership fields, the context
  reads the owner by primary key in the typed identity or push-subscription
  collection. A loaded row answers in memory, and a cold key can load one row
  to determine the recipients. A fact with known owners refreshes their
  subscriptions only. A clear or a fact whose owner cannot be resolved,
  including a missing row or unavailable collection, can refresh each current
  subscription from its own serving agent. A storage error in the lookup
  follows the page fan-out failure and recovery path. The saved
  `profile_notification_channel_set` action stays at the notification library,
  which forwards the write to the person's agent. The agent writes the
  preference and sends the existing `notification_preferences_changed` channel
  map to the person's group. The map updates the channel switches. A full
  answer projects the preferences again from memory.
- A Devices page carries the same notification section beside its device list.
  `AbstractHilosProfileSectionPage::notificationPreferencesOf()` chooses its
  source for Notifications and Devices alike: the person's agent answers through
  `AbstractUserAgent::profileNotificationPreferences()` from memory, and at a
  shared agent the projector reads the collections. A refusal of the person's
  agent fails the page whole. A committed creation, expiry, renewal or removal
  of a device reaches each open Devices tab of that person as a `page_response`
  carrying the `profileDevices` list alone. The channel state, `hasAddress` of
  push included, comes with a complete answer: the Devices screens of chat and
  pmd read it from there and do not apply `notification_preferences_changed`.

Changing a read source does not reroute a page. In the table, a section served by
its person is one whose address names the person's agent; the same section at a
shared agent keeps the collection reads and the worker-side groups. The last
column says what a section takes from the person's agent and names the leaf that
moved it first, in chat; the other demos moved with HIL-2713 and HIL-2714. See
[app topology](../app-topology.md) for project bindings. The
[release rule](#releasing-one-connection) applies to every row.

| Section | Source today | Updates today | At the person's agent |
|---|---|---|---|
| Overview | Name where bound, `accountDeletions`, shared time zone list; served by its person, the name and the deletion state come from the memory of the person's agent | `selfConnection` for name changes, `AccountDeletionGroup` for deletion state | Name and deletion state from memory, each tab with its own connection (built, HIL-2701). |
| Ways to sign in | Common `profileIdentities` list, project providers; served by its person, the list takes identities and credentials from the person's agent | List follows identity and credential changes, including labels | Sign-in methods and passkeys from memory (built, HIL-2702). |
| Security | Common `secondFactor` snapshot; served by its person, it comes from the memory of the person's agent | `SecondFactorGroup`, bound to the open page on the socket master when the section is served by its person, joined by the worker at a shared agent | Common `secondFactor` state from memory without a second copy or moving `PROFILE_SECOND_FACTOR_*` commands, with page-scoped `SecondFactorGroup` membership (built, HIL-2703). |
| Sessions | Name where bound, DB sessions, RT tabs, current session by connection; served by its person, the name comes from the memory of the person's agent while DB sessions and RT tabs stay with their sources | `selfConnection` and DB/RT changes to `profileSessions` | Name from memory alongside common section state, keeping DB session and RT tab sources intact (built, HIL-2704). |
| Notifications | Preferences and addresses, from the person's memory when the section is served by its person. The projector checks available channels and settings, and the page supplies the optional sign-in link from the project catalog | The existing `notification_preferences_changed` group signal updates channel switches. Served by its person, a committed identity or push-subscription fact affecting the open subscription causes a full `page_response` rebuild from memory and project state | Preferences and addresses from the person's agent (built, HIL-2705). The notification library forwards `profile_notification_channel_set` to that agent, which writes the preference and sends the per-person channel map. |
| Devices | DB push subscriptions including expired rows, notification channel state; served by its person, the devices, preferences and addresses come from the memory of the person's agent | `profileDevices` list changes; the channel state comes with a complete `page_response` | Personal subscriptions from memory alongside channel state (built, HIL-2706). |
| Agreements | DB acceptances, catalog and date at reply time; served by its person, the acceptances come from the memory of the person's agent | Served by its person, the complete `page_response` is re-sent on committed `legalAcceptances` DB-sync facts. At a shared agent `LegalAgreementsGroup` updates state, and a change of held or current revision triggers a full refresh of state and texts together | Apply the current catalog and date to acceptances in memory, with complete page resends on acceptance facts (built, HIL-2707). |
| Revision history | Personal acceptance marks on shared published revisions; served by its person, the marks come from the memory of the person's agent | Served by its person, the complete `page_response` is re-sent on acceptance facts. At a shared agent the marks follow `LegalAgreementsGroup`. Text and comparison are on demand | Read marks from memory against the shared history and re-send on acceptance facts (built, HIL-2708). |
| Your data | Export agent's `dataExports` row for this person or its absence; served by its person, the page takes the common sections from memory and still reads `dataExports` | `DataExportGroup` reports readiness and other changes for that person | Served by the person's agent, with the export agent still supplying copy state and updates (built, HIL-2709). |

### Releasing one connection

[Per-instance routing](../signals/routing.md#per-instance-page-subscriptions)
already supports `SESSION_USER` (HIL-627). It uses the confirmed person on
the connection, independent of route params. The registered unindexed fallback
handles a guest's ordinary 401. An accepted close delta or the absence of a
previously witnessed socket from a fresh snapshot confirms closure. The serving
master revokes an unwritten opening or addresses its release to the original
worker IPC once the subscribe has started writing there. A version gap or
peer session loss alone leaves closure unconfirmed. On explicit `page_unsubscribe`
or a replacement browser `page_subscribe`, the socket master publishes a
[`releasePage` order](transport.md#the-node-session) for an already addressed
remote opening, using its saved address before dropping or replacing its
registration. This applies even when the new page uses the same agent.
Navigation proceeds independently of the release result. A parameter update
through `page_update_subscription` keeps the opening. On a change of person that
replaces the opening, the master requests release at the previous destination
before asking the new one to reassess access and answer. Handoff expiry and
internal reassessment address cleanup to the historical holder. For the exact
current opening with a confirmed relay address, the master uses that address
to publish the release. A direct remote release can be refused if the
historical node has no usable peer session. Before writing an ordinary scoped
answer, the socket checks the current page delivery, its live registration
and the connection's page-handoff identity. These checks limit late answers
from the previous opening independently of remote worker cleanup.
The Roblox [cluster browser test](../../../demo/roblox-game-server/tests/e2e/cluster/live/sessions.spec.ts)
checks that an open profile receives name changes before and after its agent
moves between nodes, using the same browser document and socket. The recovered
opening keeps the new owner alive through an expired idle check. The test
observes the profile subscription on that worker before navigation and its
removal after navigation. It then ages the same owner and keeps the original
document and socket open through the worker's idle stop, the daemon's confirmation
and the placement's disappearance from the leader's view. The test checks that
the socket sends a single recovery subscribe request through that confirmation.
Every registered profile page uses this subscription route.
An indexed page action needs a live subscription to that page.
`hilos_link_oauth_start` uses that subscription to reach the agent serving Ways
to sign in. The revision text and comparison actions reach the agent serving
Revision history the same way.

When the release reaches the serving worker, release only the old page's
resources for this connection. Leave other tabs subscribed.

- On replacement, [departure or disconnect](../signals/subscriptions.md#unsubscribe),
  stop the page's work for this connection in `onUnsubscribe`.
- A [domain refusal](page-access-control.md#a-refusal-releases-what-the-page-holds)
  runs the same cleanup but keeps the registration for reassessment.
  A 401 resumes through the auth gate.
- A temporary 500 on a resend or reassessment with unchanged params uses
  `onDeliveryFailure` and keeps the subscription mirror and last resource
  link for a full retry. An initial failure uses `onUnsubscribe`.

Navigation does not imply leaving all groups. The page-scoped
`SecondFactorGroup` membership bound to the opening of a profile section served
by its person ends on replacement, explicit leave, connection close, or an admitted refusal,
move or handoff expiry for that exact opening, leaving other group families,
other tabs and any newer opening intact. A change of person ends the
connection's old memberships. Closing one tab does not stop the personal
agent on the spot. Its [idle rule](agent-lifecycle.md#idle-stop-an-agent-that-lives-as-long-as-it-is-spoken-to)
still applies.

Preserve [access while frozen](account-standing.md#exits-are-declared-at-their-place)
to Agreements, Revision history and Your data, and the restrictions on
impersonation. Keep page actions on their declaring pages, library commands
and session confirmations with their existing handlers. Address each page
action's result only to the requesting tab.

## Operations Over Many Instances

The following are today's retained terminal paths, not a standing exception
for any sweep, erasure or merge:

- **Account erasure:** the due sweep and `test:account:force-purge` open or
  observe a durable operation. Each participant deletes its own rows and saves
  its result in one local transaction; a later refusal leaves earlier commits
  intact and the operation unfinished for recovery (HIL-1952).
- **Account merge:** the sessions holder coordinates a durable operation.
  Personal owners transfer the loser's rows and record their results in their
  own transactions; project owners move their registered rows the same way.
  HIL-1999 connected the browser and CLI entrances and retired the old borrowed
  merge writes.
- **Stops:** a deleted person row stops the affected personal agent; an agent
  not running does not rise, and the survivor is not stopped. Erasure stops
  the personal agent after its final write and confirmed part (HIL-1952).
  The prepared merge commits source copy deletion and its strict cleanup result
  together after receipt, then requests stop; exact saved replay can request the
  same stop. A wait or transaction failure does not stop the source. Its context
  is restored before ordinary startup work.
  HIL-1999 removed the immediate stop on a merge row: the loser stops only
  after its copy cleanup commits or its exact saved result replays.

Ordinary cross-owner writes are separate, finite transitions. The chat agent's
history-clear request calls `unlinkEventsOf()` through the journal's personal
owner, whose answer precedes event deletion.
The users library hands its journal link to that same owner after creating the
feed event (HIL-1896). Creating the first administrator moved from
`mintAdminUser()` at the sessions holder to the users library in HIL-1898; the
holder still authorizes and binds the session.
The personal owner creates and renews trust through one atomic grant-or-renew
write; the session holder has no insert or re-grant fallback. The administrator's
term and switch-off still reach each owner through the saved restriction frame.
The complete [Writer Map](account-operations.md#writer-map)
and [ordinary transitions](account-operations.md#ordinary-transitions) cover
the other rows and the exact current operations.

The three phases have distinct end points: ordinary moves left only the
named erasure/merge debts; HIL-1952 switched erasure, and HIL-1999 switched
merge and removed its remaining debt. The detailed
[erasure canon](account-operations.md#erasure) records the personal finishing
mode: the same agent, including a folded account's, closes ordinary actions
and late frames, accepts only continuation of its own operation and finishes
its own part. The closing and refusal are live in the erasure path (HIL-1952;
prepared in HIL-1939). Its final deletion of the
merge row, journal, capture and person and completion of its request follow the
required results; its stop follows its last own write, made by the agent itself
(HIL-1942, enabled in HIL-1952).
The erasure coordinator correlates assignments and answers to one operation
and stage (HIL-1950); the holder's recovery pass and an owner's start find open
obligations from DB (HIL-1951; [The erasure recovery](account-operations.md#current-implementation));
the live due and force-purge paths open those operations in HIL-1952.

The [prepared give](account-operations.md#the-prepared-loser-give)
replays its exact saved result and copy for a folded loser without reading
business sets. The [prepared cleanup and finishing](account-operations.md#the-prepared-loser-cleanup-and-finishing)
restore a source from its exact saved give and both immutable preparations,
including after cleanup or operation completion. The live source stop follows
its exact cleanup result, not the merge-row write.
The detailed [merge canon](account-operations.md#merge) gives the folded loser
a finishing mode: it accepts only continuation of its own operation, copy
replay, the personal give of a project part and cleanup, and stops after cleanup
commits following receipt. Ordinary
access and late service writes stay closed; `AddressablePerson::require()` gains
no general bypass. Pending cleanup or an unresolved context lookup pins the
instance locally against idle stop, without a DB read in `hasWorkInFlight()`.
Cleanup releases the pin after commit or exact saved replay. A cleaned source
skips ordinary startup trust materialization and keeps no idle pin; after merge
completion it can serve its own erasure. Source stop does not finish the merge:
the [prepared holder end](account-operations.md#the-prepared-merge-end) still
requires both holder results, every original project result, the fixed personal
proofs and current copy absence. The holder reads copy metadata and gains no
right to delete it. Project stage carry preserves the original preparing
expectation's owner, id and result binding.
Prepared DB recovery raises it only to complete those durable obligations,
including after a lost frame or a move. This finishing mode and its cleanup-
owned stop are live from HIL-1999.

The live erasure path uses the durable operation for both new starts and open
work; the former holder-side erasure calls and grants were retired in HIL-1952.
HIL-1999 connected merge to the same durable owner path and retired its former
holder-side writes and grants.

The erasure and merge cutovers retired their respective foreign rights,
comments and debt entries with the paths they replaced. Do not add another
foreign writer under the name of a set operation or sweep.

## Anti-Patterns

- **A library writes ordinary content edits of one owned instance.** Send the
  edit to the instance owner. For the name, the administrator flag and the block
  this is done (HIL-1404), for the sign-in methods and passkey credentials
  (HIL-1405), for the second factor (HIL-1406) and for the step-up confirmations
  and the browser trust (HIL-1407), and for the notification marks, channel
  preferences and push unsubscribe (HIL-1408), and for calling off a deletion
  request and the profile photo (HIL-1409).
- **The owner writes only its own row and merely reads its children.** Own the
  child set as well, with the executor exceptions above. Owning the children
  was the owner's explicit decision of 2026-09-17; the person's figure carries
  it (HIL-630).
- **The owner writes every row in its set literally, including executor work.**
  Keep the executor's one writer. Routing each delivery-status change through
  the recipient's agent would raise it for every attempt; that shape was
  rejected on 2026-10-04.
- **A reader warms a projection from the database before each snapshot instead
  of asking the owner.** Avoid making that the ownership model. This workaround
  was accepted but discouraged on HIL-410 (2026-08-20). The owner's
  [internal profile reads](#memory) retain complete results, including the
  notification preferences, push subscriptions and legal acceptance history.
- **One monolithic library holds all entities.** Keep the idea of a library,
  not hleb's monolithic `Library` shape. Follow
  [One Entity, One Library](entity-libraries.md#the-unit-one-entity-one-library).

## Where The Pieces Land

When implementing a step, [search all of `docs/` by its key](../rule-authoring.md#a-rule-written-ahead-of-its-code).
In the same commit, correct each affected statement, clear the marker for
what landed and point any remaining promise at its implementing leaf.

| Leaf | Piece |
|---|---|
| HIL-630 | The person's agent as a figure: its row and set, raised on demand, asleep when idle (built). |
| HIL-1404 | Name, administrator flag and block edits (built). |
| HIL-1405 | Sign-in methods and passkey credentials, including sign-in (built). |
| HIL-1406 | Second-factor edits, including a reset whose delay elapsed (built). |
| HIL-1407 | Step-up confirmations and browser trust revocation (built). |
| HIL-1408 | Notification marks, channel preferences and push unsubscribe (built). |
| HIL-1409 | Account-deletion requests and profile photos (built). |
| HIL-1410 | Erasure and merge stop the affected instance agents (built). |
| HIL-1411 | The people library is the only full owner of codes and registration holds (built). The code agent writes neither table; the sessions holder retains only borrowed `Remove` on codes for account erasure. Verification codes are outside the person's set (P-163, 2026-08-30). |
| HIL-1412 | Cluster behavior of the person's agent (built). |
| HIL-1989 | Owner-guarded atomic creation of enrollments, backup-code sets and reset requests; trust grant-or-renew with no holder fallback (built). |
| HIL-1403 | A session has no instance owner today: standalone, written by the sessions holder; an agent per session keyed by its stable id is acceptable later (decided 2026-10-11, [Session Ownership](entity-libraries.md#session-ownership)). |
| HIL-2697 | [Internal owner memory](#memory) for the person row, sign-in methods, passkey credentials, authenticator enrolments, backup code rows, optional second-factor settings, reset and account-deletion histories, notification preferences, push subscriptions and legal acceptances (built). |
| HIL-2698 | [Committed changes and recovery of complete sets](#what-keeps-the-memory-true), and the [admission](#who-may-be-read) of a profile read (built). |
| HIL-2699 | [Name and sign-in list sources](#what-a-subscription-reads) of a page the person's agent serves (built). |
| HIL-2700 | [Second-factor source](#what-a-subscription-reads) of a page the person's agent serves, and one computation for its answers and updates (built). |
| HIL-2701 | The first [chat subscription](#what-a-subscription-reads), Overview, at the person's agent, its deletion state taken from the memory (built). |
| HIL-2702 | Chat's [Ways to sign in subscription](#what-a-subscription-reads) at the person's agent, with identities and passkeys taken from memory. The tab's live subscription routes `hilos_link_oauth_start` to that same agent (built). |
| HIL-2703 | Chat's [Security subscription](#what-a-subscription-reads) at the person's agent, taking the common `secondFactor` state from memory without moving `PROFILE_SECOND_FACTOR_*` commands, and binding `SecondFactorGroup` membership to each admitted profile opening on the socket master in chat (built). |
| HIL-2704 | Chat's [Sessions subscription](#what-a-subscription-reads) at the person's agent, taking the person's name and common section state from memory while keeping durable sessions and live tabs with their sources (built). |
| HIL-2706 | Chat's [Devices subscription](#what-a-subscription-reads) at the person's agent, with the push devices and the notification section taken from memory; device facts reach open tabs as the `profileDevices` list (built). |
| HIL-2707 | Chat's [Agreements subscription](#what-a-subscription-reads) at the person's agent, projecting `legalAgreements` and `legalAgreementTexts` from acceptance memory against the current catalog and date, with complete page resends on committed `legalAcceptances` DB-sync facts instead of `LegalAgreementsGroup` (built). |
| HIL-2708 | Chat's [Revision history subscription](#what-a-subscription-reads) at the person's agent, with personal acceptance marks, the shared catalog and complete page resends on acceptance facts (built). |
| HIL-2709 | Chat's Your data [subscription](#what-a-subscription-reads) at the person's agent, with the export agent still supplying copy state and updates (built). |
| HIL-2710 | Chat integration tests cover the provider-link start after a session change, including provider refusals and replies addressed to the requesting tab (built). |
| HIL-2711 | Chat integration tests cover `hilos_legal_revision_text` after a session handoff and Revision history resubscription, including a successful read while frozen and errors addressed to the requesting tab for an unknown document or a revision from another document. They also verify that unsubscribing one tab removes its action route and preserves the other tab's subscription and route to the same owner. |
| HIL-2712 | Chat integration tests cover `hilos_legal_revision_changes` across a Revision history resubscription, with results and refusals sent only to the requesting tab. Leaving History releases that tab's Compare route while the other tab can still compare (built). |
| HIL-2713 | The 26 registered profile pages of pmd, concert-tickets, polls and roblox-game-server at the person's agent, and the [rule of the person's address](#what-a-subscription-reads) in the framework instead of chat's own overrides (built). |
| HIL-2714 | The 26 registered profile pages of the remaining eight demos at the person's agent, and the [address of the person](#what-a-subscription-reads) held by the framework's base page instead of being named by each page (built). |
| HIL-2715 | Concert Tickets and Solar System Model each register six shared browser scenarios for profile navigation, name moderation, name drafts, email change, data export and deletion cancellation. Separate tests cover sign-in and sessions in Concert Tickets, account erasure in Solar System Model, profile edits, device ownership, deletion and export in PMD, OAuth return and reconnect in Chat, and personal agreement history in Polls. |
| HIL-2716 | The Roblox live cluster scenario checks profile name updates across the person's agent move and a single automatic resubscription on the original socket. The same owner survives an expired idle check while serving that opening. The test observes the subscription's removal on the serving worker before aging the owner, then confirms the idle stop in the worker and daemon journals and the placement's disappearance from the leader's view. |

The verification attempt guard is a separate decision after HIL-1411; no leaf
removes it yet. See [verification-codes.md](verification-codes.md). There is no
leaf for a chat room owner either: its candidacy above is not an assignment.

## Related

- [entity-libraries.md](entity-libraries.md) — operations over the entity's set.
- [table-agents.md](table-agents.md) — the reader's surface beside either owner.
- [truth-source.md](truth-source.md) — declarations, widths and write guards.
- [agent-lifecycle.md](agent-lifecycle.md) — startup, idle stop and identity.
- [people-table.md](people-table.md) — the person's own row and account merge.
- [account-deletion.md](account-deletion.md) — the erasure transaction.
- [../orm/entity.md](../orm/entity.md) — whose set a row belongs to.
- [account-operations.md](account-operations.md) — the approved research design
  that splits the erasure and the merge across owners; not code.
