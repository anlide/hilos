# Page Access Control

Access to a page is controlled by two layers, checked in this order:

1. **The page access level** (`ACCESS_LEVEL` constant, `PageAccessLevel` enum) —
   a hard gate every page carries. The framework admin surface is **closed by
   default**: `AbstractHilosPage` inherits `ADMIN` to all of its descendants,
   and openness is an explicit declaration on the page class.
2. **Declarative browser guards** in the page's `BROWSER` config — resource and
   subscriber checks a page opts into (`DB_EXISTS`, `ACCESS`, `AUTHENTICATED`).

A guard is page data, not an interface or an authorizer object: the same
mechanism that enforces "does this resource exist" (404) also enforces "may this
connection see this page" (403).

This is the low-level mechanism. A future role/permission system (RBAC) sits on
top of it; it does not replace these layers. The admin view mode relaxes the
first layer for looking, not for acting: with the mode on, a non-admin on an
`ADMIN` page is shown the page and refused its actions
(`PageAccessVerdict::VIEW`) — [admin-view-mode.md](admin-view-mode.md).

## Page access levels (the closed-by-default gate)

Every page class declares (or inherits) `ACCESS_LEVEL`, a `PageAccessLevel`:

- `PUBLIC` — no identity check. The `AbstractPage` default, so project pages
  keep the anonymous-read model unless they declare otherwise.
- `AUTHENTICATED` — the connection must resolve to a user, else 401.
- `ADMIN` — the connection must also act as an admin
  (`BrowserContext::actsAsAdmin()`: the `isAdmin()` seam, or an administrator's
  rights carried into a takeover — *The takeover gate*, below), else 403
  (401 when anonymous). The `AbstractHilosPage` default: every framework admin
  page is closed unless it explicitly relaxes its level.

The framework relaxations are pinned by an exact-composition unit test
(`PageAccessLevelRegistryTest`): `PUBLIC` = About/Terms/Privacy/License,
`AUTHENTICATED` = the profile and its sections, everything else `ADMIN`. Note
`AbstractHilosProfileSectionPage` extends `AbstractPage` directly and declares
`AUTHENTICATED`; the profile root and its section pages inherit that declaration.
Since `AbstractPage` defaults to `PUBLIC`, omitting the level on the shared
profile base would open the profile pages to guests.

`PageAccessGate` is the single carrier of the rule and is enforced at:

- **subscribe** — `PageSignalRouter::dispatchPageSubscribe`, *before*
  `onSubscribe`, so the page builds no payload for a session that will be
  refused. The freeze, the route params and the page's own browser guards follow
  in the same breath, through `BrowserContext::assertSubscriptionAccess()`. The
  denial is a `PageSubscriptionException`, so the subscription stays alive for
  live-promotion (sign-in / admin grant resumes delivery without re-subscribe).
  The update path (`dispatchPageUpdateSubscription`) is judged the same way, on
  the params the update would leave the subscription holding.
- **every delivery** — `BrowserContext::assertPageGuards`, after the
  protected-mode lockdown and before the browser guards, which starves a denied
  kept-alive subscription of fan-out and table windows. This second point is
  load-bearing: most admin pages declare no browser guards at all.
- **actions** — `PageSignalRouter::dispatchAction` reaches `runAction()`, which
  asks three gates before the handler, in the order below.

All three gates share `LookOnlyActions::opens()`: an action is open in look-only
states exactly when its owner lists it in `READING_ACTIONS` or it belongs to
`LookOnlyActions::SESSION_ACTIONS`, the one framework list of session actions.
Pages of every access level and agents can declare reading actions; the
dispatcher reads either owner through `ActionHostInterface::readingActions()`.

1. **Page level, for page-owned actions only** —
   `PageAccessGate::assertAction()`: `PUBLIC` passes this step; an `ADMIN`-page
   viewer passes only when `opens()` answers true, otherwise 403 `view_mode`
   (`ActionViewModeException`). For everyone else on a non-public page: a guest
   gets 401 `ActionUnauthorizedException`; a frozen person on a page without
   `OPEN_WHILE_FROZEN` gets 403 `account_frozen`
   (`ActionAccountFrozenException`); a connection that does not act as an admin
   on an `ADMIN` page gets 403 `ActionForbiddenException`.
2. **Sign-in and freeze, for either owner** — `assertActionAuthorized()`: a
   guest calling an `AUTH_ACTIONS` name gets 401. Every action of a signed-in
   frozen person is judged: `opens()` passes; a declared freeze exit passes
   only outside a takeover; anything else gets 403 `account_frozen`. An exit is
   an owner's `FROZEN_EXIT_ACTIONS` name or an action of a page declaring
   `OPEN_WHILE_FROZEN` (*The freeze step*, below).
3. **Takeover, for either owner** — `assertTakeover()`: `opens()` passes without
   an `impersonated_action` line; a session outside a takeover passes too.
   Inside a takeover, scope `view` refuses with 403 `impersonation_view_only`;
   with account access off, an `ImpersonationAccountAccess::ACTIONS` name is
   refused with 403 `impersonated`; what passes leaves one `impersonated_action`
   line (*The takeover gate*, below).

A page's level closes the actions the *page* holds, and it does not travel with
the name. An agent action has its own `AUTH_ACTIONS` sign-in requirement and is
judged by the freeze and takeover gates, but has no page-level admin gate —
except an upload: the uploads agent judges it by its target's access level, the
order of a page's verdict ([uploads.md](uploads.md), *Targets And Checks*). The
per-action `AUTH_ACTIONS` list also serves project pages with anonymous reads
and authenticated writes. Which names may leave the page, and the two-step
shape of the ones that may not, is in
[entity-libraries.md](entity-libraries.md#the-lock-does-not-travel-with-the-name-hil-771).

Identity comes from two `BrowserContext` seams (see the identity hook below):
`resolveActionUserId()` answers "which user", and `isAdmin(int $userId): bool` —
answered by the framework from `hilos_user.admin` — answers "is that user an
admin"; the `ADMIN` level asks `actsAsAdmin()` over it. A project without a
mounted browser context fails **closed**: nothing resolves, the surface denies.

## The freeze step (a frozen account)

Between 401 and 403 the gate asks one more question (HIL-945): is the person the
session acts as frozen — past a legal deadline under
`legal.refusal_after_deadline = freeze`? If so, every `AUTHENTICATED` and `ADMIN`
page refuses them with `PageAccountFrozenException`, 403 `account_frozen`. The
step comes after 401, so an anonymous visitor is asked to sign in, and before the
admin 403, so a frozen administrator is told about the freeze and stays out of
the admin. A `PUBLIC` page passes, and a viewer of the admin view mode never
reaches the step.

The action freeze gate then judges **every action of a signed-in person**,
whether or not it is in `AUTH_ACTIONS`, and whether its owner is a page or an
agent. `LookOnlyActions::opens()` lets the owner's reading actions and the
framework's session actions through. The exits are declared at their place,
never in a list beside the gate: `OPEN_WHILE_FROZEN = true` for a page and its
actions, `FROZEN_EXIT_ACTIONS` for an action of either owner. An action that
needs one of these exit declarations passes only when the session is **outside
a takeover**; inside one it is refused with `ActionAccountFrozenException`,
403 `account_frozen`, even if the takeover allows writing. Reading and session
actions still pass the common rule.

A `PUBLIC` page therefore does not open writing to a signed-in frozen person.
Conversely, a reading declaration does not open a page the first gate refused:
the page's level is judged first. A guest's `AUTH_ACTIONS` requirement also
stays in force. What the freeze is, the one place that composes it, and the exact
exits: [account-standing.md](account-standing.md).

## The view verdict (the admin view mode)

With the admin view mode on, the gate answers an `ADMIN` page with a third
verdict for a connection that did not prove an admin — *view*, beside allow and
refuse: `PageAccessGate::verdict()` returns `PageAccessVerdict::VIEW` where it
returns `PageAccessVerdict::ALLOW` for an admin, and a refusal stays an
exception. `PageAccessGate::assert()` — may the connection look — lets *view*
through: the subscription, its update and every delivery go, and each frame that
leaves for such a viewer passes the personal-data bridge, asked per delivery by
`BrowserContext::isAdminViewModeViewer()`. `PageAccessGate::assertAction()` —
may it act — refuses a viewer with `ActionViewModeException` (403 `view_mode`),
except when `LookOnlyActions::opens()` answers true. The framework session
actions are owned by the sessions agent, so this page-only gate never meets
them. The error text of a failed action goes by the actor, not by the page's
level: only a connection that proves an admin now (`PageAccessGate::provesAdmin()`)
is told the exception's class and message, and a page's own frame carries
`AbstractPage::failureText()`.
With the mode off, everything below in this document holds without a
qualification — except that the text rule holds there too: a non-admin whose
action the gate refused is not told the text of the refusal. The mode whole —
the switch and its production latch, who a viewer is, the bridge, the browser
side, what a new admin section owes — is [admin-view-mode.md](admin-view-mode.md).

## The takeover gate (an administrator inside someone else's account)

Inside a takeover the impersonation settings (`ImpersonationSettings`, HIL-1170)
are read live on every action that writes, by
`PageSignalRouter::assertTakeover()`, right after the sign-in and freeze guard.
An action writes exactly when `LookOnlyActions::opens()` answers false,
whatever its owner's access level or `AUTH_ACTIONS` list. This gate lets the
owner's reading actions and `LookOnlyActions::SESSION_ACTIONS` through without
reading the session row or writing an `impersonated_action` line. Subscriptions
and table windows do not enter this action gate. For every other action the
administrator behind the connection is read off the session row
(`Takeover::administratorBehind()`); outside a takeover the action passes.

- `auth.impersonation.scope = view` refuses every writing action with 403
  `impersonation_view_only`.
- `auth.impersonation.account_access` off refuses an action that touches the
  sign-in (`ImpersonationAccountAccess::ACTIONS`) with 403 `impersonated`.

Guest sign-in actions are writing too — login, registration, password reset,
links, OAuth (including `HILOS_OAUTH_RESUME`), device keys and second factor at
sign-in. Being outside `AUTH_ACTIONS` does not open them to a view-only takeover
or a signed-in frozen person. To enter as someone else, sign out or use Stop.

Both takeover refusals are `ActionImpersonationException`. Like `view_mode` and
`account_frozen`, they are journaled by `failAction()` as one INFO verdict with
no trace. Every writing action that passes the gates inside a takeover leaves
one journal line
`impersonated_action {event, admin, user, host, action, session}` with both
people. It carries the event and the action name together and is found by either
filter; no duplicate line is needed. Reading and session actions leave no such
line. The takeover's start and stop still have their own `impersonate_start` and
`impersonate_stop` events.

Carried admin rights (`auth.impersonation.carry_admin`) open the admin surface
through `BrowserContext::actsAsAdmin()`, the one question the `ADMIN` level and
the admin view mode ask: the connection's person is an admin, or an admin works
inside their account and the setting carries the rights in. Only the surface
is carried: the actions on people — rights, block, deletion, merge, another
takeover — re-check the active administrator at their owner
(`AskingAdministrator`) and refuse a session inside a takeover whatever
`actsAsAdmin()` answers. Whether and whom a takeover may start is judged by the
sessions library at the start, not here
([people-table.md](people-table.md)).

## Declaring a guard

Guards live under `BrowserConfigKey::GUARDS` in a page's `BROWSER` const — a list
of maps, each keyed by `BrowserGuardKey`:

```php
// demo/chat/backend/Pages/BotPage.php
public const array BROWSER = [
    BrowserConfigKey::SIGNAL => ChatSignalConstants::SUBSCRIPTION_PAGE_BOT,
    BrowserConfigKey::PARAMS => [
        BotPageSubscribeParams::BOT_ID => [
            BrowserParamKey::TYPE => BrowserParamType::POSITIVE_INT,
            BrowserParamKey::REQUIRED => true,
        ],
    ],
    BrowserConfigKey::GUARDS => [
        [
            BrowserGuardKey::TYPE => BrowserGuardType::DB_EXISTS,
            BrowserGuardKey::SOURCE => ChatBrowserSource::DB_BOTS,
            BrowserGuardKey::KEY => ChatBrowserRef::BOT_ID,
            BrowserGuardKey::ERROR => BrowserSubscriptionError::NOT_FOUND,
        ],
    ],
];
```

No page declares an `ACCESS` guard today. An admin page is closed by the
`ADMIN` level, not by a guard on the admin flag: the level is what the admin
view mode opens for looking, while an `ACCESS` guard is judged after the level
and keeps a viewer out ([admin-view-mode.md](admin-view-mode.md), *The View
Verdict*).

Guard types (`BrowserGuardType`):

- `DB_EXISTS` — the route-param `KEY` must resolve to a row in `SOURCE`,
  otherwise 404 (or 403 if `ERROR` says so). Checks a *resource*.
- `ACCESS` — the subscribing connection's current user must hold a truthy `FIELD`
  on `SOURCE` (e.g. `User::admin`), otherwise 403 (401 when anonymous). Checks
  the *subscriber*.
- `AUTHENTICATED` — flagless: the connection must resolve to a user at all,
  otherwise 401. For a page whose only requirement is "signed in", prefer
  declaring `ACCESS_LEVEL = PageAccessLevel::AUTHENTICATED` instead — one access
  rule on the class beats a parallel guard entry (the former framework users of
  this guard type migrated to the level in HIL-441).

Guard keys (`BrowserGuardKey`): `TYPE`, `SOURCE`, `KEY` (DB_EXISTS route param),
`FIELD` (ACCESS flag column), `ERROR` (which code to raise on a miss).

## Who the subscriber is — the identity hook

`DB_EXISTS` checks a resource by a route param and needs no identity. `ACCESS`
must know *which user* is behind the WebSocket accept key — and that mapping is
project-owned state (RT `connections`) the framework cannot see. One protected
hook bridges it, and it answers **three** states rather than two: this user, no
user at all, or not known yet. The framework default is a settled "nobody":

```php
// BrowserContext — no acceptKey→user map exists at framework level
protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
{
    return ConnectionIdentity::resolved(null);
}
```

The project overrides it on its `BrowserContext` to read its own RT identity:

```php
// ChatBrowserContext
protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
{
    try {
        $connection = Hilos::$rt?->connections[$acceptKey];

        return $connection === null
            ? ConnectionIdentity::pending()
            : ConnectionIdentity::resolved($connection->userId);
    } catch (Throwable) {
        return ConnectionIdentity::resolved(null);
    }
}
```

`userId === null` on a settled answer → the connection is treated as
unauthenticated for the guard → 403. The admin-flag read itself is not new code:
the `ACCESS` guard reuses the guard source mechanism (`SOURCE` = users, the
resolved id, `FIELD` = admin).

**Why the third state exists (HIL-599).** The connection is identified by the
agent that owns its WebSocket, in *that* agent's worker, while the guards run in
whatever worker serves the page — with the RT sync in between. A frame arriving
inside that window used to read as a guest and be answered 401, so a signed-in
person reconnecting saw "sign in". A missing row now means *pending*, and
`PageSignalRouter` parks the frame — page subscribe, action, table viewport
alike — in a per-connection FIFO queue instead of judging it, sweeping the queue
on the worker tick once the row lands. After 500 ms of waiting the frame is
judged exactly as it would have been without the queue, so nothing here can make
a connection worse off than before. A storage failure stays a settled "nobody"
on purpose: a broken registry must close access, not suspend it.

`resolveCurrentUserId()` is `final` — it is now the flattened reading of this
seam (`->userId`), not an override point, so a project has one identity source
and not two that can disagree.

The **page access level** uses a second seam next to it: `isAdmin(int $userId):
bool`. The framework answers it from its own person table — the admin flag of the
user's `hilos_user` row; a missing row, or a process with no database layer,
denies, while a failed read is thrown rather than turned into a denial
(HIL-575). The block is not looked at: a blocked account holds no session to ask
with (HIL-289). Unlike a declarative `ACCESS` guard, the seam runs in whatever
worker serves the page, so it reads a source readable there — the framework
declares `users` in `HilosDbContext::processWideReadCollections()` (HIL-750). A
project may override the seam when it decides otherwise; when a central
authorization hook lands (HIL-309), only this method's body changes. The level
asks it through `actsAsAdmin()`, which adds only the rights carried into a
takeover (*The takeover gate*). [Site MCP admission](site-mcp.md#admission) asks
the seam directly for a caller who is a person, when an operation requires more
than guest access, and an `admin` operation needs a yes.

## Error codes

A guard failure throws a `PageSubscriptionException` subclass, which is caught and
sent to the client as a `subscription_page_error` signal. One child is the
exception: `PageMovedException` (301) is not a refusal and is answered with the
`page_moved` frame, below. The refusal frame carries the
exception's HTTP status and error code, but not its message: that text is written
for the journal, and the router logs it in full on the refusal's info line, while
`PageSubscriptionErrorSignalData::forStatus()` supplies required `title` and
`message` from the server's `PageErrorMessages` catalog. The frontend displays
those words and uses the codes only for behavior
([the refusal-copy rule](../frontend/wire-protocol.md#a-failure-reason-is-a-domain-sentence-never-an-engine-message)):

- 404 `not_found` — `PageResourceNotFoundException`: the resource is missing.
- 404 `not_served` — no page class registered by the project serves the key, including a page of an inactive feature. The master answers when
  the subscription has no destination; a fallback page agent answers when its factory has no page. This is not a guard verdict, and the client
  does not wait for an access reassessment that nobody can answer. The client draws the same refusal for a page its view layer has not built (`HILOS_UNBUILT_PAGES`), without sending a subscription frame.
- 403 `forbidden` — `PageForbiddenException`: authenticated but lacks rights.
  This is the admin gate — a guest is authenticated by its cookie, just not admin.
- 403 `account_frozen` — `PageAccountFrozenException`, a `PageForbiddenException`
  with a code of its own: the person is frozen and the page is not open while
  frozen ([account-standing.md](account-standing.md)). It opens no sign-in, and
  every place that handles a 403 handles it unchanged.
- 401 `unauthorized` — `PageUnauthorizedException`: not authenticated at all.
  Raised by the `AUTHENTICATED`/`ADMIN` access levels and the `AUTHENTICATED`
  guard; the frontend mounts the in-place sign-in surface over the page.
- 301 `moved` — `PageMovedException`: **not** a refusal. The page lives at
  another address now, and its own check of the address names that address: the
  key of the target page and all the params of its address. The answer is the
  `page_moved` frame, which carries no code and no words for a person, sets no
  page debt, and replaces `page_response`
  ([wire-protocol.md](../frontend/wire-protocol.md#page-subscriptions-01)). The
  access verdict comes first, so only a subscriber who would be let in at the
  old address is told the new one. Do not guard the param that carries the
  address with `DB_EXISTS`: the guard answers 404 for the old value before
  the page can say where it went.
- 500 `internal_error` — `PageInternalErrorException`: **not** a guard verdict.
  The declaration itself is broken — a `SIGNAL` that is not a name, a guard of an
  unknown `TYPE`, an access guard with no `FIELD`, a source naming no collection.
  Nothing the subscriber did produces it and no sign-in clears it; it is the
  page's own `BROWSER` const that has to be fixed. It is reported rather than
  read as "this page has no browser data", the silence that used to make a typo
  indistinguishable from a plain page.

An action the gate refuses is answered on `action_error`, not here, with the
codes of the page — 401 `unauthorized`, 403 `forbidden`, 403 `account_frozen`
(`ActionAccountFrozenException`, carried on a tracked and an untracked action's
error alike) — and its own: 403 `view_mode` (`ActionViewModeException`),
the refusal of a viewer of the admin view mode, and 403
`impersonation_view_only` / `impersonated` (`ActionImpersonationException`),
the refusals of the takeover gate. `ActionViewModeException` and
`ActionImpersonationException` declare `PersonFacingFailure` and carry their safe
server reason; unmarked exceptions keep the generic action reason. The codes
and access behavior are unchanged.

## Guards run on EVERY delivery path

A guard checked only at subscribe leaks: reactive and viewport updates would
still reach a rejected subscription. Guards are re-checked on every path that
delivers page data:

- **subscription request** — `PageSignalRouter` asserts the guards through
  `assertSubscriptionAccess()` before the page builds anything (throws → error
  signal). It runs on the request and not inside the snapshot, so it also covers
  a page that declares no browser config and one that declares guards but names
  no browser signal — both of which the snapshot returned early on, leaving the
  freeze to the client's own placeholder.
- **reactive fan-out** — `emitBrowserSignals` calls the non-throwing
  `pageGuardsAllow()` per accept key (memoized for the pass) before delivering.
- **viewport** — `sendTableWindow` runs the same check before sending a window.

While a guard fails, the fan-out delivers no page data to that connection.
If a language change superseded a queued first 403 or 404, the
[subscription retry](browser-source-fanout.md#page-translation-refresh)
runs the guard again and can report a current 403 or 404 even while delivery
owes a full answer.

A broken declaration is skipped the same way, but for one subscription only: the
fan-out catches `PageInternalErrorException` around each subscription's turn,
logs it, and moves on to the next; `sendTableWindow` does the same around the
window it was asked for. Those traps are not tidiness — both paths are
dispatched bare (nothing between them and the worker's `exit`), and a
declaration is static, so without them one mistyped `BROWSER` const would take
the worker down on every flush or window request and `ensureMinWorkers` would
restart it straight back into the same one, with every other subscriber on that
worker as collateral. Only the subscribe path lets it through, and on purpose:
there it reaches the client as the 500 above, which is the one place a person
sees it.

## Preserve-on-fail and live-promotion

A failed guard does **not** tear the subscription registration down — preserving
that registration is intentional. It enables *live-promotion*: open `/user/10`
when only 9 users exist → 404 ErrorPage; user #10 is then created → the same
live subscription resumes delivering on the backend with no re-subscribe. The
access case is symmetric: a person denied access is granted the required flag →
delivery resumes.

This rules out both tearing the subscription registration down and a static
"guard passed" tag set once at subscribe. The guard is re-evaluated dynamically
on each delivery (above), so the instant it passes, delivery resumes.

A 404 or 403 clears the client's page scope, so the preserved subscription is
owed a whole page, just as it is after an internal error on the first answer.
Once the guard passes, the next eligible source fact or requested window tries
`PageResender` → `PageSignalRouter::resendPage()`: the page's own data,
`pageLabel`, `pageLead`, `pageBreadcrumb`, `pageChildren`, and its browser part
arrive in one complete `page_response`. A failed or refused probe stays silent
and keeps the debt; a complete answer pays it, and later facts may be deltas.
The same debt applies when reassessment or a subscription update sends a new
error that clears the scope. See
[Coming Back Without A Reload](browser-source-fanout.md#coming-back-without-a-reload).

On the frontend, that `page_response` for the current page clears the error
view (`PageSubscription.ingestPageResponse`), so the promoted page replaces
the error surface where the visitor is standing, with no navigate and no refresh.

**The 401 is the one status data does not lift.** It is not a denial waiting to be
overruled — it is the auth gate holding the page while the person identifies
themselves, and it comes down by `HilosRouter.clearPageError` from the gate's own
resume (`createAuthGate`), never by an answer. The gate postpones that resume
while the session owes an ack (HIL-422), and an answer clearing the 401 inside
that window would pull the sign-in surface out from under the panel and show a
page nobody has acknowledged. The payload is ingested all the same, which is why
the resume costs no round trip: the page is already in the scope when the error is
lifted off it.

### A refusal releases what the page holds

A domain refusal during subscribe, access reassessment, `resendPage`, or a
change of params calls `AbstractPage::onUnsubscribe()` before any refusal
frame. A silent resend still runs the release. The router logs a release
failure and sends the refusal when that path reports one. A 401 follows the
auth gate's resume path without setting page debt.

Everything the page opened for that connection outside the page answer is
released in `onUnsubscribe`: its subscriber set, a viewer count, a channel at
another agent. A call for a connection the page was not serving is an empty
move.

What stays is the subscription registration, and the debt a failed answer
owes. A later admission does not revive what was released; the next
`onSubscribe` registers it again.

A temporary 500 when resending or reassessing the same subscription and
params calls `AbstractPage::onDeliveryFailure()`, even on a silent probe.
The first 500 from a browser publication also invokes that hook through the
serving worker before sending the error. The default hook delegates to
`onUnsubscribe`. The serving page can preserve recovery state such as a
window descriptor. The subscription mirror and last resource link stay
available so a later source fact can find the page and send it whole.
Failures in the initial subscribe or the params-update handler use
`onUnsubscribe`.

A live refusal of a row deleted while the page was open uses this same
release. `PageSignalRouter::refuseDeletedResource` calls
`releaseUnservedConnection` before the frame. The method runs
`onUnsubscribe` and drops the resource link through
`SubscriptionRegistry::clearPageResource`. The subscription registration
stays. A 401, 403 or 503 from the access gate or the browser guards goes
out as that status and carries no deletion line. Every other result of
those guards is the ordinary 404 with the line. The page's own subscribe
is not called. Which flush decides to refuse is in
[browser-source-fanout.md](browser-source-fanout.md#a-deleted-row-before-grouping).

A move to another address releases in the same way, though it is not a
refusal: on the roads that open a page the `page_moved` answer follows
`releaseUnservedConnection` like a refusal frame, and the live move of a row
whose address was renamed goes through `PageSignalRouter::moveRenamedResource`,
which calls it before the frame. The subscription registration stays until the
client's next `page_subscribe`, and no page debt is set. That subscribe is
judged whole at the new address
([browser-source-fanout.md](browser-source-fanout.md#a-renamed-address-before-grouping)).

The window and the limit are named, and neither is closed. The window runs
from the write that removes the rights until the stop reaches the file owner:
the time the signals are in flight, tens to hundreds of milliseconds. The
owner's tick inside that window may send one batch of lines, and an answer to
a read handed over before the removal may likewise return one page of lines.
A rights change nobody announced — a flag written straight into the database —
is not noticed, the same as the rest of re-deciding an open page, the limit
written under
[Re-deciding an OPEN page when rights change](#re-deciding-an-open-page-when-rights-change)
(**The limit, written down rather than engineered away**).

## Re-deciding an OPEN page when rights change

Live-promotion answers "the guard starts passing". It does not answer the moment
the *verdict itself* changes: the access verdict is reached once, at subscribe,
and afterwards only re-checked as a gate on delivery. So a revoke used to leave
privileged content on screen and a grant used to leave a 403 there, both until the
person reloaded. Re-deciding closes that (HIL-621).

**The announcement is part of the operation.** The sweep is started where the
user's tabs are TOLD who they now are, next to the handshake re-send that already
tells them what they may now show — the shared owner of the project's connection
rows, which applies the `hilos_session_state` frame the project hands it, described
in full below. A rights change gets there the way every other identity change does:
`AbstractSessionsLibraryAgent` answers the grant command, has the person's agent
write the flag (HIL-1404), and on its answer restates that person's sessions
(`announceAdminGrant`). The connection copy supplies its known session tokens first,
with their existing accept keys; then every unexpired session row for the person is
added if it was not already named. A stored session with no sockets in that copy
still gets a frame, with `acceptKeys: []`. So a project mounting the framework grant
gets the re-decision by inheritance: it hands the frame over and has no call site of
its own to start (HIL-729).

`PageAccessReassessment::forUser($userId)` queues one `page_access_reassess_user`
announcement naming that person and returns. Each worker of the cluster then runs
`PageAccessReassessment::sweepThisWorker($userId)` over its own live page
subscriptions, reads each accept key through `BrowserContext::connectionIdentity`,
and queues one `page_access_reassess` frame per page that user has open there. Each
frame is routed exactly like the subscribe it re-judges — to the page's own agent, by
the same page→agent resolution — and answered by the same code, so allow sends a full
`page_response` and deny sends the `subscription_page_error` the same verdict would
have produced at subscribe. One path, one shape on the wire. With the admin view mode
on, a revoke on an `ADMIN` page is answered with the page as a viewer sees it rather
than the 403, because the same gate answers *view* there
([admin-view-mode.md](admin-view-mode.md)).

**Announcing and sweeping are two steps because they live in two processes**
(HIL-644). The pages of one person are spread across workers of every node, while who
is behind a connection can be answered only where a browser context is mounted — in a
worker. So the writing worker announces, the master fans the announcement out to
every local worker link and publishes a `reassessUser` order in its
`browser_connections` topic for every remote node known at issue time, slaves
included (HIL-1306). A receiving node does not republish it: the
subscription mirror lives in a worker of the node serving the page's agent. It
writes the announcement to its workers at once when the master's effect queue is
empty, and otherwise after the frames that arrived before it. Each worker sweeps
the mirror it owns. The topic order waits for the restored RT copy and for complete
delivery to the original worker links. The publisher keeps its order across
link and logical session loss. During an active verification window, receiving
workers share the [freeze dispatch budget](transport.md#freeze-dispatch-budget)
for visits, encoding and physical IPC writes. The re-decision therefore
reaches every open page of that person, wherever it is served, and not merely
the pages of the worker that happened to write the rights.

The master's local part is one buffered write per worker. It
resolves no identity, walks no registry, and holds no reverse "connections of user X"
lookup — that would be a second source of truth beside
`BrowserContext::connectionIdentity`. The local announcement is queued in the master
rather than acted on at receipt, because the database sync of the flag that was just
written rides the same queue in front of it; a local frame acted on at receipt would
overtake the sync and set a worker re-deciding against a flag it has not seen change. A
received topic order enters the same master effect queue as incoming facts and
agent signals, so the order of one line is preserved.

**A downgrade is the second trigger, and it carries its own criterion** (HIL-652).
Signing out is not a rights change: nothing is written about what the person may
see, the session simply stops being theirs. The by-user announcement cannot serve
it, and not for want of plumbing — a downgrade REMOVES the identity that criterion
matches on. Announced after the runtime write that un-points the connections,
"the pages of user N" matches nothing; announced before it, the pages match but
are judged with the identity being destroyed, so the sweep answers allow and
re-sends the privileged page. Worse than doing nothing.

So the criterion is the accept keys, which the operation holds directly and which
name the same sockets on both sides of that write.
`PageAccessReassessment::forConnections($acceptKeys)` queues one
`page_access_reassess_connections` announcement, and each worker runs
`PageAccessReassessment::sweepThisWorkerConnections($acceptKeys)` over its own
mirror — never asking `BrowserContext::connectionIdentity` anything, which is
exactly what lets it outlive the write. It is a frame of its own beside the by-user
one rather than a payload carrying either, because they are two different
questions and a merged shape would make every receiving worker first establish
which of the two it is holding.

**The seam is one frame, `hilos_session_state`,** published by the session library
through its after-commit path and applied by the owner of the project's
connection rows. `AbstractSessionsLibraryAgent` resolves the stored session but
cannot write those project rows. A project's connection owner extends
`AbstractSessionConnectionsAgent`, takes the frame in its own `onSignalAgent()`
and hands it to the inherited `applySessionState()`.

For an ordinary frame the connection owner takes the named accept keys in order,
then the other sockets its register knows for the session token. A frame with
neither a session id nor a user id never reaches other sockets by token
(`SessionStateRecipients::acceptKeys()`).

The owner checks the id, user and token of every frame with a session id against
the stored session: when it accepts the frame, on each visit to a socket, and
again before the frame's final effects (`SessionStateRecipients::isCurrent()`).
Before each write it also checks that the socket's row is still the one it
accepted the frame for, with the same identity
(`SessionStateTarget::stillAddresses()`). A stale opening names a socket without
a row and no longer matches the stored session: it reaches no socket, and in the
shop it does not wake the saved guest cart transfer either.

A socket without a registered row is eligible only when the frame names that
address alone and carries no request id, action or outcome, and while the owner
does not remember its close. The owner remembers each close it receives for 120
seconds, in its own memory (`ClosedSockets`), so a frame that arrives behind the
close within that time registers nobody. The owner skips a row the project cannot
trust yet, one awaiting unregister, and one already naming a newer session than
the frame.

Two kinds of frame carry a null session id and user id:

- **A connecting guest's frame** carries no request id, action or outcome. It
  reaches the named tab while its row has no session id or does not yet exist.
  The tab's browser inputs can be absent.
- **A frame that answers an action** is sent when the token names nobody any
  more, and not only after a cancellation. A tab whose eligible row has no session
  id takes the ordinary path: the guest handshake, the reassessment, then the
  reply. When no eligible socket is left, the owner sends the initiating socket
  the ordinary action reply alone, with its action name, request id and outcome.
  There is no connection write, handshake, group change, ticket or page
  reassessment.

In every other case with no eligible connection left, the owner returns before
resolving identity, writing RT state or reassessing pages.

The session library takes the accept keys from its copy of the connection rows
and from its own memory of tabs whose handshake it accepted and whose row has not
reached that copy yet (`ConnectingTabs`, kept for 60 seconds at most). It names a
remembered tab in a frame of its own, so an identity change that overtakes the
tab's first frame still registers the row; after a sign-in on a new token that
frame makes the tab a guest of the token the session has left.

The shared owner writes each accepted connection identity before sending its
`handshake_response`. When a response waits on group changes, the owner waits for
the applicable group confirmations and checks that the same connection incarnation
and membership generation still carry the frame. It then queues the page
reassessment of the frame through `reassessSessionPages()`. By default that is
`forUser($userId)` when the frame names a person, or `forConnections(...)` when it
names no user, using only frame-named accept keys whose visits actually applied: an
extra socket found in the project register does not by itself cause a guest page
sweep. A project may override the choice, as the shop does.

The order is the identity, the rotation ticket when there is one, the reassessment
request, the action reply. Runtime writes precede the reassessment request on the
worker's signal queue, and the reply never leaves the worker before that request. It
does not wait for the reassessment to finish on any node. A tab may have eight
replies pending, and one counts until it has left the worker; an action past them is
answered with a failure. A reply sent alone, with no eligible socket left, does not
count towards that limit. At worker IPC, each addressed effect of a visit still
requires the confirmed visit's original row, session identity and membership
generation, with no pending removal of the row.

**A phase change of the node is the third trigger, and it names a SESSION** (HIL-911).
Nothing about the person moves when protected mode opens its verification window, but
what their open pages were answered with does: the operator's tabs stayed subscribed
through the freeze, come off the stub onto the pages they already had, and the backup
page built its reopen section while the phase was still inactive. Neither earlier
criterion fits. The freeze row records the initiator by session hash, not by person,
and the accept keys of those tabs are known to nobody who writes the phase.

`PageAccessReassessment::forSession($sessionTokenHash)` queues one
`page_access_reassess_session` announcement, and unlike its twins it is queued BY the
master and consumed BY the master: which sockets carry a session is answered where the
sockets were accepted. The dispatch pass walks its WebSocket clients exactly as
`sendToSessionClients()` does, collects the accept keys whose hash matches, and turns
the session criterion into those exact keys. It hands every worker the existing
`page_access_reassess_connections` frame and publishes `reassessConnection` orders
for those keys in `browser_connections`; the worker half remains the same
by-connection sweep. A session with no connection on the node announces nothing.
The keys found on this node also go to every other known node as by-connection
orders (HIL-1306). For a verification-window notice, the sender checks the exact
tab and window after the preceding RT writes before each topic publication.
A pending check wakes on application or revocation. Once published, the
recipient re-decides from its current data and reports completion through the
topic. Local notices check authority through the first IPC byte. The one caller is
`DaemonProtectedModeExecutor::enterVerifying()`, through the
`ProtectedModeClientNotifier::reassessPagesOfSession()` seam, and it calls AFTER the
agents are resumed: a page is answered by the agent that serves it, and while the agents
stand nobody would. Closing the window back and the final lift do not call it — behind
the stub nothing of a page is visible, and the lift reloads the pages on the client.

**A freeze that sets in or lifts is one more trigger, and it names the person**
(HIL-945). No right moves, but the gate's answer does: a deadline passing or the
refusal setting changing sets a freeze in, an acceptance lifts it. Nobody writes
such a change as an announcement, so the sessions library finds it on its tick,
comparing each person's standing with what their tabs were told
([account-standing.md](account-standing.md), *Who Keeps Open Surfaces In Step*),
and where `frozen` changed calls `PageAccessReassessment::forUser($userId)` — the
by-user criterion of a rights change, unchanged. The pages a freeze closes get the
`account_frozen` refusal, and once it lifts they are answered again with a full
`page_response`, without a reload.

**The reach is cluster-wide.** The handshake re-send reaches a tab on any master
(HIL-668), and the re-decision announcement reaches workers on every node (HIL-1306).
On each node the announcement follows everything that its sender sent earlier on the
same peer link. A rights write by a third node may arrive by another link, so its
causal lead over the announcement is not ordered by that channel; the reader has the
same guarantee as any other read of a remote replica.

**A tab on another node is re-judged by the agent that serves it.** The bound record
of a per-instance page (`PageAgentIndexRoute`) is kept by the master holding the
socket, while the mirror the sweep walks is in a worker of the agent's node. The
master of that node has no record for such a connection, so it resolves the agent by
the rule that addressed the subscribe: the route param, or the person behind the
connection in its own runtime copy. It hands the frame to that agent and never to
another node. The answer goes to the tab the way any page answer does, under the
token of the page's opening, so the socket master releases with a refusal, and binds
again with the next whole answer, what belongs to that opening. The profile pages
[served by their person](instance-owners.md#what-a-subscription-reads) and the shop's
product, cart and checkout are such pages.

The frame is dropped without an error line when nobody on the node can answer it: the
address leads to another node or to the page's fallback agent, or the person is not
known there yet. So is the frame of a connection of this node with no record of the
page: that tab has left it. A guest's page served by the fallback agent, like the
shop's cart, is therefore not re-judged by the sweep while its tab is on another node.
A change of the person behind the connection does not depend on the sweep: for a page
that follows the connection's identity the socket master queues the re-decision itself.

**A re-decision is not a re-subscribe.** The frame has its own branch in
`DaemonManager::updateSubscriptions`, because a real re-subscribe carries three
side effects that have no place here: the registry entry would be rewritten, the
connection's table viewports would be dropped ("a (re)subscribe reloads the page"),
and the visit would be billed again in analytics. The subscription does not change;
only the answer to it does.

**Pages a rights change cannot move are skipped** — PUBLIC level and no browser
guards. Otherwise granting admin would push a full page answer into every open chat
tab of that person: harmless frames, pure noise.

That skip is also what a project's own admin page must not fall into. A page left
PUBLIC while its route carries `admin: true` is re-decided by nobody, yet the
client reaction below reads the marker and waits for an answer that never comes —
so signing out leaves the tab waiting instead of showing the sign-in invitation.
The marker states surface type; the closure is the page class's own
`ACCESS_LEVEL` (or its guard). See
[admin-features.md](admin-features.md#closing-a-projects-own-admin-page).

**The frontend reacts ahead, the server's answer rules.** `bindAccessReaction`
watches three facts the handshake response carries — the admin marker, the person,
and the node's admin view mode — and splits on which of the first two moved:

- **the marker falls, the identity stands:** draw the 403 and drop the page data at
  once, on an administrative route. Stale privileged rows must not survive one
  frame while the server's verdict is on the wire. With the admin view mode on,
  drop the page data and wait instead, drawing nothing: the server answers with the
  view of the page, not a 403
  ([admin-view-mode.md](admin-view-mode.md), *The Browser Side*).
- **the identity goes** (HIL-652), on an administrative route: drop the page data
  and wait for the answer, drawing nothing. 403 says "not for you", while the true
  answer for somebody who just signed out is the 401 invitation the server is
  already sending — and drawing a verdict known to be wrong while the right one is
  in flight buys nothing.
- **the marker is gained** while a 403 is displayed: return the page to its
  just-navigated state. With the admin view mode on and no error displayed — the
  person was looking at the view — drop the view and wait for the full page.
- **anything else,** including every non-administrative route: no reaction at all.
  There is no "needs a signed-in visitor" marker, so /profile and a guarded project
  page are closed by the server's answer alone.

The client sends nothing in any of them: it never rules on access, and a 403 it
drew wrongly is overruled by the first `page_response` that arrives. The surface
test is the route's own `admin` marker, which states surface *type* rather than
required rights, which is why it is deliberately not the only defense.

Order does not matter and is not synchronized. Handshake before the answer: the
client shows waiting and the answer ends it. Answer before the handshake: the data
cleared the error by itself. A server 403 landing on a 403 the client already drew
is the same state. All four orders converge, so there is no queue and no frame
version.

**The limit, written down rather than engineered away.** A rights change nobody
announced — a flag written straight into the database, or a future grant path that
forgets the call — is not noticed. Detecting it would mean re-deciding every live
subscription's verdict on every tick: a cost paid always, against a case that is
code which already owes the announcement.

This section is one instance of a general obligation:
[../signals/screen-invalidation.md](../signals/screen-invalidation.md).

## The cross-agent guard rule

**An `ACCESS` guard must sit on a page whose subscribing agent OWNS — not mirrors
— the identity sources the guard reads.**

The reactive guard re-check runs inside the agent that fans out that page. If
that agent reads the user/connection identity through a *cross-agent mirror* (a
lagging copy synced from another agent), the guard can flicker to 403 mid-session
on a stale read — flashing the 403 ErrorPage over live content.

Worked example: gating a page served by an agent that only *mirrors* the
users/connections owned by the chat agent flickered to 403 during edits. Moving
the gate to a page served by the chat agent — which OWNS users and connections —
resolves identity authoritatively in-process, with no race. When you place an
`ACCESS` guard, confirm the page's `SUBSCRIPTION_AGENT_TYPE` agent is the truth
source for the `SOURCE` the guard reads.

## Frontend

The `subscription_page_error` signal is consumed at the core level and renders a
full-page error view (by `httpCode`) in place of the page, cleared on navigate and
by the next `page_response` for that page. Demos need no change — the error view
lives in the SDK outlet, and `bindAccessReaction` is wired by `bootHilos`.

**A refused page holds no data**, whoever refused it: the page scope is re-opened
along with the error, not merely covered by it. That matters because the page scope
is the most specific layer of entity resolution — a users-table row carrying
`admin: true` outranks the session's own `admin: false` — and a refused subscription
receives no fan-out to correct the copy it is holding. Before the re-decision every
refusal arrived moments after a subscribe, onto a page scope that had just been
opened and was empty, so this costs those paths nothing.

Granting the flag an `ACCESS` guard checks (e.g. making a user admin) is a
control-plane operation — see [command-server.md](command-server.md). For the
subscription signals these errors travel on, see
[../signals/subscriptions.md](../signals/subscriptions.md).
