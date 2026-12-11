// The framework Hilos log-viewer admin headless: the catalog of readable sources,
// the address that names one file, the reading of its lines, and the entry
// view-model the per-framework HilosLogsViewPage view renders from. It is
// framework-agnostic (imports no UI framework) and reads only @hilos/core
// primitives, so the Vue/React/Angular viewer views stay thin
// (multiframework-core.md).
//
// Two things travel to this screen and they travel apart. The catalog — which
// nodes, batches and streams exist — is the page's own signal, sent on subscribe
// and again whenever it changes. The lines are the `logs_read_lines` action,
// asked for only once a file is fully named. One frame carrying both would make
// every page of lines re-deliver the catalog.
//
// The owner filters lines and cuts their timestamp and level prefixes. This
// module lays those fields out in columns and groups an entry with its
// continuation lines, so a twenty-frame stack stays behind one marker.
//
// Following the live tail is here too, and there is no Refresh button on
// purpose: freshness arrives as a push, not as a re-request. Scrolling up
// releases the STICKINESS and not the follow — the tail keeps running, what
// arrives while the reader is above piles up in a buffer beside the feed, and
// the return control says how much of it is waiting. The rejected alternative
// (the follow switching itself off, which is what the mockup drew) loses
// whatever grew while the reader was away, silently and without a size, and
// this subsystem loses nothing silently anywhere else.
//
// So the feed is a list of ITEMS and not of lines: a rotation, a jump, a
// server-side stop and a buffer overflow are notes standing at their own place
// in the sequence, and the grouping into entries runs over that list and breaks
// on a note. A line arriving after a rotation does not belong to the error
// above it.

import {
  LOG_VIEWER_CATALOG_SIGNAL,
  LOG_LINES_APPENDED_SIGNAL,
  logViewerLineSchema,
  logsLinesAppendedSchema,
  type HilosLogViewerCatalog,
  type HilosLogViewerNode,
  type HilosLogViewerStream,
} from '../../protocol/logsSignals.js'
import { z } from 'zod'
import {
  type ActionLifecycle,
  ActionError,
} from '../../connection/actionLifecycle.js'
import { type HilosConnection } from '../../connection/HilosConnection.js'
import { formatBytes } from '../../format/bytes.js'
import { formatMoment } from '../../format/moment.js'
import { hilosReaderDisplay } from '../../format/readerDisplay.js'
import { resolveHilosPath } from '../../routing/hilosAdmin.js'
import { HilosPages } from '../../routing/hilosPages.js'
import { type PageRouteMatch } from '../../routing/PageRouter.js'
import { isHiddenValue, type Hideable } from '../../state/hiddenValue.js'
import {
  computedSignal,
  createSignal,
  subscribeSignal,
  type ReadonlySignal,
  type Unsubscribe,
} from '../../state/signal.js'
import { hilosToasts } from '../../state/toasts.js'

export {
  LOG_VIEWER_CATALOG_SIGNAL,
  LOG_LINES_APPENDED_SIGNAL,
  type HilosLogViewerCatalog,
  type HilosLogViewerNode,
  type HilosLogViewerStream,
  LOGS_VIEWER_SIGNAL_SCHEMAS,
} from '../../protocol/logsSignals.js'

/** The action one page of lines is asked for by (PHP `LOGS_READ_LINES`). */
export const LOGS_READ_LINES_ACTION = 'logs_read_lines'

/**
 * The action the live tail is begun by (PHP `LOGS_FOLLOW_START`).
 *
 * Its reply is the first page, which is why no read is sent before it: a read
 * followed by a start would cost a round trip and still leave a gap between the
 * page it answered and the moment the owner began watching.
 */
export const LOGS_FOLLOW_START_ACTION = 'logs_follow_start'

/** The action the live tail is ended by (PHP `LOGS_FOLLOW_STOP`). */
export const LOGS_FOLLOW_STOP_ACTION = 'logs_follow_stop'

/** Source value: the live journal, the file still being written to. */
export const LOG_SOURCE_LIVE = 'live'

/** Source value: a file inside one archived batch (PHP `LogsReadLinesActionDTO::SOURCE_BATCH`). */
const LOG_SOURCE_BATCH = 'batch'

/**
 * Legacy address segment for the node of a standalone installation.
 * New addresses use the effective node id; this token remains for old bookmarks.
 */
export const LOG_NODE_SELF_SEGMENT = '-'

/** Route param naming the node, matching the `{nodeId?}` slot of the viewer route. */
const LOG_VIEWER_NODE_PARAM = 'nodeId'

/** Route param naming the source, matching the `{source?}` slot of the viewer route. */
const LOG_VIEWER_SOURCE_PARAM = 'source'

/** Route param naming the stream, matching the `{stream?}` slot of the viewer route. */
const LOG_VIEWER_STREAM_PARAM = 'stream'

/** Route param naming the moment of the entry the viewer is opened on, unix milliseconds. */
const LOG_VIEWER_ANCHOR_PARAM = 'anchor'

/**
 * How near the bottom the reader counts as being AT it, in pixels.
 *
 * Not zero: a pane rounded to fractional pixels never reports an exact bottom,
 * and a tail that unsticks itself on a rounding error would be unusable.
 */
const LOG_VIEWER_TAIL_THRESHOLD_PX = 24

/** The largest count the badge on the way back to the tail writes in digits. */
const LOG_VIEWER_PENDING_SHOWN_MAX = 999

/**
 * The most lines the feed holds; the oldest are cut off the top past it.
 *
 * Ten pages of reading (PHP `LogStoreAgent::READ_PAGE_LINES` = 200) and ten
 * rounds of the tail (PHP `LogStoreAgent::FOLLOW_PUSH_MAX_LINES` = 200, once a
 * second), which is far more than a screen and is what stands in for the
 * virtualized list this pane deliberately does not have.
 */
const LOG_VIEWER_FEED_MAX_LINES = 2000

/** The most lines the buffer beside the feed holds while the reader is above it. */
const LOG_VIEWER_PENDING_MAX_LINES = 2000

/** One page of lines as the owner of the file answers a read — and a start — with. */
const logsReadLinesReplySchema = z.looseObject({
  readable: z.boolean(),
  lines: z.array(logViewerLineSchema),
  nextCursor: z.number().nullable(),
  hasMore: z.boolean(),
  // Absent from a reply to a read that named no anchor, null from an owner saying so.
  anchorFound: z.boolean().nullable().optional(),
  // Optional like anchorFound, though the owner sends both on every page: a reply
  // without them is a page with no cursor to continue, so a missing label can only
  // make Earlier refused out loud, never put another file's lines above the feed.
  fileId: z.string().nullable().optional(),
  rotated: z.boolean().optional(),
})

/** One line as it comes off the wire, before it is keyed and laid out. */
type LogViewerWireLine = z.infer<typeof logViewerLineSchema>

/** One follow frame, as it comes off the wire. */
type LogsLinesAppended = z.infer<typeof logsLinesAppendedSchema>

/** A log level the level picker offers, and the value it sends. */
export interface HilosLogLevelOption {
  /** The wire value sent as the level field (empty asks for every level). */
  readonly value: string
  /** The label shown in the level picker. */
  readonly label: string
}

/**
 * The choices the level picker offers, matching the backend `Logger::LEVEL_*`
 * values. The empty value is "any level" and clears the field.
 */
export const HILOS_LOG_LEVEL_OPTIONS: readonly HilosLogLevelOption[] = [
  { value: '', label: 'Any level' },
  { value: 'ERROR', label: 'ERROR' },
  { value: 'WARNING', label: 'WARNING' },
  { value: 'INFO', label: 'INFO' },
  { value: 'DEBUG', label: 'DEBUG' },
]

/**
 * The file being read: a node, a source, and a stream. Each is null until it is
 * chosen — entering from the menu chooses none of them, and a stream is never
 * guessed, because opening the wrong file looks exactly like an answer.
 *
 * A legacy dash address is resolved against the standalone catalog before reading.
 */
export interface HilosLogViewerSelection {
  /** Effective node id, legacy dash pending catalog resolution, or null when unchosen. */
  readonly nodeId: string | null
  /** {@link LOG_SOURCE_LIVE}, an archived batch in UTC epoch milliseconds, or null when unchosen. */
  readonly source: typeof LOG_SOURCE_LIVE | number | null
  /** The file name inside that source, or null when unchosen. */
  readonly stream: string | null
  /**
   * Unix milliseconds of the entry the viewer was opened on, or null.
   *
   * Only an address naming all three slots before it carries one: the slots are
   * positional, and an anchor behind an unchosen stream would name a place in a file
   * nobody chose. It belongs to that one line of that one file, so anything the
   * operator does next drops it.
   */
  readonly anchorAtMs: number | null
}

/** One line as the pane lays it out: the clock, level, and entry text or hidden mark. */
export interface HilosLogViewerLine {
  /** The `HH:MM:SS.mmm` the line began with, or empty when it began with no timestamp. */
  readonly time: string
  /** The level the reader recognized; a continuation inherits its entry's. */
  readonly level: string
  /** Entry text after its prefixes, or the hidden mark. */
  readonly text: Hideable<string>
}

/** A visible frame in the stack under an entry. */
export interface HilosLogViewerFrame {
  readonly time: string
  readonly level: string
  readonly text: string
}

/** One entry of the pane: a line that started it, and the frames that continue it. */
export interface HilosLogViewerEntry extends HilosLogViewerLine {
  /** Stable across a page of older lines arriving above, so an opened stack stays open. */
  readonly key: string
  /**
   * The stack of this entry, hidden behind the stack marker until it is opened:
   * the frames of the trace in its structured context, its continuation lines,
   * or the one followed by the other.
   */
  readonly frames: readonly HilosLogViewerFrame[]
  /**
   * Whether this is a continuation whose own start line was never read.
   *
   * Such a line is drawn on its own and dimmed rather than folded into the entry
   * above it: folding it would claim it belongs to an error it may have nothing
   * to do with.
   */
  readonly orphan: boolean
  /** Whether this is the entry the viewer was opened on, drawn highlighted. */
  readonly anchored: boolean
}

/** One line as it was read, with the identity its entry is keyed by. */
export interface HilosLogViewerReadLine {
  /** Stable for the life of the pane, so an opened stack survives a page above it. */
  readonly id: string
  /** Timestamp in the file, without brackets, or null for an unstamped line. */
  readonly time: string | null
  /** Entry text after its prefixes, or the hidden mark. */
  readonly text: Hideable<string>
  /** The level the reader recognized for it. */
  readonly level: string
  /** Whether the line continues the entry above it instead of starting one. */
  readonly isContinuation: boolean
}

/** What a note in the feed has to say, each of them a break in the reading. */
export type HilosLogViewerNotice =
  /** The file was carried off and reading restarted at the start of the new one. */
  | 'rotated'
  /** The owner jumped ahead over bytes it was too far behind to read. */
  | 'skipped'
  /** The buffer overflowed while the reader was above it. */
  | 'dropped'
  /** The follow ended on the server's side. */
  | 'stopped'
  /** The entry the address named is not in the file, and the pane shows its end instead. */
  | 'anchorMissing'

/**
 * One item of the feed: a line that was read, or a note about what happened
 * between the lines around it.
 *
 * The notes travel IN the sequence rather than beside it, because a rotation
 * that arrived while the reader was above must land back where it happened once
 * the buffer is poured in — not at the end of everything.
 */
export type HilosLogViewerFeedItem =
  | { readonly kind: 'line'; readonly line: HilosLogViewerReadLine }
  | {
      readonly kind: 'notice'
      readonly key: string
      readonly notice: Exclude<HilosLogViewerNotice, 'skipped'>
      readonly text: string
    }
  | {
      readonly kind: 'notice'
      readonly key: string
      readonly notice: 'skipped'
      /** The size jumped over, kept as a number and written with the rows. */
      readonly skippedBytes: number
    }

/** One row of the pane: an entry with its continuation frames, or a note. */
export type HilosLogViewerRow =
  | ({ readonly kind: 'entry' } & HilosLogViewerEntry)
  | {
      readonly kind: 'notice'
      readonly key: string
      readonly notice: HilosLogViewerNotice
      readonly text: string
    }

/**
 * The slice of the navigator the viewer drives: it reads the address it was
 * entered by, and rewrites it whenever another file is chosen.
 *
 * {@link HilosRouter} is a structural fit; a test passes a fake. Rewriting rather
 * than navigating is the whole point — another file is the same page, and a
 * navigation would re-subscribe it and drop the catalog it just delivered.
 */
export interface HilosLogViewerAddress {
  /** The matched route, whose params name the file when the address carries one. */
  readonly currentRoute: ReadonlySignal<PageRouteMatch>
  /**
   * Rewrite the current address without re-subscribing the page.
   *
   * @param pathname The address the current selection resolves to.
   */
  replacePath(pathname: string): void
}

/**
 * The project-supplied context the log viewer reads from: the connection the
 * catalog arrives on, and the action lifecycle the reads dispatch over.
 * Everything else — the view-model, the address format, the wording — is the
 * framework's.
 *
 * The navigator is not here on purpose: it belongs to the view layer, which
 * injects it, and passes it as the second argument of
 * {@link createHilosLogViewer}. A project supplies where its data lives, not how
 * its pages are routed.
 */
export interface HilosLogViewerContext {
  /** The connection the catalog arrives on. */
  readonly connection: HilosConnection
  /** The action lifecycle one page of lines is read over. */
  readonly actions: ActionLifecycle
}

/**
 * Reads the file an address names.
 *
 * A slot the address stopped short of stays null rather than becoming an empty
 * choice; a source segment that is all digits is an archived batch, and anything
 * else is the live journal, which is the only other thing that segment can be.
 *
 * @param params The route params of the viewer route.
 */
export function readLogViewerAddress(
  params: Record<string, string>,
): HilosLogViewerSelection {
  const node = params[LOG_VIEWER_NODE_PARAM]
  const source = params[LOG_VIEWER_SOURCE_PARAM]
  const stream = params[LOG_VIEWER_STREAM_PARAM]
  const anchor = params[LOG_VIEWER_ANCHOR_PARAM]

  return {
    nodeId: node ?? null,
    source: source === undefined ? null : readSourceSegment(source),
    stream: stream === undefined ? null : stream,
    anchorAtMs:
      anchor === undefined || stream === undefined
        ? null
        : readAnchorSegment(anchor),
  }
}

/**
 * The address a selection resolves to.
 *
 * A chosen node and source survive even before a stream is chosen; an anchor
 * travels only with a stream. The level, the substring and the byte cursor are
 * deliberately absent — the first two change every half minute, and the third
 * stops meaning anything at the next rotation.
 * The place an entry was written at travels as its moment instead, which a
 * rotation does not take away.
 *
 * @param selection The file currently being read.
 */
export function logViewerPath(selection: HilosLogViewerSelection): string {
  if (selection.nodeId === null || selection.source === null) {
    return resolveHilosPath(HilosPages.LOGS_VIEW)
  }

  return resolveHilosPath(HilosPages.LOGS_VIEW, {
    [LOG_VIEWER_NODE_PARAM]: selection.nodeId,
    [LOG_VIEWER_SOURCE_PARAM]: String(selection.source),
    ...(selection.stream === null
      ? {}
      : { [LOG_VIEWER_STREAM_PARAM]: selection.stream }),
    ...(selection.stream === null || selection.anchorAtMs === null
      ? {}
      : { [LOG_VIEWER_ANCHOR_PARAM]: String(selection.anchorAtMs) }),
  })
}

/**
 * Displays a line's UTC moment in the reader's zone with millisecond precision.
 *
 * @param time Complete ISO UTC timestamp, or null for an unstamped line.
 */
export function logLineClock(time: string | null): string {
  if (time === null) return ''
  return formatMoment(time, { kind: 'time', milliseconds: true }) ?? ''
}

/**
 * Takes the stack trace out of the structured context at the end of a line and
 * hands it back as frames of its own.
 *
 * The writer packs an event's context into the tail of the SAME physical line
 * (PHP `Logger::writeLine()`), so a trace arrives escaped inside it and the
 * grouping by continuation lines never sees one. Cutting it here rather than at
 * the writing end leaves the journal's format alone — and with it the batches
 * that are already written, which is where the fault was found.
 *
 * Where the message ends and the context begins is looked for from the LEFT,
 * because a message may carry an object of its own: the tail taken from the
 * first candidate would then hold two objects in a row and parse as neither,
 * while the next candidate holds exactly the context.
 *
 * A line whose context carries no trace, and a trace carrying no frame, come
 * back untouched — one rule rather than two, and the line is drawn whole the way
 * it is drawn today.
 *
 * @param text The line with the timestamp and level prefixes already cut off it.
 */
export function splitLogTrace(text: string): {
  text: string
  frames: readonly string[]
} {
  if (!text.endsWith('}') || !text.includes(LOG_CONTEXT_TRACE_MARKER)) {
    return { text, frames: [] }
  }

  for (
    let at = text.indexOf(' {');
    at !== -1;
    at = text.indexOf(' {', at + 1)
  ) {
    let context: unknown
    try {
      context = JSON.parse(text.slice(at + 1))
    } catch {
      continue
    }

    if (typeof context !== 'object' || context === null) {
      return { text, frames: [] }
    }

    const rest = context as Record<string, unknown>
    const trace = rest[LOG_CONTEXT_TRACE_KEY]
    if (typeof trace !== 'string') {
      return { text, frames: [] }
    }

    const frames = trace.split('\n').filter((frame) => frame !== '')
    if (frames.length === 0) {
      return { text, frames: [] }
    }

    delete rest[LOG_CONTEXT_TRACE_KEY]
    const kept =
      Object.keys(rest).length === 0 ? '' : ` ${JSON.stringify(rest)}`

    return { text: `${text.slice(0, at)}${kept}`, frames }
  }

  return { text, frames: [] }
}

/** What the catalog itself has to say, before any file is named. */
export type HilosLogViewerCatalogState =
  /** No merged picture has arrived; unknown rather than empty. */
  | 'unknown'
  /** The picture arrived and no node could read its log store. */
  | 'unreadable'
  /** The picture arrived and holds no stream to open. */
  | 'empty'
  /** There is something to choose between. */
  | 'ready'

/**
 * The three answers to what the catalog has to say, or that it has something to
 * offer.
 *
 * Told apart because they are cured differently and only one of them is a fault:
 * waiting on the aggregator, a picture in which nothing can be read, and a
 * catalog holding nodes that have nothing to offer.
 *
 * @param catalog The latest catalog, or null before the first one arrives.
 */
export function logViewerCatalogState(
  catalog: HilosLogViewerCatalog | null,
): HilosLogViewerCatalogState {
  if (catalog === null || catalog.available === null) {
    return 'unknown'
  }
  if (!catalog.available) {
    return 'unreadable'
  }

  return catalog.nodes.some((node) => node.streams.length > 0)
    ? 'ready'
    : 'empty'
}

/**
 * Whether cluster mode makes the node select useful.
 *
 * @param catalog The latest catalog, or null before the first one arrives.
 */
export function hasLogViewerNodes(
  catalog: HilosLogViewerCatalog | null,
): boolean {
  return catalog?.clusterEnabled === true
}

/**
 * The streams a node offers under one source, in the order the catalog holds them.
 *
 * @param node The node whose streams are being offered, or null when none is chosen.
 * @param source The chosen source, or null when none is chosen.
 */
export function logViewerStreamsOf(
  node: HilosLogViewerNode | null,
  source: typeof LOG_SOURCE_LIVE | number | null,
): readonly HilosLogViewerStream[] {
  if (node === null || source === null) {
    return []
  }

  return node.streams.filter((stream) =>
    source === LOG_SOURCE_LIVE
      ? stream.live
      : stream.batchTimestamps.includes(source),
  )
}

/**
 * The stream names to display, including an explicit choice absent from the
 * catalog. Offering that name does not claim that its file exists.
 *
 * @param node The chosen node, or null before its catalog arrives.
 * @param selection The source and stream currently chosen.
 */
export function logViewerStreamKeys(
  node: HilosLogViewerNode | null,
  selection: HilosLogViewerSelection,
): readonly string[] {
  const keys = [
    ...new Set(
      logViewerStreamsOf(node, selection.source).map((stream) => stream.key),
    ),
  ]
  if (selection.stream !== null && !keys.includes(selection.stream)) {
    keys.push(selection.stream)
  }

  return keys
}

/**
 * The latest available archive of the chosen live stream on its own node.
 * Computing the link neither opens that archive nor changes the live choice.
 *
 * @param catalog The latest catalog, or null before the first one arrives.
 * @param selection The live file currently chosen.
 */
export function logViewerLatestBatchPath(
  catalog: HilosLogViewerCatalog | null,
  selection: HilosLogViewerSelection,
): string | null {
  if (catalog?.available !== true || selection.source !== LOG_SOURCE_LIVE) {
    return null
  }

  const node = logViewerNodeOf(catalog, selection.nodeId)
  if (node?.available !== true) {
    return null
  }

  const stream = node.streams.find((item) => item.key === selection.stream)
  const batches = stream?.batchTimestamps.filter((timestamp) =>
    node.batches.includes(timestamp),
  )
  if (batches === undefined || batches.length === 0) {
    return null
  }

  return logViewerPath({
    ...selection,
    source: Math.max(...batches),
    anchorAtMs: null,
  })
}

/**
 * The node of the catalog a selection names, or null when the catalog has none.
 *
 * @param catalog The latest catalog, or null before the first one arrives.
 * @param nodeId The node the selection names, or null when none is chosen.
 */
export function logViewerNodeOf(
  catalog: HilosLogViewerCatalog | null,
  nodeId: string | null,
): HilosLogViewerNode | null {
  if (catalog === null || nodeId === null) {
    return null
  }

  return catalog.nodes.find((node) => node.nodeId === nodeId) ?? null
}

/** What the pane shows: lines, or the reason there are none. */
export type HilosLogViewerPaneState =
  /** No merged picture has arrived yet. */
  | 'unknown'
  /** The picture arrived and no node could read its log store. */
  | 'unreadable'
  /** The picture arrived and holds no stream to open. */
  | 'empty'
  /** Nothing has been chosen yet; the stream is never guessed. */
  | 'unchosen'
  /** The named file could not be read - rotation carried it off, or nothing wrote it yet. */
  | 'missing'
  /** The level or the substring matched nothing in a file that reads fine. */
  | 'nomatch'
  /** The file reads fine and holds nothing - a stream nobody has written to yet. */
  | 'silent'
  /** There are lines to draw. */
  | 'lines'

/**
 * What the pane has to say, in the order the answers outrank each other.
 *
 * CONTENT is asked first: lines in the pane of a chosen stream outrank every
 * other answer, and the empty states of the catalog above all — they cancel
 * "the cluster picture has not arrived yet". The tail is
 * followed by the address in the URL and needs no catalog at all, so a pane
 * holding lines while the picture is still on its way is a normal thing on a
 * slow cluster — and drawing an empty-catalog notice over lines the operator can
 * see says something plainly untrue. The stream has to be chosen for that to
 * apply: without a choice there can be no lines, and asking about the choice
 * first would make 'unchosen' unreachable behind a junk count.
 *
 * A completed unreadable answer for a fully named file comes next, even when
 * the catalog has no streams. Otherwise the catalog precedes the choice and
 * filter. A fresh read clears the previous unreadable answer while it is
 * pending; refusals have their own surface in the view and outrank this pane.
 *
 * @param catalog The latest catalog, or null before the first one arrives.
 * @param selection The file being read.
 * @param rowCount How many rows the pane holds — notes count, so a note in a file with no lines is not hidden under "this file is empty".
 * @param readable Whether the named file could be read at all.
 * @param filtered Whether a level or a substring is narrowing the read.
 */
export function logViewerPaneState(
  catalog: HilosLogViewerCatalog | null,
  selection: HilosLogViewerSelection,
  rowCount: number,
  readable: boolean,
  filtered: boolean,
): HilosLogViewerPaneState {
  if (rowCount > 0 && selection.stream !== null) {
    return 'lines'
  }
  if (
    selection.nodeId !== null &&
    selection.source !== null &&
    selection.stream !== null &&
    !readable
  ) {
    return 'missing'
  }
  const state = logViewerCatalogState(catalog)
  if (state !== 'ready') {
    return state
  }
  if (selection.stream === null) {
    return 'unchosen'
  }
  if (!readable) {
    return 'missing'
  }
  if (rowCount > 0) {
    return 'lines'
  }

  return filtered ? 'nomatch' : 'silent'
}

/**
 * Whether the reader is at the tail, which is what decides between a line
 * sticking to the bottom and a line waiting in the buffer.
 *
 * It lives here rather than in a view so the React and Angular viewers measure
 * the same edge as the Vue one: a threshold restated per framework is a
 * threshold that drifts.
 *
 * @param scrollTop How far the pane is scrolled from its top.
 * @param scrollHeight The full height of the pane's content.
 * @param clientHeight The visible height of the pane.
 */
export function isLogViewerPinned(
  scrollTop: number,
  scrollHeight: number,
  clientHeight: number,
): boolean {
  return scrollHeight - scrollTop - clientHeight <= LOG_VIEWER_TAIL_THRESHOLD_PX
}

/**
 * The widest text the badge on the way back to the tail ever shows.
 *
 * The room for that control is held by an invisible twin carrying exactly this
 * text, so the room never changes size when the control arrives or its count
 * grows (docs/agents/frontend/styling-rules.md, "The room a live message
 * takes"). It lives here rather than in a view for the same reason as the tail
 * threshold: the React and Angular viewers hold the same room as the Vue one.
 */
export const LOG_VIEWER_PENDING_WIDEST_LABEL = `${LOG_VIEWER_PENDING_SHOWN_MAX}+`

/**
 * The text of the badge counting lines that arrived while the reader was away
 * from the tail: empty for none, the number up to the ceiling, and
 * {@link LOG_VIEWER_PENDING_WIDEST_LABEL} past it.
 *
 * The ceiling is what keeps the live control inside its room: a count without
 * one would grow the control wider than the twin holding its place, and on a
 * phone the strip above the feed would wrap and push the feed down.
 *
 * @param count How many lines are waiting in the buffer.
 */
export function logViewerPendingLabel(count: number): string {
  if (count <= 0) {
    return ''
  }

  return count <= LOG_VIEWER_PENDING_SHOWN_MAX
    ? String(count)
    : LOG_VIEWER_PENDING_WIDEST_LABEL
}

/**
 * The Bootstrap theme color one level is drawn in — the tag beside a line and
 * the bar down its left edge.
 *
 * A level this build does not know is drawn in the neutral color rather than as
 * an error: the writer may be newer than the viewer, and shouting about a line
 * because its level is unfamiliar is a false alarm the operator cannot silence.
 *
 * @param level The level the reader recognized.
 */
export function logLevelVariant(level: string): string {
  switch (level) {
    case 'ERROR':
      return 'danger'
    case 'WARNING':
      return 'warning'
    case 'INFO':
      return 'primary'
    default:
      return 'secondary'
  }
}

/** The live log viewer a view drives. */
export interface HilosLogViewer {
  /** The latest catalog this connection was sent, or null until the first one arrives. */
  readonly catalog: ReadonlySignal<HilosLogViewerCatalog | null>
  /** The file being read, each slot null until it is chosen. */
  readonly selection: ReadonlySignal<HilosLogViewerSelection>
  /** The rows the pane draws — entries and notes — oldest first. */
  readonly rows: ReadonlySignal<readonly HilosLogViewerRow[]>
  /** The confirmed entry's clock in the reader's zone, or null until found. */
  readonly anchorClock: ReadonlySignal<string | null>
  /** The entry count, or the confirmed entry around which lines are shown. */
  readonly entryCountLabel: ReadonlySignal<string>
  /** Where the Follow switch stands: whether the reader WANTS the tail. */
  readonly followRequested: ReadonlySignal<boolean>
  /** Whether the tail is actually running on the server; this is what the badge burns by. */
  readonly following: ReadonlySignal<boolean>
  /** Whether the chosen source can be followed at all; an archived batch cannot. */
  readonly canFollow: ReadonlySignal<boolean>
  /** Whether the reader is at the tail, so new lines stick instead of waiting. */
  readonly pinned: ReadonlySignal<boolean>
  /** How many LINES wait in the buffer; an entry whose continuations have not arrived is not assembled yet. */
  readonly pendingLines: ReadonlySignal<number>
  /** Level asked of the server, empty for any level. */
  readonly level: ReadonlySignal<string>
  /** Substring asked of the server, empty for no substring. */
  readonly substring: ReadonlySignal<string>
  /** What stands in the substring field, applied or not. */
  readonly substringDraft: ReadonlySignal<string>
  /** Whether what stands in the field differs from what was asked of the server. */
  readonly substringDirty: ReadonlySignal<boolean>
  /** True while a page of lines is being waited for. */
  readonly busy: ReadonlySignal<boolean>
  /** Whether the named file could be read at all; false is a state, not a fault. */
  readonly readable: ReadonlySignal<boolean>
  /** Whether older matching lines remain beyond what has been read. */
  readonly hasMore: ReadonlySignal<boolean>
  /** The refusal of the last read (an unknown or offline node), or null. */
  readonly refusal: ReadonlySignal<string | null>
  /**
   * Choose another file, keeping the stream when the new place also has it.
   *
   * An entry the viewer was opened on is dropped: another file is never that place.
   *
   * @param change The slots that change; the others are kept.
   */
  select(change: Partial<HilosLogViewerSelection>): void
  /**
   * Ask the server for one level only.
   *
   * @param level A `Logger::LEVEL_*` value, or empty for any level.
   */
  setLevel(level: string): void
  /**
   * Put text into the substring field without asking the server anything.
   *
   * Typing is not applying: the feed goes on answering for the substring last
   * applied, and `substringDirty` says so until the two agree again.
   *
   * @param next The text standing in the field.
   */
  editSubstring(next: string): void
  /**
   * Ask the server for lines carrying the text that stands in the field.
   *
   * Applying the same text again is a plain re-read: a reply to the read it
   * replaces is dropped by the generation, so nothing waits for it.
   */
  applySubstring(): void
  /**
   * Raise or lower the Follow switch.
   *
   * Lowering it pours the buffer into the feed rather than throwing it away: the
   * lines already arrived and are real. Raising it on a viewer opened on an entry
   * moves off that entry and reads the tail anew.
   *
   * @param next Whether the reader wants the tail.
   */
  setFollow(next: boolean): void
  /**
   * Say where the reader is, as {@link isLogViewerPinned} measured it.
   *
   * @param next Whether the reader is at the tail.
   */
  setPinned(next: boolean): void
  /**
   * Pour the buffer into the feed and stick to the tail again; on a viewer opened on
   * an entry, move off it and read the tail anew with the switch raised.
   */
  returnToTail(): void
  /** Read the page before the oldest line held, keeping what is already shown. */
  readOlder(): void
  /** Start listening for the catalog and read what the address names — call on mount. */
  start(): void
  /** Stop listening — call on unmount. */
  dispose(): void
}

/**
 * The log viewer: the catalog it offers, the address it keeps, and the lines it
 * reads.
 *
 * Every change of the file is a read from the tail with the cursor thrown away,
 * because a byte offset means nothing in another file. A reconnect is the same
 * thing for the same reason: a rotation may have happened while the socket was
 * down, and the old offset would then point inside a file that has moved. A
 * rotation that happens while the viewer stays put is caught by the label every
 * page carries: Earlier sends it back with the cursor, and a file that is no
 * longer the one labeled answers with an empty page marked rotated instead of
 * its own lines.
 *
 * @param context The project context (connection and action lifecycle).
 * @param address The navigator whose address names the file being read.
 */
export function createHilosLogViewer(
  context: HilosLogViewerContext,
  address: HilosLogViewerAddress,
): HilosLogViewer {
  const catalog = createSignal<HilosLogViewerCatalog | null>(null)
  const selection = createSignal<HilosLogViewerSelection>(
    readLogViewerAddress(address.currentRoute.get().params),
  )
  const feed = createSignal<readonly HilosLogViewerFeedItem[]>([])
  const rows = createSignal<readonly HilosLogViewerRow[]>([])
  const level = createSignal('')
  const substring = createSignal('')
  const substringDraft = createSignal('')
  // Computed rather than a flag: agreement of the two texts is what "applied"
  // means, and a flag would have to be lowered at every place they meet again.
  const substringDirty = computedSignal(
    () => substringDraft.get() !== substring.get(),
  )
  const busy = createSignal(false)
  const readable = createSignal(true)
  const hasMore = createSignal(false)
  const refusal = createSignal<string | null>(null)
  // The switch stands up by default: an operator opening a live file is looking
  // at what is happening now, and asking them to turn that on is asking twice.
  // Opened on an entry it stands down instead: starting the tail answers with the
  // end of the file, which is exactly the place the reader did not ask for.
  const followRequested = createSignal(selection.get().anchorAtMs === null)
  const following = createSignal(false)
  const canFollow = computedSignal(
    () => selection.get().source === LOG_SOURCE_LIVE,
  )
  // Opened on an entry the pane is not stuck to the tail: the entry comes first on
  // its page, and the pane stays at the top by itself.
  const pinned = createSignal(selection.get().anchorAtMs === null)
  const pendingLines = createSignal(0)
  const teardown: Unsubscribe[] = []
  let cursor: number | null = null
  // The label of the file the cursor was measured in, opaque here; it travels
  // back with the cursor so the owner can tell a rotated file from the same one.
  let fileId: string | null = null
  // The line the anchored read found, drawn highlighted; null when the viewer was
  // not opened on an entry, did not find it, or has moved off it.
  let anchoredLineId: string | null = null
  const anchorTime = createSignal<string | null>(null)
  const anchorClock = computedSignal(() =>
    selection.get().anchorAtMs === null
      ? null
      : logLineClock(anchorTime.get()) || null,
  )
  const entryCountLabel = computedSignal(() => {
    const clock = anchorClock.get()
    return clock === null
      ? `${rows.get().filter((row) => row.kind === 'entry').length} entries shown`
      : `Lines around the entry of ${clock}`
  })
  let page = 0
  // What arrived while the reader was above the tail, and how many lines fell out
  // of the front of it. The dropped count is held apart from the buffer so that
  // the note it becomes is not itself buffered and counted.
  let pending: readonly HilosLogViewerFeedItem[] = []
  let pendingDropped = 0
  let notices = 0
  // The requestId of the start in progress: every frame of that follow is stamped
  // with it, and frames of a follow already left behind may still be in flight.
  let followId: string | null = null
  // The node the follow was begun on, which is the node the removal is addressed
  // to — a switch that has moved on since would name a different one.
  let followNode: string | null = null
  // Only the newest read may write the pane: a reply to a file the operator has
  // already moved off would otherwise land under the selects of another one.
  let generation = 0
  // The address this viewer itself last wrote, so its own echo is not read back
  // as a navigation. A choice still missing its node or source resolves to the
  // bare address, which carries less than the selection does.
  let ownPath: string | null = null

  const publish = (items: readonly HilosLogViewerFeedItem[]): void => {
    const kept = trimFeedItems(items, LOG_VIEWER_FEED_MAX_LINES)
    feed.set(kept)
    rows.set(toLogViewerRows(kept, anchoredLineId))
  }

  const store = (
    stored: readonly LogViewerWireLine[],
  ): readonly HilosLogViewerFeedItem[] => {
    page += 1

    return stored.map((line, index) => ({
      kind: 'line',
      line: {
        id: `${page}:${index}`,
        time: line.time,
        text: line.text,
        level: line.level,
        isContinuation: line.isContinuation,
      },
    }))
  }

  const note = (
    notice: Exclude<HilosLogViewerNotice, 'skipped'>,
    text: string,
  ): HilosLogViewerFeedItem => {
    notices += 1

    return { kind: 'notice', key: `notice:${notices}`, notice, text }
  }
  // A jump keeps its size as a number: the rows write it in the formats of the
  // tab's region each time they are drawn, so a change of region rewrites it.
  const jumpNote = (skippedBytes: number): HilosLogViewerFeedItem => {
    notices += 1

    return {
      kind: 'notice',
      key: `notice:${notices}`,
      notice: 'skipped',
      skippedBytes,
    }
  }

  // Pouring the buffer in rebuilds the entries over the WHOLE feed rather than
  // appending assembled ones: a stack whose first frames arrived before the
  // reader scrolled up and whose last ones waited in the buffer has to end up
  // under its own error line, not as an orphan under the seam.
  const drain = (): void => {
    if (pending.length === 0 && pendingDropped === 0) {
      return
    }

    const poured =
      pendingDropped === 0
        ? pending
        : [
            note(
              'dropped',
              `${pendingDropped} lines were dropped while you were away.`,
            ),
            ...pending,
          ]
    pending = []
    pendingDropped = 0
    pendingLines.set(0)
    publish([...feed.get(), ...poured])
  }

  const buffer = (items: readonly HilosLogViewerFeedItem[]): void => {
    const all = [...pending, ...items]
    const kept = trimFeedItems(all, LOG_VIEWER_PENDING_MAX_LINES)
    pendingDropped += countFeedLines(all) - countFeedLines(kept)
    pending = kept
    pendingLines.set(countFeedLines(kept))
  }

  /**
   * Forget the follow in progress and empty what it had buffered.
   *
   * The owner is told only when nothing is starting in its place: a start on the
   * same connection replaces the previous follow by itself, and a removal sent
   * alongside it would race the replacement it is not needed for.
   */
  const unfollow = (tellOwner: boolean): void => {
    const node = followNode
    followId = null
    followNode = null
    following.set(false)
    pending = []
    pendingDropped = 0
    pendingLines.set(0)
    if (tellOwner && node !== null) {
      // Untracked on purpose: the removal is answered with nothing, and a handle
      // waiting for a reply that is not coming would time out for show.
      context.connection.sendAction(LOGS_FOLLOW_STOP_ACTION, { nodeId: node })
    }
  }

  const read = (older: boolean): void => {
    if (!older) {
      anchorTime.set(null)
    }
    const current = selection.get()
    const knownDashNode =
      catalog
        .get()
        ?.nodes.some((node) => node.nodeId === LOG_NODE_SELF_SEGMENT) === true
    // A dash may be a legacy alias or a configured node ID. Wait only if the
    // standalone catalog has not named an actual dash node yet.
    if (
      current.nodeId === LOG_NODE_SELF_SEGMENT &&
      catalog.get()?.clusterEnabled !== true &&
      !knownDashNode
    ) {
      generation += 1
      return
    }
    if (
      current.nodeId === null ||
      current.source === null ||
      current.stream === null
    ) {
      unfollow(true)
      // The generation moves although nothing is asked for: a reply still on the
      // wire belongs to the file just left, and without this it would pass the
      // guard below and republish its lines under a selection that names no file.
      generation += 1
      busy.set(false)
      publish([])
      hasMore.set(false)
      readable.set(true)
      refusal.set(null)

      return
    }

    // Reading older lines leaves the tail alone: the two travel in opposite
    // directions and the operator asked for both. A first page opened on an entry
    // never starts the tail — the start answers with the end of the file.
    const anchorAtMs = older ? null : current.anchorAtMs
    const starts =
      !older &&
      anchorAtMs === null &&
      current.source === LOG_SOURCE_LIVE &&
      followRequested.get()
    if (!older) {
      unfollow(!starts)
      // An unreadable answer belongs to the completed read, never to the file
      // or filter whose reply is now on its way. Keep Earlier's current pane.
      readable.set(true)
    }

    generation += 1
    const mine = generation
    busy.set(true)
    refusal.set(null)
    const handle = starts
      ? context.actions.dispatch(
          LOGS_FOLLOW_START_ACTION,
          {
            nodeId: current.nodeId,
            stream: current.stream,
            level: level.get() === '' ? null : level.get(),
            substring: substring.get() === '' ? null : substring.get(),
          },
          { replySchema: logsReadLinesReplySchema },
        )
      : context.actions.dispatch(
          LOGS_READ_LINES_ACTION,
          {
            nodeId: current.nodeId,
            source:
              current.source === LOG_SOURCE_LIVE
                ? LOG_SOURCE_LIVE
                : LOG_SOURCE_BATCH,
            batchTimestamp:
              current.source === LOG_SOURCE_LIVE ? null : current.source,
            stream: current.stream,
            level: level.get() === '' ? null : level.get(),
            substring: substring.get() === '' ? null : substring.get(),
            cursor: older ? cursor : null,
            fileId: older ? fileId : null,
            // Only when there is one: an ordinary read says nothing about an anchor.
            ...(anchorAtMs === null ? {} : { anchorAtMs }),
          },
          { replySchema: logsReadLinesReplySchema },
        )
    if (starts) {
      // Taken synchronously, not off the reply: the owner begins pushing the
      // moment it takes the file, and the first frames can outrun the first page.
      followId = handle.requestId
      followNode = current.nodeId
    }
    handle.done.then(
      (result) => {
        if (mine !== generation || result.reply === undefined) {
          return
        }

        const reply = result.reply
        busy.set(false)
        readable.set(reply.readable)
        hasMore.set(reply.hasMore)
        cursor = reply.nextCursor
        // The label belongs to the cursor: with nothing left to continue there is
        // no file for it to name.
        fileId = cursor === null ? null : (reply.fileId ?? null)
        if (starts && followId === handle.requestId) {
          // The id and not the generation: lowering the switch stops the follow
          // without asking for anything, so it leaves the generation where it is
          // and a reply still on the wire would otherwise light the badge for a
          // tail that has just been called off.
          following.set(true)
        }
        const items = store(reply.lines)
        if (older) {
          if (reply.rotated === true) {
            // The cursor was measured in a file that has since been rotated away,
            // so the open file has nothing older for it. Said at the top, where
            // the reader pressed and the older lines would have gone, with where
            // they went instead; the reply carries no cursor, so Earlier is out.
            publish([
              note(
                'rotated',
                'The file was rotated. Its older lines moved to a batch.',
              ),
              ...feed.get(),
            ])

            return
          }

          // Older lines go ABOVE what is shown, and the view holds its scroll
          // position, so the page the operator was reading does not move.
          publish([...items, ...feed.get()])

          return
        }

        const first = items[0]
        anchoredLineId =
          reply.anchorFound === true && first?.kind === 'line'
            ? first.line.id
            : null
        if (
          anchorAtMs !== null &&
          reply.readable &&
          reply.anchorFound === true &&
          first?.kind === 'line' &&
          logLineClock(first.line.time) !== ''
        ) {
          anchorTime.set(first.line.time)
        }
        // An entry that is not there any more is said so above the tail standing in
        // for it: showing the tail in silence would pass it off as the place.
        publish(
          reply.anchorFound === false
            ? [
                note(
                  'anchorMissing',
                  'The entry this link points at is no longer in this file. Showing the end of the file instead.',
                ),
                ...items,
              ]
            : items,
        )
      },
      (error: unknown) => {
        if (mine !== generation) {
          return
        }

        busy.set(false)
        if (starts && followId === handle.requestId) {
          // The start was refused, so no frame will ever carry this id: keeping
          // it would leave the badge lit for a tail that never began.
          unfollow(false)
        }
        if (error instanceof ActionError && error.outcome === 'disconnected') {
          // Not a refusal of anything: the socket was not open when the mount
          // asked. The reconnect below reads again, and saying so in the pane
          // would put a fault where the shell already shows the transport.
          return
        }

        // A node this cluster does not have, or one the master last saw offline,
        // is shown in the pane and not as a toast: the operator is looking
        // straight at it, and a toast is for somebody looking elsewhere.
        refusal.set(
          error instanceof ActionError ? error.message : 'The read failed.',
        )
      },
    )
  }

  /**
   * Takes one frame of the follow it belongs to.
   *
   * Four shapes and never two at once, so exactly one of the branches speaks.
   * Where the result goes is the other question, and the only one the reading
   * position decides: stuck to the tail it goes into the feed, above it into the
   * buffer, and the pane under the reader's eyes does not move either way.
   */
  const appended = (frame: LogsLinesAppended): void => {
    if (frame.followId !== followId) {
      return
    }

    let items: readonly HilosLogViewerFeedItem[]
    if (frame.lines.length > 0) {
      items = store(frame.lines)
    } else if (frame.rotated) {
      items = [
        note(
          'rotated',
          'The file was rotated. Reading continues from the start of the new one.',
        ),
      ]
      // The cursor was measured in the file that has just gone, so Earlier stops
      // here whether the note lands in the feed or in the buffer.
      cursor = null
      fileId = null
      hasMore.set(false)
    } else if (frame.skippedBytes !== null) {
      items = [jumpNote(frame.skippedBytes)]
    } else if (frame.stopped) {
      items = [note('stopped', 'Following stopped on the server.')]
      followId = null
      followNode = null
      following.set(false)
      // The switch goes down by itself here, and only here: the fact changed
      // against the reader's wish, and a raised switch over a dead tail lies.
      followRequested.set(false)
    } else {
      return
    }

    if (pinned.get()) {
      publish([...feed.get(), ...items])

      return
    }

    buffer(items)
  }

  // What can be chosen without guessing, once there is a catalog to choose from.
  // The node only on a standalone installation; in a cluster, picking one for
  // the operator would open some machine's log because it reported first. The
  // stream is never preselected at all: the wrong file open looks exactly like
  // an answer.
  const preselect = (
    next: HilosLogViewerCatalog,
    previous: HilosLogViewerCatalog | null,
  ): void => {
    const current = selection.get()
    const single = !next.clusterEnabled && next.nodes.length === 1
    if (single && current.nodeId === LOG_NODE_SELF_SEGMENT) {
      if (next.nodes[0].nodeId === LOG_NODE_SELF_SEGMENT) {
        const alreadyKnown =
          previous?.clusterEnabled === false &&
          previous.nodes.some((node) => node.nodeId === LOG_NODE_SELF_SEGMENT)
        if (!alreadyKnown) {
          read(false)
        }
        return
      }
      selection.set({ ...current, nodeId: next.nodes[0].nodeId })
      ownPath = logViewerPath(selection.get())
      address.replacePath(ownPath)
      read(false)
      return
    }
    if (current.nodeId === LOG_NODE_SELF_SEGMENT && next.clusterEnabled) {
      if (previous?.clusterEnabled !== true) {
        read(false)
      }
      return
    }
    if (current.nodeId === LOG_NODE_SELF_SEGMENT) {
      return
    }
    if (current.nodeId !== null && current.source !== null) {
      return
    }

    selection.set({
      nodeId: current.nodeId ?? (single ? next.nodes[0].nodeId : null),
      source: current.source ?? LOG_SOURCE_LIVE,
      stream: current.stream,
      anchorAtMs: current.anchorAtMs,
    })
  }

  const choose = (change: Partial<HilosLogViewerSelection>): void => {
    const current = selection.get()
    const next: HilosLogViewerSelection = {
      nodeId: change.nodeId === undefined ? current.nodeId : change.nodeId,
      source: change.source === undefined ? current.source : change.source,
      stream: change.stream === undefined ? current.stream : change.stream,
      // Another file is never the place an anchor named, so choosing one drops it.
      anchorAtMs: null,
    }
    anchoredLineId = null
    selection.set(
      change.stream === undefined
        ? withKeptStream(catalog.get(), current, next)
        : next,
    )
    ownPath = logViewerPath(selection.get())
    address.replacePath(ownPath)
    read(false)
  }

  /**
   * Move off the entry the viewer was opened on.
   *
   * Anything the operator does next — another level, a substring, the tail — asks a
   * different question than "show me that line", and an address still carrying the
   * anchor would go on promising a place the pane no longer shows. A reload keeps
   * the anchor only because the address was never touched.
   */
  const dropAnchor = (): void => {
    anchorTime.set(null)
    if (selection.get().anchorAtMs === null) {
      return
    }

    anchoredLineId = null
    selection.set({ ...selection.get(), anchorAtMs: null })
    ownPath = logViewerPath(selection.get())
    address.replacePath(ownPath)
  }

  /**
   * Leave the entry for the tail: the ordinary first read, with the switch raised.
   *
   * There is no buffer to pour on a viewer opened on an entry — the tail never ran —
   * so raising the switch and going back to the tail are one and the same movement.
   */
  const leaveAnchorForTail = (): void => {
    dropAnchor()
    followRequested.set(true)
    pinned.set(true)
    read(false)
  }

  return {
    catalog,
    selection,
    rows,
    anchorClock,
    entryCountLabel,
    followRequested,
    following,
    canFollow,
    pinned,
    pendingLines,
    level,
    substring,
    substringDraft,
    substringDirty,
    busy,
    readable,
    hasMore,
    refusal,
    select: choose,
    setLevel(next) {
      dropAnchor()
      level.set(next)
      read(false)
    },
    editSubstring(next) {
      substringDraft.set(next)
    },
    applySubstring() {
      dropAnchor()
      substring.set(substringDraft.get())
      read(false)
    },
    setFollow(next) {
      if (next && selection.get().anchorAtMs !== null) {
        leaveAnchorForTail()

        return
      }

      followRequested.set(next)
      if (next) {
        if (canFollow.get()) {
          read(false)
        }

        return
      }

      // What waited in the buffer is shown rather than dropped: the lines
      // arrived and are real, and losing them is the very thing the rejected
      // design was rejected for. Nothing is re-read — the switch answers for the
      // tail, not for what has already been shown.
      drain()
      unfollow(true)
    },
    setPinned(next) {
      if (next) {
        drain()
      }
      pinned.set(next)
    },
    returnToTail() {
      if (selection.get().anchorAtMs !== null) {
        leaveAnchorForTail()

        return
      }

      drain()
      pinned.set(true)
    },
    readOlder() {
      read(true)
    },
    start() {
      teardown.push(
        context.connection.on('projectSignal', (signal) => {
          if (signal.type === LOG_VIEWER_CATALOG_SIGNAL) {
            // Validated against logViewerCatalogSchema at the parse boundary; this
            // cast is the declared typed selector for that schema's output.
            const next = signal.data as HilosLogViewerCatalog
            const previous = catalog.get()
            catalog.set(next)
            preselect(next, previous)

            return
          }
          if (signal.type === LOG_LINES_APPENDED_SIGNAL) {
            // Validated against logsLinesAppendedSchema at the same boundary.
            appended(signal.data as LogsLinesAppended)
          }
        }),
        // A read refused with no requestId answers no pending request: nothing here
        // is waiting for it, so it surfaces as a toast rather than in the pane.
        context.connection.on('actionError', (signal) => {
          if (
            signal.requestId === undefined &&
            signal.action === LOGS_READ_LINES_ACTION
          ) {
            hilosToasts.push(signal.reason, { severity: 'error' })
          }
        }),
        // A reconnect reads from the tail again with the cursor thrown away: a
        // rotation may have happened while the socket was down, and the offset
        // would then point into a file that is no longer this one. The follow is
        // gone with the old connection — the owner keys its viewers by accept
        // key, and the reconnected browser carries a different one — so it is
        // begun anew and not removed: there is nothing left to remove.
        context.connection.on('state', (state) => {
          if (state === 'connected') {
            unfollow(false)
            read(false)
          }
        }),
        // Back and forward move through addresses of this same page, so the
        // selection follows them. Rewriting our own address lands here too, and
        // is skipped by the path rather than by comparing the selections: a
        // choice missing its node or source still writes the bare address,
        // which read back would undo the choice that produced it.
        subscribeSignal(address.currentRoute, (route) => {
          const next = readLogViewerAddress(route.params)
          if (logViewerPath(next) === ownPath) {
            return
          }

          ownPath = null
          if (!sameSelection(next, selection.get())) {
            selection.set(next)
            // An address naming an entry opens the pane on it the way entering by
            // one does: the tail stays down and the pane is not stuck to it.
            if (next.anchorAtMs !== null) {
              followRequested.set(false)
              pinned.set(false)
            }
            read(false)
          }
        }),
        // The rows are written in the reader's zone and the region's
        // formats, so either changing rewrites them over the same feed.
        subscribeSignal(hilosReaderDisplay, () => {
          rows.set(toLogViewerRows(feed.get(), anchoredLineId))
        }),
      )
      read(false)
    },
    dispose() {
      for (const off of teardown.splice(0)) {
        off()
      }
    },
  }
}

/**
 * Groups the feed into rows: a line that starts an entry, the lines continuing
 * it, and the notes standing between them.
 *
 * A continuation whose start line was never read stays a row of its own, marked
 * an orphan. Folding it into whatever happens to be above it would claim a
 * relationship the read cannot know about — and a note closes whatever entry was
 * open for the same reason: the first line after a rotation belongs to the new
 * file, not to the error that was being written when the old one was carried off.
 *
 * The clocks of the lines and the size of a jump are written here, in the
 * reader's zone and the formats of the tab's region, never kept in the feed.
 *
 * @param items The accumulated feed, oldest first.
 * @param anchoredLineId The id of the line the viewer was opened on, whose entry is
 *   drawn highlighted, or null when there is none.
 */
export function toLogViewerRows(
  items: readonly HilosLogViewerFeedItem[],
  anchoredLineId: string | null = null,
): readonly HilosLogViewerRow[] {
  const rows: (EntryDraft | HilosLogViewerRow)[] = []
  let open: EntryDraft | null = null
  for (const item of items) {
    if (item.kind === 'notice') {
      rows.push(
        item.notice === 'skipped'
          ? {
              kind: 'notice',
              key: item.key,
              notice: item.notice,
              text: `Jumped over ${formatBytes(item.skippedBytes)} to catch up.`,
            }
          : item,
      )
      open = null
      continue
    }

    const line = item.line
    const split: HilosLogViewerLine = {
      time: logLineClock(line.time),
      level: line.level,
      text: line.text,
    }
    if (line.isContinuation && open !== null && !open.orphan) {
      if (!isHiddenValue(open.text) && !isHiddenValue(split.text)) {
        open.frames.push({ ...split, text: split.text })
      }
      continue
    }

    // Only a line that starts an entry is read for context: a continuation never
    // carries one, so an orphan is left exactly as it was written.
    const traced: { text: Hideable<string>; frames: readonly string[] } =
      line.isContinuation || isHiddenValue(split.text)
        ? { text: split.text, frames: [] }
        : splitLogTrace(split.text)

    open = {
      kind: 'entry',
      key: line.id,
      ...split,
      text: traced.text,
      frames: traced.frames.map((frame) => ({
        time: '',
        level: split.level,
        text: frame,
      })),
      orphan: line.isContinuation,
      anchored: line.id === anchoredLineId,
    }
    rows.push(open)
  }

  return rows
}

/** One entry while it is still being filled with the frames that continue it. */
interface EntryDraft {
  kind: 'entry'
  key: string
  time: string
  level: string
  text: Hideable<string>
  frames: HilosLogViewerFrame[]
  orphan: boolean
  anchored: boolean
}

/** How many of the feed's items are lines; the notes are not lines. */
function countFeedLines(items: readonly HilosLogViewerFeedItem[]): number {
  return items.reduce(
    (count, item) => (item.kind === 'line' ? count + 1 : count),
    0,
  )
}

/**
 * Cuts the oldest items off the front until no more than `maxLines` lines are
 * left, notes and all.
 *
 * The cap is counted in LINES because that is what the memory is spent on; a
 * note riding along at the front costs nothing and would only be cut with the
 * line it stands before.
 *
 * @param items The feed or the buffer, oldest first.
 * @param maxLines The most lines to keep.
 */
function trimFeedItems(
  items: readonly HilosLogViewerFeedItem[],
  maxLines: number,
): readonly HilosLogViewerFeedItem[] {
  let lines = countFeedLines(items)
  if (lines <= maxLines) {
    return items
  }

  let cut = 0
  while (lines > maxLines) {
    if (items[cut].kind === 'line') {
      lines -= 1
    }
    cut += 1
  }

  return items.slice(cut)
}

/** The context key a stack is written under (PHP `ErrorConstants::CONTEXT_KEY_TRACE`). */
const LOG_CONTEXT_TRACE_KEY = 'trace'

/** What a line must hold before its tail is worth parsing as context at all. */
const LOG_CONTEXT_TRACE_MARKER = '"trace":"'

/**
 * Reads a source address segment: all digits is an archived batch, anything else
 * is the live journal.
 *
 * @param segment The source segment of the address.
 */
function readSourceSegment(segment: string): typeof LOG_SOURCE_LIVE | number {
  return /^\d+$/.test(segment) ? Number(segment) : LOG_SOURCE_LIVE
}

/**
 * Reads an anchor address segment: all digits is the moment of an entry, anything
 * else is no anchor at all.
 *
 * Not a refusal: the address came from outside — typed, pasted, cut short — and a
 * place that cannot be read still leaves a file that can be.
 *
 * @param segment The anchor segment of the address.
 */
function readAnchorSegment(segment: string): number | null {
  return /^\d+$/.test(segment) ? Number(segment) : null
}

/**
 * Keeps the chosen stream when returning to live on the same node, even when
 * its live file is absent. Other destinations must offer the stream themselves.
 *
 * Dropping it is the honest answer: the same file name on another node is another
 * file, and one that is not in the new batch at all cannot be opened there.
 *
 * @param catalog The latest catalog, or null before the first one arrives.
 * @param previous The selection before the node or source changed.
 * @param selection The selection with its new node or source already in it.
 */
function withKeptStream(
  catalog: HilosLogViewerCatalog | null,
  previous: HilosLogViewerSelection,
  selection: HilosLogViewerSelection,
): HilosLogViewerSelection {
  if (
    previous.nodeId === selection.nodeId &&
    typeof previous.source === 'number' &&
    selection.source === LOG_SOURCE_LIVE
  ) {
    return selection
  }

  const streams = logViewerStreamsOf(
    logViewerNodeOf(catalog, selection.nodeId),
    selection.source,
  )
  if (streams.some((stream) => stream.key === selection.stream)) {
    return selection
  }

  return { ...selection, stream: null }
}

/**
 * Whether two selections name the same file and the same place in it.
 *
 * @param one The first selection.
 * @param other The second selection.
 */
function sameSelection(
  one: HilosLogViewerSelection,
  other: HilosLogViewerSelection,
): boolean {
  return (
    one.nodeId === other.nodeId &&
    one.source === other.source &&
    one.stream === other.stream &&
    one.anchorAtMs === other.anchorAtMs
  )
}
