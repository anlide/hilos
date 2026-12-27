# WebSocket Handshake Flow

How a new connection goes from TCP connect to receiving initial chat data.

## Step by step

```
Browser                   WS Server (master)         SessionsLibrary (worker)        ChatAgent (worker)
  │                               │                            │                               │
  ├── TCP connect ───────────────▶│                            │                               │
  ├── HTTP Upgrade request ──────▶│                            │                               │
  │                               ├── mint acceptKey and queue internal handshake             │
  │◀─ HTTP 101 ───────────────────┤                            │                               │
  │◀─ {type:"handshake"} ──────────┤                            │                               │
  │                               ├── dispatch handshake ────▶│                               │
  │                               │                            │ validate session;              │
  │                               │                            ├── hilos_session_state ───────▶│
  │                               │                            │            applySessionState() │
  │◀─ {type:"handshake_response"} ────────────────────────────────────────────────────────────┤
  │                               │                            │                               │
  ├── page_subscribe("main") ────▶│                            │                               │
  │                               ├── `PAGE_SUBSCRIBE` ───────────────────────────────────────▶│
  │                               │                            │          build initial snapshot
  │◀─ {type:"page_response", page:"main", payload:{tables:{mainEvents,...}}} ───────────────────┤
```

## acceptKey

The master mints a random `acceptKey` on HTTP Upgrade. The key stays stable for
the lifetime of the connection and identifies its RT row and addressed signals.
`Sec-WebSocket-Accept` is part of the HTTP 101 response.

## Token validation

On the ordinary upgrade path, the master queues the internal WebSocket
`handshake` for SessionsLibrary before buffering the HTTP 101 response and the
framework welcome (`type: "handshake"`). SessionsLibrary validates the session
and publishes `hilos_session_state`. Chat applies that frame through the shared
connection owner, which sends the browser `handshake_response`.

## Re-handshake after reconnect

The SDK opens a new WebSocket on reconnect. After the new `handshake_response`,
it sends `page_subscribe` for the current page. The master assigns the new socket
its own `acceptKey` and the connection owner cleans up the old row on close.

## Page route params

The `params` field on a PAGE_SUBSCRIBE envelope is still transported as
`Record<string, string>`. The page signal router wraps it into
`Hilos\Core\Page\PageRouteParams` before calling `onSubscribe()`. Pages read
the map through typed accessors (`requirePositiveInt()`, `requireString()`,
`requireEnum()`, …). A missing or malformed route param becomes a structured
HTTP 400 subscription error (`missing_page_route_param` or
`invalid_page_route_param`) — the connection stays open, only the subscribe
attempt fails.
