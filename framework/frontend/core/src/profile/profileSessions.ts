import {
  createHilosRowDelete,
  type HilosRowDelete,
} from '../conflict/rowDelete.js'
import {
  hilosSignalRowEditSource,
  type HilosActionRun,
} from '../conflict/rowEditSession.js'
import { type ActionHandle } from '../connection/actionLifecycle.js'
import { type ActionLifecycle } from '../connection/actionLifecycle.js'
import { formatMoment } from '../format/moment.js'
import {
  readNumber,
  readNumberOrNull,
  readString,
  readStringOrNull,
} from '../state/fieldReaders.js'
import {
  computedSignal,
  createSignal,
  type ReadonlySignal,
} from '../state/signal.js'

/** Client→server action ending one other browser session. */
export const PROFILE_SESSION_END_ACTION = 'hilos_session_end'

/** Client→server action ending every other non-impersonated browser session. */
export const PROFILE_SESSIONS_END_OTHERS_ACTION = 'hilos_sessions_end_others'

/** Row payload key of the durable session id. */
export const PROFILE_SESSION_ID_FIELD = 'id'
/** Row payload key of the user who owns the durable session. */
export const PROFILE_SESSION_USER_ID_FIELD = 'userId'
/** Row payload key of the stored device label. */
export const PROFILE_SESSION_DEVICE_NAME_FIELD = 'deviceName'
/** Row payload key of the time zone reported by this session's browser. */
export const PROFILE_SESSION_BROWSER_TIME_ZONE_FIELD = 'browserTimeZone'
/** Row payload key of the session creation instant. */
export const PROFILE_SESSION_CREATED_AT_FIELD = 'createdAt'
/** Row payload key of the session's last activity instant. */
export const PROFILE_SESSION_LAST_SEEN_AT_FIELD = 'lastSeenAt'
/** Row payload key of the session expiry instant. */
export const PROFILE_SESSION_EXPIRES_AT_FIELD = 'expiresAt'
/** Row payload key of the administrator working through the session. */
export const PROFILE_SESSION_IMPERSONATOR_USER_ID_FIELD = 'impersonatorUserId'
/** Row payload key of a live tab's connection key. */
export const PROFILE_SESSION_TAB_ACCEPT_KEY_FIELD = 'acceptKey'
/** Row payload key of the durable session a live tab belongs to. */
export const PROFILE_SESSION_TAB_SESSION_ID_FIELD = 'sessionId'
/** Row payload key of the instant a live tab connected. */
export const PROFILE_SESSION_TAB_CONNECTED_AT_FIELD = 'connectedAt'

/** The subscriber's own connection and durable session. */
export interface HilosProfileSelfConnection {
  readonly acceptKey: string
  readonly sessionId: number | null
}

/** One live tab nested under a durable session. */
export interface HilosProfileSessionTab {
  readonly acceptKey: string
  /** UTC epoch milliseconds when the tab connected. */
  readonly connectedAt: number
  readonly current: boolean
}

/** One durable browser sign-in and the tabs currently using it. */
export interface HilosProfileSession {
  readonly id: number
  readonly deviceName: string | null
  readonly browserTimeZone: string | null
  /** UTC epoch milliseconds. */
  readonly createdAt: number
  /** UTC epoch milliseconds. */
  readonly lastSeenAt: number
  /** UTC epoch milliseconds, or null for a session without expiry. */
  readonly expiresAt: number | null
  readonly current: boolean
  readonly impersonated: boolean
  readonly tabs: readonly HilosProfileSessionTab[]
}

/** Raw durable session plus the live connection rows joined to its owner. */
export interface HilosProfileSessionSource {
  readonly session: Readonly<Record<string, unknown>>
  readonly connections: readonly Readonly<Record<string, unknown>>[]
}

/** The action lifecycle the profile session controls dispatch through. */
export interface HilosProfileSessionActionContext {
  readonly actions: ActionLifecycle
}

/** Commands exposed to the three profile-session views. */
export interface HilosProfileSessionActions {
  /** End one session by its durable id. */
  endSession(sessionId: number): ActionHandle
  /** End all other non-impersonated sessions. */
  endOtherSessions(): ActionHandle
}

/** Live inputs shared by the two profile session confirmations. */
export interface HilosProfileSessionEndWindowsOptions {
  readonly sessions: ReadonlySignal<readonly HilosProfileSession[]>
  /** Whether the session list is authoritative, if it can become temporarily unavailable. */
  readonly ready?: ReadonlySignal<boolean>
  /** A change of page or profile identity closes both windows. */
  readonly page?: ReadonlySignal<unknown>
}

/** Confirmations for ending one session or signing out everywhere else. */
export interface HilosProfileSessionEndWindows {
  readonly endSession: Omit<HilosRowDelete<number>, 'open' | 'submit'> & {
    open(sessionId: number): boolean
    submit(run: HilosActionRun): Promise<void>
  }
  readonly endOtherSessions: Omit<HilosRowDelete<true>, 'open' | 'submit'> & {
    open(): boolean
    submit(run: HilosActionRun): Promise<void>
  }
  readonly endableCount: ReadonlySignal<number>
}

/**
 * Resolve durable session rows into the shared profile view-model.
 *
 * @param sources Durable sessions and the owner's live connection rows.
 * @param selfConnection The subscriber's own connection, when the mounting surface has one.
 */
export function resolveHilosProfileSessions(
  sources: readonly HilosProfileSessionSource[],
  selfConnection?: HilosProfileSelfConnection,
): readonly HilosProfileSession[] {
  return sources
    .map(({ session, connections }) => {
      const id = readNumber(session, PROFILE_SESSION_ID_FIELD)
      const tabs = connections
        .filter(
          (connection) =>
            readNumberOrNull(
              connection,
              PROFILE_SESSION_TAB_SESSION_ID_FIELD,
            ) === id,
        )
        .map((connection) => {
          const acceptKey = readString(
            connection,
            PROFILE_SESSION_TAB_ACCEPT_KEY_FIELD,
          )

          return {
            acceptKey,
            connectedAt: readNumber(
              connection,
              PROFILE_SESSION_TAB_CONNECTED_AT_FIELD,
            ),
            current: selfConnection?.acceptKey === acceptKey,
          }
        })
        .sort((left, right) => right.connectedAt - left.connectedAt)

      return {
        id,
        deviceName: readStringOrNull(
          session,
          PROFILE_SESSION_DEVICE_NAME_FIELD,
        ),
        browserTimeZone: readStringOrNull(
          session,
          PROFILE_SESSION_BROWSER_TIME_ZONE_FIELD,
        ),
        createdAt: readNumber(session, PROFILE_SESSION_CREATED_AT_FIELD),
        lastSeenAt: readNumber(session, PROFILE_SESSION_LAST_SEEN_AT_FIELD),
        expiresAt: readNumberOrNull(session, PROFILE_SESSION_EXPIRES_AT_FIELD),
        current: selfConnection?.sessionId === id,
        impersonated:
          readNumberOrNull(
            session,
            PROFILE_SESSION_IMPERSONATOR_USER_ID_FIELD,
          ) !== null,
        tabs,
      }
    })
    .sort((left, right) => {
      if (left.current !== right.current) {
        return left.current ? -1 : 1
      }

      return right.lastSeenAt - left.lastSeenAt
    })
}

function isEndableProfileSession(session: HilosProfileSession): boolean {
  return !session.current && !session.impersonated
}

/**
 * Count the other sessions the bulk action may end.
 *
 * @param sessions Current session view-models.
 */
export function endableProfileSessionCount(
  sessions: readonly HilosProfileSession[],
): number {
  return sessions.filter(isEndableProfileSession).length
}

/**
 * Build the tracked profile-session commands over one connection lifecycle.
 *
 * @param context The action lifecycle to dispatch through.
 */
export function createHilosProfileSessionActions(
  context: HilosProfileSessionActionContext,
): HilosProfileSessionActions {
  return {
    endSession(sessionId) {
      return context.actions.dispatch(PROFILE_SESSION_END_ACTION, { sessionId })
    },
    endOtherSessions() {
      return context.actions.dispatch(PROFILE_SESSIONS_END_OTHERS_ACTION, {})
    },
  }
}

/**
 * Confirm a durable session id or the live set of other endable sessions.
 *
 * @param actions The tracked session commands supplied to the view.
 * @param options The live sessions and their readiness and page identity.
 */
export function createHilosProfileSessionEndWindows(
  actions: HilosProfileSessionActions,
  options: HilosProfileSessionEndWindowsOptions,
): HilosProfileSessionEndWindows {
  const { sessions, ready, page } = options
  const heldId = createSignal<number | null>(null)
  const single = createHilosRowDelete<HilosProfileSession, number>({
    source: {
      open(key) {
        const fresh = sessions
          .get()
          .find((session) => session.id === Number(key))
        if (fresh === undefined) return null
        heldId.set(fresh.id)
        return fresh
      },
      live: computedSignal(() => {
        const id = heldId.get()
        return sessions.get().find((session) => session.id === id)
      }),
      close: () => heldId.set(null),
    },
    capture: (session) => session.id,
    sameTarget: (id, session) => session.id === id,
    offered: isEndableProfileSession,
    ready,
    page,
    words: { deleted: 'This session has already ended' },
  })

  const endableCount = computedSignal(() =>
    endableProfileSessionCount(sessions.get()),
  )
  const others = createHilosRowDelete<number, true>({
    source: hilosSignalRowEditSource(endableCount),
    capture: () => true,
    offered: (count) => count > 0,
    ready,
    page,
    words: { deleted: 'Your other sessions have already ended' },
  })

  return {
    endSession: {
      ...single,
      open: (sessionId) => single.open(String(sessionId)),
      submit: (run) =>
        single.submit((sessionId) => actions.endSession(sessionId), run),
    },
    endOtherSessions: {
      ...others,
      open: () => others.open(),
      submit: (run) => others.submit(() => actions.endOtherSessions(), run),
    },
    endableCount,
  }
}

/**
 * Format a backend datetime in the reader's locale, preserving an unreadable value.
 *
 * @param value UTC epoch milliseconds, ISO UTC datetime, or null when no instant exists.
 */
export function formatProfileDateTime(value: string | number | null): string {
  if (value === null) {
    return 'never'
  }
  return formatMoment(value, { kind: 'dateTime' }) ?? String(value)
}
