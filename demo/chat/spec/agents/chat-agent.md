# ChatAgent

**Type:** `AgentType::CHAT` (`'chat'`) | **Worker:** Monopolistic

The central agent owns chat DB/RT state and handles chat-wide lifecycle signals.
`MainPage` validates and admits a message submission, then starts its moderation
through this agent. Uploads belong to the framework uploads agent.

## Responsibilities

- **Session handshake**: the framework sessions library validates the session and
  publishes the `hilos_session_state` agent signal. `ChatAgent::onSignalAgent()`
  hands the frame to the inherited
  `AbstractSessionConnectionsAgent::applySessionState()`. Before target
  installation, Chat captures affected checks and invalidates changing composers,
  removing their old publication permission. After installing targets, it releases
  upload holds and settles old moderation checks. `sessionVisitIsReady()` keeps a
  visit waiting while a mandatory composer-clear RT write remains owed. The shared
  owner writes connection identity and sends the browser `handshake_response`.
- **Message moderation**: opens the first shared check, applies fresh framework verdicts, and checks attached images one at a time under the first check's deadline.
- **Attachment publication**: receives the registry's `chat_attachments_published` answer, writes the approved event and binds its files. Binary WS frames go to the framework uploads agent.
- **Bot lifecycle**: handles generated bot messages and chat-visible bot events.
- **Truth source**: owns DB `ChatDbContext::events`, `eventMessages`, `eventAttachments`
  and `eventUserRegistrations`, and RT `ChatRtContext::connections`, `userStates`. It
  does not own `users`. The users library creates registration and rename-feed events;
  their later changes belong to `ChatAgent`, subject to the current terminal rights in
  the framework [Writer
  Map](../../../../docs/agents/architecture/account-operations.md#writer-map).
  ChatAgent reads `userRenames` to find linked users during history cleanup; each journal's
  personal owner unlinks its own rows on request before the events are deleted.
- **Erasure participant**: deletes the person's messages across every room, attachment
  links, registration details and feed events in one transaction of its own with its result.
  `ChatAgent::eraseAccountPart()` runs in the live erasure through the
  `chat_account_operation_step` ask/answer entry (HIL-1952).
  It uses saved event ids and the personal journal owner's confirmed unlink; other
  people's mentions keep their existing `SET NULL` fate, and attachment files follow
  the existing post-commit path. After erasure starts, ChatAgent refuses a message
  after an approved verdict before handing attachments to the registry, and
  again when the registry replies before writing; the connected tab sees the
  unavailable state. ChatAgent is the sole message writer and runs each handler
  to completion; the holder's post-commit sign-out frame cannot close this door.
  The live erasure switch (HIL-1952) retired the session holder's project seam and its
  borrowed erasure rights; HIL-1999 retired its borrowed merge message-update right.
  The framework [erasure canon](../../../../docs/agents/architecture/account-operations.md#erasure)
  owns the protocol and its participant boundary.

- **Merge participant**: transfers the loser's message authorship across every room
  in one transaction with its result. Other message and attachment fates remain
  unchanged; it writes no rename journal. The directory's `chat` singleton
  implements both project owner interfaces. Its prepared `mergeAccountPart()`
  runs in `AccountMergeProjectStep` and records exactly `{"rows":{"messages":<n>}}`.
  The existing `chat_account_operation_step` ask/answer entry selects merge or
  erasure by the assignment operation's durable kind. The live merge coordinator
  sends this assignment route from HIL-1999. The late-publication guard already rejects
  a committed merged author through the existing draft/unavailable outcome,
  without publishing as the survivor: it uses fresh `isMergedInDatabase()` at
  both write doors, including null-survivor tombstones, before sign-out or
  DB_SYNC. Preparing alone leaves sending open; erasure's `startedOf()` guard
  stays, and unbound registry files follow `removeUnlinkedPublicationFiles()`.
  HIL-1999 connected the live merge path and removed the holder's borrowed
  `Update` on `eventMessages`; ChatAgent owns the author transfer and its result.
  The framework
  [merge canon](../../../../docs/agents/architecture/account-operations.md#merge)
  owns the protocol and its participant boundary.

## Key Signal Handlers

| Signal | Handler |
|---|---|
| `WS_CLOSE` | `onSignalConnectionClose()` - unregister connection (its uploads are the uploads agent's to remove) |
| `PAGE_SUBSCRIBE(main)` | `MainPage::onSubscribe()` - send initial state |
| `WS_ACTION(message)` | `MainPage::onAction()` - text and/or complete uploads named by client id |
| `AGENT_SIGNAL(hilos_session_state)` | `onSignalAgent()` -> inherited `AbstractSessionConnectionsAgent::applySessionState()` |
| `HILOS_MODERATION_VERDICT` | `onSignalAgent()` -> apply the current shared check and continue or finish the composer |
| `AGENT_SIGNAL(chat_attachments_published)` | `onSignalAgent()` -> write the approved message with its files |
| `AGENT_SIGNAL(bot_message)` | Publish generated bot message |
| `DB_SYNC_*` | `onSignalDbSync*()` - keep local cache in sync |

The shared owner waits for applicable group confirmations before releasing frame
effects. It sends a rotation ticket to the initiating connection, queues the page
reassessment, then relays any action reply to that same connection. At most eight
addressed action replies can be pending for one tab. When the frame would add a
ninth, the owner refuses that reply and still applies the accepted identity and
rotation ticket. An exact repeat of a pending ticket alone leaves the latest
projection in place. The worker checks the confirmed visit again when sending
the ticket and action reply over IPC.

## Rate Limiting

Outbound submissions: 10 seconds per user.
Tracked in `ChatRtContext::userStates.lastOutboundSubmittedAt` through `UserStatesActions`.
The limit applies to text-only, attachment-only, and mixed messages.

## File Upload

Uploads, unfinished and complete, are rows of the framework uploads agent (`Hilos::$rt->hilosUploads`); the chat declares the one target `chat_attachment` and keeps no upload state of its own.
See `data-flow/file-upload-flow.md`.

## Moderation State

The six outbound composer fields on `Connection` are the browser-facing draft
and status. The immutable attempt and its deadline live in the shared
`hilosModerationChecks` RT collection; the framework `ModerationAgent` reads
that row and returns the common verdict. Chat does not keep a second queue or
hold the message composer in the session subsystem.

## Cron

- `cleanup_history` (every 30 minutes): ChatAgent asks each person whose
  journal row still links an event to unlink. After all answers confirm, it
  collects attachment file ids, deletes all events, adds the `chat_cleared`
  event and hands the ids to `Hilos::$files->remove()` — the files library
  removes the rows and their bytes at once. Inserting `chat_cleared` fires
  `chat_bot_message_count_reset`, which resets every bot's nonzero
  `message_count` to zero. With no linked users, cleanup happens in the same
  tick. A refusal or missing answer leaves the history for the next cron.
