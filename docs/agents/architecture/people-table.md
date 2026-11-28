# Architecture: The People Table

Read this before touching the table that holds a person — `hilos_user`: adding a
column to it in a project, renaming a person, folding one account into another,
or writing a framework table that points at a person. A person is not an admin
feature: sign-in, sessions, notifications, the data export and the legal texts
all read this table, so its rules live here and not in
[admin-features.md](admin-features.md), which keeps the admin boundary and the
account card and points here.

This page is written ahead of its code — it is the target structure the leaves
of epic HIL-1133 land on. Every sentence about a mechanism that does not exist
yet carries a marker naming the leaf that lands it, and that leaf clears the
marker in the same commit ([../rule-authoring.md](../rule-authoring.md), *A Rule
Written Ahead Of Its Code*).

## Core Rule

The person is the framework's table `hilos_user`, with the columns `id`, `name`,
`admin`, `block`, `last_activity`, `theme_pick`, `time_zone`,
`last_browser_time_zone`, `language_id`, `locale_id`. Its Entity declares
`Entity::SET_STANDALONE` with `_setRoot = true` — a person belongs to
nobody's set and is the root other tables hang their sets on — and the verdicts
`FAKE_NAME` on `name` and `NULLIFY` on `time_zone`, `last_browser_time_zone`,
`language_id`, and `locale_id`.
The collection key `users` is mounted by `HilosDbContext`. The core `user` schema
unit is selected independently of admin features. `time_zone` and
`last_browser_time_zone` are nullable `VARCHAR(64)` with default `NULL`; the second
is kept apart from the person's own choice and off every browser payload. The
person's agent writes into it the last usable zone a browser of the person
reported. `language_id` and `locale_id` are nullable `INT UNSIGNED` with default `NULL`,
keeping the person's chosen language and optional regional format; they carry the
index `idx_user_language (language_id)`. They are soft references without foreign keys,
as language and locale catalog tables exist only when the optional I18N feature is
activated, while `hilos_user` is always present in the core. In a catalog-initialized project, run `db:framework:pull` and apply its
generated project migrations for the current `create_hilos_user.sql` form and
subsequent changes; see the
[migration canon](../orm/migrations.md#framework-tables-in-a-project-hil-1326).
The three demos migrate their former `user` tables to this shape. The shared
columns and indexes match the stub: `name` is `VARCHAR(255)`, while the code
keeps the rename limit at 64 characters.

The owner's frame (2026-09-24, the HIL-1111 interview), in the owner's words
rendered in English: *it has to be framework-level, and a project inherits it
and extends it as needed.* The occasion: asking why a passkey carries no foreign
key onto its way in, the interview found the stub rule "framework stubs never FK
across the framework/project boundary" standing on the person table being the
project's.

## Extending It

A project that needs columns of its own on the person extends `hilos_user` the
way any framework table is extended — by subclassing the whole ORM chain and
mounting it under the framework's `users` key
([../orm/inheritance.md](../orm/inheritance.md)). Not a side table of
additions, not a copy of the table under a project name.

No project extends the person today. The chat demo's subclass, the one that kept
`merged_into` on it, left when the merge table took that fact over (HIL-1199); the
first project chain over a people table is the chat demo's on the rename journal,
`demo/chat/backend/Database/Entity/Item/UserRename.php` and its column `event_id`
(HIL-1196).

## Who Owns The Row

The set of people belongs to the framework's people library — the users library
agent (`AbstractUsersLibraryAgent`), which already owns the person's ways in,
codes, reservations and second factor. Its claim on `users` is declared on the
base class itself, not in a project subclass, and covers creating a person.
Ownership and the reader interest a claim raises:
[truth-source.md](truth-source.md).

The row's name, administrator flag, block and theme choice are written by the
person's own agent (`AbstractUserAgent`, HIL-1404 and HIL-1427) —
[instance-owners.md](instance-owners.md). The theme choice is
`hilos_user.theme_pick`, written on the agent's `hilos_user_theme_pick_write`
ask (HIL-1427).

The nullable `hilos_user.time_zone` choice (`null` for Automatic) is also
written by the person's own agent. The
[AbstractUserAgent](../../../framework/backend/Users/Agent/AbstractUserAgent.php)
handles the internal `hilos_user_time_zone_write` ask, carried by
[UserTimeZoneWriteSignalData](../../../framework/backend/Users/DTO/UserTimeZoneWriteSignalData.php).
It checks that `userId` is its own and writes through
[UserActions::setTimeZone()](../../../framework/backend/Database/Actions/Item/UserActions.php).
It answers with `hilos_user_time_zone_write_done`
([UserTimeZoneWriteDoneSignalData](../../../framework/backend/Users/DTO/UserTimeZoneWriteDoneSignalData.php));
the [users library](../../../framework/backend/Auth/Library/AbstractUsersLibraryAgent.php)
resumes the original action from that done frame. On a successful write,
including a repeat, the agent requests
`hilos_user_sessions_restate`, which refreshes that person's sessions and tabs.

The nullable `hilos_user.language_id` and `hilos_user.locale_id` choices (persisting and
recording the account language and regional format choice) are also written by the
person's own agent. The
[AbstractUserAgent](../../../framework/backend/Users/Agent/AbstractUserAgent.php)
handles the internal `hilos_user_language_write` ask, carried by
[UserLanguageWriteSignalData](../../../framework/backend/Users/DTO/UserLanguageWriteSignalData.php).
It checks that `userId` is its own and writes through
[UserActions::setLanguage()](../../../framework/backend/Database/Actions/Item/UserActions.php).
It answers with `hilos_user_language_write_done`
([UserLanguageWriteDoneSignalData](../../../framework/backend/Users/DTO/UserLanguageWriteDoneSignalData.php));
the [users library](../../../framework/backend/Auth/Library/AbstractUsersLibraryAgent.php)
resumes the original action (`hilos_language_choice`, carried by
[LanguageChoiceActionDTO](../../../framework/backend/Auth/Library/DTO/LanguageChoiceActionDTO.php))
from that done frame. On a successful write, including a repeat, the agent requests
`hilos_user_sessions_restate`, which refreshes that person's sessions and tabs.

The libraries judge those edits and do what follows them;
creation, including the guest's submitted theme choice and the first
administrator, stays with the users library. The person's agent updates its
own row and performs the loser's block during its merge give; it also removes
the row in its erasure final. After a successful write of the password (changed or
recovered) or of a block flag that really changed, the person's agent sends the
mandatory security notice (`SecurityNotifier`, HIL-294); a notice that cannot be
queued goes to the agent's log and does not undo the write.

The sessions holder authorizes and binds the session; it has no borrowed write
to another person's row. HIL-1898 moved creation of the first administrator
to the users library, HIL-1952 retired the holder's erasure `Remove`, and
HIL-1999 retired its merge `Update`. The
[Writer Map](account-operations.md#writer-map) records these terminal writes
beside ordinary creation. Under the detailed
[erasure canon](account-operations.md#erasure), the personal owner removes its
merge row, `userRenames` and `users` last, after required participant results,
and completes its own request in that final local transaction. That final is
live from HIL-1952 (prepared in HIL-1942) and uses the personal agent's
production `Remove` claim. Under the detailed
[merge canon](account-operations.md#merge), the loser writes its own block
after its merge row in the
[prepared give transaction](account-operations.md#the-prepared-loser-give).
The live merge coordinator sends that owner entry and assignment match from
HIL-1999, which retired the holder's borrowed `Update`.

## What The Framework Does For A Person

Each operation below is the framework's on the target structure, and each row
names the leaf that moves it there. Until that leaf lands, the operation stays
where it is today — a hook the project implements.

| What | Leaf |
|---|---|
| Creating a person, the name shown for one, "an administrator is not deleted" (`assertAdministratorMayDelete()`) | HIL-1194 |
| Renaming a person — the write, the journal row, the notification (`AbstractUserAgent::renamePerson()`, `askRename()`, `afterUserRenamed()`) | HIL-1195, HIL-1404 |
| Creating the first administrator through the users library (HIL-1898), granting and removing rights (`AbstractUserAgent::writeAdminFlag()`), blocking (`AbstractUserAgent::writeBlockFlag()`, with its notice), whether one person may take another over (`assertImpersonationAllowed()`) | HIL-1197, HIL-1404, HIL-294 |
| The `ADMIN` gate (`BrowserContext::isAdmin()`), reading `block` (the column itself, wherever a guard stands), the circle of administrators (`AdminAudience`, behind `ADMIN_AUDIENCE`), the "me" the handshake answers with (`AbstractAgent::handshakeIdentity()`) | HIL-1198 |
| The tombstone of a merged account and "is this account already folded" (`assertMergeable()`, the merge table `hilos_user_merge`), the refusals to a folded account | HIL-1199 |
| Erasing a person — the framework deletes the person's rename journal and row after the project's rows, along with accounts folded into that person ([account-deletion.md](account-deletion.md)) | HIL-1200 |
| The people table and the merge-candidates table in the admin section | HIL-1201 |
| Foreign keys onto the person from every framework table that points at one | HIL-1202 |
| A person's published photo, keyed by the person and linked to the files registry | HIL-1205 |
| `name` and `lastActivity` on the frontend `User` entity | HIL-1193 |

What stays the project's: hooks over its own columns and its own rows — the chat
messages a merge re-attributes, the project's own tables an erasure clears. The
people library and the sessions library stay abstract by convention alone: the
project registers its own subclass of each, as it does every agent.
`afterUserCreated()` stays the project's hook, because what it writes lands in
the project's own tables — the chat's registration event in its room. How each
of the other hooks is held is decided by the leaf that moves the operation; this
page does not name it.

## A Person's Photo

The optional `hilos_user_photo` table holds the published photo of one person,
linked to its registry file by a restrictive foreign key. The person's agent
writes it (HIL-1409). It is reached through `Hilos::$db->userPhotos[$userId]`,
without a photo column on `hilos_user`. Its details, checking and browser wire are in
[profile-photo.md](profile-photo.md).

## Renaming A Person

A rename is a framework operation (HIL-1195): the people library asks for it
(`AbstractUsersLibraryAgent::askRename()`) and the person's own agent writes it
(`AbstractUserAgent::renamePerson()`, HIL-1404). One transaction in the agent
writes `hilos_user.name` and one row of the framework's rename journal
`hilos_user_rename`: whom (`user_id`), by whom (`renamed_by_user_id`), the old
name (`old_name`), the new name (`new_name`), when (`renamed_at`). A name the
person already carries writes nothing. The journal row is in the person's set,
so the agent claims adding rows to that set alone; the library holds the journal
for editing, to read the row back and let the project's hook add to it.

Who renamed is the owner's frame (2026-09-28, the HIL-1195 interview), in the
owner's words rendered in English: *put the id of the user who renamed into
`renamed_by_user_id`, or null if it was not a user; never mind the old rows.* So
the column holds the person who did the rename — the renamed person's own id
when they renamed themselves — and is empty only when the author is not a person
(the system, a console). The rows the demos carried over from their own journals
never recorded the author and are empty there. When an author's account is
erased, the database clears the reference and the row stays: it is the renamed
person's history.

On the agent's answer, the library tells a person renamed by somebody else — an
empty author included — with the framework notification `user.renamed`
(`UserNotificationType::RENAMED`), not a mandatory one; then the project's hook
`afterUserRenamed()` runs with the journal row. What the hook writes is news: its
failure is logged and does not undo the rename. Then the library answers whoever
waits: the card under the name it gave, or — for a person renaming themselves —
their own connection, and only with a refusal.

The handler of `hilos_user_admin_rename`
(`HilosSignalConstants::HILOS_USER_ADMIN_RENAME`) is the framework's, and so is
the forwarding from the person's card (`AbstractHilosUserPage`); the project's
check BEFORE the rename — the chat demo's moderation of a name — stays the
project's. The journal is born with its foreign keys onto `hilos_user`.

A project that needs something of its own on a rename row extends the journal by
[../orm/inheritance.md](../orm/inheritance.md); the chat demo's link from a
rename to the event of its feed is the first case: the column `event_id`, which
the users library's `afterUserRenamed()` now links through a frame to the renamed
person's owner after creating the feed event — empty in the framework and left
for exactly this (HIL-1196). The hook remains. Creating the feed event there is
creation; linking an already-created journal row is a later write, performed by
the renamed person's owner (HIL-1896).

When chat history is cleared, `ChatAgent` reads the journal to find linked users
and obtains confirmed unlink from each journal's personal owner before deleting
the events. Neither a database `SET NULL` nor deletion of the journal before
its event ids were read substitutes for that hand-over.
HIL-1952 retired the holder's borrowed journal-removal grant; the personal
owner deletes its journal in the live final transaction after required results.

For erasure, the rename-feed event ids are kept by the capture of the journal's
personal owner, whose transaction takes the journal off them
(`UserRenamesActions::unlinkForErasure()`, `ChatErasureRenameFeed`); `ChatAgent`
reads them from that capture and writes no journal. The chat's
`afterUserRenamed()` writes no feed event, and asks for no link, for a person
whose erasure has begun. These guards and the capture are live from HIL-1952.
That owner deletes its journal only in the final personal transaction after
required results; the final uses its production `Remove` claim (prepared in
HIL-1942). These are the erasure steps of
[account-operations.md](account-operations.md#erasure); neither gives
`ChatAgent` a new journal write.

## Taking A Person Over

Whether one person may take another over is
`AbstractSessionsLibraryAgent::assertImpersonationAllowed()`, the one judge of
both ways in — the person's card and `impersonate:start`. The asker must be an
administrator, and only then is the target looked up. Then the impersonation
settings (`ImpersonationSettings`, HIL-1170): impersonation must be allowed
(`auth.impersonation.allowed`), and a blocked person, a frozen person (by
`AccountStandingResolver`) or another administrator is taken over only while
its switch is on (`auth.impersonation.blocked`, `.frozen`, `.equal`). A refusal
speaks the words the card shows under its switched-off button
(`ImpersonationMessages`). The asker naming themselves is not "another
administrator": the library refuses that on its own, after. An account folded
into another one is refused before any setting is asked (HIL-1292): a tombstone
is nobody to act as, whatever the settings allow, and its card offers no
takeover.

Whom may be taken over — `.blocked`, `.frozen`, `.equal` — is judged at the
start and nowhere later: a takeover under way is not ended by a later switch,
the way a sign-in method switched off signs nobody out. Impersonation itself
switched off (`auth.impersonation.allowed` from on to off, HIL-1308) returns
every takeover under way to its administrator, by whichever door it was
written. The settings library holds the answer to that write and sends the
session holder `hilos_auth_impersonation_off_apply`; the holder walks every
session with an `impersonator_user_id` down the path of `impersonate:stop` —
no token rotation, the new identity to every live tab of the session — tells
the administrator why on that session's toast, and only then answers the write.
A tab on another node of a cluster comes back on its own handshake, which
already reads the rewritten session row. What may be done inside is judged on
every action instead ([page-access-control.md](page-access-control.md), *The
takeover gate*).

## A Merged Account

The tombstone of an account folded into another is a framework table, one row
per folded account, and not a column on `hilos_user` (HIL-1199). The owner's
decision D (2026-09-24), in the owner's words rendered in English: *I do not
want to spend a whole column on a rare operation; let us plan a 1:1 table for
it.*

The table is `hilos_user_merge`, mounted as `userMerges`: which account was
folded (`user_id`, the key of the row), into which (`survivor_user_id`), when
(`merged_at`). Keyed by the folded account, so an account is folded at most once
and "is this account merged" is `Hilos::$db->userMerges[$userId] !== null`. The
folded account's agent stops when that row appears. A frame addressed to the
folded account afterwards is refused before the hop, in the words a folded
account was already refused in, and is not sent on to the survivor. Two
columns are null by design: `merged_at` on the rows carried over from the chat
demo's former column, which never recorded the moment, and `survivor_user_id`
only on older rows left when the survivor was erased before HIL-1200 began
taking folded accounts with it.

Its two keys onto `hilos_user` are chosen apart. The folded account is
`RESTRICT`: its row goes only with the account's own erasure, which removes it
among the framework's rows, and a forgotten merge row stops that erasure loudly.
The survivor is `SET NULL`: it lets the survivor's row go if it is deleted first,
without making a folded account an unmerged candidate. Erasure takes folded
accounts first (HIL-1200), so this key does not run on its normal path. The
HIL-1202 confirms this choice as the pattern for the other person keys.

In the live erasure, the circle is fixed before any link is broken
(HIL-1952). Each folded account's
personal owner removes its own merge row before its survivor goes, keeping that
leaf-first order: the merge row is the first row its final deletes, and the
survivor's final waits while any account is folded into it. This is live in
HIL-1952 (prepared in HIL-1942); the holder's former erasure rights were
retired at that switch.

The table remains the sessions library's whole for reads and coordination;
the merge's row writes belong to the personal owners. The sessions holder
opens and drives the durable operation. The loser's agent transfers its own
rows under their existing ids, applies the password fate to its own previous
password, then writes the merge row and its block with its nonsecret result
and separate private hand-over copy. The detailed
[merge canon](account-operations.md#merge) describes this live path.

HIL-1999 connected the browser and CLI entrances to the coordinator and
retired the holder's borrowed merge writes and grants. The survivor admits the
handover under the [durable fence against stale frames](account-operations.md#durable-merge-admission)
and commits its own captured password/protection writes with the exact receipt;
local startup resumes an existing receive obligation from its current rows.
The shared first/hourly holder pass and owner-start resume continue open merge
duties from DB. The [loser cleanup and finishing](account-operations.md#the-prepared-loser-cleanup-and-finishing)
commit copy deletion with strict `{"cleanup":"cleaned"}` after the exact
receipt, then request stop; an exact saved replay can request the same stop.
Startup restores the source from immutable DB proofs before ordinary trust
work, retaining a local idle pin while cleanup is pending or lookup unresolved.
Ordinary access and late service writes stay closed. The keys, chain and readers
below retain their meanings.

The live merge refuses (HIL-1960) when either account is in the circle of an
open erasure operation, from preparation on (owner's decision 2026-11-12,
HIL-1938). HIL-1999 connected this preflight to the owner transfer and receipt
path; the guard remains alongside the erasure cutover.

The second-factor choice is independent of the password choice. A protected
loser requires an explicit transfer, or retaining the survivor's existing
protection when both have one. All five second-factor tables leave no rows on
the loser; the removal delay never becomes shorter. The live reset refusals,
trust revocation and session consequences are specified in
[second-factor.md](second-factor.md#account-merge).

A folded account is refused, both ways, the admin flag and the block
(`AbstractUserAgent::writeAdminFlag()`, `writeBlockFlag()`), an administrator's
deletion after the refusal to an administrator (`assertAdministratorMayDelete()`),
a rename (`AbstractUserAgent::renamePerson()`, before anything is read of the
name), a
takeover (`assertImpersonationAllowed()`, right after the target is found and
before any setting is asked; HIL-1292), and a place in the administrators'
circle (`AdminAudience`) — the last one asked by name even though the merge
blocked it, since the flag can be lifted past the library. Every refusal speaks
`MERGED_ACCOUNT_REFUSED_MESSAGE`. The table is read process-wide beside the
people for that reason. The person's data copy carries both sides of their
merges in its `merges` section.

Where a folded account is seen (HIL-1292): as the `merged` fact of its standing
([account-standing.md](account-standing.md)), shown ahead of the block the merge
left, with the live end of its chain and that account's name — on the admin
card, which says where the account went and offers no action; in the people
list, as a gray "Merged" badge read off the row's inline `merge` slot
(`AbstractHilosUsersTable::SLOT_MERGE`); and on a project's own page of the
person through two computed fields of a person's row,
`HilosUserTableRow::FIELD_MERGED_INTO` and `FIELD_MERGED_INTO_NAME`
(`BrowserContext::computeBrowserField()`, over `UserMerges::liveSurvivorOf()`),
which the chat demo's `/user/{id}` reads as its `userMerge` data and stays on
the merged account's own address with. The chain is followed up to the first
account with no merge row of its own; a chain that stops at an erased survivor
or closes a loop ends nowhere, and the card says so without a link. Chains are
allowed: a survivor may later be merged into a third account. The earlier
tombstone row is not rewritten — it stays the record of who was folded into
whom, and when — and readers follow the chain, up through `liveSurvivorOf()`
and down through `foldedInto()`. An account whose erasure has begun is seen on
the card by its `erasing` standing ([account-standing.md](account-standing.md),
Who Draws What), with no action either (HIL-1957).

## Foreign Keys Onto The Person

Every framework row that belongs to a person points at `hilos_user` with
`ON DELETE RESTRICT`. Account erasure deletes that row in its own transaction
before the person row; any forgotten row refuses the deletion and rolls the
erasure back. The four columns of `hilos_session` also use RESTRICT: erasure
signs out sessions bound to or impersonating the person, clears second-factor
waits and lowers blocked-account cards before deleting the person. A forgotten
session reference must refuse erasure too (HIL-1202).

That rollback is the whole erasure's today, because the erasure is one
transaction. Under the detailed erasure canon
([Erasure](account-operations.md#erasure), step 7) the keys keep the same role
as the last check: a forgotten row refuses the person's agent's final delete
and rolls back that one transaction, the operation stays open at that step with
the safe refusal named — the account's number and the referencing table's name,
kept on the operation and shown in the card's erasure block — and the end is
proved by every owner's recorded result, the soft references among them, which
no key catches. The final and its refusal are live in HIL-1952 (prepared in
HIL-1942). The sessions holder releases its own four references, waits and
cards in its live participant step:
`eraseAccountSessionsPart()` records `{"sessions":<n>,"accessLog":<m>}` in the
same transaction and tells the tabs after the commit (HIL-1952). These parts
are live on the owner-local path. The keys, their `RESTRICT` /
`SET NULL` choice and the absence of `CASCADE` do not change, and no key is
added to a soft reference by it.

Where a person is only mentioned inside another row, the row survives and the
mention uses `ON DELETE SET NULL`: `hilos_file.owner_user_id`,
`hilos_user_rename.renamed_by_user_id` and
`hilos_user_merge.survivor_user_id`. No person key uses CASCADE; it would delete
rows past their owner's write path. The owner's answer on 2026-10-03 was:
*the erasure itself, and a RESTRICT key*. The rename journal and merge tombstone
were born with their keys; HIL-1202 added the rest across six demos.

A soft reference is kept only with its own reason. The
`hilos_account_deletion.user_id` row deliberately survives the person as the
trace of their request, and the export builder reads it to discard an in-flight
copy. A delivery points softly at its notification because the two are pruned
independently; the verifier circle points softly at a way in because the pair is
named before it has to exist. `hilos_change_log` is an unwritten placeholder
without an Entity or writer; HIL-351 replaces it with partitioned receipts in a
separate database, where MariaDB cannot install these keys
([change-log.md](change-log.md)).
`language_id` and `locale_id` on `hilos_user` are soft references without foreign keys
onto `hilos_language` and `hilos_locale`: those catalog tables exist only when the
I18N feature is configured and selected in a project, whereas `hilos_user` is core
framework infrastructure present in every installation.

The rule "framework stubs never FK across the framework/project boundary" was
revoked by the owner on 2026-09-24 — decision E, in the owner's words:
*let us revoke this rule.* It followed from the person table being the
project's, and that premise is gone. HIL-1202 removed its sentence from the
existing migration stubs; do not copy it into a new stub.

## Anti-Patterns

- A `user` table of the project's own, copied per project. The person is
  `hilos_user`; a project adds columns by extending it.
- A side table of "extra columns" next to the person, or a copy of `hilos_user`
  under a project key. Extend the chain and mount it under `users`.
- A column on `hilos_user` for a rare fact — `merged_into`. The tombstone is a
  1:1 table.
- A soft reference onto the person justified by "framework and project do not
  FK across the boundary". The premise is revoked; declare the key and decide
  its `RESTRICT` / `SET NULL`. CASCADE is not used.
- Renaming a person by editing the row from a project page or agent. The rename
  is the people library's operation, and the journal row and the notification
  come with it.
- Naming here what a neighbouring leaf introduces — the mount point, the
  journal's columns, the tombstone's name. This page states the rule; the leaf
  states the name.

## Related

- [account-deletion.md](account-deletion.md) — the erasure and its order.
- [admin-features.md](admin-features.md) — the admin boundary and the account
  card.
- [../orm/inheritance.md](../orm/inheritance.md) — how the chain is extended.
- [../orm/entity.md](../orm/entity.md) — the verdict and the set an Entity
  declares; the soft references that keep their reason.
- [truth-source.md](truth-source.md) — who owns the collection.
- [account-operations.md](account-operations.md) — the approved research design
  of the split erasure and merge; not code.
