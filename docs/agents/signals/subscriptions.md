# Signal Subscriptions

Subscriptions track which WebSocket connection is on which page or group.
The daemon tracks the current page address for routing. Group membership is
committed at the master that holds the socket after the group admits the join.

## Subscription types

### Page subscription
One connection subscribes to one page at a time.
```
Client sends: PAGE_SUBSCRIBE { page, acceptKey, params }
Daemon:       Hilos::$sr->subscribeToPage($page, $data)
Agent:        onSignalPageSubscribe() called
```

Page params carry route variables (e.g. `['id' => '42']` for `/users/42`).

A new leader epoch triggers `page_resubscribe` for pages served by cluster
agents with `LEADER` placement. A confirmed replacement of a `POLICY` page
worker can also trigger a page subscribe.

### Group subscription
One connection can subscribe to multiple groups simultaneously. The worker
serving the group judges admission. The master that holds the live WebSocket
(`S`) records the accepted membership. The owner builds the answer after S
confirms that write.
```
Client sends: GROUP_SUBSCRIBE { group, acceptKey, params }
Worker:       GroupSubscriptionDispatcher resolves the class and full name
              AbstractGroup::assertSubscribable() -> refuse or request entry
Socket master: apply the join to the exact socket and generation
Worker:       on the applied result, AbstractGroup::buildGroupPayload()
Server sends: GROUP_RESPONSE { group, payload? }
        or:   SUBSCRIPTION_GROUP_ERROR { group, httpCode, errorCode, message }
Agent:        onSignalGroupSubscribe() runs once after the outcome is queued
```

If the connection row is unconfirmed on S, it defers the identity read and
admission together. Once the row is confirmed, S issues `groupJoinAttemptId`
before handing admission to the group owner. The owner checks that the
connection generation and serving attempt still hold before judging admission. S
checks and consumes that exact attempt when it applies the order. A successful
join records a separate `groupOperationId` on the accepted membership. The
worker holds only unfinished admission work. If the worker or its IPC is
replaced, its pending outcomes cannot release work for the replacement. See
[group operation transport](../architecture/transport.md#group-operations-on-the-socket-master).

For a current browser attempt, queue one answer or one refusal, including a
`group_response` when the payload is empty. A repeat join can answer again and
still leave one membership. `hilos_languages` and `hilos_strings:<key>` can
also be answered again without a join, as described for each of them below.
A successful response and a refusal while building content are tied to the
exact accepted entry and its generation through the first physical byte.
Closing the socket, changing generation, leaving the group, or replacing that
entry retires its queued answer. A stale attempt for an old connection or
identity falls away silently. See [group fan-out](../architecture/browser-source-fanout.md#group-fan-out).

The answer carries the full name that S accepted. The refusal echoes the
requested name so the client can match its pending join.
Domain refusals use `group_not_served` (no registered class serves the name or
the target is absent within a registered family or the socket master returns
`absent` to a current join), `group_forbidden`
(admission denied), `group_address_mismatch` (wrong address form), or
`group_unauthenticated` (no person on an identity-addressed connection). A
technical failure for a current attempt uses the same refusal frame with
`internal_error`.

**Admission defaults to DENY.** `AbstractGroup::assertSubscribable()` throws unless a
group overrides it. A group is a fan-out channel, and one that admits by default leaks
the moment somebody registers it and forgets the method.

**A group is addressed by an entity, not by an arbitrary string**, and the kind of
entity settles who may name it (`GroupAddressSource`):

| `ADDRESS` | Who names the entity | Full name |
|---|---|---|
| `SINGLETON` | nobody, the group belongs to no entity | the declared name |
| `SESSION_USER` | the SERVER, out of the identity behind the connection | `<name>:<userId>` |
| `SESSION` | the SERVER, out of the session behind the connection | not served yet — the first group that needs it names it |
| `PARAM` | the CLIENT, and the group class judges admission | `<name>:<id>` or `<name>:<catalogKey>` |

The `hilos_languages` `SINGLETON` group admits every connection, including
guests, and answers each join with the full list of available languages, as
described in [The language list](#the-language-list).

The public `PARAM` group family `hilos_strings:<key>` admits guests and
signed-in tabs. For example, `hilos_strings:layout` selects the `layout` group
in the merged translation catalog. The entire case-sensitive suffix names the
group; subscription params do not choose a language or supply string values.
After the socket master reports `Applied`,
`AbstractHilosStringsGroup::buildGroupPayload()` reads the accepted language,
text variant and revision for the current generation. The library sends one
addressed `group_response` for the accepted full name. An explicit repeat join
answers under a fresh entry. A current entry also receives an
[addressed refresh](../architecture/browser-source-fanout.md#addressed-group-refresh)
when the tab accepts a new translation decision. The entry and its refresh
survive page navigation. Leaving, replacing the join, changing identity or
losing the physical socket closes the old wait. A new socket or generation
needs its own admitted join.

For a declared group, an accepted null language yields a successful
`group_response` with `payload.strings: []` and the accepted revision. A
declared empty group or an unavailable reader also yields an empty list.
Failure while reading or assembling a current answer yields
`subscription_group_error` with `500 internal_error` and the revision when
one was read. An early admission refusal keeps its usual unnumbered form.
See [Interface Translations](../architecture/language-and-region.md#from-users-to-profile)
for the payload and first-use record.

The transport outcome ends the internal refresh send. The browser receives
content only through the addressed `group_response`. If placement, worker
admission or confirmed delivery of the request fails terminally, the
socket master checks the original physical address, generation, join and
revision. `DaemonGroupOperationsTrait::refuseTranslatedGroupRefresh()` queues one
`subscription_group_error` with the full accepted group, that revision and
the same safe `500 internal_error` message used for a failed build, provided
that attempt still awaits an answer. A superseded or ended attempt falls
away silently, and so does a request sent before a newer language list reached
the join. See [the transport outcome](../architecture/transport.md#the-outcome-a-sender-is-owed).

A class declares its name WITHOUT a param; the param travels after a colon on the
wire, and resolution is exact name first, then the head up to the first colon. So a
name with a param sent to a group the server addresses itself is refused with
`group_address_mismatch` rather than checked against the identity: someone else's
"my" group cannot be NAMED, which is a stronger thing than "can be named, but we
check".

#### The language list

Every answer and update of `hilos_languages` is the whole list, its countries
[named for that tab](../architecture/language-and-region.md#country-names). A
tab without an accepted decision reads the default language. While the join
stands, two things bring the list again without a new one:

- a new decision, through the
  [addressed refresh](../architecture/browser-source-fanout.md#addressed-group-refresh).
  A change confined to formats is no new decision and brings nothing;
- a committed change of the reference, through an
  [update written for each reader](../architecture/browser-source-fanout.md#updates-written-for-each-reader).

| Frame | When the tab gets it |
|---|---|
| `group_response` with `translationRevision: N` | The answer to decision `N`; an update while no answer or refusal numbered `N` has been written; an update the socket master had to request from the library |
| `group_response` without the number | The answer to a join and every update while the tab has no decision |
| `hilos_languages_state` | Every other update under decision `N`. Its payload is the list alone, without a number |
| `subscription_group_error` with `translationRevision: N` | A failure to answer decision `N`. The join stands, so a later answer still counts. The browser keeps the list it has and joins again with the next `handshake_response` that names a language |

The browser follows the numbers, and under another language it applies the list
together with the page and the shared strings
([Another language reaches the screen whole](../frontend/core-and-connection.md#another-language-reaches-the-screen-whole)):

- A decision replaced before its outcome was written can be left without one.
  The browser waits for the latest decision alone and drops a `group_response`
  with a lower number.
- `group_response` with the same `N` can come more than once under one join. A
  repeat can carry a newer list, so the browser applies each one whole and drops
  none as a duplicate.
- `hilos_languages_state` comes after an outcome of the decision it was written
  for, and belongs to the last decision whose outcome the tab has received. While
  the parts of decision `N` are gathered, the browser holds a list that comes
  after the outcome `N`, a refusal included, and applies it with them. A list
  that comes before that outcome is no part of decision `N`.
- A refresh and an update leave after the `handshake_response` of their
  decision. The answer to a join that was still pending when the decision
  changed can come before it, because the library reads the decision itself. The
  browser holds such an early answer for that response, unless the tab has no
  language to keep.
- While the socket master cannot confirm the tab's decision, an update brings
  no frame. The list follows once it can, as `group_response` with the number;
  a tab without a decision gets it with its first decision or the next update.

#### Update or leave a group

For `GROUP_UPDATE_SUBSCRIPTION` and `GROUP_UNSUBSCRIBE`, S looks up the held
name for that socket, preferring the exact name and then a matching held name
under the requested head. It sends the original request and the resolved name
separately. When no membership matches, the resolved name is absent and the
owner receives the original request. The worker passes that decision to the
existing handler without rebuilding the name from identity or a mirror.

For an update with a match, S records a pending operation against that exact
entry. The owner runs its existing update handler and the group's admission
check. Only an admitted update can return `updateGroup` with the operation id
and change params at S. A successful update sends no initial response, and an
update without a held entry uses `subscription_group_error`.

For a leave, S removes the matching entry locally before dispatching the
original unsubscribe to the handler with the held full name, or the requested
name on a miss. A leave also cancels pending joins under the requested name.
A leave naming a held full name cancels a pending repeat join under its base
name on the same socket and generation. `GroupOperationAuthority` holds the
socket, generation and name observation through queueing, dispatch and
physical delivery of any guarded response. A late operation loses its original handler and cannot
remove a new membership of the same name.

### Update subscription
Used when page params change without leaving the page (e.g. SPA navigation within same route).
```
PAGE_UPDATE_SUBSCRIPTION
```

Each ordinary page update is its own tracked attempt with a `deliveryId`. When a
WebSocket `ACTION` leaves while that exact page subscribe or update is still in
flight, the first `peer_signal` may carry the optional `actionPageDeliveryId`
for that attempt. It is server-originated, omitted when absent, and accepted as
absent on older peer frames. It does not reuse `pageSubscriptionDeliveryId` or
an action's `requestId`, and it is not inferred from the accept key, action name,
or agent address: two openings can otherwise look alike. The token correlates
the pending page attempt; it grants no right to answer the action.

After confirming the replacement worker, the old `POLICY` owner returns the
exact pending attempt to the socket master under the original peer admission.
An ordinary attempt already relayed to the replacement can also return through
the existing exact-token path where that path is admitted. The socket master
settles the returned attempt. While the same opening is current, it sends one
`page_resubscribe {page,params}` with its full current address. A late return
of an older update settles its own token after a newer update completes. It
can support a control already owed for the same opening. The return of an
unanswered first subscribe can still start recovery using the merged params
when an update completed at a replacement without a mirror. A full answer in
the held subscription packet commits the opening at its matching completion.
The same control can retain an ordinary one-admission return and a placement
return from different live sessions. If one expires, another live return
can still release it. Proven placement recovery stops correlated actions
before admission. An older update's own action decisions stay with actions
already bound to it. Newly parsed actions follow the live recovery authority
for their opening, or the ordinary route when it carries no placement proof.

A confirmed cold start can recover a completed opening when its old worker
held the mirror. The socket master shares one arbiter across that recovery,
exact returns and pending FULL or UPDATE attempts for the opening. It honors
ordinary completion and freeze ordering and settles obsolete attempts against
the confirmed start. The arbiter permits one control for the same opening
and generation. If the writer loses the proof before any bytes or TLS
retention are accepted, the same opening can still recover when proof returns.

The browser writer waits for the local verdict on updates that were parsed
before the first write. An update awaiting that verdict leaves the preceding
request eligible to start recovery. The writer reads the full accepted
registration for that opening, or the original full subscribe if the
registration is still absent.
A refused update clears its own wait and leaves the accepted address intact.
An admitted local residual relay uses this same opening and accepted address.
It can wait for an earlier completion through a later local veto. A live
registration still supplies the update verdict for the first subscribe's
control after ordinary publication has been retired.
The first accepted byte or TLS retention fixes the remaining frame. An exact
FIFO return first accepted after that boundary can still stop newly parsed
actions for the same opening while its proof is live. The first frame remains
the only browser control. Leaving the page, reopening it or changing identity
retires an unstarted control and ends the old return's effect on fresh actions.
The browser sends a new ordinary `page_subscribe` with its current table windows.

### Unsubscribe
The browser sends `PAGE_UNSUBSCRIBE` on explicit page leave. The socket master
publishes an exact release for an addressed remote opening before dropping
its registration. A replacement subscribe releases the preceding remote
token even when the page and parameters match. A confirmed socket close can
retire the opening on the original IPC.

The worker registers ordinary page openings after assembling their answer.
The mirror keeps the socket opening token when supplied, including for
Integrations, Daemon and Logs. An exact unsubscribe removes the matching
parked subscribe or identity wait and the matching mirror. With a live
holder, the usual agent and page unsubscribe hooks release the page's
resources, including viewer registrations, and the worker drops its
subscriber count and releases source interest when its remaining work permits
it. A different tab or a newer token keeps its own registration. When a
replacement for an opening with a token reaches the same worker under a
different owner first, the worker runs the previous owner's cleanup before
registering the new opening.
The page's `onUnsubscribe` cleanup also runs on a refusal
([A refusal releases what the page holds](../architecture/page-access-control.md#a-refusal-releases-what-the-page-holds)).
```
PAGE_UNSUBSCRIBE
```

**A group membership does not outlive the person behind the connection (HIL-1284).**
Writing a new person on a connection — the accepted session identity through
`HilosSessionConnectionActions::applySessionIdentity()`, or the person alone through
`HilosConnectionActions::bindUser()`, with a user id other than the one it held:
sign-out, sign-in, the start and end of an impersonation from the browser or the CLI,
a block — ends EVERY group membership of that connection through its previous
`membershipGeneration`. S applies the cutoff for the socket. A fresh higher
generation observed in RT also retires all earlier entries and prepared operations,
including operations on an absent name and operations superseded by a newer
membership. Later generations survive the cutoff. Writing the same person again
without another group reset leaves the groups alone.

The connection is let back in by whoever normally joins it. The notification
bell asks for the new person's group, and a page can join from
`onSubscribeAfterResponse()` when it is answered for the new person. The
"Access closed" card's export joins after the cutoff in
`AbstractAgent::sendHandshakeResponse()` and ends with the card. The handshake
and the initiating session's matching ticket and action reply follow that
exact family receipt in queue order. Each independent page answer carries its
own authority. The same cutoff covers singleton and server-managed groups.
`GroupMembership::join()` sends
an addressed join to S for a group the server manages, such as the shop cart.
A server-only group needs no browser subscription class in `Hilos::GROUPS`.
Its join settles the server's own attempt and produces no `group_response`.

## One subscription answers everything the page renders

One page subscription answers in **one** `page_response` frame (PHP
`SignalTypeConstants::PAGE_RESPONSE`, TypeScript `SIGNAL_TYPE_PAGE_RESPONSE`)
with everything that page needs for its first render. A client does not make a
second request in order to render the page it just subscribed to: the reply to
`PAGE_SUBSCRIBE` is the whole answer, and until it lands the view shows a
placeholder — see [core-and-connection.md](../frontend/core-and-connection.md),
"A page shows a placeholder until its subscription answers".

That subscription answer remains one complete first-render frame. A live
publisher may later send `page_response` with only changed page `data`; it has
no browser windows and is a scope update, not another subscription answer or a
window acknowledgement. The wire distinction is in
[wire-protocol.md](../frontend/wire-protocol.md).

That `page_response` is one logical signal; its physical WebSocket message may
carry other signals in a `signal_batch`. For a browser-issued `page_subscribe`,
the socket master starts an internal hold before routing the request. Application
frames queued on that connection — including the page's own state and session
or toast frames — stay held until the serving handler has queued its state,
`page_response` or refusal, table facets and after-hook work. The worker then
queues an addressed `hilos_delivery_complete` marker in order; the master
consumes it before browser encoding and releases the completed delivery. Thus
legacy page-owned frames sent before `page_response` can share its physical
packet while remaining separate, ordered inner signals. The client does not
send the master-minted delivery id.

`page_update_subscription` is tracked for its matching reply and delivery grace,
but it does not hold the connection's whole queue. Synthetic resends without a
browser-issued token do not start or finish another request's hold. Unsubscribe,
navigation, disconnect or loss of the serving attempt cancels the unfinished
packet. A correlated transport refusal already proved by the socket master
or received from the authenticated peer remains owed after that packet is
canceled. It keeps its own position relative to other surviving refusals.
A reconnect starts with a new socket queue. Canceling the tab's wait or
starting a new subscribe can leave an outstanding
[`releasePage` order](../architecture/transport.md#the-node-session) for the
old opening. That order is settled by its applied record within the
publisher's process lifetime.

When a remote identity handoff reaches its deadline, the socket settles the
exact attempt. Expiry and internal reassessment address cleanup to the
historical holder, using the recorded relay release address when there is
one. The receiving master clears the matching hold or sends the release to
the holder's worker. When a stop retires a live mirror, the worker runs the
agent's and page's unsubscribe hooks before `onStop()` and drops the mirror
and its source interests.
For an in-place POLICY restart, confirmed mirrors can stay on the original IPC
through the start and, for a socket in its live roster, until the worker can
confirm the connection row again. The retained mirror cannot publish a whole
while its identity is unconfirmed. An exact release can reach the original IPC
during the restart and can only retire the original attempt. A positive grant
can start its IPC line only while the exact serving attempt and the node's
placement authority still hold.

The first identity-bearing `PAGE_SUBSCRIBE` keeps the existing handoff: its one
complete `page_response` follows confirmation of the connection proof. Returning
an in-flight attempt does not add another answer shape. Leaving, navigating,
disconnecting, or replacing the opening cancels that exact pending attempt.

Independent application frames keep their order, and only the terminal refusal
can publish under the expired attempt. An internal change of owner also keeps
independent frames while the new attempt holds its whole answer.
If the connection's RT row becomes stale and
a whole is discarded, confirmation of that row starts a fresh answer for the
still-open subscription. See [the delivery window](work-in-portions.md#the-stream-to-an-open-page)
and [the wire packet shape](../frontend/wire-protocol.md#signal-batches-and-delivery-coalescing).

The sole public-file exception is `/status`: nginx files supply its first
render and every later read, even with a live connection; `page_response` is
neither its source nor a condition of reading. See
[status-page.md](../architecture/status-page.md#reading-status). This does not
permit a second data action on any subscribed page.

The rule is absolute rather than a preference because the cost of breaking it is
not one extra request. A page that needs `N` answers has `2^N` intermediate
states: someone draws a placeholder for each, someone writes a test for each, and
a cold load pays `N` round trips instead of one. The neighboring hleb codebase
answers a page in one reply and its pages carry no assembly state at all — there
is nothing to assemble, because the answer arrives whole.

### The three forbidden shapes

Each is named, because each gets invented by an author who is not thinking about
the protocol at all — only that this page also needs one more thing:

- **A second client-to-server action sent to obtain data for the first render.**
  An action fired on mount because the payload lacked something is a violation;
  the data belongs in the payload.
- **A companion server signal the client waits for in addition to
  `page_response`.** If a view cannot render until a second frame arrives, that
  second frame's content belongs in the first.
- **A page-independent request/response used to render the page** — a catalog, a
  reference list, a lookup asked for on its own. This is the shape HIL-624's
  interview proposed for admin page identity, and rejecting it is why this rule
  is written down.

### Where the data goes instead

Into the page's own answer, assembled on the backend:

- `AbstractPage::buildPagePayload()` — the page builds its payload and reads
  whatever foreign source it needs while building it. It receives the accept key
  of the subscriber, so a payload may be personal: the `page_response` frame it
  rides is addressed to the one connection that asked;
- `AbstractPage::onSubscribeBeforeResponse()` — when the assembly is a side
  effect rather than payload, or has to refuse the subscription outright;
- `BrowserContext::buildSubscribeSnapshot()` — the page's browser part: the
  lists, tables and data of its browser sources and the first window of each of
  its viewport tables, from `BROWSER_*` and `PAGE_*`. It is built for the
  subscriber and returned, not sent: `AbstractPage::onSubscribe()` lays the
  page's own part over it, the page's key winning where both write one, and the
  whole rides the same `page_response` (HIL-1236). The counts beside a window's
  filters follow that frame as a frame of their own. A page re-sent after a
  failed delivery runs the same subscribe frame on the agent serving it
  (`PageResender` → `PageSignalRouter::resendPage()`), so the re-send is that
  same one frame too. A page owed whole after a failed delivery is the page
  half of the same rule as a table owed its window:
  [Coming Back Without A Reload](../architecture/browser-source-fanout.md#coming-back-without-a-reload).
  A subscription that failed on its very first answer sets that same page
  debt, including a missing resource (404) or denied rights (403). Only a
  complete answer pays it; the 401 auth gate keeps its separate resume path.

`AbstractPage::withPageIdentity()` is the worked example: the label, lead, and
breadcrumb that a project's admin page catalog owns are folded into the payload
the page built, so the client receives them in the same `page_response` instead
of asking the catalog for them. The client side needs nothing new for any of
this — `bindPageScope` ingests the one frame that arrives.

For the adopted owner's breadcrumb skeleton and tab row, read
[page-head.md](../architecture/page-head.md#one-reply-and-live-name). That canon
marks the pending identity extension; it travels in this same answer, not a
second catalog exchange.

### A page declares whether anybody navigates to it

A page answers with `AbstractPage::REACH`, a `PageReach` constant, and the answer is
one of two: `ROUTE` when the browser navigates here, `ACTION_HOST` when nobody does
and the page only hosts actions that arrive while the person is on another page. The
constant is inherited, so a base answers for its whole branch and a thin subclass
writes nothing; `UNDECLARED` belongs to `AbstractPage` alone, because an answer on a
common root would declare every page in the repository at once.

The answer matters because `READS_DB` is taken up on a page subscription and let go when
the connection leaves the page: an unsubscribe, a move to another page, or the connection's
close (`WorkerManager::takeUpPageSources()`, reached from the `page_subscribe` route).
A page nobody subscribes to is never the subject of a take-up, so a list it
writes there sits unread and its reads are refused at the moment the person presses the
button. Those reads belong in `DbContext::processWideReadCollections()` instead, which
holds interest for the life of the process — the framework's own entries are in
`HilosDbContext`, and a project overrides the method and calls the parent. The
mechanism of interest itself — who owns a collection, who reads it, and why a claim
of ownership is a reader interest too — is
[truth-source.md](../architecture/truth-source.md).

Nothing reads the declaration at runtime. It is judged by the `PAGE-REACH` guard, which
reports a page nothing in its chain answers for, an `ACTION_HOST` that still fills
`READS_DB` or `READS_RT`, and a common root that answers at all. No `ACTION_HOST` is
left in the repository: the only one was the notification center, a page by mistake —
the bell lives in the application shell and its live channel is the group above — and
HIL-860 retired it. The category stays for the projects that host actions off a page
nobody navigates to.

Checked automatically: `PAGE-REACH`, see
[automated-checks.md](../code-style/automated-checks.md).

### A page names the runtime collections behind its picture

`AbstractPage::READS_RT` is the runtime twin of `READS_DB`, read where its database
half is read (`WorkerManager::pageReadsRt()`) and added to what topology names, so a
page's runtime interest is what its tables draw from plus what it writes here. A page
needs the list when it depends on a collection without showing a row of it — a screen
built out of a mirror, a cache, an index somebody else keeps — because what asks first
is not an action but the frozen-replica mark: that mark is addressed to a page by the
RT collections it is interested in (`WorkerManager::notifyStalenessToPages()`), so a
page leaving the collection out is never told its picture stopped moving (HIL-876).

The list behaves like the database one in every other respect. Naming a collection a
table already draws from is harmless, because interest is held per collection and not
per mention; a subclass that declares its own list replaces its parent's and carries it
with `[...parent::READS_RT, …]`; and it is taken up on subscription and let go when the
connection leaves the page: an unsubscribe, a move to another page, or the connection's
close. An `ACTION_HOST` filling it is reported for the same reason.

What it does not do is refuse the page. `BrowserContext::assertPageSourcesReady()` judges
the collections the page's answer is BUILT from, which are the topological ones, and a
collection named only here stays out of that gate: a section refused whole because a mark
about it had not arrived would be worse than the staleness the mark reports. The wait is
shared — the collection is waited for like any other — but a page that gives up waiting
renders without the mark, and the mark arrives with the next freeze frame.

### Exceptions, and the test that finds them

Ask one question about the data in dispute: **would the page render complete
without it?** If yes, the rule does not apply. Three standing cases answer yes:

- the contents of a modal the user opens later;
- the window of a table the user has scrolled to;
- a file the user downloads.

The **first** window of a table is not one of them: a page is not complete
without the first screen of rows of the table it shows.

`/status` is a different, explicitly bounded exception: its complete public
picture comes from the coherent file pair, not an extra request beside a page
subscription. Its empty change hint only asks the reader to reread those files;
see [the Status contract](../architecture/status-page.md#static-publication).

### The first table window rides in the answer

A viewport table's first window is a fifth section of the `page_response`
payload, `windows` — one entry per table the page declares, keyed by table key,
carrying the same rows and the same coordinates a `table_window` reply carries
plus the order the window ran in. Nothing is asked for it and nothing waits on
it: the subscription that opens the page also opens each of its windows, and
the tab's controller reads its own out of that frame (see
[table-subscription.md](../frontend/table-subscription.md)).

A viewport table whose first window could not be built is a sixth section,
`refusedWindows` — one entry per such table, keyed by table key, carrying the
error code a `table_window_refused` reply carries. A table stands in `windows`
or in `refusedWindows`, never both. The section is omitted when empty, as every
payload section is. A table in `refusedWindows` remains owed its window whole,
and the server sends it on its own when a fact pays the debt; see
[Coming Back Without A Reload](../architecture/browser-source-fanout.md#coming-back-without-a-reload).

The window a tab is already holding travels the other way in the same pair of
frames: `page_subscribe` carries an optional `tableWindows` map, one descriptor
per table key, and the server serves back the window each descriptor names.
That is what makes a reconnect land on the window that was on the screen rather
than on the first page of the set — the server forgot it with the accept key,
and the tab is the only side that still knows. A page a tab is navigating to
has no controllers bound yet and so reports none; one rule, two scenes, and no
flag saying which is which.

The optional `requestId` on a client `table_viewport` is echoed only by the
matching `table_window.data.requestId` or
`table_window_refused.data.requestId`. Initial or recovered windows and
`refusedWindows` in a complete `page_response`, plus untracked source or
recovery catch-ups, carry no id. Any such delivery can still replace the window
authoritatively, but it does not acknowledge a tracked ask;
window correlation is separate from page-subscription delivery and action
acknowledgements. See the exact fields and lifecycle in
[table-subscription.md](../frontend/table-subscription.md#correlating-a-requested-window).

### The one legal neighbor: a group subscription

A group subscription may answer alongside a page subscription, because it does
not belong to the page: it is subscribed independently and survives navigation,
and it carries data shared across pages — editable catalogs, the current
language (see [data-model.md](../frontend/data-model.md), "The four scopes").
The notification center is the live one: `bindNotificationsScope` joins the
per-user group `hilos_notifications:<userId>`, and the bell it feeds sits in the
application shell, not on any page. Moving data only one page renders into a
group does not make it legal. The session handshake is outside the rule for the
same kind of reason: it happens before any subscription exists.

For page-specific translations and strings shared across pages, see
[Interface Translations](../architecture/language-and-region.md#interface-translations).

**The same rule holds inside a group** (HIL-721). One `GROUP_SUBSCRIBE` answers with
everything its components need, in one `group_response`: the join IS the group's first
render, so a follow-up action asking for content is the first forbidden shape one scope
over. The notification center is the worked example — it used to join and then send a
`notification_sync` action for its snapshot, and now the join carries it.

What a group's content is, is built in `AbstractGroup::buildGroupPayload()`, the twin
of `AbstractPage::buildPagePayload()`. A group that legitimately carries none returns
null and the frame goes out empty; that is an answer, not a violation.

Being addressed by an entity is what makes the rule affordable here. For a group of
"my" entity the server builds the name out of the identity behind the connection, so
the content can be read at the join without the client having said whose it is.

## Routing by subscription

From daemon's `dispatchSignals()`, `getDestinations()` resolves:
- PAGE signal → find agent declared by page `SUBSCRIPTION_AGENT_TYPE` through
  the project topology registry
- GROUP_SUBSCRIBE / GROUP_UNSUBSCRIBE / GROUP_UPDATE_SUBSCRIPTION → find the
  agent declared by group `SUBSCRIPTION_AGENT_TYPE` through `Hilos::getGroupRoutes()`,
  matching the requested name exactly and then by its head. The owner checks
  the join's address form and admits the full name. Update and unsubscribe
  handlers receive the name resolved at S when present, with the requested name
  as fallback. The master refuses a join with no owner as `group_not_served`.

## Sending to subscribers

A stream of changes to an open page goes through its declared source, not send
helpers in a loop → [work-in-portions.md](work-in-portions.md).

From an agent:
```php
// To one connection
$this->sendToUser($signalName, $acceptKey, $data);

// To every tab of one session
$this->sendToSession($signalName, $sessionTokenHash, $data);

// To all (broadcast)
$this->sendToAllUsers($signalName, $data, excludeKey: $acceptKey);

// To all in group
$this->sendToGroup($signalName, $groupName, $data);
```

What the frontend shows as a toast is addressed to a connection
(`sendToUser()` — one socket, despite the name) or to a session
(`sendToSession()` — every tab of one browser, for as long as the same person is
in it: losing the person moves the session onto a new token, HIL-1126). Anything
addressed to the user as a person goes out as a durable notification-center record, not a toast —
the surface rule is [../frontend/toasts.md](../frontend/toasts.md).

## Per-page agent override

At project level, declare per-page subscription ownership in
each page class `SUBSCRIPTION_AGENT_TYPE`; see [app-topology.md](../app-topology.md).
`SignalRouter` reads the computed `Hilos::getPageRoutes()` registry through the
project facade hook, so different pages route subscription signals to different
agents without project router config:
```php
final class BotPage extends AbstractPage
{
    public const string PAGE = PageConstants::BOT;

    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::BOT;
}
```

Use `SignalRouter::getDefaultPageSubscriptionAgentType()` only as a project
fallback for subscriptions to unregistered pages.
Without that fallback the master refuses an unregistered page with 404 `not_served`; with it the fallback agent gives the same answer.
Dashboard and child cards include only pages for which `SignalRouter::servesPage()` is true; the frontend additionally omits pages its view layer has not built (`HILOS_UNBUILT_PAGES`).
