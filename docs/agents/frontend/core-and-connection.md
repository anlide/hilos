# Core and Connection

How the Hilos frontend behaves as a running application: the no-refresh SPA
model, the state machines that govern it, and the authoritative-backend rule
that decides when state may change. This is the runtime foundation the other
topic documents build on.

## The no-refresh SPA

The whole application is a single page driven over one WebSocket connection. It
never does a full-page reload during normal use; it stays continuously
self-updating to the current backend state. Because almost everything is
deferred-loaded, **there is a placeholder for nearly every piece of data** — a
view renders its structure immediately and fills each region as data arrives
(see the per-datum state machine below and the tier-1 skeleton / empty / error
components in [sdk-packaging.md](sdk-packaging.md)).

There is an explicit, separate behavior when there is **no** connection — never
an undefined or frozen state. The ordinary shell keeps the page visible and
blocks its controls; the SDK provides an explicit shell opt-out seam for
`/status` (see Disconnect behavior).

Changing a cluster's LEADER page owner also preserves the live document and
socket. Each source master, including one that remains a follower, asks its
existing LEADER subscriptions to recover through the typed `page_resubscribe`
control signal ([wire-protocol.md](wire-protocol.md)). The current page and
params must still match. The browser sends its ordinary subscribe with fresh
table-window descriptors, keeping the same scope and ready screen until the
new owner's complete answer arrives. The subscription window restores declared
facets and focus through their existing messages. Session/protected-mode holds
and server access guards still apply. This recovers a read subscription without
reconnecting, navigating, changing cookies or replaying actions.

## The one exception: a node frozen for a destructive operation

The rule above describes normal operation. Exactly one case suspends it: a node
frozen for a **destructive operation** — a restore is the one this framework
ships. While that freeze is up the node stops serving its pages, and when the
freeze lifts the application does a real full-page reload.

**The freeze lets nobody through, the browser that started the operation
included.** While the node is frozen there is nothing to be let into: the
executor stops every agent but the one driving the operation, so no page
subscription is answered. Every browser gets a maintenance stub naming the
operation in flight, and the operator gets one thing on top of it — the restore
panel, addressed to their own session, which is the only view of their operation
they have left while their pages are shut.

The narrow page exception is the public `/status` file reader: nginx serves its
built shell and public files on a cold load without daemon, handshake or
subscription. Freeze does not replace it with the stub; the stub links to it as
**Service status**. See [status-page.md](../architecture/status-page.md#freeze-and-disconnection).
The Vue, React and Angular shells keep this read-only page available without
opening a page subscription or enabling shell requests, actions or modal
controls. Other pages keep the freeze behavior above.
Angular applies the same public-page exception with page-local interaction;
the shell keeps its caller's interaction policy.

**The ways in belong to the verification phase, and there are two of them.** By
then the operation is over and the agents are back up, so there is a live system
behind the door. The browser that started the operation is let back in by its
own identity, and any browser presenting a valid one-time code is admitted to
check the result. Both admissions belong to the window — they exist only while
it is open, and either way out of it ends them.

The same mode also takes an agent's direct request, without an operation: a
verification window from entry, serving pages to the admitted while others get
the stub; the initiating browser never sees that stub, and lifting still reloads
everyone ([../architecture/protected-mode.md](../architecture/protected-mode.md),
*Manual Maintenance*).

Two bits ride the connection so a surface can tell those states apart:
`acceptsPass` says the verification window is open, `passIssued` says at least
one code is standing, so the field has something it could take.

| Event | What the browser sees |
|---|---|
| a manual F5 inside one's own freeze | the maintenance stub, the same screen it was on before: while the node is frozen the browser that asked is held like every other, so a reload changes nothing |
| a new tab of the same profile | the maintenance stub, held the same way |
| a tab opened *before* the mode was entered | the maintenance stub, and without being reloaded to it — the push that raises the stub skips nobody |
| the verification window opening | the ordinary application, for the browser that started the operation, for every member of the circle photographed at the freeze, and for any browser holding a code: a frame of its own reaches that session, so every tab of it leaves the stub at once and none of them needs an F5. The page behind the stub is answered too — by the server for a page it already held, and by the tab itself for a page subscribe the freeze refused: `PageSubscription` sends it when the mode stops holding the connection; the notification bell joins its group again at the same moment, refused or not, because nothing on the server answers a group a second time (HIL-1079) |
| a reconnect | a fresh welcome with the state for this connection, which can include a lift the tab missed while offline |
| the mode lifting | a full-page reload by default |

**Apply the welcome's send permissions before notifying listeners.** Set
`analyticsEnabled` and the protected-mode status before emitting
`buildMismatch`. If a listener replaces the socket, stop delivering that
welcome. Otherwise, compare the mode with the last status published to
listeners and publish any change before `handshake`. This lets the next
welcome announce a lift applied but never published on the old socket.
For a separate `protectedMode` push, publish even an unchanged status and
use it for subsequent welcome comparisons.

**The reload on the way out is full, and that is not cosmetic.** A page is sent
its data snapshot exactly once, in reply to `page_subscribe`; everything after
that is a delta, and there is no catch-up snapshot to ask for once the database
underneath has been replaced. A page that merely sat through the freeze would
keep its pre-restore rows forever, with a live socket to argue it is fine. The
client hangs the decision on the two bits it already has — it reloads when the
mode neither locks this connection out nor holds a window open
(`!status.active && !status.acceptsPass` in `createHilosConnection`, whose
`onProtectedModeLift` option is the seam for that default). Both halves are
needed: an admitted verifier is told "not locked out" in the very words a lift
uses, and `acceptsPass` is what keeps that verifier from being reloaded out of
the window it was admitted to.

**The initiator is not excepted from that reload.** After a restore the data
behind the browser that drove the operation is as stale as everyone else's, so
the frame that lifts the mode goes to every connection, that one included.

The server half — which connection the freeze recognizes, by what, and where the
gate stands — is in
[../architecture/protected-mode.md](../architecture/protected-mode.md).

## Three orthogonal state machines

Connection state is not one flat machine. Three concerns are modeled
separately, layer in one direction, and **fail independently**.

### Connection — transport liveness

`connecting → connected → reconnecting → disconnected`. Purely about the socket.
A dropped socket moves to `reconnecting` and retries with exponential backoff
and jitter; it does not by itself invalidate identity. A master may also ask a
healthy tab to reconnect with `connection_move`: the state stays `connected`
through the random delay and the wait for outstanding replies, then moves to
`reconnecting` as the next socket opens without a retry pause
([wire-protocol.md](wire-protocol.md#moving-a-tab-to-another-master)).

### Authentication — identity, per session

`authenticating → authenticated → auth-failed`. Identity is established at the
handshake from the cookie credential and re-established on every new socket,
including reconnects — transparently, unless the credential is missing, expired,
or revoked. An `auth-failed` outcome surfaces **globally** (a login or "session
expired" screen), because it concerns the whole session. The handshake, the
cookie credential, and the server-side session store are specified in
[wire-protocol.md](wire-protocol.md).

The step of an unfinished sign-in belongs to the session, not to a tab. An open
sign-in window follows it only when it has nothing to lose: an empty field or an
address the session wrote in and the person has not touched, or the same address
on the field, the terms, a code or the password screen. Another address typed, a
running ceremony, a screen that ends a flow and the window's own action in flight
stay. Leaving a step is the server's to tell: it sends the other tabs of the
session back to the field, naming the address. The rule lives in
`followReportedStep()` of `framework/frontend/core/src/auth/authFlow.ts`.

Of the page changes that close an open window
([rules-and-violations.md](rules-and-violations.md), section E), only the tab
leaving the page closes the sign-in window, and it closes as a dismiss. A
sign-in, a sign-out and a new session are left to the gate's own rules: a
sign-in closes the window unless it still owes an acknowledgement — this tab's
or the one another tab of the session raised — and a sign-out and a new session
leave it standing. The view hands its modal `authGateClosesOnPageTurn` of
`framework/frontend/core/src/auth/authGate.ts`; write no subscription of your
own to the router, the person or the session for it. A refusal of a send whose
opening ended before the answer — the window closed, or closed and opened
again — reaches the person as a toast in the words its plate would have shown;
the demand for consent draws no plate and so no toast (`dispatch()` of
`authFlow.ts`).

### Authorization — permission, per resource

`allowed / forbidden`, evaluated per page, action, or resource, and dynamic. An
authorization denial is **localized**: the affected page or action renders an
explicit "no access" in place — it is never a disconnect and never a logout.
Authorization verdicts arrive as backend signals (a denied subscribe, or an
action `::fail` with an authz reason), consistent with the authoritative-backend
rule below.

### How they relate

They layer in order — connection, then authentication, then authorization — but
a failure at one layer does not cascade into the others:

- socket drop → `reconnecting`; identity remains valid → re-auth is transparent;
- `auth-failed` → global login / "session expired", regardless of connection;
- authorization-denied → localized "no access" on that one page or action only.

Authentication answers *who* you are (one identity per session); authorization
answers *what you may do* with a concrete resource (one verdict per
page/action). They are never merged into a single "logged-in" flag.

## The per-datum state machine

Every datum a view shows carries a state, not just a value:
`unknown → loading → loaded → stale → error`. This is what "a placeholder for
everything" means concretely — the universal skeleton/placeholder system is tied
to this state, not bolted on per component. `stale` is a real internal state
(see Stale data), and the normalized entity store that holds loaded values is
specified in [data-model.md](data-model.md).

## A page shows a placeholder until its subscription answers

A view never renders page content before its page subscription has replied. Until
the reply lands — a data snapshot, or a guard result such as the AUTHENTICATED
401 — the view shows a **placeholder** (a skeleton or a short loading line), never
the real content and never a surface built on an assumed outcome. Rendering early
races the reply: a second, throwaway UI mounts and is swapped the moment the
answer arrives, discarding any state it gathered — the profile sign-in form that
`reset()` mid-input when the 401 landed was exactly this. One reply, one owner of
what shows: the placeholder gives way to content on a snapshot, or to the
auth-gate surface on a 401 — the gate, not the page, owns the sign-in form.

The public `/status` reader waits for a coherent nginx file pair, never for
`page_response`; the [Status canon](../architecture/status-page.md#reading-status)
defines what it shows without a valid pair. This grants no early render to another
subscribed page. The file pair is its own first render boundary; it does not
change when ordinary subscribed pages may render.

The gate stays as it is, and a frame sent ahead of the answer is no longer lost
to it. A page that ships its own state frame before `page_response` is heard: the
connection holds the last frame of each `subscription_page_*` type and hands it
synchronously to a `projectSignal` listener that registers afterwards, so the
view has the state before its first paint. The page subscription decides how long
that lasts — it drops the held frames on subscribe, on unsubscribe, when the page
is put back to waiting, and on a refusal — while a reconnect keeps them, because
the backend re-sends the frame on the new subscribe and blanking the screen on
every socket tremor is worse than slightly stale content. See
[wire-protocol.md](wire-protocol.md) for what a frame under that name must carry.

## Another language reaches the screen whole

The server tells a tab another language in parts: the `handshake_response`
names it, the open page answers again in full, and so does every joined group
of translated content, which is `hilos_languages` and each opened
`hilos_strings:<key>`. The parts carry the number of the decision they belong
to ([Translation Decisions On The Wire](../architecture/language-and-region.md#translation-decisions-on-the-wire))
and come in any order. The parts of one decision are its **translation set**.
Until the set is complete the screen keeps the previous language; then all of it
is applied in one synchronous step, and the browser paints nothing in between.
`bootHilos` binds this with `bindTranslationSwitch()` of
[`translationSwitch.ts`](../../../framework/frontend/core/src/language/translationSwitch.ts);
a connection without the switch hands every frame on as it arrives.

**What completes a set** is judged by what is open now, after every frame and
whenever the page scope changes:

- the `handshake_response` of the decision. A part that comes ahead of it begins
  the set and waits for it;
- the full answer of the open page to its latest opening. After a move to
  another page that page is waited for, and the one left is not. No page is
  waited for where none is open, where the page stands on a refusal, and while
  protected mode holds the connection;
- an answer or a numbered refusal for every translated group the tab has joined,
  one opened meanwhile included. A refusal without a number means the tab is not
  in the group, and protected mode ends every join, so neither is waited for, and
  a `group_response` that was waiting for such a group is not applied.

**Nothing waits where there is nothing to mix.** The parts are applied as they
arrive while the tab has no language to keep, as before its first response;
under the number the screen already stands on, as after a change confined to
formats; and from a server that numbers no decisions, as in a project without
the I18N feature. Nor does a new decision wait for its page and groups when it
keeps the language and the region, as a sign-in, a sign-out or a new socket can:
the response that says so completes the set by itself, as a rule in the same step
that began it. The exception is a language that comes back while frames of an
earlier decision are waiting, as in `en → ru → en`. The set of the later decision
is then gathered to its end: what followed those frames is in the other language,
and the new answers have to cover it.

| Frame that arrives while a set is gathered | What happens to it |
|---|---|
| `handshake_response` | Heard at once; when it names another person, right behind the waiting [signals to the person](#a-signal-and-a-change-of-person). Only its `tabLanguage` and `languageChoice` nodes wait. A response numbered below the latest decision, or without a number after a numbered one, changes neither |
| The open page's full `page_response` and a `group_response`, with the number of the set | Waits |
| `hilos_languages_state`, once the list has had its outcome under the number of the set | Waits |
| `subscription_page_error`, `page_moved`, a refusal of a translated group | Heard at once. A page refusal takes away data the person may no longer see; a refused group keeps the words it has |
| The welcome, `protected_mode`, `rt_staleness`, `hilos_session_rotate`, `connection_move`, `page_resubscribe` | Heard at once |
| Everything else: live changes of the page, `subscription_page_*`, table frames, action replies, other signals | Heard at once until a page answer waits. Behind that answer it waits too, so the order of the stream holds, but for [signals to the person](#a-signal-and-a-change-of-person) when the person changes |
| A full `page_response`, a `group_response` or a group refusal numbered below the latest decision this socket has named | Dropped, the first `en` of `en → ru → en` included |

**The delivery.** The language goes first with its formats, `lang` and `dir`,
then the mark of the choice, then the waiting frames in the order they arrived.
Each frame is judged again as it goes out:

- a frame that waited under a number goes out only if that decision is the one
  being applied;
- a frame of the page goes out only while the page, its opening and its scope
  are the ones it came for, so the rows of a page the reader has left, or has
  been refused meanwhile, are not drawn. A `page_response` is matched by the page
  key it carries, any other page frame by the page that was open when it arrived;
- an action reply always goes out;
- any other signal goes out only while the person the tab had when it arrived is
  still behind the session.

A listener that throws does not cost the other frames their delivery: the first
error is raised after the last frame. A frame that arrives during the delivery is
judged after it.

<a id="a-signal-and-a-change-of-person"></a>
**A signal and a change of person.** The signals of the last kind do not wait
through a change of person. A frame does not say whom it is for, and the server
sends some signals to the next person ahead of the `handshake_response` that
names them: a guest's name in a project with guests, or the empty
`hilos_profile_flows` that closes the profile steps of the person before. So when
a `handshake_response` names another person, or a guest after a person, the
waiting signals go out first, in the order they arrived, and the response is
heard right behind them, whatever number it carries. They overtake what came
ahead of them: the page answer, the frames of the page, the numbered group
answers and the action replies keep their places and wait for the set. A response
that names the same person, or leaves the person out, sends nothing ahead.

A notification for the person before is thus heard while they are still the one
in the tab, and the notification center empties itself when the person changes,
so the next one does not see it. What a change of person does to the toasts on
screen is in
[toasts.md](toasts.md#lifetime-pause-and-what-overflows).

**A later decision** takes the set over. Its own parts alone complete it, and
what followed an outdated answer keeps its place among the waiting frames.

**The wait has a limit**, `TRANSLATION_SET_WAIT_MS`, 5 seconds from the first
part of the set; a later decision does not extend it. Then what has come is
applied, a late part is applied when it arrives, and each joined group that gave
no outcome is joined again once. After the limit the screen can show two
languages until the late part comes. That is the agreed exception, not a defect:
an ordinary switch takes a fraction of a second, and without the limit one failed
part would hold a ready page and the replies to actions until the server refuses
it, which can take 30 seconds
([Timer Ladder](../architecture/transport.md#timer-ladder)).

**A lost socket** drops the set with everything that waited, and the screen keeps
the language it shows. An action whose reply was waiting ends as disconnected,
like one whose reply was lost on the way. Decisions are numbered anew on the next
socket: another language gathers a new set there, and the same one waits for
nothing.

## Authoritative backend — no optimistic updates

This is the keystone rule of the runtime. Every user action does two things:

1. the UI immediately enters a loading or blocked state (the button or form
   shows loading);
2. a signal goes to the backend.

Frontend state then mutates **only** when a backend signal says so — never
optimistically on the client, **not even for the user's own edits** (they render
only once the backend echoes them). The backend is the single source of truth
for every state transition. This removes the entire class of optimistic-rollback
bugs and pairs with the universal loading state and the placeholder model.

The one edge to handle deliberately: an action whose reply never arrives (the
socket dropped mid-action). The UI must exit its loading state via the action
timeout, tied to the Connection machine — the form never hangs forever. The full
action lifecycle (deferred ~0.3s loading, `requestId`-correlated reply, ~30s
timeout, orphan reconciliation) is in [wire-protocol.md](wire-protocol.md). An action toasts its
outcome only when the result is not visible on screen; a refusal of the user's
own action answers in its modal (the surface rule is [toasts.md](toasts.md)).

This rule has a server half. The backend owes the screen a move when a fact it
has just written makes the person's next action on an open screen fail — see
[../signals/screen-invalidation.md](../signals/screen-invalidation.md).

## Disconnect behavior

The ordinary `HilosLayout` behavior is one default: while the connection state
is anything other than `connected`, the existing page stays visible and its
controls are blocked. The optional `allowDisconnectedInteraction` input opts
that layout's page content into local interaction. It does not make the
connection available for requests: `unavailable` remains true for
connection-dependent shell actions, while `blocked` reflects the page policy.
A connected connection with a stale replica is still connected; its stale-data
notice is described below.

The page is not covered by an overlay or replaced. Its existing nodes, draft,
selection and scroll remain in place; reading, selecting or copying text,
scrolling and ordinary Tab behavior are not globally suppressed. Native controls
are disabled through the page's permanent fieldset, while the local DOM binder
guards other actions and input. This does not promise draft recovery after a
reload. The binding and its focus behavior are described in
[accessibility.md](accessibility.md#connection-blocked-interaction), and the
shared core and framework adapters in
[multiframework-core.md](multiframework-core.md#connection-scoped-interaction).

The maintenance surface is structurally outside the ordinary page binding and
keeps its own connection path. Header, navigation, footer and mobile navigation
also stay outside the page binding. Sign out, Stop and Keep my account remain
independently disabled while the connection is unavailable, even when the page
opts into local interaction.

On the built Vue, React and Angular `/status` route, the shell lets only the
read-only page use its local file reader without a usable live connection, including under
freeze.
Page-level access reactions do not clear or await it because it has no server
subscription. This does not enable shell requests, actions or modal controls,
and does not change the connection policy for other pages. See
[Status reading](../architecture/status-page.md#reading-status).
Its subscription button is absent without usable live connection.

## Stale data

When on-screen data may be stale — the connection dropped, or a nudge was
received but not yet refetched — the standard UX is a **single global banner**.
Do **not** mark each stale datum individually; `stale` stays a real per-datum
state internally, but per-element stale marks are not the Hilos standard.
Projects and components may add extra connection-status indicators (not
forbidden). And never show staleness **timestamps** ("synced 3 min ago"): with a
connection the data is current, so a timestamp only deceives — not-current is
surfaced by the global status surface, not as time since sync. In the shared
shell, a connected stale replica also gets a compact sentence in the banner
region below `md`, including during maintenance. The line uses
`rtStalenessCompactLabel()` and is `aria-hidden`; the persistent connection
indicator keeps the full title and screen-reader label.

For `/status` alone, the heartbeat's age determines current knowledge even
with a live socket. A stale heartbeat means **not responding since** `<aliveAt>`
and Unknown components; the [Status reader](../architecture/status-page.md#reading-status)
defines coherent rereads and the fresh-heartbeat/disconnected case. This is the
explicit exception to the ordinary banner and timestamp rule.

## SDK shell

Project navigation stays in one panel: inline at `md` and wider, with a toggle
for that panel on narrower screens when the project has navigation to show.
The footer's build row stays invisible in its place until the welcome supplies
a value; the `HilosConnection.build` getter is a read-only snapshot of the
`build` already carried by that welcome. This adds no wire field.

## Identity-driven rendering

- **Do not render role-gated chrome before identity resolves.** Until the role
  (guest / user / admin / …) is known, do not paint role-dependent UI; once it
  resolves — which happens just before first paint and on every navigation —
  render immediately. Public pages render immediately regardless.
- **Auth-gated routing is a content-swap, not a redirect.** A guest landing on a
  non-guest page renders the auth form in place (it morphs by state: login /
  register / recover); a logged-in user lacking rights renders "no access" in
  place. The URL is the source of truth for the page subscription on cold load.
  The subscription mechanics are in [wire-protocol.md](wire-protocol.md).

## What this browser keeps

Every value the frontend leaves in the visitor's browser is **declared where it
is written**, with `browserValue({ store, key, label })` from
`@hilos/core` — beside the constant naming the key, in the module that does the
writing. The core collects the framework's declarations into `HILOS_BROWSER_VALUES`;
a project hands its own to the privacy page as an input, the way it hands the
connection its own signal schemas.

The point of the declaration is the erase block on `/privacy`: it sweeps the
registry rather than a list somebody typed out, and `eraseBrowserValues()` is
that sweep. A list typed out by hand is wrong the first time anybody adds a key,
and wrong silently — so a list assembled from declarations is only worth more
than it if a declaration cannot be left out. That is the
`BROWSER-VALUE-DECLARED` guard's whole job: a frontend source that writes to
session storage, to local storage or to a cookie and declares nothing fails the
code-style guard ([automated-checks.md](../code-style/automated-checks.md)).

The label is part of the declaration because the confirmation modal has to name
what goes, and a raw key name says nothing to a person; it is written in English,
following `HILOS_SITE_MAP`. A key the deployment names rather than the
framework — the rotation ticket's cookie, whose name derives from the session
cookie name the welcome announces — is declared as a function of the context
instead of a string, and is skipped while nothing has named it.

**The session cookie is not in the registry, and could not be.** It is HttpOnly
and can only be set on the 101, so no sweep in the browser can reach it; an entry
the erase cannot honor would be a lie in the list. It is dealt with on the server
half of the erase, which ends this browser's session and hands it a new one — so
the cookie value does change, by the same rotation machinery a sign-in uses.

A guest's choice of language is not a browser value either: it is kept on the
server's session row, so the same half of the erase, the new session, takes it
away ([language-and-region.md](../architecture/language-and-region.md#a-persons-choice)).

Nothing here is read at render time. A declaration is data and the sweep is a
click handler, which is what lets `/privacy` be prerendered with the erase block
whole and inert until the SPA mounts.

## SSG and the SPA shell

The authenticated, real-time area is a pure SPA shell (skeletons fill it as data
streams). A public, SEO-relevant surface is statically prerendered. The build
supports both; the prerender path and the env/test matrix are in
[build-and-docker.md](build-and-docker.md).
