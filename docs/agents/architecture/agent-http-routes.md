# Agent HTTP Routes: An HTTP Address Answered By An Agent

Read this before adding an HTTP address whose answer needs the database, the
files, or anything else the master may not do — a download, a preview, a
redirect decided by a row — or when a request to such an address hangs or
answers 503. The machinery is `AbstractAgent::AGENT_HTTP_ROUTES`,
`HttpRouter::addAgentRoute()`, `HttpClient`/`HttpServer` parking, and the
`http_request` / `http_reply` signals (HIL-138). The first address built on it
is the files library's `GET /_hilos/file`
([files-registry.md](files-registry.md)).

## Why

The daemon's HTTP server lives in the master process. A handler registered in
`httpRoutes()` runs there, per request, and the master may read neither the
database nor the files
([../antipatterns/heavy-work-in-master.md](../antipatterns/heavy-work-in-master.md)).
An address that has to look up a row or a session is therefore answered by an
agent in its worker, the way a CLI command is
([command-server.md](command-server.md), "Flow" — this is the same mechanism
over HTTP).

## Declaring An Address

```php
public const array AGENT_HTTP_ROUTES = [
    HttpConstants::METHOD_GET => ['/_project/cover'],
    HttpConstants::METHOD_POST => [
        '/_project/catalog-import' => [HttpConstants::HEADER_CONTENT_TYPE, 'X-Import-Format'],
        '/_project/catalog-note' => [],
    ],
];
```

`GET` takes a list of exact paths. `POST` maps each exact path to its own
list of selected request header names. An empty list selects the body alone.
A route path starts with `/` and uses letters, digits, `-`, `.`, `_`, `~` and
`/`. The agent reads query parameters by name from the request DTO.

Use exact ASCII header names without wildcards. The list is checked
case-insensitively for duplicates and cannot select `Cookie` or
`Hilos-Session-Token`. Startup reports invalid declarations and conflicts
between agents as topology errors. Each method and path has one owner, so
`GET` and `POST` can share a path. `Hilos::getHttpAgentRoutes()` gives the
method-and-path map of owner types pinned by the topology snapshots.

`DaemonManager::boot()` mounts every declared address after `/status` and
before `httpRoutes()`, taking each POST header list from its registered
owner. Agent paths match literally, including dots. A project route
on the same method and path replaces the agent route and its header
selection. An unmatched method and path gets the ordinary 404, including
`HEAD` when the project has no handler for it. The router checks `Host` and
`Origin` first there too, so a request that does not name the installation gets
[421](../../new-project/installation-addresses.md#http-and-websocket-response-summary)
instead. The one exception is an unmatched `GET` or `DELETE` at the address of a
mounted Site MCP server: there a foreign `Origin` under a `Host` of the
installation gets 403 rather than 421, and once the address check passes, the
router answers 405 ([Site MCP](site-mcp.md#2025-11-25)).

## What The Request Carries

The HTTP reader waits for the full declared body before routing. A missing
`Content-Length` means an empty body. Invalid lengths get 400,
`Transfer-Encoding` gets 411, and bodies above 1 MiB get 413. The head
limits are 32 KiB total, 8 KiB per line and 100 field lines. Oversized heads
get 431 before the router is called.

Each `HttpRequestDTO` carries a correlation ID, method, path, query map,
session token and the node holding the connection. The node ID is null
outside a cluster. GET keeps the token from the header or cookie and has
empty body and header properties. See the [query-string rule](../antipatterns/secret-in-query.md)
for the token sources.

POST carries the original body bytes and the selected headers, with a null
session token. Header keys are lowercased. Missing fields are omitted and
empty values are retained. The HTTP parser trims the values and keeps the
last occurrence of a repeated field. IPC and peer JSON carry the body as a
base64 string and the headers as an object of base64 strings, including
`{}` for an empty selection. A numeric header name such as `0` remains
the same name on the wire. The DTO rejects missing or malformed POST fields
with fixed reasons.

## The Trip

1. `HttpRouter::route()` matches an agent's address and, instead of a response,
   returns a `ParkedHttpRequest` carrying the request DTO with a fresh
   correlation ID. Only a request that names the installation is parked. The
   router itself refuses a `Host` or `Origin` outside `HILOS_ORIGINS`, at an agent's
   address as at any other ([responses](../../new-project/installation-addresses.md#http-and-websocket-response-summary)).
2. `HttpClient` holds itself in its `HttpServer` under the correlation id,
   queues `http_request` (source DAEMON, name `"<METHOD> <path>"`) and parses no
   further request of that connection — a pipelined one waits in the buffer.
3. `SignalRouter` routes it to the declaring agent; placement moves it to the
   node the agent runs on. The worker writes `HTTP: took …` to the agent's
   journal and calls `onSignalHttpRequest()`.
4. The agent answers with `replyToHttpRequest()`: `HttpReplyDTO::response()` or
   `refusal($request, $status)` — a JSON `{"error": …}` with `no-store`. The body
   is binary and travels base64; the reader refuses one that is not.
5. `http_reply`, named by the correlation id, routes to the connection: here
   when the request came from this node, or over the origin node's session
   as `peer_http_reply`. During a link cut the session holds the reply until
   it resumes. The origin writes the reply if the connection is still parked. The master writes status, headers and body, adds
   `Connection` by the keep-alive rule, records the completed request in the
   analytics journal with the reply's status and time since parking, counts it on
   its registered route ([The HTTP Counters](daemon-section.md#the-http-counters)),
   and goes on parsing.

The addressed agent may carry the held request onward in one of its own
frames and answer when it returns. Whoever calls `replyToHttpRequest()` sends
the response; the original request still carries the correlation and origin
node. [Image variants](images.md) use this trip: the files library sends the
request to the renderer and receives it back with the temporary copy, then
stores and serves that copy without keeping a wait map of its own.

## When Nobody Answers

- **The master cannot hand it over** — no agent declares it, the agent is not
  placed, the peer send was refused, its start was refused, or its worker died
  before the start was reported. The master returns 503. A peer request can
  also wait in its original session across a cut. If that session ends before
  a writer takes the request, the master queues one 503 on `HTTP_REPLY` for
  the original correlation and origin node. After a writer handoff the
  delivery is uncertain and the caller keeps its ordinary timeout.
  When protected mode refuses to start the agent during a freeze, the HTTP
  request stays parked without a response at that gate. See the
  [master-worker channel](transport.md#the-master-worker-channel).
- **The handler threw** an `AgentException`. The worker answers 500. For POST
  the transport records the address, correlation ID and exception class, and
  masks PHP warnings inside `onSignalHttpRequest()` the same way; other
  exceptions in a POST handler reach the worker's failure path with that safe
  diagnostic. Work handed onward to `AGENT_SIGNAL`, `onTick()`,
  `onSentSignalFailed()` or another callback runs outside that POST guard and
  must mask its own scope when client values must stay out of logs
  ([exceptions.md](../code-style/exceptions.md#php-warnings-log-before-catch)).
- **The agent declared the address and never overrode the handler**: the
  default answers 500 and says so in the journal.
- **The browser left** while parked: the server drops the hold and tells the
  master through the command channel's `AbandonedCommandSink`, which drops a
  frame held for a starting agent. The request and its wait count on the route
  without an answer status. A reply that arrives later is a warning.

There is no server-side clock. An agent that neither answers nor throws — or
throws something other than an `AgentException`, or dies with its worker — is
caught by the client's own timeout — nginx's `proxy_read_timeout`, the
browser's — whose close is the event above.

## What Is Not Here

- Streaming, `Range`, and bodies larger than a frame should carry: the reply is
  one frame, through the master and in a cluster over the peer link (8 MiB write
  queue). A large file is nginx's to send — `X-Accel-Redirect` in the reply.
  The files library and the data export never send their own body to a browser on another node:
  without X-Accel such a request is a 500 whose line names the node and the env
  ([files-registry.md](files-registry.md), "Serving A File").
