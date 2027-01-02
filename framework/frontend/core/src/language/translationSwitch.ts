// The switch of one tab to another language. The server tells a language in
// parts: the handshake response names it, the open page answers again, and so
// does every joined group of translated content. The parts of one numbered
// decision are its translation set. Until the set is here, or its wait runs
// out, the screen keeps the previous language; then the whole of it reaches the
// screen in one synchronous step.
//
// Frames are held rather than values: a listener of page_response reads what
// the page scope has just taken from the same frame, so both have to move
// together. Module memory is this tab's projection of one socket and ends with
// it, so nothing here is replicated back (Hilos::$rt was weighed and not
// chosen; docs/agents/framework-first.md).
import {
  captureCurrentSocket,
  capturePageOpening,
  deliverHeldFrames,
  PAGE_FRAME_PREFIX,
  translationPasses,
  type HilosConnection,
  type TranslationNode,
  type TranslationPass,
} from '../connection/HilosConnection.js'
import { assertNever } from '../protocol/assertNever.js'
import {
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_GROUP_RESPONSE,
  SIGNAL_TYPE_GROUP_SUBSCRIPTION_ERROR,
  SIGNAL_TYPE_PAGE_MOVED,
  SIGNAL_TYPE_PAGE_RESPONSE,
  SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR,
} from '../protocol/constants.js'
import {
  type GroupResponse,
  type GroupSubscriptionError,
} from '../protocol/groupError.js'
import {
  type ParsedSignal,
  type ProjectSignal,
  type UnknownSignal,
} from '../protocol/parseSignal.js'
import { type PageResponseWire } from '../protocol/scopePayload.js'
import {
  handshakeResponseUserId,
  sessionUserId,
  type SessionScopeOptions,
} from '../session/sessionScope.js'
import { type ScopeManager } from '../state/ScopeManager.js'
import { subscribeSignal } from '../state/signal.js'
import {
  capturePageDelivery,
  type PageSubscription,
} from '../subscription/PageSubscription.js'
import {
  LANGUAGES_GROUP,
  SIGNAL_LANGUAGES_STATE,
} from './availableLanguages.js'
import {
  handshakeTabLanguageSchema,
  hilosTabLanguage,
  type HilosTabLanguage,
} from './tabLanguageState.js'
import { translatedGroupsOf } from './translatedGroups.js'

/**
 * How long the parts of a translation set wait for one another. Counted from the
 * first part, and a later decision does not extend it, so no frame is held
 * longer. An ordinary switch takes a fraction of it: this is for a part that
 * failed or is very slow.
 */
export const TRANSLATION_SET_WAIT_MS = 5000

interface HeldFrame {
  readonly signal: ParsedSignal
  /** The decision whose language the frame is in, when it names one. */
  readonly revision?: number
  /** Whether it is the whole answer of the open page. */
  readonly answersPage?: boolean
  /** Whether it waits for the person in the tab, not for the page or an action. */
  readonly forPerson?: boolean
  /** Whether the page it came for, or the person it found in the tab, is still there. */
  readonly isCurrent: () => boolean
}

/** What has arrived of the decision the tab is moving to. */
interface TranslationSet {
  revision: number
  /** How the decision's handshake response compares with the screen; null before it. */
  told: 'same' | 'another' | null
  /** That response's language nodes, ready to publish. */
  readonly writes: Map<TranslationNode, () => void>
  /** Held frames in the order they arrived. */
  held: HeldFrame[]
  /** Whether a page answer is held, and with it the stream that followed it. */
  holdsStream: boolean
  readonly timer: ReturnType<typeof setTimeout>
}

/** A delivery of held frames in progress. */
interface Delivery {
  /** The held frame its listeners are hearing. */
  frame: ParsedSignal | null
  /** Frames judged after it: the response it goes ahead of, then what arrived meanwhile. */
  readonly arrived: ParsedSignal[]
}

/** What becomes of the language nodes of the handshake response being heard. */
type NodeRule = 'publish' | 'hold' | 'drop'

/** Whether a decision keeps the language and region already on screen. */
function keepsLanguage(
  shown: HilosTabLanguage | null,
  next: HilosTabLanguage | null,
): boolean {
  return (
    shown?.languageId === next?.languageId && shown?.localeId === next?.localeId
  )
}

const always = (): boolean => true

let activeRelease: (() => void) | null = null

/**
 * Show another language as a whole: its language, direction and formats, the
 * open page and the joined translated groups change in one step. Bind right
 * after {@link bindPageScope} and before the socket opens. Where there is
 * nothing to mix with, parts apply as they arrive: before the tab has shown a
 * language, under an unchanged language and region, and in a project whose
 * server numbers no decisions.
 *
 * A second bind releases the first. The returned release is idempotent, drops
 * the frames still held and cannot undo a newer binding.
 *
 * @param connection The application's one connection.
 * @param scopes The application's scope-partitioned stores.
 * @param pages The page subscription bound to the connection.
 * @param session Current-user slot and entity-type overrides.
 * @returns A release for this binding.
 */
export function bindTranslationSwitch(
  connection: HilosConnection,
  scopes: ScopeManager,
  pages: PageSubscription,
  session: SessionScopeOptions = {},
): () => void {
  activeRelease?.()

  const userId = sessionUserId(scopes, session)
  const groups = translatedGroupsOf(connection, userId)
  /** The latest decision this socket named. With no set, the screen stands on it. */
  let latest: number | null = null
  let set: TranslationSet | null = null
  let nodeRule: NodeRule = 'publish'
  /** Frames being heard now; a set is weighed after the outermost of them. */
  let depth = 0
  let delivery: Delivery | null = null

  /**
   * Follow the number of a part, beginning a set for a new decision.
   *
   * @param revision The decision the part belongs to.
   * @returns False when a later decision is known, so the part is out of date.
   */
  function follow(revision: number): boolean {
    if (latest !== null && revision < latest) {
      return false
    }
    if (revision === latest) {
      return true
    }
    latest = revision
    if (set !== null) {
      // What the previous decision had gathered goes out of date with it. Its
      // frames stay in their places: what followed them still has to be heard.
      set.revision = revision
      set.told = null
      set.writes.clear()
    } else if (hilosTabLanguage.get() !== null) {
      const begun: TranslationSet = {
        revision,
        told: null,
        writes: new Map(),
        held: [],
        holdsStream: false,
        timer: setTimeout(() => expire(begun), TRANSLATION_SET_WAIT_MS),
      }
      set = begun
    }

    return true
  }

  function endSet(): void {
    if (set !== null) {
      clearTimeout(set.timer)
      set = null
    }
  }

  function ownsPage(pageKey: string | undefined): (() => boolean) | false {
    const owns =
      pageKey !== undefined &&
      pages[capturePageDelivery](pageKey, { kind: 'response' })
    if (owns === false) {
      return false
    }
    const isOpening = connection[capturePageOpening]()

    return () => owns() && isOpening()
  }

  function ownsPerson(): () => boolean {
    const person = userId.get()

    return () => userId.get() === person
  }

  /**
   * Keep a frame behind the page answer it followed.
   *
   * @param signal The frame.
   * @param owner Captures what the frame is about; false when that is gone already.
   * @returns Whether the frame goes out now.
   */
  function passStream(
    signal: ParsedSignal,
    owner: () => (() => boolean) | false,
  ): boolean {
    const isCurrent = set?.holdsStream === true && owner()
    if (set === null || isCurrent === false) {
      return true
    }
    set.held.push({ signal, forPerson: owner === ownsPerson, isCurrent })

    return false
  }

  function passPageAnswer(signal: ProjectSignal): boolean {
    const { page, translationRevision: revision } =
      signal.data as PageResponseWire
    if (revision === undefined) {
      return passStream(signal, () => ownsPage(page))
    }
    if (!follow(revision)) {
      return false
    }
    const isCurrent = set !== null && ownsPage(page)
    if (set === null || isCurrent === false) {
      return true
    }
    set.held.push({ signal, revision, answersPage: true, isCurrent })
    set.holdsStream = true

    return false
  }

  function passGroupAnswer(signal: ProjectSignal): boolean {
    const { group, translationRevision: revision } =
      signal.data as GroupResponse
    if (revision === undefined) {
      return passStream(signal, ownsPerson)
    }
    if (!follow(revision)) {
      return false
    }
    groups.noteOutcome(group, revision)
    set?.held.push({ signal, revision, isCurrent: always })

    return set === null
  }

  function passGroupRefusal(signal: ProjectSignal): boolean {
    const { group, translationRevision: revision } =
      signal.data as GroupSubscriptionError
    if (revision === undefined) {
      return groups.has(group) || passStream(signal, ownsPerson)
    }
    if (!follow(revision)) {
      return false
    }
    groups.noteOutcome(group, revision)

    return true
  }

  function passLanguagesState(signal: ProjectSignal): boolean {
    // The list carries no number. It belongs to the last decision whose outcome
    // the tab has had (docs/agents/signals/subscriptions.md, "The language list").
    if (set === null || !groups.hasOutcome(LANGUAGES_GROUP, set.revision)) {
      return passStream(signal, ownsPerson)
    }
    const { revision } = set
    set.held.push({ signal, revision, isCurrent: always })

    return false
  }

  /** Pass a frame known by its name alone: a state frame of the page, or a word to the person. */
  function passNamed(signal: ProjectSignal | UnknownSignal): boolean {
    return passStream(
      signal,
      signal.type.startsWith(PAGE_FRAME_PREFIX)
        ? () => ownsPage(pages.pageKey())
        : ownsPerson,
    )
  }

  /** Decide what the language nodes of a handshake response do while it is heard. */
  function hearResponse(signal: ProjectSignal): void {
    const response = handshakeTabLanguageSchema.safeParse(signal.data)
    const told = response.success ? response.data.data : null
    if (told?.translationRevision === undefined) {
      // After a numbered response this is a failed read on the server, which
      // sends an empty language beside a real choice. The next one restates both.
      nodeRule = latest === null ? 'publish' : 'drop'
      return
    }
    if (!follow(told.translationRevision)) {
      nodeRule = 'drop'
      return
    }
    if (set === null) {
      nodeRule = 'publish'
      return
    }
    set.told = keepsLanguage(hilosTabLanguage.get(), told.tabLanguage)
      ? 'same'
      : 'another'
    nodeRule = 'hold'
  }

  /**
   * Take out of the queue what waits for the person in the tab, when a handshake
   * response names another one.
   *
   * @param response The handshake response.
   * @returns The frames in the order they arrived; none when the person stays.
   */
  function takePersonFrames(response: ProjectSignal): HeldFrame[] {
    const next = handshakeResponseUserId(response.data, session)
    if (set === null || next === undefined || next === userId.get()) {
      return []
    }
    const { held } = set
    set.held = held.filter(({ forPerson }) => forPerson !== true)

    return held.filter(({ forPerson }) => forPerson === true)
  }

  function passResponse(signal: ProjectSignal): boolean {
    // The server sends the next person some signals ahead of this response, and
    // nothing in a frame says whose it is. After the change none of them would
    // go out, so they are heard first and the response is judged again behind them.
    const frames = takePersonFrames(signal)
    if (frames.length > 0) {
      handOut([], frames, [signal])
      return false
    }
    hearResponse(signal)

    return true
  }

  function passProjectSignal(signal: ProjectSignal): boolean {
    switch (signal.type) {
      case SIGNAL_HANDSHAKE_RESPONSE:
        return passResponse(signal)
      case SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR:
      case SIGNAL_TYPE_PAGE_MOVED:
        // A refusal takes away data the person may no longer see, so it waits for
        // nothing, and the server does not repeat it under another number.
        return true
      case SIGNAL_TYPE_PAGE_RESPONSE:
        return passPageAnswer(signal)
      case SIGNAL_TYPE_GROUP_RESPONSE:
        return passGroupAnswer(signal)
      case SIGNAL_TYPE_GROUP_SUBSCRIPTION_ERROR:
        return passGroupRefusal(signal)
      case SIGNAL_LANGUAGES_STATE:
        return passLanguagesState(signal)
      default:
        return passNamed(signal)
    }
  }

  /** Whether a frame that has just arrived goes to its listeners now. */
  function passes(signal: ParsedSignal): boolean {
    switch (signal.kind) {
      case 'handshake':
      case 'protectedMode':
      case 'rtStaleness':
      case 'sessionRotate':
      case 'connectionMove':
      case 'pageResubscribe':
        return true
      case 'actionSuccess':
      case 'actionError':
        return passStream(signal, () => always)
      case 'tableWindow':
      case 'tableWindowRefused':
      case 'tableViewportFrozen':
      case 'tableViewportDelta':
      case 'tableViewportCount':
      case 'tableFacetCounts':
      case 'tableViewportAppend':
      case 'tableViewportOwnCreate':
      case 'tableViewportAnnounce':
      case 'tableViewportUnannounce':
      case 'tableProgress':
      case 'tableBulkReport':
        return passStream(signal, () => ownsPage(pages.pageKey()))
      case 'unknown':
        return passNamed(signal)
      case 'project':
        return passProjectSignal(signal)
      default:
        return assertNever(signal)
    }
  }

  function awaitsPage({ held, revision }: TranslationSet): boolean {
    return (
      scopes.page() !== undefined &&
      pages.pageError.get() === null &&
      !connection.protectedMode.active &&
      !held.some(
        (frame) =>
          frame.answersPage === true &&
          frame.revision === revision &&
          frame.isCurrent(),
      )
    )
  }

  function isComplete(current: TranslationSet): boolean {
    const { held, revision, told } = current
    if (told === null) {
      return false
    }
    // A decision that keeps the language has nothing to wait for, its own early
    // parts included. Held parts of an earlier decision are in another language,
    // and the new parts have to cover what followed them.
    if (
      told === 'same' &&
      held.every((frame) => (frame.revision ?? revision) === revision)
    ) {
      return true
    }

    return !awaitsPage(current) && !groups.awaits(revision)
  }

  /**
   * Make one delivery. A step that fails costs no other its turn, and the first
   * failure is raised after the last of them. Nothing goes on past the socket the
   * delivery began on.
   *
   * @param writes What is published ahead of the frames.
   * @param frames Held frames, each judged again as its turn comes.
   * @param next What is judged after them, ahead of the frames that arrive meanwhile.
   */
  function handOut(
    writes: Iterable<() => void>,
    frames: Iterable<HeldFrame>,
    next: readonly ParsedSignal[],
  ): void {
    const failures: unknown[] = []
    const attempt = (step: () => void): void => {
      try {
        step()
      } catch (error) {
        failures.push(error)
      }
    }
    const isSocket = connection[captureCurrentSocket]()
    const own: Delivery = { frame: null, arrived: [...next] }
    delivery = own
    connection[deliverHeldFrames]((dispatch) => {
      for (const write of writes) {
        attempt(write)
      }
      for (const { signal, isCurrent } of frames) {
        if (!isSocket()) {
          return
        }
        if (isCurrent()) {
          own.frame = signal
          attempt(() => dispatch(signal))
        }
      }
      delivery = null
      for (const signal of own.arrived) {
        if (!isSocket()) {
          return
        }
        attempt(() => dispatch(signal))
      }
    })
    if (failures.length > 0) {
      throw failures[0]
    }
  }

  /** Publish the language, then hand the held frames out in their order. */
  function applySet({ held, revision, writes }: TranslationSet): void {
    endSet()
    handOut(
      writes.values(),
      held.filter((frame) => (frame.revision ?? revision) === revision),
      [],
    )
  }

  function expire(current: TranslationSet): void {
    const { revision } = current
    try {
      applySet(current)
    } finally {
      // The server can drop the joins together with a change of language, which
      // the tab cannot tell from a slow answer. Ask once more.
      groups.rejoinSilent(revision)
    }
  }

  function weigh(): void {
    if (depth === 0 && delivery === null && set !== null && isComplete(set)) {
      applySet(set)
    }
  }

  function reset(): void {
    endSet()
    latest = null
    delivery = null
  }

  const pass: TranslationPass = {
    frame(signal, deliver) {
      if (delivery !== null && delivery.frame !== signal) {
        delivery.arrived.push(signal)
        return
      }
      depth += 1
      try {
        if (delivery !== null || passes(signal)) {
          deliver()
        }
      } finally {
        depth -= 1
        weigh()
      }
    },
    node(node, write) {
      if (nodeRule === 'publish') {
        write()
      } else if (nodeRule === 'hold') {
        set?.writes.set(node, write)
      }
    },
  }
  translationPasses.set(connection, pass)

  const stops = [
    connection.on('state', (state) => {
      if (state !== 'connected') {
        reset()
      }
    }),
    // Leaving a page and a refusal drawn by the tab itself both change the scope.
    subscribeSignal({ get: () => scopes.page() }, weigh),
  ]
  const release = (): void => {
    stops.forEach((stop) => stop())
    reset()
    if (translationPasses.get(connection) === pass) {
      translationPasses.delete(connection)
    }
    if (activeRelease === release) {
      activeRelease = null
    }
  }
  activeRelease = release

  return release
}
