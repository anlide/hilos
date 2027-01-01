# Browser Source Fan-Out

Read this before changing DB/RT sync fan-out into browser payloads,
`BrowserContext`, `SourceChange`, or worker-local subscription mirrors.

## Core Rule

Page-shaped DB/RT browser state belongs to `Hilos::$browser`
(`Hilos\Core\Browser\Context\BrowserContext`). Do not use browser fan-out as a
project-wide event bus: declare the concrete page/table contract that owns the
state, or use a typed frontend state payload when the value is not page-shaped.

## Source Flow

Each worker owns its own browser context. The daemon does not keep browser
state and does not decide which frontend collections changed.

1. Local code writes DB or RT through the normal collection/actions layer.
2. DB_SYNC/RT_SYNC is queued.
3. The worker turns the sync payload into `SourceChange` via its browser
   source-change recording path.
4. The worker records the source fact in `Hilos::$browser`.
5. The daemon forwards the sync to interested workers. It skips local
   application for DB collections named by `DbSyncAdmission::transportOnly()`.
6. A receiving worker applies the sync and records the accepted source fact
   in its own browser context.

For catalog history, the master forwards local and peer facts without
applying them. The receiving worker checks the primary on a create or update
for a held key, or on a create for a complete cache. In a partial cache, a
create from either origin or an update for an unheld key leaves the read to
the first lookup. That lookup reads the current primary row, which may have
changed again or been deleted. The worker passes accepted facts to its browser
and agent handlers with the writer's original values.

If a primary read to refresh a held row fails, the next access that needs
that row retries any refresh still pending. This includes a View walk and
serialization, a collection edge or a candidate passed to a reading
predicate. The open-attempt scan can settle a pending refresh for a row it
finds on the primary outside a transaction or test rollback scope. It
installs all selected rows before the first mirror callback. The history
store delivers the scan's local repairs as AppliedRemote in application
order. A callback can apply a history sync or settle a pending read in the
same store. Its repair follows the queued scan repairs, including any
earlier change for the same key. If a mirror throws, delivery stops, the
outstanding notifications are discarded, and the subscriber error reaches
the caller. A row outside the scan's filter may still exist. A later fact
can leave a new refresh for the walk to settle.

Structural Object walks and membership checks leave the refresh pending.
Confirmed absence removes the row from the cache and from the read result.
An accepted delete repairs the mirrors from the held snapshot and clears a
pending refresh without reading the primary.

The originating worker receives its daemon echo too, but it recognizes its own
broadcast and does not record the fact a second time. Every DB and RT sync
frame carries the `emitter` identity of the process that broadcast it, and
comparing it with the receiving process's own is the whole verdict, for a row
sync, a runtime state sync and a collection clear alike. No marker is kept, so
however many frames of its own for one row are in flight, none of their echoes
is applied back, and a frame of someone else's spends nothing. An unstamped
frame counts as someone else's, so a fact that cannot be attributed is applied
rather than swallowed.

## Delivery

Browser flush happens in the worker after queued DB/RT sync messages are sent.
The worker then drains the ordinary router queue again so flush output is
delivered in the same tick.

`Hilos::$browser->flushToSignalRouter()` emits page-shaped
`BrowserPageSignalData` payloads addressed to local accept keys subscribed to
matching pages. The daemon routes each addressed `WS_USER` frame to that exact
accept key.

This worker-local fan-out prevents duplicate frontend broadcasts: a connection
is served by one worker, and each worker targets only accept keys present in
its local subscription mirror.

Before grouping, that flush also refuses an open page whose row a raw DB
delete or clear removed
([A deleted row, before grouping](#a-deleted-row-before-grouping)), and moves
an open page whose row a raw DB update gave a new address
([A renamed address, before grouping](#a-renamed-address-before-grouping)).

### A deleted row, before grouping

`flushToSignalRouter()` matches deletions to open pages before it groups the
buffer (`refuseDeletedPageResources()`). Grouping can fold a delete into a
later create of the same id and hide it, so the refusal reads the raw facts
first. When a raw DB `Delete` or `Clear` matches a bound page resource, this
pass also triggers one full-page attempt in the same flush for a subscription
that already owes a whole delivery, unless that connection authored the delete.
The resource match is independent of the page's declared browser-table source
list.

The walk is the subscription mirror and each connection's page resource. A raw
DB `Delete` matches the resource's collection and primary id (`sourceId`); a
raw DB `Clear` matches the collection. The business code and the display name
are not the id this pass compares. An RT fact matches nothing. A page with
no resource link is not affected: it never answered, the row was already
refused, or the connection has left.

The connection that authored the delete is the one whose accept key equals
the change's `origin` and whose `originRequestId` is non-empty. That
connection is not sent a live 404, and the action acknowledgement already
queued for it stays. `clearPageResource` drops its link, so a later fact
about the old row does not find the page still bound to it. Another
connection of the same account is not that author. The author takes no
immediate full-page attempt, even when it already owes a whole delivery.

An owed page whose connection did not author the delete gets one immediate
full-page attempt when this pass matches its resource. Before the attempt, the
flush drops the old resource link. When the resource remains missing, the
normal page verdict returns the same 404 as a reload, without the
`transitionMessage` `It was deleted just now.` If a row with that primary id
now exists, the full attempt can answer with the current page. When the current
page verdict refuses, the attempt sends the ordinary `subscription_page_error`,
but that is not a complete answer and does not pay the debt. Only `Answered`
pays it; `Refused`, `Failed`, `Unserved`, and a throw leave it standing. The
deletion-specific permission to report a domain refusal belongs to this attempt
only. Later ordinary probes remain silent about refusals and internal failures.
Internal failures in this deletion attempt remain silent too; they do not repeat
an error frame or diagnostic.

A page without existing debt keeps the existing `refuseOneDeletedPage()` path
and its deletion refusal. Whether that first refusal sets page debt remains the
rule in [What Is Owed](#what-is-owed).

Dropping the link means a later delete of that row does not skip the
connection on every following flush. A partial delta does not pay the debt.
A later complete `page_response` can, as
[What A Debt Is Paid With](#what-a-debt-is-paid-with) defines.

Every connection the pass touched is skipped for the rest of the flush,
including one whose port could not serve the page. This does not suppress the
one immediate attempt above. After it, the connection receives no browser
delta, window, mutation, facet count, staleness move or second debt probe. The
skip is `skippedForPageResource`,
memory of this one flush on this worker. A window moved to a new address
([A renamed address, before grouping](#a-renamed-address-before-grouping))
is in the same set. Nothing else reads it, so it stays
on the browser context rather than in a runtime collection, and the
`finally` of `flushToSignalRouter()` drops it with the buffer. It is a
different set from `setAsideThisFlush`.

The frame is asked through `PageResender::refuseDeletedResource`. The
production port is `WorkerManager`, which forms it on
`PageSignalRouter::refuseDeletedResource`. What that refusal releases is in
[page-access-control.md](page-access-control.md#a-refusal-releases-what-the-page-holds).
The optional line is in
[wire-protocol.md](../frontend/wire-protocol.md#page-subscriptions-01).

### A renamed address, before grouping

Right after the pass above and still before grouping, `flushToSignalRouter()`
moves an open page whose address its row has just changed
(`moveRenamedPageResources()`). A page declares that its address is read from
its row with `PageResource::addressedBy(param, column)`: the route param of the
address and the column the param is read from. Grouping folds the several
updates of one row into one change, so the pass reads the raw updates of the
buffer, as the deleted-row pass reads the raw deletes. Example: the product
"Morning meadow" is renamed "Summer meadow" while a tab is open at
`/product/morning-meadow`. The flush sends that tab `page_moved` with the
address `/product/summer-meadow`, and the tab subscribes there.

A window is moved when all of these hold:

- the page it stands on declared its address with `addressedBy()`, and the
  row of its last answer is the row this update names, by collection and
  primary key (`sourceId`). An RT fact, another row, and an update that does not
  carry the address column match nothing;
- the last update of that row in buffer order carries the column with a value
  that is not the one the subscription holds for the address param. Several
  updates of one row in one flush are read in buffer order and the last one
  wins, so a value renamed away and back moves nothing;
- the new value is a non-empty scalar. Otherwise the address cannot be named,
  and the window stays where it is.

The target is the same page with the params of the subscription, as strings,
with the address param replaced by the new value. A param that does not read as
a non-empty string is left out of the target: route params read an empty one as
absent, and a value that is not a scalar names no address.

A window to which the same flush already sent a live 404 is not moved. The
author of the rename is moved like any other window: the author of a delete is
told by the acknowledgement of the action, but nobody else would tell the author
of a rename that the address changed. The access verdict is not asked again: the
window already sees this row, and the browser's next `page_subscribe` at the
new address goes through the whole verdict, so a 401, 403 or 503 comes as the
answer to that one. No page debt is consulted and none is set.

A moved window receives no delta, window, mutation, facet count, staleness
move or debt probe for the rest of the flush, because the new subscription
answers the page whole. It is in the same `skippedForPageResource` set as a
window the deleted-row pass touched. The page releases the connection and the
link to the row is dropped, so a later update of the row does not move the
window twice.

The frame is asked through `PageResender::moveRenamedResource`. The production
port is `WorkerManager`, which forms it on
`PageSignalRouter::moveRenamedResource`. That method releases the page's hold
for the connection first, as
[page-access-control.md](page-access-control.md#a-refusal-releases-what-the-page-holds)
describes, and then sends the frame with the page and params the subscription
holds and the new address. A port that does not serve the page (`Unserved`) or
that throws is handled as for the live 404: one contained failure of that
subscription and the page is told it was not delivered. The frame is in
[wire-protocol.md](../frontend/wire-protocol.md#page-subscriptions-01).

An agent that serves one instance sends the frame through its own signal
source and releases the connection. The count of viewers is built again by the
agent of the new address, which the client's next subscription reaches
([routing.md](../signals/routing.md#per-instance-page-subscriptions)).

## Subscription Mirror

The daemon keeps page addresses for WebSocket routing. Workers keep a local
page subscription mirror for browser source decisions.

- page subscribe stores page and params by accept key;
- page update merges params;
- page unsubscribe and connection close remove local entries.

Page source fan-out should use this local router mirror, for example
`Hilos::$sr->getPageSubscriptions()` or `Hilos::$sr->getAcceptKeysForPage()`.
It must not query daemon state directly.

### A changed LEADER owner

Every source master watches the available consensus epoch (leader id and term,
with quorum), including a source that stays follower after the election. A new
available epoch starts a bounded walk over that master's immutable subscription
records. Topology limits this walk to `CLUSTER` + `LEADER` page owners.
Before addressing each socket, the walk checks that its current subscription
still matches. A newer epoch replaces an unfinished walk. A stable epoch does
not duplicate it, and an unavailable leader sends nothing.

The master queues `page_resubscribe {page,params}` to that exact accept key
through existing `WS_USER` delivery. The browser replies on the same socket
with ordinary `page_subscribe` and its current table windows. That delivered
subscribe books the viewer in the **new worker's local mirror**, through the
normal guards and parked/ensure-agent-up path, then answers with one complete
`page_response`. No page reads another worker's registry. The master keeps no
window/row cache and replicates no subscription registry; its private epoch and
cursor only schedule its own walk and lose meaning on restart. Browser scope,
filters, focus and facets survive; actions are never replayed. This owner change
is separate from the failed-delivery debt and flush ordering described below.

### A changed NODE serving address

Departure or return of the node named by a `NODE_PARAM` page can switch its
serving address between the replica and the configured fallback. When the
address changes, the socket master routes `page_unsubscribe` to the previous
owner, rechecks the current opening and the selected address, settles eligible
pending attempts captured by the event, and binds the new address. The address
change warrants recovery even for an already answered page. If the serving
address stays the same, only captured pending attempts can trigger recovery,
and the binding stays in place.

The master reads the current registration after any bind and admits an
addressed `WS_USER` `page_resubscribe {page,params}` for that opening on the
same socket. Each changed binding takes its own place in the outgoing queue.
Before offering its first byte, the writer checks the original socket,
identity, opening and binding. A superseded control is dropped in place. The
writer waits for the master's verdict on parsed updates and encodes the full
accepted address, including the node parameter (such as `nodeId`) and any
accepted filters. A first written byte or a retained TLS prefix fixes the
frame through completion. A later update can still ask for its own ordinary
recovery if it loses its owner. The accept key and `deliveryId` stay in
server-side routing and delivery.

The matching tab sends an ordinary `page_subscribe` on the same socket with
its current `tableWindows`. The new attempt follows the ordinary subscribe
guards, registers the viewer in the selected worker's local mirror, and
returns one complete `page_response`. Once the new opening takes over,
server-side delivery drops a late ordinary `page_response` tagged with the
previous attempt's `deliveryId`.
See the [page subscription wire protocol](../frontend/wire-protocol.md#page-subscriptions-01).

### A changed POLICY worker

When the old `POLICY` owner releases its queue after confirming a replacement
worker, it returns the exact pending `page_subscribe` or
`page_update_subscription` to the socket master over the original peer session.
It starts the return independently of browser actions and of when the socket
master learns the placement fact. The original peer admission and the exact
pending delivery token identify this placement return. The socket master can
accept it while the old order is still confirmed. Once it waits for a new
worker, changes to the agent's placement and loss or restoration of the
confirmed mirror wake the indexed return. An intermediate Unplaced view
keeps it waiting while its original request, opening and session are live.
After a proved FIFO return, a newer confirmed order on the original node
can also release the wait. The socket sends one `page_resubscribe {page,params}`
for the opening, using another live return if the current one expires before
the first byte or TLS retention. An admitted one-admission return, including
an ordinary worker stop, can support that same control. The writer waits
for the local registry verdict on any preceding update and uses the full
accepted address for the opening, including for an admitted local residual
relay. The relay takes its place in the opening when accepted, including
while an earlier attempt still owes completion. It can support an already
queued control when the session of another basis ends. A veto leaves the
prior accepted address and the opening's control in place while the relay
remains live. A late older update can join a live recovery after a newer
update completes. On its own it only settles
its attempt. After the writer fixes the control, an exact FIFO return for
that opening can still stop newly parsed actions while its proof is live.
When a published replacement settles an UPDATE first, the socket keeps its
original peer admission and action decision with the opening. The later exact
FIFO return can complete that decision before or after the shared control
starts. A new opening ends the original admission.
The unanswered first subscribe can start recovery for the
opening. The browser sends an ordinary `page_subscribe` with its current table
windows.

The socket master's registry indexes each opening by its effective serving
agent type and instance index. An unbound instance route enters the index only
when its owner is resolved. An event captures a cutoff for both the interested
addresses and the registrations at each address. Their cursors walk live slots
through that cutoff. An ordinary parameter update keeps the slot and the
registration supplies the current params. A change of agent address, a new
opening or a departure ends the slot. The index lives with the local registry.

For a `CLUSTER` + `POLICY` owner, the socket master can read the current
published worker start. It checks the address, node, order and worker
confirmation against its own placement registry or the authoritative
`placement_view` it accepted as a follower. The other half comes from the
local publication after its write barrier, or from the current host's
fresh `hosted_agents` copy. Either half can arrive first. A gap suspends
proof from that copy until the repairing snapshot is accepted.
A follower whose writes settle during temporary self-fence publishes the
confirmed start when the same placing authority returns and that launch
still owns the slot.

The reader compares starts for as long as a local address has a registration.
The same execution on a new peer session or under an inherited assignment
can wake waiting work without opening another cohort. `KEEP` on the original
worker IPC preserves the generation and the worker's local mirrors. The
optional `pageMirrorGeneration` in `hosted_agents` lets the socket master
recognize a replacement process even when its host and order stay the same.
With a legacy publication, a changed host or strictly later confirmed order
proves a replacement. An omitted generation leaves the last known basis
available.

A new basis cuts a finite cohort of existing registration slots. The serving
master captures the execution at the first IPC byte of an ordinary FULL.
The successful page response and the completion must come back on that IPC
for the same attempt. An UPDATE, refusal or synthetic completion conveys no
execution evidence. If the socket is remote, the exact peer return carries
the execution generation. A local FULL can establish its basis ahead of the
confirming placement view. The placement reader still needs usable published
facts before it can request recovery.

The socket master compares the completed FULL's basis with the confirmed
start, regardless of which arrived first. A FULL already served by that
worker and a repeated publication leave the opening in place. A start observed
on the return session before the request was sent cannot displace the execution
proved by its return. A legacy peer completion leaves the socket master's
earlier route observation as its basis. While a new peer session awaits its
first hosted snapshot, this can be the last start confirmed for the same
address, host and order. The return still requires the exact new session and
attempt, and recovery waits for a usable current publication.
A confirmed same-order generation change across that FULL then warrants
one recovery because either execution may have served it. This can produce
one extra FULL with mixed versions. A peer that omits its hosted generation
still supports recovery on a confirmed change of host or later order. A first
confirmed start can reconcile an older active registration whose serving basis
is unknown. Full pictures visit the local address index in portions and look
up each address in the current copy. Before acting, the consumer reads the exact
proof again. A new placement view leaves the current finite pass in progress
and schedules a follow-up pass over the latest view's cohort. The reader's
cursors and comparison bases live only with this socket master.

The same opening arbiter handles completed registrations and pending attempts.
It settles obsolete FULL or UPDATE attempts and uses the existing protected
writer to send one addressed `page_resubscribe` for the opening and generation.
The browser sends its current windows in an ordinary subscribe. The confirmed
worker builds the full answer and starts serving live changes from its own
mirror. See [the subscription lifetime](../signals/subscriptions.md#update-subscription).

## Group Fan-out

Each group entry belongs to the master `S` holding its live WebSocket.
`SubscriptionRegistry` keys membership by the exact socket, its accept key and
the full group name. `GroupSubscription` holds the params and
`membershipGeneration` for that entry.
S alone applies joins, updates and leaves and reads the entry for delivery.
A fresh RT connection row confirms the generation. The registry, cutoffs and
prepared operations live with the socket and are released on close, read error
or master stop. RT can confirm or retire an entry but cannot recreate one.

A `WS_GROUP` publication expands in bounded portions on the publishing master
and travels once to the other masters as `peer_client_fanout`. Each receiving
master expands it only against its own local physical sockets, even when the
publishing master and the group owner have no local members. Both walks apply
`excludeAcceptKey`. A remote master performs local delivery with no addressed
route back to another node and no peer echo. A candidate must still name a
current membership on the accepted generation at physical delivery.

The serving worker may move or restart while S and the WebSocket stay live.
An accepted membership still participates in the next admissible publication
from the new owner, without a new join or an automatic `group_response`.
A publication of a [translated group](#updates-written-for-each-reader) can
itself reach a tab under that name.
The serving worker's unfinished requests end with their original attempt.
If S restarts or the socket closes, the new socket needs its own join.

An owner's downtime creates no group-content snapshot or publication backlog.
Continuing membership preserves the audience for future publications. A new
browser join, when requested, builds the group's current content. Page and
table snapshot recovery below applies to their own deliveries. See
[group admission and responses](../signals/subscriptions.md#group-subscription)
and [group operation transport](transport.md#group-operations-on-the-socket-master).

### Updates Written For Each Reader

The content of `hilos_languages` and of `hilos_strings:<key>` depends on the
tab's accepted language and text variant. These are the translated groups, and
[`TranslatedGroupRefreshSignalData::isTranslatedGroup()`](../../../framework/backend/I18n/DTO/TranslatedGroupRefreshSignalData.php)
names them. A publication to one carries
[`TranslatedGroupSignalData`](../../../framework/backend/Core/Group/DTO/TranslatedGroupSignalData.php):
each distinct content once, with every language pair that reads it. Any other
payload is dropped with an error in the log. The strings groups publish
nothing today.

The language list is published by the i18n library. Its own committed write to
languages, locales, countries or country names marks the list, and the next
pass of its worker sends one `hilos_languages_state` for all the writes before
it ([`AvailableLanguagesAudience`](../../../framework/backend/I18n/AvailableLanguagesAudience.php)).
[`Languages::availableByReaders()`](../../../framework/backend/Database/View/Collection/Languages.php)
writes the list for a reader without a language, for each language and for
each of its locales with a country. Switched-off ones are included, because a
tab keeps its pair until its language is reassessed; the list itself offers
only what is available. A failed build sends nothing and stays marked for the
next pass.

The publication takes the path above and reaches every master whole. Each
master finds the edition of each local member by the pair of its decision in
[`DaemonGroupOperationsTrait::translatedGroupDelivery()`](../../../framework/backend/Core/Daemon/DaemonGroupOperationsTrait.php).
`TranslatedGroupFrames` indexes the editions once per publication and prepares
a browser frame once for all the local tabs that get the same content under
the same name and number.

For the join the new content is a new edition of its answer:
`GroupTranslationDelivery::beginEdition()` retires the unwritten frames of the
earlier one and lets the same decision be requested and answered again. The
state of the tab then decides what it is sent.

| State of the tab | What leaves for it |
|---|---|
| Decision `N` is confirmed and its handshake was admitted to the socket; this join has written no answer or refusal numbered `N` | `group_response` numbered `N` with the new content |
| The same, after such an outcome was written | The published signal, without a number |
| The confirmed copy has no decision, and no numbered handshake waits for it | `group_response` without a number, with the content for a reader without a language |
| No edition names the pair of decision `N`: the row of its language or locale is gone | Nothing; the master sends the [addressed request](#addressed-group-refresh) for `N` |
| The handshake of the decision has not reached the socket, or the copy is unconfirmed | Nothing; the join is marked as owing the content (`listOwed`) |

A copy restored behind the decision already reported to the tab counts as
unconfirmed. The content of a marked join is requested once: by the walk of
the decision's handshake, which takes such a join even when it is still
unanswered, or, for a decision already reported, after the copy is confirmed
again. The request begins an edition of its own, so an answer composed before
the change and still unwritten does not stand for it. The request needs a
decision, so a marked join of a tab without one waits for the first decision
or the next publication.

Editions are counted on the socket master alone; the request and its answer
carry no edition. An answer that was composed before the change and arrives
between the request for the owed content and the reply to it is taken for that
reply, and the tab keeps the older list until the next publication or
decision.

### Addressed Group Refresh

For the joins of translated groups, the socket master compares an admitted
addressed `handshake_response` with the confirmed RT decision for that socket,
including its generation and recipient. In
[`DaemonGroupOperationsTrait::observeTranslationHandshake()`](../../../framework/backend/Core/Daemon/DaemonGroupOperationsTrait.php)
a new revision starts one bounded walk of the socket's existing joins of these
groups.
Repeated handshakes for that revision leave the walk alone. If the copy is
behind, a connection-row change or [RT confirmation](transport.md#rt-snapshot-confirmation)
wakes it. If confirmation is lost during the walk, the same finite tail
resumes. The walk skips entries that have left or been replaced and ends if
the socket, generation or decision changes.

The first decision of a generation can use the answers of still-unanswered
joins that owe no content. If a late first answer uses an older decision, the
socket master discards it and requests the latest confirmed one for that join
once.
A newer decision whose handshake has yet to be confirmed gets its own walk.
`GroupTranslationDelivery` keeps the edition, its requested, queued and written
revisions, the last decision whose outcome was written in an earlier edition
and the mark of an owed content with the accepted join, including through
parameter updates.

The master sends the confirmed `hilos_translated_group_refresh` agent request
to the existing `hilos_i18n_library`. The worker builds the content from the
accepted language and variant in the request, even when its local copy is
behind: the strings of the named group, or the whole language list. A
ready copy with a newer revision in that generation can retire the request.
The answer returns to the original socket and group operation through the
[addressed group path](../signals/subscriptions.md#group-subscription).
The refresh reuses the accepted membership and leaves the first-use record of
a strings group alone. It goes to one socket, outside the `WS_GROUP`
publication path.

The library answers a failed build with the numbered refusal itself. A
[wiring refusal](../code-style/wiring-refusals.md) leaves its handler instead,
which ends the delivery of the request, and the socket master sends the tab
the same refusal with the same number.

### Translation Checks At The Socket

For local and peer returns, the socket checks the physical address and
generation, plus the exact group entry or page opening. A numbered answer
ahead of the RT copy waits for confirmation. A superseded one ends its own
attempt. A frame of a translated group, a published update included, also
belongs to the join's [edition](#updates-written-for-each-reader) at the time
it was queued and ends when a newer edition begins.
[`WebSocketClient::bytesToWrite()`](../../../framework/backend/Socket/Client/WebSocketClient.php)
checks those conditions again after packing and before the first byte,
including the owner identity on the ordinary page path. A frame whose
write has started finishes with its original numbers. Page cancellation can
retire an unwritten page frame while the socket's numbered handshake and
the frames of its translated groups remain eligible in their original order.
For a profile section served by its person, a full answer can bind the
second-factor group on confirmed admission. A numbered answer waiting for
the copy binds when the confirmed write starts. Ending the subscription or
admitting its refusal or move revokes the outstanding binding effect. A
subsequent admitted full answer can bind the group again.

## Page Snapshots

`AbstractPage::onSubscribe()` answers a subscription with one `page_response`
(HIL-1236). It builds the page's own part first (`buildPagePayload()`), hides it
from a viewer of the admin view mode and lays the catalog identity under it
(`withPageIdentity()`), then asks
`Hilos::$browser?->buildSubscribeSnapshot(...)` for the page-shaped browser
part — built and returned, nothing sent; the windows of the page's viewport
tables are registered on the way — and sends the own part laid over it
(`PagePayload::over()`). The browser part is not hidden a second time: its rows
come hidden column by column already, and hiding it as a section of the page
would leave a viewer whole tables of hidden marks. The counts beside each
window's filters follow the answer (`sendSnapshotFacetCounts()`). The method
is `final`, so the one frame cannot be lost by an override that forgets
`parent::`.

A page that needs route-param validation, domain checks, or specialized
subscribe behavior (for example a custom snapshot that is not browser-table
shaped) puts that work in `onSubscribeBeforeResponse()`, which runs ahead of the
answer; work that may only run once the subscription is answered goes in
`onSubscribeAfterResponse()`. An audience the page keeps in step — the
connection on a live push list, the viewers of a section — is not written by
that hook itself: the hook hands the record to `AbstractPage::recordAudience()`,
and the record lands only as the answer leaves the worker (see
[What A Debt Is Paid With](#what-a-debt-is-paid-with)). A server-side group join
from the hook is an independent request to S and can proceed if the page answer
is canceled. Put sends that need the membership behind its result, as described
in [group operation transport](transport.md#group-operations-on-worker-ipc).
The join itself produces no browser `group_response`. `PageSignalRouter`
reaches the whole verdict on level, freeze, declared params and declared guards
before `onSubscribe()` calls either hook.

The Security overview is another page-owned projection. `AbstractHilosSecurityPage::buildPagePayload()` reads `settings` and `oauthProviders` through `HilosSecurityOverviewData::fromSources()` into `data.securityOverview` in its first answer; it opens no table windows. `AbstractHilosSecurityPage::observesOverviewChange()` recognizes committed changes to either source. `BrowserContext::addBrowserChange()` checks the current `acceptKey` still names the Security subscription after the normal page guard, then uses the existing `PageResender` path. The existing `publishedWholeThisFlush` ledger deduplicates whole answers by accept key within the flush. Its `dataFields()` and the viewer bridge continue to shape the page data.

A page whose delivery failed is re-sent the same way. The client that was told
its page could not be delivered wiped it, so the first delivery that succeeds
afterwards — a fan-out to the subscription or a window it asks for — calls
`resendWholePage()`, and that asks the worker (`PageResender`, bound by
`WorkerManager::run()`) to run the subscribe frame again on the agent its
subscription mirror names: `PageSignalRouter::resendPage()`, the verdict and
`onSubscribe()`, under that agent and that connection, inside the same flush.
It is not a re-subscribe: nothing is booked, and an empty report of windows
hands each table the window the mirror is holding. The worker writes the
serving agent into its mirror on a subscribe and on a re-decision of rights.
Only a complete `page_response` (`Answered`) pays the debt, and it pays it when
its frame leaves the worker, not when the answer queues it (see
[What A Debt Is Paid With](#what-a-debt-is-paid-with)). An answer canceled
after it was queued applies nothing, and the debt stands. An unsuccessful
probe of an existing debt (`Refused`, `Failed`, `Unserved`, or a throw) keeps it.
Ordinary probes repeat neither the first error frame nor its log line. The
one attempt triggered by a matching raw DB resource deletion may report its
current domain refusal as `subscription_page_error`, without a
`transitionMessage`; that refusal is not an `Answered` result. This permission
is invocation-scoped and does not carry into later probes. The debt's lifetime,
eligible facts, and silent probes are defined in
[Coming Back Without A Reload](#coming-back-without-a-reload), especially
[One Try](#one-try).

As a convention, do not use either hook only to send an empty subscription ack
via `sendToUser()` with blank `SignalData` or `BrowserPageSignalData`. Hub pages
without `PAGE_TABLES` normally carry no browser part, and their answer is the
page's own part alone.

### Page Translation Refresh

[`BrowserContext::observesTranslationChange()`](../../../framework/backend/Core/Browser/Context/BrowserContext.php)
matches an RT fact for the subscribed recipient's row in the mounted
session connections collection, including facts from a remote copy. It reads
the final accepted revision after changes in the flush have been grouped.
The current opening needs a full answer if that revision is new to it.
While the first answer is still being built, that answer uses the latest
decision available to its attempt. A later fact for an already answered
revision adds no full reply.

After the normal page guard, the translation path discards partial
publications accumulated for this opening and uses the existing whole-answer
path. It runs the normal verdict again with the current route params, table
windows and filters and books no visit. This path can run with a healthy
page and without an ordinary data delta. When delivery already owes a
snapshot, the same full answer can pay it under the usual
[recovery rules](#what-a-debt-is-paid-with). Ordinary deltas use their own
publication path.

`AbstractPage::answerPageSubscription()` and `SignalRouter::runPageAnswer()`
check the opening and decision around assembly. A newer decision for the
same recipient can rebuild the pending attempt under the same opening.
Until the first outcome leaves the worker, a retry uses the tab's original
window report for any table that still lacks a committed window. A current
window in the mirror takes precedence.

If the change supersedes the first 403 or 404 in the worker queue, the
subscription path judges the opening again, including its access guards.
It can send a current 403 or 404 once for that opening. The page debt stays
open and ordinary probes after that refusal remain silent. Other outcomes
use the ordinary reporting rules, including a verified move with its own
permission.

Only a current full answer leaving the worker records its revision on the
registration. Refusals and moves keep their normal outcomes. A numbered
full reply is a barrier in
[`DeliveryCoalescer`](../../../framework/backend/Socket/WebSocket/Delivery/DeliveryCoalescer.php).
The [socket delivery checks](#translation-checks-at-the-socket) discard
unwritten replies to an earlier opening even if the browser reopens the
same page address.

### Rows The Serving Agent Owns

The agent serving a page may hold some of its rows itself, as a person's agent
holds that person's [profile](instance-owners.md#what-a-subscription-reads). Such
an agent implements `BrowserSourceOwner`, and `BrowserContext` asks it before it
reads a DB source of a declared row (HIL-2699):

- `null` says the rows are somebody else's, and the collection is read as for
  any other page.
- A list, an empty one included, is the whole answer, and the collection is not
  read. The declaration does not change with it: the row key, `WHERE`, `VIA` and
  `FIELDS` apply to these rows as they do to the collection's.
- An exception says the owner cannot vouch for its rows. Nothing is read in
  their place, and no list goes out empty or short: the delivery fails, and the
  page is [owed whole](#what-is-owed).

For its own answer, the first and a repeated one alike, the page names its agent
to `buildSubscribeSnapshot()`: on a first answer the subscription mirror does not
name it yet. A live change has only the subscription, so the context finds the
agent through `BrowserSourceOwnerLocator`, which `WorkerManager` implements by the
mirror. It looks once per delivery and starts no agent; when none is found, the
collections are read.

## Browser Tables

Browser table configs declare the DB/RT sources that shape a page row. A source
fact can trigger a `BrowserPageSignalData` row update, delete, or a whole-table
clear when the subscribed page includes a table observing that source.

Register browser-only table config classes in `Hilos::BROWSER_TABLES` and bind
them to pages through `Hilos::PAGE_TABLES`; see
[app-topology.md](../app-topology.md). Project browser contexts should resolve
those registries instead of owning local page or table lists.

Screen-specific table rows may still live on concrete table definitions or
browser table config classes. Declare every DB/RT source that materially
changes the browser row so a source fact never has to be bridged by imperative
agent/page fan-out.

A source declaration that names no collection, or names one of an unknown kind,
is a mistake in the config and is refused with `PageInternalErrorException` — on
subscribe it reaches the client as a 500 `subscription_page_error`, and in the
reactive fan-out it is logged and skips that one subscription. A table with a
window is the exception: whatever its live road throws freezes that one window
instead — a line in the log and one `table_viewport_frozen` frame to its
connection, the whole window on the next delivery that succeeds — and the page
around it stays live (HIL-1139). The window remains owed whole until a fact pays
the debt — see [Coming Back Without A Reload](#coming-back-without-a-reload)
below. It used to be
read as "this source is currently empty", which dropped the row fragment (or the
whole collection) with nothing said, so a mistyped `KEY` looked exactly like a
page whose data had not arrived yet. An unknown collection under a well-formed
declaration is a different thing and stays silent: the project may mount it
later, and the fan-out treats it as nothing to deliver yet.

A row config may name the fields of its row a viewer of the admin view mode is
shown in the `notPersonal` key (`BrowserFieldKey::NOT_PERSONAL`, a list of wire
names) — fields of an RT source, `computed` ones, and fields of a DB item that
are not columns (an overlay, a property its object computes; P-443). A field a
DB source reads out of a column is judged by that column's verdict, never by
this key: the start refuses `notPersonal` naming one once the collections are
mounted (`TopologyValidator::validateReferences()`), and at run time the column
keeps its verdict even where the check did not run. The row is hidden for a
viewer once it is whole, after the VIA joins have read the real values
([admin-view-mode.md](admin-view-mode.md), *Personal Fields On The Wire*).

A table with a window builds one mutation per source change and knows nothing
of the window it lands in (`ViewportTable::buildMutationForSourceEvent()`): a
row of the users table is the same row in every tab. A table whose rows depend
on the subject its window is opened on — the names of one language, carried in
the window's filter, where the row of German reads differently in the window of
English and in the window of French — implements
`WindowScopedViewportTable` instead (HIL-1477). Its
`buildMutationsForWindow(SourceChange, TableQueryDTO)` is asked once per open
window, with the query that window was served by, and answers with a list: one
change may reach several rows of one window, as a country renamed in the
default language relabels every language with a locale of that country. Every
mutation of the list takes the road a single one takes — arrival, count,
announcement, delta, a followed dialog — so the marks of the live table
(updated in place, will move, will leave, arriving) survive; the freeze, the
catch-up and the facet mark stay once per window. That is the difference from
sending the window again, which the live table would show as a reload. Reach
for it only when the row truly depends on the window: a table whose rows are
the same for every reader stays on the single-row build, and its
`buildMutationForSourceEvent()` on a window-scoped table stays `null`.

The separate `table_mutation` transport remains server-authoritative immediate
table state. Use it for table-store mutations, not for new page-shaped browser
payloads.

## Coming Back Without A Reload

A table or page that could not reach the tab comes back by itself when the
cause is gone: no F5, no button, no timer. One rule covers every failure
(owner's decision, HIL-1151, 2026-10-04): the server remembers that this
connection is owed a window or a page whole, and facts try that debt. The
reader's actions — changing the window, reconnecting, reloading — keep their
own meaning and are outside this rule.

### What Is Owed

A **window owed whole** is one whose live road froze, with
`table_viewport_frozen` (HIL-1139). A refused window is owed whole too, whether
the refusal arrived as `table_window_refused` in reply to a request or in the
`refusedWindows` section of `page_response`. When the table names the row of a
change it could not build, only the windows holding that row freeze; the others
skip the change and owe nothing
([Backend contract surface](../frontend/table-subscription.md#backend-contract-surface-the-gate)).

A **page owed whole** is one whose delivery failed and whose connection was
told `subscription_page_error`. The subscription's very first answer sets
the same debt for an internal error, a missing resource (404), denied rights
(403), or another error that clears the page scope. The 401 auth gate is the
exception: it follows its own resume path, described in
[Preserve-on-fail and live-promotion](page-access-control.md#preserve-on-fail-and-live-promotion)
and acquires no page debt. An error on access reassessment or a subscription
update owes the same full page until a complete answer is sent.

A complete `page_response` for a still-current source registration that cannot
be JSON-encoded also opens this page debt: no part of the page was delivered,
so the subscription still waits for a whole answer. If that registration has
already been replaced, the attempt opens no debt on the new subscription and
reports no error against it.

There is one debt per window and one per page subscription, whoever set it:
a window that froze and was then refused is still one window owed whole.
What the tab was told decides only what it
shows — rows under "not updated since" or the "List unavailable" tile — and
never what the server owes.

A debt lives and dies with what is owed. Remove it where the window or page
subscription is removed: leaving the page, closing the connection, or
starting a real new subscription. The new subscription's own error sets a new
debt: registration after an immediate first answer preserves it; a parked
first answer sets it when its verdict is reached. A page owed whole carries
its windows' debts: its answer
accounts for each table in `windows` or `refusedWindows`. A window in `windows`
pays its debt; an entry in `refusedWindows` sets it again.

### What A Debt Is Paid With

Use the existing frames; there is no new frame and HIL-943's refusal contract
does not change. A window is paid with a `table_window` of the reply's shape,
followed by its facet counts; the tab lays it down as it does after a broken
socket — see the three roads in
[Backend contract surface](../frontend/table-subscription.md#backend-contract-surface-the-gate).
A page is paid with the same one `page_response` that answers a subscription,
re-sent on its serving agent (`PageResender` → `PageSignalRouter::resendPage()`;
see [Page Snapshots](#page-snapshots)). It includes the page's own data,
`pageLabel`, `pageLead`, `pageBreadcrumb`, `pageChildren`, and its browser part.
That complete answer pays the page debt when its frame leaves the worker,
including when an update calls `onSubscribe()` directly. An answer canceled
after it was queued pays nothing, and the debt stands. A refused or failed
probe leaves it standing; no partial page or lone requested window may follow
that unsuccessful probe.

A page debt has three states on its connection: none, standing, and being paid
(HIL-2525). A whole `page_response` or a `page_moved` the answer queues starts
paying a standing debt. The answer keeps what it changes — the windows and
counts it drew, the page's resource, the debt, its own bookkeeping, the
project's `onQueued` and the audience its after-hook records — until its frame
leaves the worker: the drain of the
router's queue reaches the frame and admits it with the check every frame of
the answer passes, its guard and the currency of its address. The consequences
then run once, in the order they were staged, each as the code that staged it —
the same agent, connection and request — and the debt is paid. A frame that
does not leave — the answer was canceled because its address stopped being
current, or the address changed — applies nothing: the debt stands as it stood
before the answer, and a canceled first subscribe that had no debt gets none.
When the worker's stream to the master is waiting on a `handshake_response`
turn for the same socket, the exit is not decided when the frame is taken from
the router's queue; it is deferred to the moment the turn actually writes to
the stream, for the whole attempt together (main frame and its companions)
(HIL-2526). If the stream closes or the worker cleans up before that turn
writes, the attempt does not leave: nothing is applied and the debt stands.
The exit is decided by the router that drains the frame, so a router that lost
the connection to another decides none: its frames are never drained, nothing
of them is applied, and its debt stays being paid while the new router serves
the tab through its own subscription. A failure while a paying answer is in
flight is recorded once per flight: its page release is staged on that answer
and one `subscription_page_error` frame is queued behind it, guarded by its
exit, while the debt stands after the exit. If the paying answer leaves, the
error frame follows the `page_response` (whose arrival cleared the earlier
error on the tab); if the paying answer is canceled and does not leave, both
the staged release and the error frame are dropped with it.

The audience is recorded the same way (HIL-2527). Everything the record
compares or keeps — what a person's card showed, the fingerprint of what a
section showed, the count of what a section's tick sent — is read in the
after-hook, at once and with its own exceptions; `recordAudience()` stages only
the assignment of the values already read, which never throws. A canceled
answer, or a tab that left the page or closed before the frame went, is never
held as a viewer. Outside an attempt answering that connection — no router, an
answer to another connection, a hook a test calls directly — the record runs at
once. A section that keeps one "sent" mark for all its viewers compares, as it
records a newcomer, what it showed the newcomer with that mark; when they
differ, it forgets the mark, and its next tick sends the current state to every
viewer of the section, the others getting the same state again. A section
whose tick is gated by a stale flag (Maintenance, setting presets) raises the
flag on every such exit; Legal, which counts its tick's sends instead of
keeping a fingerprint, compares that count and marks itself stale when it
moved. The export state on Legal's acceptances page goes out past the tick, so
its sends are checked by a count of their own, kept whether anybody is
subscribed or not: when one went out in between, the nearest tick of the
exports sends the newcomer its administrator's current state once. The Logs
overview marks its first viewer before the answer, so a lone newcomer there is
not sent its state twice; the other Logs pages leave their marks to the tick,
and a lone newcomer there may be sent its state once more, as before. A lone
newcomer of Maintenance or setting presets finds no mark, and the next tick
sends it the current state once.

A full `page_response` that cannot be JSON-encoded is decided at the worker's
IPC exit against the source registration that produced it, including when a
`handshake_response` turn holds the stream while it waits on RT and the
deferred write later reaches that stream. If that
registration is no longer current, discard the answer, its companion frames,
and its staged consequences without reporting against the replacement. For a
current registration with no page debt, discard those same outputs, open the
debt once, and emit a separate, address-guarded `subscription_page_error` at
the full answer's position, carrying its delivery metadata and admission guard.
On an initial subscription it exits before the existing `delivery_complete`.
The error uses HTTP 500 / `internal_error` and the standard 500 message. The
one diagnostic for opening the debt records the page, `acceptKey`, and concrete
encoding reason, with no page data. If that registration's debt already stands
or is temporarily being paid, another encoding failure keeps that debt and its
current payer; it emits neither another refusal nor another diagnostic. The
separate error for an independent failure during a paying answer still follows
the rule above.

Only the answer itself — and the paths that guard their follow-up work behind
its exit — tells a debt being paid from a standing one. The facet counts
beside its windows go with it, counted over the window it is building. A
`table_viewport` under the debt starts no second answer while one is in flight
and otherwise tries the page once; its window is built only behind an accepted
answer and leaves only after it, and when it replaces a window while a paying
answer is already in flight, its `table_facet_counts` are queued behind that
same answer with its exit guard (unchanged windows of other tables are not
recounted). The retry bookkeeping lets the exit, not the outcome `Answered` or
`Moved`, clear the debt. The first delivery failure while a paying answer is
in flight stages its page release on that answer and queues one
`subscription_page_error` behind its exit (since the exiting answer clears the
earlier error on the tab), while further failures during the same flight stay
silent and log lines stay silent because the failure was already logged.
Everybody else reads a debt being paid as standing, as before the answer: a
publisher sends the whole page instead of a delta, and the one try of the
flush keeps it to one answer, so no second whole page and no partial frame
follow; partial work stays silent, because the tab has not received the new
page and its focus and windows belong to the old one; a project action refused
on an owed page and a viewer not counted on one stay so until the frame leaves,
which is when the page's resource is bound; and a recovery after a pause is
recorded and left to the flush's one try.

Any window pays the window's debt. A refusal never pays it: it changes the
visible state to the tile, and the debt stands.

While a window is owed whole, send it no live frame: no `table_viewport_delta`
of any kind, including `row_stale`; no `table_viewport_count`,
`table_viewport_append`, `table_viewport_own_create`, `table_viewport_announce`,
or `table_viewport_unannounce`; no second `table_viewport_frozen`. This already
holds for a frozen window. It holds for a refused window too, and a refused
window is not told it froze. The tab also
drops these frames; that is a defense, not the rule's enforcement.

### The Facts That Try A Debt

1. A change of the table's own source that the table built for this window
   without a throw proves that its road is back. It tries a frozen window's
   debt today (HIL-1139), and a refused window's debt too.
   For a page owed whole, the fact is the
   next eligible delivery to it: a change of its own DB/RT source or a window
   it asked for, once the page guards allow it. A source fact tries the whole
   page even when the failed first answer left it without any viewport. For a
   picture table, this fact is a portion published by `publishTableMutations`;
   the flush tries its owed window. A raw DB `Delete` or `Clear` that matches
   the page's bound resource is another eligible fact for an owed page whose
   connection did not author the delete,
   regardless of the page's declared browser-table sources; the pre-grouping
   pass tries it once in that flush (see
   [A deleted row, before grouping](#a-deleted-row-before-grouping)).
2. The database came back: the worker's first successful query after it lost its
   database connection tries all that worker's debts — windows and pages — once
   each, in the next flush. The fact stays inside the worker that saw it; it is
   not announced to other processes, each of which has its own connection and
   debts (owner's decision, 2026-10-04).
   The table that needs this fact is step-up on `/hilos/security/2fa`: it has
   no sort, search, or filter, and its live source — the step-up setting keys
   — almost never changes. After a database failure, it used to have only F5.
3. Reserved, not built: the table's holder came up. When the
   [table agent](table-agents.md) exists, its start joins this list as another
   fact; the rule needs no rewrite.

No timer, no probe, no repeat button: a fact, not a clock (HIL-943 Design).

### One Try

A fact tries a debt once. A successful try sends the whole window or page and
pays the debt. A failed window try sends nothing, not even a refusal. Ordinary
page-debt probes repeat neither an error frame nor its diagnostic. The one page
attempt prompted by a matching raw DB resource deletion may send the current
domain refusal as an ordinary `subscription_page_error`, without the deletion
`transitionMessage`; that refusal leaves the debt standing. The permission is
for that call only, so the debt waits for the next eligible fact and its
ordinary probe stays silent.

A suitable fact can retry an encoding debt with the whole `page_response`. If
that answer cannot be encoded again while the same debt stands, keep the debt
and send neither another error frame nor another diagnostic. A successful whole
answer pays it on its normal worker exit; a new registration closes that cycle
and starts its own.

A try that fails again writes no new log line: the line was written when the
debt was set. Set aside a window that could
not be built for the rest of that flush; this already holds for a frozen
window. A window the try sent whole is set aside for the rest of that flush
too: it was built from the table as it is, so it holds the flush's later
changes already, and a delta of one of them would count it twice (P-588).
Picture publication through `publishTableMutations` marks an owed window instead
of trying it with each portion: the mirror changes in portions within a worker
tick, so a window built on the first portion would not hold the later ones. The
flush tries the marked window once after those changes, from the table as the
tick left it.
A bar of work sent through `publishTableProgress()` stands outside both: it is
neither a source fact nor a part of the window. The holder of a picture of work
— today `AccountStandingAudience`, for the erasure bars of the people list
(HIL-1955) — hands one subscriber one bar for one open window of a table its page
binds. No total and no delivered row is touched. A page owed whole after a
failed delivery is first sent whole, as by any publisher: that page then carries
the picture, and the bar itself does not go. Only a window's debt is not tried,
and a window set aside in that flush still gets the bar, since its catch-up
carries rows and not bars. A bar that cannot be sent is logged and costs the tab
that bar only;
the page is not failed for it.
A page tried whole is set aside for the rest of that flush too:
another row fact sends neither a second full answer nor a partial delta or
progress frame. Once the main frame of a full answer leaves the worker, the debt
is paid and the next flush can deliver ordinary deltas again. The server starts the try. The tab never asks again
on its own.

### The Two Cases That Still Wait

Both cases were accepted by the owner on 2026-10-04 and are recorded here;
they are also recorded in the database fact's docblock.

1. A worker on which nothing happens after the database comes back learns of
   it only on its first query. Its debts wait until then. No timer probes the
   database: that would be a clock, not a fact.
2. A table whose query timed out on a live, overloaded database, and whose
   data does not change afterwards, waits for a change or the reader. A
   timeout is not a lost connection and does not trigger fact 2. A timeout
   caused by a lock is paid by the lock holder's commit: that commit is a
   source change, fact 1.

Removing the stand's `test:table:refuse` lever is not a fact either. On the
stand, a change of the table's source made after removing the lever brings
the window back.

## Source Change DTO

`Hilos\Core\Source\SourceChange` is the source-fact carrier used by browser
fan-out:

- `kind` — `KIND_DB` or `KIND_RT`;
- `sourceKey` — DB or RT collection key;
- `sourceId` — row id or runtime state id, serialized as `string`; empty on a
  collection-scoped clear;
- `mutationType` — `TableMutationType` (`Create`, `Update`, `Delete`, `Clear`);
- `row` — full row on create, diff on update, previous row on delete when
  available, empty on clear.
- `previous` — previous values of the fields carried by an update, empty for
  other mutation types.

The `row` and `previous` payloads arrive in two vocabularies: database mutations
on create and update carry entity columns (`user_id`), database deletes carry the
object representation (`Object::toArray()`), and runtime mutations carry state
property names. A list or table declaration names fields using object names
(`Session::userId`). The fan-out matches a declared field — whether a row key or
a trigger — under either name, using the same correspondence that reads joins
(`Objects::columnForField()`).

An update can move a joined item from one logical browser row to another. Fan-out
rebuilds both the current and previous row keys, while a list anchored to the
subscribing connection considers only its anchor key and emits neither rows nor
deletes for another subscriber's key.

For `DATA` and `LIST`, the first non-`MANY` row is the subscription's scope
anchor. `anchorRowConfigs()` selects it; an absent or empty anchor `WHERE`
admits every candidate. For row-keyed changes, `rowKeysForChange()` collects
current and previous logical-key candidates and deduplicates them; anchor-field
joins continue to resolve their keys through the anchor field. Before the
shared scope check, `selfAnchoredListRowKey()` still narrows a list tied to the
subscriber's own connection to that connection's key. Every DATA or LIST
candidate then passes `browserRowKeyMatchesScope()` before its row is built.
The check reads only the anchor through `sourceItemsForRow()` with the candidate
key and this subscription's params; a current match proves membership. If it
does not match, the change must match the anchor source, its restored logical
key must equal the candidate, and the previous `WHERE` must match. The gate
reconstructs that `WHERE` from `previous` values first, then `row` values (which
carry the old row on delete), then unchanged fields from the current source item
when available, and evaluates it with the subscription's params.
`changeValueKey()` maps declared DB object fields to entity-column names when
needed. `sourceId` addresses the changed storage item; it does not replace the
declared logical `ITEM_KEY` or `ROW_KEY`. A change to an unrelated `MANY` source
cannot stand in for an earlier anchor snapshot. Joined fragments are built only
after a candidate passes this check.

After admission, `buildBrowserRow()` still builds the current row. If the anchor
is gone or no longer belongs to the subscription, the DATA value becomes `[]`
and a LIST emits the key under `deleted`; if the anchor remains, the current
item is emitted. When a `MANY` source moves between two live anchors, the former
anchor gets its row with an empty joined slot and the new anchor gets the filled
slot; a third subscription gets nothing, including no deletion. LIST items keep
the existing `page_response` shape at `payload.lists[listKey].items`, with
deletions at `payload.lists[listKey].deleted`. `Clear` still applies to the
whole observed collection and keeps its existing handling. The behavior is
covered by `BrowserContextDataScopeTest`, `BrowserContextListScopeTest`, and
the language-card fan-out case in
`I18nLanguageCardTest::testSubscribedCardReceivesEnabledLocaleCounts`.

A list item can carry a row of another table that its anchor points at by a
foreign key: the administrator acting in a session, joined by the session's
`impersonatorUserId`. Such a row declares no `ITEM_KEY`; it is not `MANY`, its
source is a database collection, and `VIA` names exactly one pair, from the
source's primary key to an anchor field —
`[SOURCE => DB users, VIA => [User::id => Session::impersonatorUserId], FIELDS => [User::id, User::name], TRIGGERS => [User::name]]`.
No vocabulary constant names this form; the missing key and the single `VIA`
pair do (`BrowserSourceConfig::anchorFieldJoin()`). The row is read by the key
held in the anchor fragment, and a session nobody acts in carries no fragment
of it. A change of its source — create, an update of a `TRIGGERS` field, or
delete — does not become an item key: the changed row's id would address
whichever item merely has the same number. `BrowserContext` asks the anchor
table instead, with the same `whereColumnIs()` call a join is read by, for the
items whose anchor field holds the changed row's key. Each candidate passes
the anchor's `WHERE` with the subscription's params before its row is built,
so the subscriber of another person's items gets neither rows nor deletions.
That is one indexed query per change and subscription, with no cache between
subscriptions. The start holds the form to the mounted tables
(`TopologyValidator::validateReferences()`): the `VIA` column is the source's
primary key, the anchor is a database source that projects the anchor field,
and that field's column is a primary key or the leftmost column of an index.
A runtime anchor or a `MANY` row of this form is refused. Declarations that
carry `ITEM_KEY` behave as before. The behavior is covered by
`BrowserContextAnchorFieldJoinTest`.

`Clear` is collection-scoped, not row-scoped: it carries the `sourceKey` with an
empty `sourceId`/`row` and means "every row in this collection was removed". It
is queued by the framework `Objects::deleteAll()` (signal `DB_SYNC_CLEARED`,
DTO `DbSyncClearedSignalData`), so any DB collection's bulk truncate fans out
without per-project wiring. A table observing the cleared source emits a
`cleared: true` marker in its list/table section; the frontend truncates the
list/table before applying any rows delivered in the same payload. Unlike
create/update/delete, a clear is browser-only and is not dispatched to agents.

`SourceChange` extends `BaseDTO`, so it is also serializable for worker/daemon
transport payloads that need to carry a source fact.

## Rules

- Do not build browser fan-out in agents/pages when the source state already
  changes DB or RT.
- Use `BrowserContext` and page/table `BROWSER` config for page-shaped DB/RT
  browser state.
- Do not put browser state in the daemon.
- Remote DB_SYNC/RT_SYNC must invalidate the receiving worker's browser source
  state.
- Self-broadcast DB_SYNC/RT_SYNC echoes must not invalidate browser consumers
  again.
- If a delete browser row needs fields such as `userId`, include the previous
  row in the delete sync payload before removing the DB/RT item.
- Keep global, non-page broadcasts separate from page-shaped browser payloads.
- Fan-out closes only what a page declared as its contract; for a fact outside
  it that still invalidates an open screen, see
  [../signals/screen-invalidation.md](../signals/screen-invalidation.md).
- Do not bring back a failed table or page by a timer or by the tab asking
  again on its own: the server owes it whole, and a fact pays the debt — see
  [Coming Back Without A Reload](#coming-back-without-a-reload).
