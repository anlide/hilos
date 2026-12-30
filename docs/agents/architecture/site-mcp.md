# Site MCP

## Which Addresses Belong To This Installation?

Start with the installation's public addresses. Keep the Site address
separate from the product link a caller wants to look up.
For the installation-wide origins list and the transition from existing
per-feature settings, see the
[installation address guide](../../new-project/installation-addresses.md).

[`HILOS_ORIGINS`](../../../framework/backend/Constants/EnvConstants.php#L351)
is declared in [`EnvCatalogStub`](../../../framework/backend/Environment/EnvCatalogStub.php#L282)
as a required cluster-wide string. The
[language hosts and their main host](../../../framework/backend/Constants/EnvConstants.php#L360)
keep separate entries, and in a project with `HilosFeature::I18N` the daemon's start
[checks them against the list](../../../framework/backend/I18n/LanguageAddresses.php#L170).
WebAuthn has no entry for its origins and
[takes them from the list](../../../framework/backend/Auth/WebAuthn/WebAuthnConfig.php#L67).
The [MCP entries in the page
catalog](../../../framework/backend/Database/Pages/HilosPageCatalog.php#L721)
describe admin pages. The daemon mounts the routes declared by registered
agents through its [shared route registration](../../../framework/backend/Core/Daemon/DaemonManager.php#L1600)
and marks declared [`MCP_HTTP_ROUTES`](../../../framework/backend/Core/Daemon/DaemonManager.php#L1610).
The [shop backend](../../../demo/ecommerce-shop/backend/Hilos.php#L571) registers
the Site pair for `POST /mcp`. Proxy access is a
[separate check](#1-what-is-at-this-product-link).

1. Supply the same ordered `HILOS_ORIGINS` list to the build and every daemon
   node. Put the installation's primary public origin first. The list
   travels as environment configuration. A Site MCP endpoint exists where
   the project [registers the server](#which-requests-reach-site). The
   daemon checks each HTTP request against the list, to that endpoint and to
   any other address alike.
2. [`DaemonApplication::run()`](../../../framework/backend/Core/Daemon/DaemonApplication.php#L110)
   and [`InstallationOrigins::assertConfigured()`](../../../framework/backend/Environment/InstallationOrigins.php#L139)
   verify at startup (before log-root claim, log files, or socket creation)
   that `HILOS_ORIGINS` is present and valid (`scheme://host[:port]` without
   userinfo, path, query, or fragment) and that `prod` and `staging` entries
   use HTTPS ([`InstallationOriginsTest`](../../../framework/tests/Unit/Environment/InstallationOriginsTest.php),
   [`InstallationOriginsDaemonStartupTest`](../../../framework/tests/Unit/Environment/InstallationOriginsDaemonStartupTest.php)).
3. [`InstallationOrigins`](../../../framework/backend/Environment/InstallationOrigins.php)
   canonicalizes default ports (`80` for `http`, `443` for `https`) and checks
   default and non-default ports across `Host` and `Origin` headers via
   [`isAllowedHost()`](../../../framework/backend/Environment/InstallationOrigins.php#L197)
   and [`isAllowedOrigin()`](../../../framework/backend/Environment/InstallationOrigins.php#L220)
   ([`installation-origins.json`](../../../framework/tests/Fixtures/installation-origins.json),
   [`InstallationOriginsTest`](../../../framework/tests/Unit/Environment/InstallationOriginsTest.php)).
4. The client's external `Host` reaches the daemon with its port through the
   local, ordinary and cluster proxies. The shop's exact `POST /mcp` route is
   connected at all three entries: [Vite](../../../demo/ecommerce-shop/frontend/vite.config.ts),
   [ordinary nginx](../../../demo/ecommerce-shop/docker/nginx.conf.template) and
   [cluster nginx](../../../demo/ecommerce-shop/docker/nginx.cluster.conf.template).
   The nginx templates set `proxy_set_header Host $http_host;` in each proxied
   location, and Vite leaves the header alone.
   [`DemoProxyHostGuardTest`](../../../framework/tests/Unit/Environment/DemoProxyHostGuardTest.php)
   refuses any other Host form in the proxy files of the demos.
   [`ShopMcpProxyTest`](../../../demo/ecommerce-shop/tests/Unit/ShopMcpProxyTest.php)
   checks the exact MCP route and daemon target at each shop entry.

## Which Requests Reach Site?

Both [2026 Streamable HTTP](https://modelcontextprotocol.io/specification/2026-07-28/basic/transports/streamable-http)
and [2025 Streamable HTTP](https://modelcontextprotocol.io/specification/2025-11-25/basic/transports)
require HTTP 403 for an invalid `Origin` supplied to the MCP endpoint.
The earlier check that the request addresses this installation, and its
421 response, are Hilos policy for every HTTP request, an address without a
route included.

Check the shared HTTP policy against that one list using an ordinary
address configuration mistake. The 403 applies only to a registered MCP
endpoint. Any other route answers an invalid `Origin` with 421,
[even if its path is `/mcp`](../../../framework/tests/Unit/HttpRouterMcpAddressTest.php#L197).

| External `Host` on registered `POST /mcp` | `Origin` | Expected result at the HTTP entry |
|---|---|---|
| Outside the installation | Absent | 421 before MCP |
| Outside the installation | Allowed | 421 before MCP |
| Outside the installation | Invalid | 421 even when both addresses are wrong |
| Allowed | Invalid | 403 before processing the RPC |
| Allowed | Absent | Continue to protocol checks |
| Allowed | Allowed | Continue to protocol checks |

The shared `Host`/`Origin` comparison and `421`/`403` status selection
([`InstallationOrigins::httpRefusalStatus()`](../../../framework/backend/Environment/InstallationOrigins.php#L261),
[`HttpConstants::HTTP_MISDIRECTED_REQUEST`](../../../framework/backend/Constants/HttpConstants.php#L84),
[`InstallationOriginsTest`](../../../framework/tests/Unit/Environment/InstallationOriginsTest.php))
and mounted MCP route marking
([`AbstractAgent::MCP_HTTP_ROUTES`](../../../framework/backend/Core/Agent/AbstractAgent.php#L287),
[`AgentHttpRouteRegistry::mcpRoutes()`](../../../framework/backend/Core/Topology/AgentHttpRouteRegistry.php#L68),
[`Hilos::getMcpHttpAgentRoutes()`](../../../framework/backend/Hilos.php#L1196),
[`TopologyValidator::validateAgentMcpHttpRoutes()`](../../../framework/backend/Core/Topology/TopologyValidator.php#L3725),
[`HttpRouter::markMcpRoute()`](../../../framework/backend/API/Router/HttpRouter.php#L169) /
[`isMcpRoute()`](../../../framework/backend/API/Router/HttpRouter.php#L184),
[`DaemonManager::boot()`](../../../framework/backend/Core/Daemon/DaemonManager.php#L1610),
covered by [`HttpRouterTrafficTest`](../../../framework/tests/Unit/HttpRouterTrafficTest.php#L183),
[`AgentHttpRouteRegistryTest`](../../../framework/tests/Unit/AgentHttpRouteRegistryTest.php#L56),
and [`TopologyValidatorTest`](../../../framework/tests/Unit/TopologyValidatorTest.php#L574))
are in the code. [`HttpRouter::route()`](../../../framework/backend/API/Router/HttpRouter.php#L233)
applies them to every request before a handler, an agent or the 404 of an address
without a route answers it, so a refused one never reaches the agent. The daemon
[always requires the check](../../../framework/backend/Core/Daemon/DaemonManager.php#L1581), and a mounted
MCP route differs only in its 403. A `GET` or `DELETE` to the Site server's address that
no route answers takes the same check, and one that passes it gets
[405](#2025-11-25) instead of the protocol checks.
[`HttpRouterMcpAddressTest`](../../../framework/tests/Unit/HttpRouterMcpAddressTest.php)
checks all six decisions and this order, [`SiteMcpHttpEntryTest`](../../../framework/tests/Unit/Socket/SiteMcpHttpEntryTest.php#L142)
checks the 421 response bytes at the Site entry, and [`HttpRouterTrafficTest`](../../../framework/tests/Unit/HttpRouterTrafficTest.php#L247)
checks the refusal at the other addresses.

A project turns the Site server on by registering one pair in its `AGENTS`
under [`HilosAgentType::HILOS_SITE_MCP`](../../../framework/backend/Constants/HilosAgentType.php#L113),
a concrete subclass of [`AbstractSiteMcpAgent`](../../../framework/backend/Mcp/Site/AbstractSiteMcpAgent.php#L69)
as the worker and one of [`AbstractSiteMcpAgentDaemon`](../../../framework/backend/Mcp/Site/AbstractSiteMcpAgentDaemon.php#L16)
as the daemon. The agent declares `POST /mcp` with its protocol headers and marks
it as an MCP route. See the [fixture facade](../../../framework/tests/Fixtures/Mcp/SiteMcpFixtureHilos.php#L16)
and [`SiteMcpTopologyTest`](../../../framework/tests/Unit/Mcp/SiteMcpTopologyTest.php).
The shop's [worker](../../../demo/ecommerce-shop/backend/Agents/Hilos/SiteMcpAgent.php)
and [daemon](../../../demo/ecommerce-shop/backend/Core/Agent/Daemon/Hilos/SiteMcpAgentDaemon.php)
inherit these declarations. The [shop topology test](../../../demo/ecommerce-shop/tests/Unit/EcommerceShopTopologyRegistryTest.php#L881)
checks the leader placement, POST route, MCP marker, three headers and typed reply route.

For guest rights with a browser cookie in either exchange, see the
[caller check](#from-a-tool-to-an-operation).

## The Trip

The client chooses and runs the model. Hilos is responsible for serving Site
requests and executing operations.

Follow one product read from the socket. The [existing HTTP trip](agent-http-routes.md#the-trip)
reaches the agent that owns the address. Keep all product reads and writes
[out of the master](../antipatterns/heavy-work-in-master.md).

1. **Receive the bytes.** [`HttpClient::processReadBuffer()`](../../../framework/backend/Socket/Client/HttpClient.php#L239)
   waits for the declared body before routing. The [request bounds](agent-http-routes.md#what-the-request-carries)
   apply before the router selects a handler.
2. **Shared POST delivery.** The agent declares a POST path with its own
   [list of header names](agent-http-routes.md#declaring-an-address).
   [`HttpRouter::route()`](../../../framework/backend/API/Router/HttpRouter.php#L218)
   parks the original body bytes and the selected headers with a null session token,
   once the [address check](#which-requests-reach-site) admits the request.
   The [DTO roundtrip](../../../framework/tests/Unit/Socket/HttpAgentRouteDtoTest.php#L209)
   checks the bytes and header map across worker messages and the peer DTO.
   The [GET download](../../../framework/backend/Files/Library/AbstractFilesLibraryAgent.php#L127)
   uses the GET request fields and the same return path.
3. **Hold the connection.** [`HttpClient::park()`](../../../framework/backend/Socket/Client/HttpClient.php#L435)
   registers the hold by correlation ID before queuing `http_request`.
   [`SignalRouter`](../../../framework/backend/Core/Router/SignalRouter.php#L3864)
   selects the declaring agent by method and path. The [worker](../../../framework/backend/Core/Daemon/WorkerManager.php#L4148)
   calls `onSignalHttpRequest()`. See the [parking](../../../framework/tests/Unit/Socket/HttpClientParkTest.php#L122)
   and [routing](../../../framework/tests/Unit/HttpSignalRoutingTest.php#L35) tests.
4. **At the Site server agent.** An admitted `POST /mcp` reaches
   [`AbstractSiteMcpAgent::onSignalHttpRequest()`](../../../framework/backend/Mcp/Site/AbstractSiteMcpAgent.php#L108)
   for both [POST exchanges](#two-post-exchanges). It establishes a Site guest,
   takes the start time and parses the RPC message once. Discovery, initialization,
   the [tool list](#tool-catalog) and search are answered at Site. The
   [tool entry tests](../../../framework/tests/Unit/Socket/SiteMcpHttpEntryTest.php#L196)
   carry both revisions from request bytes through the parked request to response
   bytes in one process.
5. **From Site to the owner.** [`dispatchMcpOperation()`](../../../framework/backend/Mcp/Site/AbstractSiteMcpAgent.php#L247)
   admits the call and sends it once as `hilos_mcp_operation`: the operation, the
   person's ID or none, the runner's level if any, and the arguments.
   [`SignalRouter`](../../../framework/backend/Core/Router/SignalRouter.php#L4466) takes this
   signal from the mounted Site server alone and finds the recipient by the `agentType`
   the operation declares. Placement picks the node, as for any agent. The
   [executor's worker](../../../framework/backend/Core/Daemon/WorkerManager.php#L4205) checks the
   sender and the recipient, [admits the call again](#from-a-tool-to-an-operation) and runs
   `executeMcp()` of the agent
   ([`McpOperationDelivery`](../../../framework/backend/Mcp/McpOperationDelivery.php#L52)).
   A change or a deletion runs under one [change receipt](#the-change-receipt).
   With the server registered, the agent of every site operation implements
   [`McpOperationExecutor`](../../../framework/backend/Mcp/McpOperationExecutor.php), or the
   [start is refused](../../../framework/tests/Unit/Mcp/McpOperationRoutingTest.php#L409).
   The tests hand calls to an executor in [the server's own
   worker](../../../framework/tests/Unit/Mcp/McpOperationWorkerTest.php#L129), in
   [another process](../../../framework/tests/Unit/Mcp/McpOperationWorkerTest.php#L163) and on
   [another node](../../../framework/tests/Unit/Mcp/McpPeerDeliveryTest.php#L185).
   The [public call tests](../../../framework/tests/Unit/Mcp/SiteMcpToolsHttpTest.php)
   exercise the same handoff from `tools/call` and supply replies through the
   agent signal handler.
6. **Back to the caller.** The executor answers with `hilos_site_mcp_reply`.
   [Site](../../../framework/backend/Mcp/Site/AbstractSiteMcpAgent.php#L128) takes the reply
   when its correlation ID, operation and sender match a waiting call, ends
   that wait and answers the parked request on its origin node. Two public calls
   [completed in reverse order](../../../framework/tests/Unit/Mcp/SiteMcpToolsHttpTest.php)
   retain their own revisions and ID types. The [peer test](../../../framework/tests/Unit/Mcp/McpPeerDeliveryTest.php#L185)
   exercises the return to each origin socket through the transport fixture.

### What The HTTP Return Already Proves

[`replyToHttpRequest()`](../../../framework/backend/Core/Agent/AbstractAgent.php#L927)
queues `http_reply` by correlation ID. [Routing](../../../framework/backend/Core/Router/SignalRouter.php#L3873)
picks the local connection or the origin node. For a remote origin the
[dispatcher](../../../framework/backend/Core/Daemon/SignalDispatcher.php#L1440)
sends [`peer_http_reply`](../../../framework/backend/Cluster/Peer/PeerServer.php#L9758)
back to the [origin master](../../../framework/backend/Core/Daemon/DaemonManager.php#L12931).
[`HttpServer::deliver()`](../../../framework/backend/Socket/Server/HttpServer.php#L124)
releases the hold before [`writeReply()`](../../../framework/backend/Socket/Client/HttpClient.php#L462).
The tests check the [destination node](../../../framework/tests/Unit/Cluster/Peer/PeerServerClientDeliveryTest.php#L930)
and [status, headers and body](../../../framework/tests/Unit/Socket/HttpClientParkTest.php#L148).

- **Before handoff.** The master can [refuse a parked HTTP request](../../../framework/backend/Core/Daemon/DaemonManager.php#L13976)
  with 503, for instance [without an agent](../../../framework/tests/Unit/DaemonManagerCommandRefusalTest.php#L365).
  When a peer session ends, [proven non-delivery](transport.md#the-outcome-a-sender-is-owed)
  also [queues 503](../../../framework/backend/Core/Daemon/DaemonManager.php#L13270)
  if no link writer ever took the request.
- **After handoff.** A [peer reply](transport.md#delivery-class-of-every-message)
  can wait across a cut within the same session. If the session ends after
  handoff, the outcome can be `unknown` and the caller can time out even
  though the work ran.
- **Client gone.** [Closing a parked connection](../../../framework/backend/Socket/Client/HttpClient.php#L645)
  abandons the hold. A [late reply](../../../framework/tests/Unit/Socket/HttpClientParkTest.php#L457)
  finds nobody to answer.

### How A Call Ends

The call from Site to the operation owner ends separately from the HTTP request
that waits for it, with one [status](../../../framework/backend/Mcp/McpOperationReplyStatus.php).

| Status | When Site answers with it |
|---|---|
| `ok` | The operation ran and its result was packed |
| `refused` | [Admission](#admission) refused the call at Site or at the executor, or the operation itself did. The reply carries the `outcome` and the `errors` |
| `not_delivered` | The operation certainly did not run. Site did not send the call, for instance because reading the caller's rights failed. Or the [delivery ended](transport.md#the-outcome-a-sender-is-owed) as `not_delivered`, `expired` or refused with `no_agent`, `agent_stopped`, `start_refused`, `hold_full`, `busy` or `too_large`. Or the check at the executor failed in the same way, or the [change receipt](#the-change-receipt) could not be opened there |
| `unknown` | The operation may have run. The send itself or the delivery failed in any other way, the operation or the packing of its result failed, or no reply came in time |

Search ends at Site. A failure during local work gives `unknown`, as the
[local work tests](../../../framework/tests/Unit/Mcp/SiteMcpAnalyticsTest.php#L185)
show. A catalog failure before a recognized call can start gives
`not_delivered`. A tool list that cannot be built gives a JSON-RPC internal
error without an operation status.
[Public call tests](../../../framework/tests/Unit/Mcp/SiteMcpToolsHttpTest.php)

Site sends each call once and never repeats it, whatever the status. The tests cover
[each end of a delivery](../../../framework/tests/Unit/Mcp/SiteMcpDeliveryTest.php#L394) and
[the same failure before and after the start](../../../framework/tests/Unit/Mcp/McpOperationWorkerTest.php#L341).
A failure right after a write is `unknown` too, and the
[stored row and the journal show one write](../../../framework/tests/Integration/McpOperationDeliveryIntegrationTest.php#L241).

- **A cut between the nodes.** A call that no link writer took ends as
  `not_delivered`. A call that was on the link, or whose operation ran while the reply
  was lost, ends as `unknown`. After the nodes meet in a new session
  [nothing is sent again](../../../framework/tests/Unit/Mcp/McpPeerDeliveryTest.php#L227).
- **The time limit.** Site counts [30 seconds](../../../framework/backend/Mcp/Site/McpPendingOperations.php#L21)
  from the send by its own monotonic clock, apart from the transport's deadlines.
  Past the limit the call [ends as `unknown`](../../../framework/tests/Unit/Mcp/SiteMcpDeliveryTest.php#L446),
  even if a reply arrives at last. The operation is not stopped.
- **The caller gone.** The connection and Site's wait are released at different moments.
  The HTTP server on the origin node drops its hold on the connection
  [at once](../../../framework/tests/Unit/Mcp/McpPeerDeliveryTest.php#L269). Nobody tells
  Site, so the operation may still run, and Site's own wait ends with the reply, a failed
  delivery, the time limit or the server's stop. The late answer finds nobody.
- **The server gone.** Waiting calls live in the memory of the server's instance.
  A stopped server [reports an `error` for each and forgets them](../../../framework/tests/Unit/Mcp/SiteMcpDeliveryTest.php#L491)
  (see [What Analytics Counts](#what-analytics-counts)), and their callers run into
  their own timeouts.

The cross-node test runs real peer servers over connections that the test holds and
cuts, with the masters' part between a worker and its peer server done by the test.
The [shop cluster stock check](#shop-cluster-stock-check) covers the live read and
reply path through both masters.
The [tool formatter](#tool-message-forms) gives these statuses their JSON-RPC forms.

## Two POST Exchanges

For both revisions the client sends each JSON-RPC message in its own POST
and lists `application/json` and `text/event-stream` in `Accept`. For an RPC
request the server can answer with one JSON object or a stream of server-sent
events (SSE). See the [versioning guide](https://modelcontextprotocol.io/docs/2026-07-28/learn/versioning)
and the two transport specifications above.

### 2026-07-28

The [version rules](https://modelcontextprotocol.io/specification/2026-07-28/basic/versioning)
apply independently to each request. Servers must implement
[`server/discover`](https://modelcontextprotocol.io/specification/2026-07-28/server/discover).
Clients may skip it. The [tools specification](https://modelcontextprotocol.io/specification/2026-07-28/server/tools)
requires a server offering tools to advertise `tools`. This revision has no
standalone GET stream or protocol session.

At `POST /mcp` the server answers discovery with the
[supported versions, server information and implemented capabilities](../../../framework/backend/Mcp/Site/AbstractSiteMcpAgent.php#L576).
It supports `2026-07-28` and `2025-11-25` and lists them in this order; the
second one is spoken only in the [legacy exchange](#2025-11-25).
Discovery advertises `"capabilities":{"tools":{}}`. The server judges each
request on its own, so a client may begin with `tools/list` or `tools/call`.
A valid request for a method outside these two and `server/discover` gets
HTTP 404 with JSON-RPC Method not found (`-32601`).
[Discovery](../../../framework/tests/Unit/Mcp/SiteMcpDiscoverTest.php),
[request checks](../../../framework/tests/Unit/Mcp/SiteMcpRequestChecksTest.php)

The protocol requires the version and client capabilities in
[`params._meta`](https://modelcontextprotocol.io/specification/2026-07-28/basic/index#_meta).
It recommends including `clientInfo` but permits its omission. Both client
fields are self-reported and stay in the body.

```json
{
  "io.modelcontextprotocol/protocolVersion": "2026-07-28",
  "io.modelcontextprotocol/clientInfo": { "name": "Example", "version": "1.0" },
  "io.modelcontextprotocol/clientCapabilities": {}
}
```

As the `params._meta` of a `tools/list` request with
`MCP-Protocol-Version: 2026-07-28` and `Mcp-Method: tools/list`, the example
above passes every check below. [`McpRpcRequest::fromHttp()`](../../../framework/backend/Mcp/Protocol/McpRpcRequest.php#L41)
makes them in a fixed order after refusing a body that is not JSON (`-32700`)
or not one JSON-RPC request with a string or integer ID (`-32600`), both with
HTTP 400. The first failed check is the answer. A request whose version header
says `2025-11-25`, and `initialize` without that header, take the checks of the
[legacy exchange](#2025-11-25) instead. A request refused here is
[not tried](../../../framework/tests/Unit/Mcp/SiteMcpRequestChecksTest.php) as a legacy one.

| Check on each modern RPC at Site | Expected comparison or response |
|---|---|
| `MCP-Protocol-Version` | Match `params._meta["io.modelcontextprotocol/protocolVersion"]` |
| `Mcp-Method` | Match the JSON-RPC `method`, here `tools/list` |
| `Mcp-Name` for `tools/call` | Require an exact match to `params.name`, decoding the protocol's Base64 form first if present |
| Same valid request without `clientInfo` | Continue to the same answer |
| Required body metadata omitted during serialization, such as `clientCapabilities` with valid headers and a matching version in the body | HTTP 400 with JSON-RPC Invalid params (`-32602`) |
| Required standard header missing, malformed or inconsistent with the body | HTTP 400 with JSON-RPC `HeaderMismatch` (`-32020`) |
| Header and body specify the same unsupported version | HTTP 400 with `UnsupportedProtocolVersionError` (`-32022`), `error.data.requested` and both supported versions in `error.data.supported` |

Under [Streamable HTTP](https://modelcontextprotocol.io/specification/2026-07-28/basic/transports/streamable-http),
header names are case-insensitive and these values are case-sensitive.
Neither `server/discover` nor `tools/list` requires `Mcp-Name`.
[`SiteMcpRequestChecksTest`](../../../framework/tests/Unit/Mcp/SiteMcpRequestChecksTest.php)
checks the JSON-RPC error in each HTTP 400 response and, for the unsupported
version response, the data of the
[version error schema](https://modelcontextprotocol.io/specification/2026-07-28/schema#unsupportedprotocolversionerror).

### 2025-11-25

The [lifecycle](https://modelcontextprotocol.io/specification/2025-11-25/basic/lifecycle)
starts with initialization. The [transport](https://modelcontextprotocol.io/specification/2025-11-25/basic/transports)
requires the version header on subsequent requests. The modern metadata
and method and name headers are not prerequisites for this exchange.
See [version negotiation](https://modelcontextprotocol.io/specification/2025-11-25/basic/lifecycle#version-negotiation)
and [compatibility with initialization-based versions](https://modelcontextprotocol.io/specification/2026-07-28/basic/versioning#backward-compatibility-with-initialization-based-versions).

1. On the same `POST /mcp`, the client starts with `initialize` carrying its
   version, capabilities and implementation information. It may omit
   `MCP-Protocol-Version`. If it sends `2025-11-25` there, the body must propose
   the same version, or the answer is HTTP 400 with `-32020`. A required field
   that is missing or has another type gets HTTP 400 with `-32602`.
2. The reply carries the server's information and actual capabilities, the same
   as in [discovery](#2026-07-28). Of the two supported revisions only
   `2025-11-25` uses initialization, so the reply
   [selects it](../../../framework/backend/Mcp/Site/AbstractSiteMcpAgent.php#L593)
   whatever version the client proposed.
3. A client unable to use the selected version should disconnect. After a
   successful negotiation it sends `notifications/initialized` without an ID and
   with `MCP-Protocol-Version: 2025-11-25`. The server accepts it with HTTP 202.
   It refuses one with another version header or none, with `params` that are
   not an object, or with a disagreeing repeat (step 4) with HTTP 400. Both answers have an
   [empty body](../../../framework/tests/Unit/Mcp/SiteMcpInitializeTest.php#L150).
   With an ID it is a malformed message: HTTP 400 with `-32600`.
4. The client continues with that header on every request and uses only the
   negotiated capabilities. The server
   [remembers nothing](../../../framework/tests/Unit/Mcp/SiteMcpRequestChecksTest.php)
   of the negotiation: it does not check that `initialize` came first, and a
   request without the header is checked as a modern one. It answers `ping` with an
   empty object and a correct request for a method this exchange does not have,
   `server/discover` included, with HTTP 404 and `-32601`.
   [`McpRpcRequest`](../../../framework/backend/Mcp/Protocol/McpRpcRequest.php#L151)
   requires no modern headers or metadata here, but refuses a request with
   HTTP 400 and `-32020` when an `Mcp-Method`, an `Mcp-Name` of `tools/call` or a protocol
   version in `params._meta` that the client did send disagrees with it.
   Both exchanges list the same guest tools and admit their calls with the
   same rules. The reply uses the revision of the request.

[`SiteMcpInitializeTest`](../../../framework/tests/Unit/Mcp/SiteMcpInitializeTest.php)
checks these answers, their request IDs and the two exchanges mixed on one agent.

The server opens no SSE stream and issues no `MCP-Session-Id`. A `GET` asking for
`text/event-stream` and a `DELETE` get HTTP 405 with an empty body, the answer the
transport gives a server without a stream or sessions to end. The
[router](../../../framework/backend/API/Router/HttpRouter.php#L332) sends it itself, after the
[address check](#which-requests-reach-site), and the agent is not asked. `Allow` lists
`POST` and any other method the project serves at that path. A project route that
matches the method and the path, by a template too, answers instead of the 405.
`HEAD` and the remaining methods without a route keep the ordinary 404, and so do
`GET` and `DELETE` once a project route replaces `POST /mcp`.
[`HttpRouterMcpAddressTest`](../../../framework/tests/Unit/HttpRouterMcpAddressTest.php#L208)
checks these answers, and [`SiteMcpHttpEntryTest`](../../../framework/tests/Unit/Socket/SiteMcpHttpEntryTest.php#L247)
checks the response bytes and the next `POST` on the same connection.

## From A Tool To An Operation

1. **One catalog.** [Operation declarations](#operation-declaration) from Hilos
   and the project build one catalog with exact name lookup. The catalog assigns
   each entry its source and rejects malformed declarations and duplicate names.
   The catalog checks each parsed `agentType` against the selected facade's
   `AGENTS` registry for a single executor addressable by type. Startup reports
   catalog failures with the other topology errors before mounting DB and RT.
2. **Tools.** The Site mount adds four [service declarations](#operation-declaration)
   to the catalog. The [tool projection](#tool-catalog) lists them alongside
   the visible frequent project operations.
3. **Target.** The [call form](#tool-message-forms) reads the external tool name
   and keeps its argument object. On a direct call the name identifies the
   operation. A runner such as `run_read` names its target in `arguments.operation`.
   The runner's declaration supplies its level. Target admission uses the
   original `arguments.params` object, or an empty object when omitted.
   A call can name its target without a preceding [search](#tool-catalog).
4. **Caller.** The public Site entry always establishes a guest. In both
   exchanges the router recognizes a freshly minted test cookie in its
   parked analytics description. The agent receives a null session token
   and no cookie header. Each request gives the same guest refusal and a
   single fact with a null user ID, whether the cookie is sent or omitted.
   A PHP fixture can call the common HTTP handler with a server-established
   person and the same request bytes.
   [Cookie check](../../../framework/tests/Unit/Socket/SiteMcpHttpEntryTest.php#L220),
   [PHP fixture](../../../framework/tests/Fixtures/Mcp/SiteMcpHttpFixtureAgent.php)
5. **Visibility.** Both [catalog results](#tool-catalog) use the
   [operations visible now](#admission) at the caller's address and apply the
   public Site guest rule.
6. **Admission.** A direct call and a run of a target each have a
   [checked entry](#admission). Whatever a list showed before, the entry checks the
   operation at the caller's address, current access, level and arguments, and
   only then builds an admitted call. The verdict does not travel with the call: the
   executor's worker [admits it again](../../../framework/backend/Mcp/McpOperationDelivery.php#L138)
   with the caller's rights of that moment, right before the operation, and the
   executor receives [nothing but an admitted call](../../../framework/tests/Unit/Mcp/McpOperationWorkerTest.php#L325).

The MCP tools specification distinguishes JSON-RPC protocol errors from
execution errors in a tool result (`isError`). Site makes that distinction at
the lookup of the external tool and at [admission](#admission). The cases below
name the shop's two reads, `shop_open_product` and `shop_check_availability`,
and their one argument, `url`.

### Operation Declaration

The project facade declares its own entries in `protected const array MCP_OPERATIONS`,
which defaults to an empty list. The [framework factory](../../../framework/backend/Hilos.php)
supplies four permanent declarations when the selected facade registers
`HilosAgentType::HILOS_SITE_MCP` in `AGENTS`. Otherwise the default framework list
is empty. Keep project declarations in `MCP_OPERATIONS` and leave framework names
to Hilos.

`Hilos::mcpOperations()` reads the active facade selected by `Hilos::appClass()`.
`Hilos::mcpOperationsOf($hilosClass)` reads both declaration lists and `AGENTS`
from the named facade, even if a different project is active. Each call builds
a fresh catalog from those declarations. [Hilos facade](../../../framework/backend/Hilos.php)

`McpOperationCatalog::fromDeclarations($framework, $project, $agents)` takes two
PHP lists with consecutive keys starting at zero and the project's `AGENTS`
registry. Either list may be empty.
The catalog is readonly. Iteration yields definitions in Hilos-then-project
order and preserves declaration order within each source. `find($name)`
looks up the exact, case-sensitive name and returns the definition or `null`.
Numeric strings retain their spelling, so `0` and `00` identify different
operations. [Catalog](../../../framework/backend/Mcp/McpOperationCatalog.php)

The catalog passes each entry and its typed `McpSource` (`hilos` or `project`)
to `McpOperationDefinition::fromDeclaration()`. The entry supplies `name`, `title`,
`description`, `address`, `access`, `level`, `parameters`, `direct` and
`agentType`. Only `widgets` is optional and defaults to an empty list.
The parser returns a readonly definition with typed fields and rejects unknown
keys, including `source`.
[Definition](../../../framework/backend/Mcp/McpOperationDefinition.php)

`name` preserves case and accepts 1–128 characters from `[A-Za-z0-9_.-]`.
`title` is the human label and `description` is text for the AI. Both must
be valid UTF-8 and non-empty after `trim()`, and the definition preserves
their original text. `direct` is a boolean, `agentType` is a non-empty
string, and `level` is `read`, `change` or `delete`.

A `site` operation declares `guest` or `user` access. An `admin` operation
declares `admin` access. The [service declarations](../../../framework/backend/Mcp/McpServiceOperations.php)
reserve these names and levels in catalog order. Each declares `both`,
`guest` and `direct: true` and names `hilos_site_mcp` as its agent type.
All other names use `site` or `admin`.

| Name | Level | Required parameter | Optional parameter |
|---|---|---|---|
| `find_operation` | `read` | `query: string` | |
| `run_read` | `read` | `operation: string` | `params: object` |
| `run_change` | `change` | `operation: string` | `params: object` |
| `run_delete` | `delete` | `operation: string` | `params: object` |

The runner descriptions tell the caller to use the exact operation name from
the search and explain that admission also checks access to the target.

`parameters` is an ordered list of entries with exactly `name`, `type`
and boolean `required`. A name must be non-empty UTF-8 with no surrounding
whitespace or exact duplicate in the list. The types are `string`, `integer`,
`number`, `boolean` and `object`. An empty list declares zero arguments.
`widgets` is an ordered list of distinct values from `confirm`, `status`,
`cards` and `table`. A `read` operation cannot declare `confirm`.

Both sources use the same supplied registry. The entry for `agentType`
must name both a worker class and a daemon class and describe a non-indexed
cluster agent with `LEADER` or `POLICY` placement. An indexed agent requires an
instance index and a node replica requires a node. The
[registry reader](../../../framework/backend/Core/Agent/AgentRegistry.php)
provides the cluster and leader defaults. The
[topology validator](../../../framework/backend/Core/Topology/TopologyValidator.php)
checks the registered classes and raw registry configuration.

For a project with an existing non-indexed cluster agent registered as
`inventory`, declare the operation on the project facade.

```php
protected const array MCP_OPERATIONS = [[
    'name' => 'inventory.find',
    'title' => 'Find inventory',
    'description' => 'Find an inventory item by its code.',
    'address' => 'site',
    'access' => 'user',
    'level' => 'read',
    'parameters' => [
        ['name' => 'code', 'type' => 'string', 'required' => true],
    ],
    'direct' => false,
    'agentType' => 'inventory',
    'widgets' => ['cards'],
]];
```

Read the operation through the active facade.

```php
use Hilos\Hilos;

$definition = Hilos::mcpOperations()->find('inventory.find');
```

The entry parser supplies the first structural diagnostic. The catalog
checks both sources and raises one `McpDeclarationException` containing the
collected errors. A malformed list names its source. An entry error gives its
source, zero-based position, name when readable as a string, and the field
and reason, such as
`project[0] ("inventory.find"): agentType "inventory" is not registered in AGENTS.`
The catalog tracks names with valid syntax even when an entry fails another
field check. A duplicate diagnostic gives the name and the positions of the
first and repeated declarations, including their sources, alongside the
field or executor errors. The factory returns a catalog only when the checks pass.

During `Hilos::validateTopology()`, the topology validator calls the same
catalog reader for the selected facade. It combines the reasons from
`McpDeclarationException` with independent topology errors in one
`InvalidTopologyException` before the facade mounts its database and runtime contexts.

The unit tests cover order and exact lookup, malformed lists, duplicates
within and across sources even when either entry has a field error, executor
registration for both sources, and declaration rules for fields, placement,
parameters and widgets.
[McpOperationCatalogTest](../../../framework/tests/Unit/Mcp/McpOperationCatalogTest.php)

The facade tests cover an empty catalog, selection of active and named
facades, and startup diagnostics for invalid executors and declarations.
[McpOperationTopologyTest](../../../framework/tests/Unit/Mcp/McpOperationTopologyTest.php)

[McpToolCatalogTest](../../../framework/tests/Unit/Mcp/McpToolCatalogTest.php)
switches the active facade in both directions and checks that the named
facade supplies its own service declarations. The
[write fixture declaration test](../../../framework/tests/Unit/Mcp/McpWriteFixtureDeclarationTest.php)
checks the four service entries followed by five project entries and their
parameter order. The isolated fixture includes `fixture_record_count`,
a direct guest read on `site` with a required string `label`. It counts the
matches in the same [record agent](../../../framework/tests/Fixtures/Mcp/McpWriteFixtureAgent.php)
that lists them for `fixture_record_find`, which is available through a runner.

### Tool Catalog

[`McpToolCatalog::listTools()`](../../../framework/backend/Mcp/Site/McpToolCatalog.php)
builds the PHP result for `tools/list`. It returns `{"tools":[...]}` with the
currently visible `direct: true` entries in declaration order. Each entry
contains `name`, `title`, `description` and `inputSchema`.

[`McpToolDescription::describe()`](../../../framework/backend/Mcp/Protocol/McpToolDescription.php)
projects those fields from the definition. Its input schema describes an
object with one `properties` entry per declared parameter using the declared
type. The schema encodes `properties` as a JSON object, including an empty
map and a map with a numeric property name. It encodes `required` as a list
of names in parameter order, including an empty list, and sets
`additionalProperties` to `false`.

`McpToolCatalog::findOperations()` builds the PHP result for `find_operation`.
It searches the visible subject operations, including frequent ones, and
excludes services according to `isService()`. Unicode whitespace splits the
query into words. Each word must occur as a case-insensitive UTF-8 substring
of `name`, `title` or `description`. Each field can match a different word.
Matching entries appear once in declaration order, with the same description
and schema plus `level` and `direct`. An empty or whitespace-only query, or a
query with no matches, gives `{"operations":[]}`.

For example, searching for `остаток` with a deferred guest read declared as
`inventory.stock` returns the following when it is the only match.

```json
{
  "operations": [
    {
      "name": "inventory.stock",
      "title": "Остаток товара",
      "description": "Считает доступные единицы товара по коду.",
      "level": "read",
      "direct": false,
      "inputSchema": {
        "type": "object",
        "properties": {"code": {"type": "string"}},
        "required": ["code"],
        "additionalProperties": false
      }
    }
  ]
}
```

Both builders use the caller's current [catalog visibility](#admission).
[`passesGuestRestriction()`](../../../framework/backend/Mcp/Site/McpToolCatalog.php)
also limits a public Site guest to services and subject operations declared
with `access: guest` and `level: read`. It checks the supplied operation
definition. Internal catalog visibility and other addresses keep their own
access rules. The
[`McpToolCatalogTest`](../../../framework/tests/Unit/Mcp/McpToolCatalogTest.php)
checks both JSON shapes, word matching, declaration order, a change in the
caller's rights and the exclusion of a guest change from both results.

### Tool Message Forms

The PHP entries below accept the parameters and revision already checked by
[`McpRpcRequest`](../../../framework/backend/Mcp/Protocol/McpRpcRequest.php).
They build one JSON-RPC reply with `Content-Type: application/json` and
`Cache-Control: no-store`. The ID retains its integer or string type, including
`0` and `"0"`. The registered POST uses these forms for both revisions.

- [`McpToolList`](../../../framework/backend/Mcp/Protocol/McpToolList.php) checks
  for the presence of `cursor` before listing. A supplied cursor gives HTTP 400
  and `-32602`. The reply carries the whole catalog projection in `result.tools`
  with no `nextCursor`. In 2026-07-28 it adds `resultType: "complete"`,
  `ttlMs: 0` and `cacheScope: "private"`. In 2025-11-25 the result has just
  `tools`, and the request may omit `params`. An internal list failure gives
  HTTP 500 and `-32603` without `error.data`.
  [Caching](https://modelcontextprotocol.io/specification/2026-07-28/server/utilities/caching),
  [pagination](https://modelcontextprotocol.io/specification/2026-07-28/server/utilities/pagination)
- [`McpToolCall`](../../../framework/backend/Mcp/Protocol/McpToolCall.php)
  reads a string `name` and an optional object `arguments`. Omission gives an
  empty object. Explicit `null` or a list in `arguments` gives HTTP 400 and
  `-32602`. Argument values retain their JSON types for [admission](#admission).
  The service declaration checks `query` for `find_operation`, and
  `operation` and optional object `params` for a runner. Site admits and runs
  search locally. The runner checks that a supplied `params` is a JSON object.
  The original object goes to target admission, where the named map is
  checked at the arguments step after the target name, access and level.
  The [runner test](../../../framework/tests/Unit/Mcp/SiteMcpToolsHttpTest.php#L156)
  checks this order with a parameter named `0` in both revisions.
  Site answers an unknown or off-address external tool name with
  HTTP 400 and `-32602`. A missing target inside a known runner or a missing
  object at the executor gives `not_found` in a tool result with HTTP 200.
- [`McpToolReply`](../../../framework/backend/Mcp/Protocol/McpToolReply.php)
  uses the revision of the call. Success wraps the operation's JSON value in an
  object such as `{"value":2.0}`. A search result is already an object such as
  `{"operations":[]}`. HTTP 200 carries that object in `structuredContent`
  and its JSON text in `content[0].text` with `type: "text"` and
  `isError: false` on the result. A subject refusal uses the same form with
  `isError: true` and the object `{"outcome":…,"errors":[…]}`. The formatter
  keeps the names and error order from a local check of the declared parameters.
  For refusals carried by executor replies it builds a safe explanation from
  the outcome. Both successes and subject refusals in 2026-07-28 add
  `resultType: "complete"`. Call results carry no cache hints.
  [2026-07-28 tools](https://modelcontextprotocol.io/specification/2026-07-28/server/tools),
  [2025-11-25 tools](https://modelcontextprotocol.io/specification/2025-11-25/server/tools)
- A technical call failure gives HTTP 500 and `-32603`. In `error.data.status`,
  `not_delivered` says the operation did not start and `unknown` says its
  outcome is uncertain. The latter warns that repeating the call may repeat
  its effects. If packing the reply after an action fails, Site sends the
  `unknown` form with the original ID, correlation ID and origin node.

[`SiteMcpToolsTest`](../../../framework/tests/Unit/Mcp/SiteMcpToolsTest.php)
checks the forms directly. The [public call tests](../../../framework/tests/Unit/Mcp/SiteMcpToolsHttpTest.php)
check local refusals, reversed replies and the technical responses through the
production entry.

### Admission

`McpCaller` says who calls and through which address. `McpCaller::guest($address)`
builds a caller without an account. `McpCaller::person($address, $userId)` builds
one that acts as that durable user. The address is `site` or `admin`. With `both`
either constructor throws a `LogicException`. Build the caller in the code that
established who calls, never from a request body or tool arguments.
[Caller](../../../framework/backend/Mcp/McpCaller.php)

`access()` answers the access the caller has now and keeps nothing between
questions. A guest has `guest`, without a read. For a person it asks
[`BrowserContext::isAdmin()`](../../../framework/backend/Core/Browser/Context/BrowserContext.php#L8900),
the [seam of the page access level](page-access-control.md#who-the-subscriber-is--the-identity-hook).
A yes gives `admin`, a no gives `user`. In a process without a browser context
every person has `user`. A failed read of the rights is neither a refusal nor an
admission. Its exception passes through and has no outcome.

`McpOperationCatalog::visibleTo($caller)` lists the operations open to the caller
now, in declaration order. It takes those declared for the caller's address or
for `both` whose `access` the caller's own covers. `admin` covers `user`, and both
cover `guest`. One list asks for the access at most once, and only when an
operation at that address requires more than `guest`.

Site applies the [catalog's guest restriction](#tool-catalog) to the resolved
subject operation at the access step, on direct calls and through runners.
A guest gets `sign_in_required` for a known Site mutation even when its
declaration says `guest`. This check precedes the target's level and arguments.
[Public admission tests](../../../framework/tests/Unit/Mcp/SiteMcpToolsHttpTest.php)

Two entries admit a call. `McpAdmittedCall::direct($catalog, $caller, $name, $arguments)`
takes a call that names the operation itself.
`McpAdmittedCall::run($catalog, $caller, $level, $target, $arguments)` takes a call
that names its target through a runner of the given level. The example admits
a run of `inventory.find` as declared above, with `direct: false`.

```php
$call = McpAdmittedCall::run(
    Hilos::mcpOperations(),
    McpCaller::person(McpAddress::SITE, $userId),
    McpLevel::READ,
    'inventory.find',
    ['code' => 'A-17'],
);
```

Both entries check in the order of this table. The first refusal is final and
throws `McpCallRefusedException` with the `outcome` and the list of `errors`.
[Entries](../../../framework/backend/Mcp/McpAdmittedCall.php),
[outcomes](../../../framework/backend/Mcp/McpOutcome.php),
[exception](../../../framework/backend/Mcp/Exception/McpCallRefusedException.php)

| Check | Case | Outcome |
|---|---|---|
| 1. Operation | No operation has that exact name, or its address is neither the caller's nor `both` | `not_found` |
| 2. Access | The caller is a guest and the declaration requires a person, or a public Site guest asks for a subject mutation | `sign_in_required` |
| 2. Access | The operation requires more than the caller has now, and the caller is a person | `forbidden` |
| 3. Level | A direct call names an operation with `direct: false` | `wrong_level` |
| 3. Level | A run names a service operation, or a target whose level is not the runner's | `wrong_level` |
| 4. Arguments | The arguments do not match the declared parameters | `invalid_parameters` |

An operation of the other address gets the same answer as a missing one.

For an internal call, pass the arguments as a PHP map in the representation
returned by `json_decode()` with `associative: true`. For a tool call, pass the
`stdClass` from the [call form](#tool-message-forms) or the runner's original
`params` object. Both go through the same declared-parameter checks.

| Declared type | Accepted value |
|---|---|
| `string` | A string |
| `integer` | An integer, not `2.0` and not `"2"` |
| `number` | An integer or a fraction |
| `boolean` | `true` or `false` |
| `object` | In a PHP map, an array other than a non-empty list. In a JSON object, a `stdClass` whose keys still form a map when cast to an array |

`null` fits no type, so leave an optional parameter out instead. A missing
required parameter and a name outside the declaration are refused too. The refusal
lists every mismatch at once, in declaration order of the parameters, followed by
the undeclared names.

A non-empty PHP list in place of the map is refused with that one error. An
object whose names run in order from `0` becomes a list when converted to a PHP
array and is refused. At a declared JSON `object` parameter, `{}` passes and
`[]` fails. Empty arrays in the internal PHP representation count as maps
without values.

An `McpAdmittedCall` carries the operation, which for a run is the target, the
PHP argument map and the caller. JSON objects, including nested ones, become
PHP maps after the argument checks. Scalars retain their types.
Its constructor is private, so holding one
proves that the call passed the checks. It stands for one call. The next call is
checked again, so a right withdrawn in between refuses the very next call that
needs it.

An executor reports a missing object with the same exception and `not_found`.
An empty selection is an ordinary successful reply. The
[fixture executor](../../../framework/tests/Fixtures/Mcp/McpWriteFixtureAgent.php#L74)
answers both ways.

The unit tests cover [the caller](../../../framework/tests/Unit/Mcp/McpCallerTest.php) and its access,
[the visible operations](../../../framework/tests/Unit/Mcp/McpOperationVisibilityTest.php),
[both entries](../../../framework/tests/Unit/Mcp/McpAdmittedCallTest.php) with each outcome, the
order of the checks and a failed read, and [the arguments](../../../framework/tests/Unit/Mcp/McpArgumentsTest.php).

The integration tests read the rights from stored people and hand each admitted
call to the fixture executor. After every refusal they [compare the stored
record](../../../framework/tests/Integration/McpAdmissionIntegrationTest.php#L260).
[McpAdmissionIntegrationTest](../../../framework/tests/Integration/McpAdmissionIntegrationTest.php)

## The Change Receipt

The [feed filter](../../../framework/backend/Database/ChangeLog/Section/ChangeLogFeedFilter.php#L13)
recognizes `mcp`. The executor's worker
[opens one such receipt](../../../framework/backend/Mcp/McpOperationDelivery.php#L162) around the
agent's `executeMcp()`. It does so after the call is admitted there, and only for an
operation whose level is `change` or `delete`.
[`JournalReceiptData::mcp()`](../../../framework/backend/Database/ChangeLog/JournalReceiptData.php#L75)
fills it, and the [unit tests](../../../framework/tests/Unit/Mcp/McpJournalReceiptTest.php)
compare every field.

| Field | Value |
|---|---|
| Person | The person the call acts for, or empty for a guest |
| On whose behalf, session | Empty |
| Action | The name of the operation that is performed, for a run the target |
| Agent | The executor. The [change log](change-log.md#the-receipt) replaces it with the agent that wrote when the write was handed on |
| Source | `tool` and the operation's name for a direct call, `tool run_change` or `tool run_delete` for a run at that level |

The receipt holds no arguments, no result and no request identifiers. The
[isolated HTTP check](#5-who-changed-and-then-deleted-the-test-row) compares
the receipt and the stored row with the reply sent by the registered POST in
both revisions.

- **One operation, one receipt.** A change and the deletion after it have
  [two receipts](../../../framework/tests/Integration/McpOperationDeliveryIntegrationTest.php#L84), and every journal
  row of an operation carries the number of its own.
- **Nothing to journal.** A [read](../../../framework/tests/Integration/McpOperationDeliveryIntegrationTest.php#L114) opens no
  receipt, and a [refused call](../../../framework/tests/Integration/McpOperationDeliveryIntegrationTest.php#L167) never
  reaches one. When the executor [finds no such record](../../../framework/tests/Integration/McpOperationDeliveryIntegrationTest.php#L208)
  or changes nothing and hands nothing on, the empty receipt is removed as the call ends.
- **A receipt already there.** A call that carries a receipt number is performed
  [under that receipt](../../../framework/tests/Integration/McpOperationDeliveryIntegrationTest.php#L263), and no second
  one is opened. Site opens none when it sends a call. What the executor hands on to
  another agent carries the number as [any handover does](change-log.md#the-receipt).
  The reply carries none.
- **No journal.** Without a configured journal the operation runs with no receipt. When the
  journal is configured and the receipt cannot be opened, the operation
  [does not run](../../../framework/tests/Unit/Mcp/McpOperationWorkerTest.php#L367) and the call ends as
  `not_delivered`.
- **A failure after the write.** The journal row [stays with its
  receipt](../../../framework/tests/Integration/McpOperationDeliveryIntegrationTest.php#L241), and the call ends as
  `unknown`. A receipt is not a transaction and undoes nothing.

## What Analytics Counts

The [router](../../../framework/backend/API/Router/HttpRouter.php#L235) starts
ordinary HTTP accounting. The [collector](../../../framework/backend/Core/Analytics/AnalyticsCollector.php#L675)
ignores request parameters and [finishes](../../../framework/backend/Core/Analytics/AnalyticsCollector.php#L698)
an [`api_request`](analytics.md#the-records) with status and duration. For a
parked request this happens on [reply](../../../framework/backend/Socket/Client/HttpClient.php#L471)
or on [departure with a null status](../../../framework/backend/Socket/Client/HttpClient.php#L658).
For an early HTTP refusal before any tool call is recognized, trace only the
HTTP accounting reached. A parser refusal can precede the router altogether.

[Apart from that accounting](../../../framework/tests/Unit/Mcp/McpPeerDeliveryTest.php#L269), Site hands
analytics one fact for each `tools/call` that passes the outer request checks.
Site takes the start time at HTTP entry. The
[observation](../../../framework/backend/Mcp/Site/McpCallObservation.php) ends once
when the answer is ready to send or when the server stops.
The [HTTP integration test](../../../framework/tests/Integration/SiteMcpToolsIntegrationTest.php#L404)
checks the same collector before returning the executor's reply to Site and
after each scenario.

- **What counts.** A search is a call, and so is a [refusal](../../../framework/tests/Unit/Mcp/SiteMcpAnalyticsTest.php#L260).
  A run is one call of its target. Only Site reports, so neither the runner nor the
  [handover to the executor](../../../framework/tests/Integration/McpOperationDeliveryIntegrationTest.php#L84)
  adds a fact, on [another node](../../../framework/tests/Unit/Mcp/McpPeerDeliveryTest.php#L185) either. A [search and the run of what it found](../../../framework/tests/Unit/Mcp/SiteMcpAnalyticsTest.php#L102)
  are two.
- **One end, one fact.** A call handed to an executor is reported when it ends: with the
  executor's reply, a failed [send](../../../framework/tests/Unit/Mcp/SiteMcpDeliveryTest.php#L533) or
  [delivery](../../../framework/tests/Unit/Mcp/SiteMcpDeliveryTest.php#L394), the
  [time limit](../../../framework/tests/Unit/Mcp/SiteMcpDeliveryTest.php#L446) or the
  [server's stop](../../../framework/tests/Unit/Mcp/SiteMcpDeliveryTest.php#L491). A
  [foreign](../../../framework/tests/Unit/Mcp/SiteMcpDeliveryTest.php#L310) or a
  [late](../../../framework/tests/Unit/Mcp/SiteMcpDeliveryTest.php#L331) reply adds nothing. A
  [cut between the nodes](../../../framework/tests/Unit/Mcp/McpPeerDeliveryTest.php#L227) gives one `error`, and a
  [client that left](../../../framework/tests/Unit/Mcp/McpPeerDeliveryTest.php#L269) does not change the outcome of its
  call. Calls that wait together
  [keep their own client, person and duration](../../../framework/tests/Unit/Mcp/SiteMcpDeliveryTest.php#L260).
- **What does not.** Discovery, negotiation, notifications, tool listing and
  a request refused for its RPC form give
  [no fact](../../../framework/tests/Unit/Mcp/SiteMcpAnalyticsTest.php#L277). Neither does a request
  [dropped](../../../framework/tests/Unit/Mcp/SiteMcpDeliveryTest.php#L282) because a call already waits under
  its correlation ID.
- **When analytics fails.** The operation and the
  [answer](../../../framework/tests/Unit/Mcp/SiteMcpDeliveryTest.php#L566) do not depend on it. Site does not
  send the fact again and [journals the class of the failure alone](../../../framework/tests/Unit/Mcp/McpCallObservationTest.php#L179).

The fact is an [`AnalyticsMcpCall`](../../../framework/backend/Core/Analytics/AnalyticsMcpCall.php)
of eight fields. It holds no arguments, product URL, answer, changes, secrets or ID of the
request, and each unknown detail is `null` on its own.

| Field | Value |
|---|---|
| `operation`, `level` | From the [declaration](#operation-declaration) of the operation, or of the target of a run, if the site offers it. A search has its own name and level `read`. A known Site target keeps its name and declared level even when the runner's arguments fail their schema. Both fields are `null` when the external tool or target is unknown or off-address, the runner has no usable target, the target is a service, or the catalog fails. [Attribution tests](../../../framework/tests/Unit/Mcp/SiteMcpToolsHttpTest.php) |
| `outcome` | `ok`, one of the five [admission outcomes](#admission), or `error`. Everything technical is [one `error`](../../../framework/tests/Unit/Mcp/McpCallObservationTest.php#L172): `not_delivered`, `unknown`, an [answer that could not be written](../../../framework/tests/Unit/Mcp/SiteMcpDeliveryTest.php#L520) and a stop of the server |
| `durationMs` | From the receipt at Site until the answer is ready, both by Site's own monotonic clock. It includes the admission, the trip to the executor and its work |
| `clientName` | `name` of `clientInfo` in `params._meta` of [the same request](../../../framework/backend/Mcp/Site/McpCallContext.php#L36), as sent. `null` if it is absent, not a text, blank, longer than 255 characters, a URL or has [control characters](../../../framework/tests/Unit/Mcp/McpCallObservationTest.php#L115). A name told in `initialize` alone is not remembered |
| `address` | `site`, the address the call was made at |
| `visitId` | Set by the server and [never read from the request](../../../framework/tests/Unit/Mcp/McpCallObservationTest.php#L124). Give calls their visits (not in the code yet — HIL-2683) |
| `userId` | The person the server established, `null` for a guest |

The [collector](../../../framework/backend/Core/Analytics/AnalyticsCollector.php#L235) gives the fact
to the receiver passed to its constructor. The base facade creates its default
collector without a receiver. On an allowed shop cluster stand, the [shop facade](../../../demo/ecommerce-shop/backend/Hilos.php#L961)
supplies a local receiver when no collector was passed. It writes [fixed markers](../../../demo/ecommerce-shop/backend/ShopFront/ShopMcpClusterObservation.php#L22)
for the stock scenario to the Site agent log.
Collect, store and report the facts (not in the code yet — HIL-2346).

The [analytics journal accounts for losses](analytics.md#the-ceiling-and-the-account-of-losses)
and [has no record for this fact](../../../framework/tests/Unit/Analytics/AnalyticsMcpCallTest.php#L99).

## Five Checks From Question To Evidence

Use the storefront as the reference for product answers. Its tests exercise
the shop, independently of MCP. For the public cases start with an admitted
address and either [POST exchange](#two-post-exchanges). The last case has
its own test identity.

The [fixture HTTP exchange](../../../framework/tests/Integration/SiteMcpToolsIntegrationTest.php#L305)
runs discovery and self-contained requests with the 2026 headers, and runs
`initialize` and `notifications/initialized` before tools in the 2025
revision. It checks the numeric `0` and string `"0"` IDs, respectively, and
the status and body of each response on the parked connection. The [tool reply
checks](../../../framework/tests/Integration/SiteMcpToolsIntegrationTest.php#L372)
compare both JSON representations and the revision-specific fields.

### 1. What Is At This Product Link?

The [seeded clay pot](../../../demo/ecommerce-shop/backend/Database/Migration/Seed/001_hilos_flowers.sql#L185)
costs 9500 kopecks, or 95 ₴ ([100 kopecks per hryvnia](../../../demo/ecommerce-shop/frontend/src/money/money.ts#L20),
[displayed as ₴95](../../../demo/ecommerce-shop/frontend/src/money/money.ts#L47)).
[`ProductReading::atAddress()`](../../../demo/ecommerce-shop/backend/ShopFront/ProductReading.php#L53)
looks up the exact current slug before consulting history. See the [page's
move and card test](../../../demo/ecommerce-shop/tests/Integration/ProductPageTest.php#L1588)
and the [old link after a rename](../../../demo/ecommerce-shop/tests/e2e/tests/shop-front-live.spec.ts#L395).

1. Check that the shop connects `POST /mcp` and offers the guest a frequent
   operation to open `/product/clay-pot-12-cm` directly by URL at each
   entry point. The [Vite proxy](../../../demo/ecommerce-shop/frontend/vite.config.ts#L84)
   matches only `/mcp` with an optional query and uses the same HTTP daemon
   target as `/_hilos/data-export`. The [ordinary nginx location](../../../demo/ecommerce-shop/docker/nginx.conf.template#L139)
   sends the exact path to the configured daemon; the [cluster nginx location](../../../demo/ecommerce-shop/docker/nginx.cluster.conf.template#L171)
   sends it to the selected HTTP node and returns 421 when no node is selected.
   [`ShopMcpProxyTest`](../../../demo/ecommerce-shop/tests/Unit/ShopMcpProxyTest.php)
   checks these three routes.
2. The shop [declares](../../../demo/ecommerce-shop/backend/Hilos.php#L324)
   `shop_open_product` as a direct Site guest read with one required string, `url`.
   The [catalog test](../../../demo/ecommerce-shop/tests/Unit/EcommerceShopTopologyRegistryTest.php#L828)
   finds it after the four services in `tools/list` and by title in `find_operation`.
   Both [call forms](#tool-message-forms) accept the same link. For example, the
   `tools/call` parameters for the clay pot are
   `{"name":"shop_open_product","arguments":{"url":"/product/clay-pot-12-cm"}}`
   or `{"name":"run_read","arguments":{"operation":"shop_open_product","params":{"url":"/product/clay-pot-12-cm"}}}`.
   [Invalid links and argument maps](../../../demo/ecommerce-shop/tests/Integration/ShopOpenProductTest.php#L115)
   give `invalid_parameters`.
3. The [products library](../../../demo/ecommerce-shop/backend/Agents/ProductsLibraryAgent.php#L132)
   runs [`ShopOpenProduct`](../../../demo/ecommerce-shop/backend/ShopFront/ShopOpenProduct.php#L30).
   [`ShopProductUrl`](../../../demo/ecommerce-shop/backend/ShopFront/ShopProductUrl.php)
   accepts a shop URL or a root-relative product path. Each call reads a fresh
   storefront snapshot. The [rename test](../../../demo/ecommerce-shop/tests/Integration/ShopOpenProductTest.php#L53)
   checks the new price and current absolute URL at both addresses, including
   after a rename back. The operation reads the card without entering the
   [page subscription that counts viewers](../../../demo/ecommerce-shop/backend/Pages/ProductPage.php#L211).
4. A read [opens no change receipt](#the-change-receipt). The [shop integration
   test](../../../demo/ecommerce-shop/tests/Integration/ShopOpenProductTest.php#L27)
   checks the entire value for “Clay pot 12 cm” on both paths — `name`, `kind`
   (`stock`), `price` (9500 kopecks), `description` and `url` on the primary
   origin — and compares the stored product row before and after the calls.
   The [guest e2e](../../../demo/ecommerce-shop/tests/e2e/tests/shop-front.spec.ts#L184)
   sends the open page's URL to `POST /mcp` through the shop's nginx in a
   separate HTTP context. It checks all five fields against the storefront
   in both `structuredContent.value` and the JSON text of the 2026-07-28
   reply. The page shows no other viewer before or after the call.
5. For each successful `shop_open_product` call, Site hands analytics
   [one fact](#what-analytics-counts) with level `read` and outcome `ok`.
   [`McpCallObservation::finish()`](../../../framework/backend/Mcp/Site/McpCallObservation.php#L89)
   reports the target [once](../../../framework/tests/Unit/Mcp/McpCallObservationTest.php#L63),
   without the URL, arguments or reply. The
   [guest HTTP test](../../../framework/tests/Integration/SiteMcpToolsIntegrationTest.php#L108)
   checks this for a fixture read called directly and through `run_read`.
   The [analytics test](../../../framework/tests/Unit/Mcp/SiteMcpAnalyticsTest.php#L102)
   counts a preceding search separately.

### 2. How Many Are Left?

The [fixture HTTP read](../../../framework/tests/Integration/SiteMcpToolsIntegrationTest.php#L76)
finds the list and count operations by words from their descriptions. For the
same labels, the list through `run_read` has one record or is empty, and the
count gives 1 or 0 both directly and through `run_read`. In each revision the
test compares structured content and its text representation with a freshly
minted test cookie and without one. Each search and read produces one fact at
the collector, and the journal rows and receipts stay at their initial counts.

[`storedUnitsOfProducts()`](../../../demo/ecommerce-shop/backend/Database/Object/Collection/ProductWarehouseStocks.php#L53)
starts each sum at zero. The [warehouse rows](../../../demo/ecommerce-shop/backend/Database/Migration/Seed/001_hilos_flowers.sql#L310)
give the clay pot 3 units and the [sand ceramic pot](../../../demo/ecommerce-shop/backend/Database/Migration/Seed/001_hilos_flowers.sql#L181)
30 + 12 = 42. The [next reading](../../../demo/ecommerce-shop/tests/Integration/ProductAgentReadingTest.php#L166)
picks up edits. On its [own product](../../../demo/ecommerce-shop/tests/e2e/tests/shop-front-live.spec.ts#L70),
the browser test [sets three units](../../../demo/ecommerce-shop/tests/e2e/tests/shop-front-live.spec.ts#L343)
and [checks the return to zero without reloading](../../../demo/ecommerce-shop/tests/e2e/tests/shop-front-live.spec.ts#L361).

1. As a guest, search with `find_operation` for `остаток` (“stock”) and
   expect a description of the stock operation, absent from the frequent
   set. The [catalog example](#tool-catalog) shows this shape with an example
   declaration. The shop [declares](../../../demo/ecommerce-shop/backend/Hilos.php#L343)
   `shop_check_availability` as a Site guest read with `direct: false` and one
   required string, `url`. The [catalog test](../../../demo/ecommerce-shop/tests/Unit/EcommerceShopTopologyRegistryTest.php#L828)
   gets it as the only match for this word and does not see it in `tools/list`.
2. An empty query gives a successful `{"operations":[]}` through both HTTP
   exchanges. The catalog also returns that object when no operation matches.
   [HTTP](../../../framework/tests/Unit/Socket/SiteMcpHttpEntryTest.php#L198),
   [catalog](../../../framework/tests/Unit/Mcp/McpToolCatalogTest.php)
3. [Admission](#admission) checks current access, level and arguments on every
   run of a target. For the stock operation the [shop
   test](../../../demo/ecommerce-shop/tests/Integration/ShopCheckAvailabilityTest.php#L100)
   gets `wrong_level` by its own name, through `run_change` and through
   `run_delete`, and `invalid_parameters` for a missing or mistyped `url` and
   for an undeclared name. An empty link or a category path passes admission,
   and the executor refuses it as `invalid_parameters`.
4. The [stock test](../../../demo/ecommerce-shop/tests/Integration/ShopCheckAvailabilityTest.php#L52)
   gives 42 for 30 + 12 units in two warehouses and 0 on the next call once
   their rows are gone, at the former and the current address of its own product.
   The browser test [finds the operation](../../../demo/ecommerce-shop/tests/e2e/tests/shop-front-live.spec.ts#L285)
   by `остаток` and takes its name from the answer. After the administrator
   [sets three units](../../../demo/ecommerce-shop/tests/e2e/tests/shop-front-live.spec.ts#L343)
   of the temporary product and [returns them to zero](../../../demo/ecommerce-shop/tests/e2e/tests/shop-front-live.spec.ts#L361),
   one fresh `run_read` each time gives 3 and then 0 for the same URL,
   without a new search or reconnecting. The shared clay pot is only read: the
   [guest e2e](../../../demo/ecommerce-shop/tests/e2e/tests/shop-front.spec.ts#L219)
   gets 3 for the link of its open page and
   [42 units across two warehouses](../../../demo/ecommerce-shop/tests/e2e/tests/shop-front.spec.ts#L228)
   for `/product/ceramic-pot-18-cm-sand`.
5. A read [opens no change receipt](#the-change-receipt). The [Site server
   test](../../../demo/ecommerce-shop/tests/Integration/ShopCheckAvailabilityTest.php#L134)
   finds the products, their stock, the whole journal and its receipts
   unchanged after the search and four calls of the stock operation.
6. A search followed by one read gives
   [two facts](../../../framework/tests/Unit/Mcp/SiteMcpAnalyticsTest.php#L102), one for the search
   and one for the target, and each further call gives one more. The [Site server
   test](../../../demo/ecommerce-shop/tests/Integration/ShopCheckAvailabilityTest.php#L134)
   takes one fact for the search and one for each call of
   `shop_check_availability`, all at level `read`.

### 3. Is The Product Missing Or Out Of Stock?

[`ProductAvailability::of()`](../../../demo/ecommerce-shop/backend/Constants/ProductAvailability.php#L41)
distinguishes stock at zero from a unique piece without a warehouse.
[`ProductPage::requireReading()`](../../../demo/ecommerce-shop/backend/Pages/ProductPage.php#L325)
rejects a missing or unplaced product before considering a move. Compare
the [same page refusal](../../../demo/ecommerce-shop/tests/Integration/ProductPageTest.php#L1616)
with [first placement](../../../demo/ecommerce-shop/tests/Integration/ProductAgentReadingTest.php#L248).
The page subscription's 404 defines no MCP error code.

1. [Admission](#admission) does not look for the object. A call for a missing one
   is admitted, and the fixture executor [answers `not_found`](../../../framework/tests/Integration/McpAdmissionIntegrationTest.php#L144).
   The [shop test](../../../demo/ecommerce-shop/tests/Integration/ShopOpenProductTest.php#L80)
   admits a guest with an unknown link and with both links of an unplaced
   unique piece, directly and through `run_read`.
2. The executor checks the [storefront visibility rule](../../../demo/ecommerce-shop/backend/ShopFront/ProductReading.php#L97)
   before building the current URL. Each missing case gives the same
   `not_found` with “Product not found.” at the executor. The
   [HTTP formatter](../../../framework/backend/Mcp/Protocol/McpToolReply.php#L140)
   supplies the public message for that outcome. Both links return the card
   after placement. The [stock item at zero](../../../demo/ecommerce-shop/tests/Integration/ShopOpenProductTest.php#L27)
   stays visible.
3. The stock operation [looks the product up the same
   way](../../../demo/ecommerce-shop/backend/ShopFront/ShopVisibleProduct.php#L28).
   Its [test](../../../demo/ecommerce-shop/tests/Integration/ShopCheckAvailabilityTest.php#L75)
   gets the same `not_found` for an unknown link and for both links of an
   unplaced piece, and `{"kind":"unique","availability":"free"}` at those two
   links after placement. A [visible stock item with no warehouse
   rows](../../../demo/ecommerce-shop/tests/Integration/ShopCheckAvailabilityTest.php#L52)
   gives a successful 0. Through `POST /mcp` the [admin
   e2e](../../../demo/ecommerce-shop/tests/e2e/tests/admin-products.spec.ts#L223)
   takes the address of an unplaced piece from the administrator's page and gets
   the answer an unknown product gets. The [guest
   e2e](../../../demo/ecommerce-shop/tests/e2e/tests/shop-front.spec.ts#L228)
   gets `free` for the seeded
   [unique orchid](../../../demo/ecommerce-shop/backend/Database/Migration/Seed/001_hilos_flowers.sql#L165)
   [placed in a warehouse](../../../demo/ecommerce-shop/backend/Database/Migration/Seed/001_hilos_flowers.sql#L305).
4. A read [opens no change receipt](#the-change-receipt), whatever it finds. The [Site
   server test](../../../demo/ecommerce-shop/tests/Integration/ShopCheckAvailabilityTest.php#L134)
   finds no write and no receipt after all four cases: a stock item at zero, a
   free piece, an unplaced piece and an unknown link.
5. For a missing product, Site reports [one fact](#what-analytics-counts)
   for `shop_open_product` at level `read` with outcome `not_found`.
   [`McpCallObservation::outcomeOf()`](../../../framework/backend/Mcp/Site/McpCallObservation.php#L74)
   [preserves the executor's refusal](../../../framework/tests/Unit/Mcp/McpCallObservationTest.php#L172).
   The [missing record test](../../../framework/tests/Integration/SiteMcpToolsIntegrationTest.php#L223)
   checks one `not_found` per call under the fixture operation's name and
   level (`change`), directly and through `run_change`. Each call of the stock
   operation gives [one read fact](../../../demo/ecommerce-shop/tests/Integration/ShopCheckAvailabilityTest.php#L134)
   with the actual outcome: `ok` for 0 and for a free piece, `not_found` for an
   unplaced piece and for an unknown link.

### 4. Can A Caller Still Write After Finding A Tool?

1. The [HTTP refusal test](../../../framework/tests/Integration/SiteMcpToolsIntegrationTest.php#L166)
   first finds a change as the trusted test person. A guest gets
   `sign_in_required` through the direct tool and the runner, with and without
   a browser cookie. The test checks that early refusals send nothing to the
   owner and compares the stored record and the whole journal. An unknown
   external tool gives RPC `-32602`. A known tool called for an absent record
   reaches the owner and returns a tool result with `not_found`, leaving no
   new journal entry or stored receipt.
2. When the target requires more than the caller has, [admission](#admission)
   refuses a guest with [`sign_in_required`](../../../framework/tests/Integration/McpAdmissionIntegrationTest.php#L36)
   and a person with [`forbidden`](../../../framework/tests/Integration/McpAdmissionIntegrationTest.php#L105).
   A test user whose right was withdrawn after the list of open operations was
   shown receives [`forbidden` on the next call](../../../framework/tests/Integration/McpAdmissionIntegrationTest.php#L129).
   With access granted, a delete called by its own name and a change run at the
   read level receive `wrong_level`
   ([delete](../../../framework/tests/Integration/McpAdmissionIntegrationTest.php#L57),
   [change](../../../framework/tests/Integration/McpAdmissionIntegrationTest.php#L70)).
   A mistyped name and a value of another type receive `invalid_parameters`
   ([name](../../../framework/tests/Integration/McpAdmissionIntegrationTest.php#L81),
   [value](../../../framework/tests/Integration/McpAdmissionIntegrationTest.php#L93)).
   A refusal builds no admitted call, so the fixture executor does not run and the
   [record stays as it was](../../../framework/tests/Integration/McpAdmissionIntegrationTest.php#L260).
   On the delivery path Site sends nothing for a refused call. Handed to the executor
   past that check, the same call is refused there too, with
   [no operation performed and the same row](../../../framework/tests/Integration/McpOperationDeliveryIntegrationTest.php#L164).
3. The delivery test compares the row and [the whole journal](../../../framework/tests/Integration/McpOperationDeliveryIntegrationTest.php#L164)
   before and after each of its refusals. A refusal adds neither a row nor a
   [change receipt](#the-change-receipt), not even an empty one.
4. Each refused call is [one fact](../../../framework/tests/Unit/Mcp/SiteMcpAnalyticsTest.php#L262)
   with the outcome of the refusal. It names an operation only when the site offers it, and
   no person for a guest. The same call handed to the executor past Site
   [adds none](../../../framework/tests/Integration/McpOperationDeliveryIntegrationTest.php#L164).

### 5. Who Changed And Then Deleted The Test Row?

1. Outside the public shop, configure the journal and prepare one isolated
   journaled test record. Record its identifier and supply a trusted test
   person and role independently of tool arguments. The
   [write fixture](../../../framework/tests/Fixtures/Mcp/McpWriteFixtureEnvironment.php#L39)
   prepares all of this for each case. Its tests read back
   [the record](../../../framework/tests/Integration/McpWriteFixtureIntegrationTest.php#L20) and
   [the two people with their roles](../../../framework/tests/Integration/McpWriteFixtureIntegrationTest.php#L40).
2. [Admission](#admission) checks permission, level and parameters for each call,
   so the change and the delete are checked separately. The test person changes the
   record by a [direct call](../../../framework/tests/Integration/McpAdmissionIntegrationTest.php#L44) and deletes it with a
   [run at the delete level](../../../framework/tests/Integration/McpAdmissionIntegrationTest.php#L57).
3. The [HTTP mutation test](../../../framework/tests/Integration/SiteMcpToolsIntegrationTest.php#L127)
   supplies the trusted person from PHP and uses the common HTTP handler. It
   calls the change directly, calls it again through `run_change` with a
   different label, then calls `run_delete`. Each reply carries `{"value":null}`.
   It reads the row after both updates and verifies its absence after deletion.
4. Each mutation adds one journal entry and one new `mcp` receipt, linked by
   receipt ID. The [journal assertions](../../../framework/tests/Fixtures/Mcp/McpWriteFixtureEnvironment.php#L179)
   check the target operation, the executor, the trusted person and the source.
   Each mutation also gives one `ok` fact attributed to its target with its
   declared level and the same person.
5. The [post-write failure test](../../../framework/tests/Integration/SiteMcpToolsIntegrationTest.php#L237)
   reads the changed row and its single new journal entry and receipt. The
   answer is HTTP 500 with RPC `-32603` and `data.status: "unknown"`. Site
   gives the collector one `error` fact and the operation runs once.

The [fixture cleanup](../../../framework/tests/Fixtures/Mcp/McpWriteFixtureEnvironment.php#L298)
reads the database after rollback, before dropping its tables, and requires
the record and its journal data to be gone. The
[lifecycle test](../../../framework/tests/Integration/McpWriteFixtureLifecycleIntegrationTest.php#L28)
also checks cleanup across three successive fixture runs, including a failed run.

## Scope And Verification

This chapter covers HIL-2681 requirements 1–8, 15 and 16. The HTTP fixture
covers the registered route, operation delivery and the reply in one PHP
process, with database effects observed inside the
[rollback scope](../testing/integration-tests.md#what-the-test-proves) and
facts observed at the collector's receiver. Official client compatibility is
checked in the [live shop e2e scenario](../../../demo/ecommerce-shop/tests/e2e/tests/shop-front-live.spec.ts#L254)
using `@modelcontextprotocol/client` `2.6.0` pinned to revision `2026-07-28`
through `server/discover` against `POST /mcp` (for that client and revision
only).

In-place updates of an existing shop installation without resetting data —
covering ordinary nginx, the local Vite dev proxy, and the shop cluster,
preserving former product links, published files, and existing data exports
while serving guest reads on `POST /mcp` — have been verified; see
[Upgrading to guest Site MCP](../../../demo/ecommerce-shop/README.md#upgrading-to-guest-site-mcp)
for the operator runbook and verification boundaries.

Personal keys (HIL-2682), visits, subscriptions and `wait_for_change`
(HIL-2683), product search (HIL-246) and general roles (HIL-306) are outside
this phase. So are administration, browser sign-in, widget presentation, the cart,
Tasks, CLI, sampling and product Skills.

### Shop Cluster Stock Check

The [live stock test](../../../demo/ecommerce-shop/tests/e2e/cluster/live/stock-failover.spec.ts#L108)
was run in a focused shop cluster selection. Both nginx master routes reach
the same Site agent on the leader, with the Products and Stock libraries on
different workers. The guest MCP reads follow the open storefront through
`32 → 33 → 32` as stock is edited and restored. While the fresh reply with
`33` is held, Site accepts an independent read that returns `3`. Both replies
carry their own JSON-RPC ids, one a string and one a number. The follower's
HTTP log shows the client leaving before its late reply arrives under the
same server correlation id. Site hands off one call fact for each of the five
marked reads, including the disconnected call.

The live test requests the stop of the slave holding Stock. In the same
selection, the [after-loss test](../../../demo/ecommerce-shop/tests/e2e/cluster/after-loss/catalog-admin.spec.ts#L109)
finds Stock on the surviving slave and verifies a second stock edit across
the two masters. The [coverage map](#coverage-map) links both phases and the
separate official-client exchange. The saved-installation check is recorded
in the [upgrade runbook](../../../demo/ecommerce-shop/README.md#upgrading-to-guest-site-mcp).

### Coverage Map

The five checks above walk each question end to end; this table maps each
covered case to the suite that owns it and the regression it catches.

| Case | File and test | What it catches |
|---|---|---|
| HTTP entry, `Host` 421 / `Origin` 403 check, 2026/2025 framing, GET 405, cookie isolation | [`SiteMcpHttpEntryTest`](../../../framework/tests/Unit/Socket/SiteMcpHttpEntryTest.php#L113) (`testDiscoveryIsAnsweredOverTheConnectionItCameIn`, `testTheLegacyExchangeRunsOverOneConnection`, `testTheToolListAndEmptySearchTravelOverHttp`, `testBrowserCookiesDoNotSignInAnMcpCaller`, `testAClientStillSetUpForTheFormerDomainIsRefusedAndTheAgentIsNotAsked`, `testAGetForAnEventStreamIsRefusedAndTheAgentIsNotAsked`), [`HttpRouterMcpAddressTest`](../../../framework/tests/Unit/HttpRouterMcpAddressTest.php#L105) (`testARequestToAHostOutsideTheListIsMisdirected`, `testAPageOnADomainOutsideTheListIsForbidden`) | Broken `server/discover` or 2025 handshake, wrong `Host` allowed past 421, foreign `Origin` allowed past 403, GET SSE accepted, or a browser cookie signing in an MCP caller |
| Service operations, schemas, access filtering and Unicode search | [`McpToolCatalogTest`](../../../framework/tests/Unit/Mcp/McpToolCatalogTest.php#L23) (`testTheServiceOperationsFollowTheActiveOrNamedFacade`, `testBothResultsUseTheSameInputSchemaInDeclarationOrder`, `testBothResultsFollowTheAddressAndCurrentRights`, `testSearchMatchesEveryUnicodeWordAcrossThePublicTextFields`) | Drift between `tools/list` and `find_operation`, schema order or rights leak, or broken non-ASCII search (such as `остаток`) |
| Outer RPC validation, runner refusal order, revision correlation and technical errors | [`SiteMcpToolsHttpTest`](../../../framework/tests/Unit/Mcp/SiteMcpToolsHttpTest.php#L91) (`testTheCursorAndOuterCallShapeAreCheckedBeforeObservation`, `testTheExternalNameAndRunnerTargetHaveDifferentRefusals`, `testPrematureRunnerRefusalsAreAttributedOnlyToKnownSiteTargets`, `testRunnerChecksTargetLevelBeforeItsNumberedParameterName`, `testGuestAccessIsCheckedOnTheTargetBeforeItsLevelAndParameters`, `testReversedRepliesKeepBothRevisionsAndEndOnce`, `testDeliveryAndPackingFailuresAnswerOnceWithTheirTechnicalStatus`) | Wrong refusal order on runners, misattributed unknown targets, mixed-up out-of-order replies across revisions, or double responses on delivery/packing failure |
| Full HTTP read, write, refusal and post-write failure over both revisions | [`SiteMcpToolsIntegrationTest`](../../../framework/tests/Integration/SiteMcpToolsIntegrationTest.php#L76) (`testGuestListsSearchesAndReadsWithAndWithoutABrowserCookie`, `testTrustedPersonChangesDirectlyThenChangesAndDeletesThroughRunners`, `testHttpDistinguishesAdmissionRefusalsFromAMissingRecordAtTheOwner`, `testFailureAfterAWriteReturnsUnknownAndDoesNotRunAgain`) | Dual JSON/text mismatch, cookie changing guest access, write/delete not journaling under an `mcp` receipt, refusal touching storage, or retry after post-write `unknown` |
| Admission rules and executor `not_found` | [`McpAdmissionIntegrationTest`](../../../framework/tests/Integration/McpAdmissionIntegrationTest.php#L36) (`testAGuestSeesFindAndCountAndIsAskedToSignInToChange`, `testAPersonSeesTheSiteOperationsAndChangesTheRecordByADirectCall`, `testADeleteCalledByItsOwnNameIsAnsweredWrongLevelAndRunsAtTheDeleteLevel`, `testAChangeRunAtTheReadLevelIsAnsweredWrongLevel`, `testAMistypedParameterNameIsAnsweredInvalidParameters`, `testAnIdWrittenAsTextIsAnsweredInvalidParameters`, `testOnlyAnAdministratorInspectsTheRecordAndOnlyInTheAdmin`, `testARightWithdrawnAfterTheListWasShownRefusesTheNextCallOfTheSameCaller`, `testAnAdmittedCallForARecordThatIsNotThereIsAnsweredNotFoundByTheExecutor`) | Stale cached rights after revocation, wrong `sign_in_required` / `forbidden` / `wrong_level` / `invalid_parameters`, or executor failing to return `not_found` |
| Site-to-executor delivery, double-check at executor and change receipts | [`McpOperationDeliveryIntegrationTest`](../../../framework/tests/Integration/McpOperationDeliveryIntegrationTest.php#L81) (`testAPersonChangesTheRecordByADirectCallAndDeletesItThroughTheRunner`, `testAnotherPersonChangesTheRecordThroughTheRunnerAndTheReadsAroundItLeaveNoTrace`, `testARefusedCallIsNeverPerformedAndTheRecordStands`, `testAFailureAfterTheWriteIsAnsweredUnknownAndTheWriteIsNotRepeated`, `testACallThatCarriesItsReceiptIsPerformedUnderThatOne`) | Executor running a call bypassed past Site, reads opening journal receipts, or an existing receipt being replaced |
| Analytics call facts, attribution and failure isolation | [`SiteMcpAnalyticsTest`](../../../framework/tests/Unit/Mcp/SiteMcpAnalyticsTest.php#L102), [`McpCallObservationTest`](../../../framework/tests/Unit/Mcp/McpCallObservationTest.php#L63), [`SiteMcpDeliveryTest`](../../../framework/tests/Unit/Mcp/SiteMcpDeliveryTest.php#L566) (`testACallEndsOnceWithItsUsualAnswerWhenAnalyticsFails`) | Search merged with target call, non-call RPCs emitted, request arguments overriding `visitId`, wrong server-side `userId` attribution, refusal collapsed into `error`, or analytics failure breaking or duplicating the MCP reply |
| Isolated write-fixture journaling and rollback teardown | [`McpWriteFixtureIntegrationTest`](../../../framework/tests/Integration/McpWriteFixtureIntegrationTest.php#L20), [`McpWriteFixtureLifecycleIntegrationTest`](../../../framework/tests/Integration/McpWriteFixtureLifecycleIntegrationTest.php#L28) | Test fixture leaking rows, journal entries or receipts across consecutive or failing runs |
| Shop proxy routes and topology registration | [`ShopMcpProxyTest`](../../../demo/ecommerce-shop/tests/Unit/ShopMcpProxyTest.php#L14), [`EcommerceShopTopologyRegistryTest`](../../../demo/ecommerce-shop/tests/Unit/EcommerceShopTopologyRegistryTest.php#L828) (`testSiteMcpCatalogOffersTheProductReadsToGuests`, `testSiteMcpServerRoutes`) | Vite or ordinary/cluster nginx misrouting `/mcp`, wrong short list or hidden `shop_check_availability`, or broken Site agent route/header registration |
| Shop product card read, renames, unplaced visibility and invalid links | [`ShopOpenProductTest`](../../../demo/ecommerce-shop/tests/Integration/ShopOpenProductTest.php#L27) (`testDirectAndRunReadOpenTheSameZeroStockProductWithoutChangingIt`, `testBothAddressesReturnTheCurrentCardAfterEachRename`, `testAnUnplacedPieceLooksMissingUntilPlaced`, `testInvalidLinksAndArgumentsAreRefusedAsInvalidParameters`) | Zero-stock product hidden, former slug not returning current card/URL, unplaced piece leaked before placement, or bad URL accepted |
| Shop stock sum, zero vs unplaced vs free unique piece, no writes/receipts | [`ShopCheckAvailabilityTest`](../../../demo/ecommerce-shop/tests/Integration/ShopCheckAvailabilityTest.php#L52) (`testStockIsSummedOverWarehousesAndReadAfreshAtBothAddresses`, `testAnUnplacedPieceLooksMissingUntilPlaced`, `testMistakenCallsAreRefusedWithTheirOutcome`, `testAGuestFindsTheOperationAndReadsFourLinksThroughTheSiteServer`) | Wrong multi-warehouse sum, stale reading after edit, unplaced piece distinguished from unknown link, wrong-level call accepted, or read opening a journal receipt |
| Shop fixture delete accuracy and picture cleanup | [`AdminProductsPageTest`](../../../demo/ecommerce-shop/tests/Integration/AdminProductsPageTest.php#L492) (`testFixtureCleanupIsExactAndRepeatable`), [`ProductPictureFilesTest`](../../../demo/ecommerce-shop/tests/Integration/ProductPictureFilesTest.php#L283) (`testFixtureCleanupRemovesItsPictureAfterTheCommit`) | Fixture delete removing the wrong addresses, failing on repeat, or leaving an orphan published picture |
| Direct HTTP e2e storefront examples and hidden-piece refusal | [`shop-front.spec.ts`](../../../demo/ecommerce-shop/tests/e2e/tests/shop-front.spec.ts#L184) (`Site MCP opens a guest product link and tells how many are left without adding a viewer`), [`admin-products.spec.ts`](../../../demo/ecommerce-shop/tests/e2e/tests/admin-products.spec.ts#L223) via [`createShopMcpClient`](../../../demo/ecommerce-shop/tests/e2e/helpers/shopMcp.ts#L244) | Storefront card/MCP mismatch, MCP read incrementing live viewer count, wrong seeded sums (`3`, `42`, `0`, `free`), or unplaced piece answering differently from unknown link through nginx |
| [Shop cluster stock check](#shop-cluster-stock-check) | [`stock-failover.spec.ts`](../../../demo/ecommerce-shop/tests/e2e/cluster/live/stock-failover.spec.ts#L108) in `live`, [`catalog-admin.spec.ts`](../../../demo/ecommerce-shop/tests/e2e/cluster/after-loss/catalog-admin.spec.ts#L109) in `after-loss` | Stale reads, mixed RPC ids, a missing or duplicate call fact, mishandling a late HTTP reply, or a stock edit failing to reach the other master after Stock moves |
| Official SDK guest exchange, live `3 → 0` stock change and fixture teardown | [`shop-front-live.spec.ts`](../../../demo/ecommerce-shop/tests/e2e/tests/shop-front-live.spec.ts#L70) (`a guest sees live price, stock, and address changes on a product`), [`createLiveShopMcpClient`](../../../demo/ecommerce-shop/tests/e2e/helpers/shopMcp.ts#L340), [`standMcpFetch.mjs`](../../../framework/frontend/scripts/standMcpFetch.mjs#L58) | Official `@modelcontextprotocol/client` `2.6.0` failing `2026-07-28` `server/discover`, extra requests or `Authorization`/`Cookie` headers, stale stock on `3 → 0`, or fixture not deleted under the renamed name on success (teardown also closes the client and guest context and restores unfinished stock if a run fails) |

### Repeating The Official Client Exchange

Run the live storefront e2e spec from `demo/ecommerce-shop` against a clean
local test stand:

```sh
composer run test:e2e-full -- tests/shop-front-live.spec.ts
```

The first test in [`shop-front-live.spec.ts`](../../../demo/ecommerce-shop/tests/e2e/tests/shop-front-live.spec.ts#L70)
connects [`@modelcontextprotocol/client`](../../../demo/ecommerce-shop/tests/e2e/helpers/shopMcp.ts#L185)
`2.6.0` over `StreamableHTTPClientTransport` through
[`createStandMcpFetch`](../../../framework/frontend/scripts/standMcpFetch.mjs#L71)
to the stand's primary `POST /mcp` (no `Authorization` or `Cookie` header,
`maxRedirects: 0`, `maxRetries: 0`), pins revision `2026-07-28`, and runs six
HTTP 200 JSON-RPC exchanges (`resultType: "complete"` on the wire):
`server/discover` → `tools/list` → `shop_open_product` (checked against the
open storefront card and its absolute URL) → `find_operation({ query: "остаток" })`
(resolving `shop_check_availability`, absent from `tools/list`) → `run_read`
at `3` units → `run_read` at `0` units. Teardown closes the SDK client and
guest context, restores any unfinished stock write to `0`, and deletes the
fixture under both names (confirming `deleted: true` for the renamed name and
`deleted: false` for the original name once the rename step completes). This
check proves the guest path only for `@modelcontextprotocol/client` `2.6.0` on
revision `2026-07-28`; it does not certify other MCP clients or package
versions.

Before changing routes, signals, DTOs or persisted or runtime data shapes,
follow the [contract approval gate](../../../agents.md#contract-approval-gate-hard-stop).
In the commit that implements a marked behavior, [search all of `docs/` by
ticket key](../rule-authoring.md#a-rule-written-ahead-of-its-code), check
each claim against the implementation, link its tests, clear only the
fulfilled markers and assign each remainder to its implementing ticket.
