// The canonical parse boundary: the only place a raw socket frame may be
// interpreted (wire-protocol.md). Narrowing is layered — raw unknown → signal
// envelope → concrete signal by `type` tag. The framework owns the envelope
// and category layers; the project supplies schemas for its concrete leaf
// signals. Shape-sniffing a message anywhere else is a gross violation.
import type { ZodType } from 'zod'
import {
  SIGNAL_TYPE_ACTION_ERROR,
  SIGNAL_TYPE_ACTION_SUCCESS,
  SIGNAL_TYPE_CONNECTION_MOVE,
  SIGNAL_TYPE_HANDSHAKE,
  SIGNAL_TYPE_SIGNAL_BATCH,
  SIGNAL_TYPE_PAGE_RESUBSCRIBE,
  SIGNAL_TYPE_PROTECTED_MODE,
  SIGNAL_TYPE_RT_STALENESS,
  SIGNAL_TYPE_SESSION_ROTATE,
  SIGNAL_TYPE_TABLE_BULK_REPORT,
  SIGNAL_TYPE_TABLE_PROGRESS,
  SIGNAL_TYPE_TABLE_VIEWPORT_ANNOUNCE,
  SIGNAL_TYPE_TABLE_VIEWPORT_UNANNOUNCE,
  SIGNAL_TYPE_TABLE_VIEWPORT_APPEND,
  SIGNAL_TYPE_TABLE_VIEWPORT_OWN_CREATE,
  SIGNAL_TYPE_TABLE_FACET_COUNTS,
  SIGNAL_TYPE_TABLE_VIEWPORT_COUNT,
  SIGNAL_TYPE_TABLE_VIEWPORT_DELTA,
  SIGNAL_TYPE_TABLE_WINDOW,
  SIGNAL_TYPE_TABLE_WINDOW_REFUSED,
  SIGNAL_TYPE_TABLE_VIEWPORT_FROZEN,
} from './constants.js'
import {
  signalEnvelopeSchema,
  handshakeSignalDataSchema,
  actionErrorSignalDataSchema,
  actionSuccessSignalDataSchema,
  tableWindowSignalDataSchema,
  tableWindowRefusedSignalDataSchema,
  tableViewportFrozenSignalDataSchema,
  tableViewportDeltaSignalDataSchema,
  tableFacetCountsSignalDataSchema,
  tableViewportCountSignalDataSchema,
  tableViewportAnnounceSignalDataSchema,
  tableViewportUnannounceSignalDataSchema,
  tableViewportAppendSignalDataSchema,
  tableProgressSignalDataSchema,
  tableBulkReportSignalDataSchema,
  tableViewportOwnCreateSignalDataSchema,
  sessionRotateSignalDataSchema,
  connectionMoveSignalDataSchema,
  pageResubscribeSignalDataSchema,
  type PageResubscribeSignalData,
  type SignalEnvelope,
  type TableWindowSignalData,
  type TableWindowRefusedSignalData,
  type TableViewportFrozenSignalData,
  type TableViewportDeltaSignalData,
  type TableFacetCountsSignalData,
  type TableViewportCountSignalData,
  type TableViewportAnnounceSignalData,
  type TableViewportUnannounceSignalData,
  type TableViewportAppendSignalData,
  type TableProgressSignalData,
  type TableBulkReportSignalData,
  type TableViewportOwnCreateSignalData,
} from './envelope.js'
import {
  protectedModeBlockSchema,
  toProtectedModeStatus,
  type ProtectedModeStatus,
} from './protectedMode.js'
import {
  rtStalenessBlockSchema,
  toRtStalenessStatus,
  type RtStalenessStatus,
} from './rtStaleness.js'

/**
 * Project-declared concrete signal schemas, keyed by signal `type`. Framework
 * signal types take precedence and cannot be shadowed. `data` stays `unknown`
 * on the parsed signal until the declaration-merging typing of the action
 * step; the consumer narrows it with a typed selector per declared schema.
 */
export type ProjectSignalSchemas = Record<string, ZodType>

/** A frame that parsed into a signal the core understands or tolerates. */
export type ParsedSignal =
  | {
      kind: 'pageResubscribe'
      data: PageResubscribeSignalData
      envelope: SignalEnvelope
    }
  | {
      kind: 'handshake'
      build: string
      /** Session cookie name of this deployment; absent from an older daemon's welcome. */
      sessionCookieName: string | undefined
      /** Shared cookie domain announced for split-host sessions; undefined when host-only or absent. */
      sessionCookieDomain: string | undefined
      /** Project time zone from the welcome; absent, or dropped when the field is empty or not a string. */
      projectTimeZone: string | undefined
      analyticsEnabled: boolean
      protectedMode: ProtectedModeStatus
      envelope: SignalEnvelope
    }
  | {
      kind: 'sessionRotate'
      ticket: string
      envelope: SignalEnvelope
    }
  | {
      kind: 'connectionMove'
      /** Longest wait for outstanding replies before the reconnect, in milliseconds. */
      waitMs: number
      envelope: SignalEnvelope
    }
  | {
      kind: 'protectedMode'
      state: ProtectedModeStatus
      envelope: SignalEnvelope
    }
  | {
      kind: 'rtStaleness'
      state: RtStalenessStatus
      envelope: SignalEnvelope
    }
  | {
      kind: 'actionSuccess'
      action: string
      message: string | undefined
      reply: unknown
      requestId: string | undefined
      envelope: SignalEnvelope
    }
  | {
      kind: 'actionError'
      action: string
      reason: string
      errorCode: string | undefined
      errorType: string | undefined
      errorDetail: string | undefined
      requestId: string | undefined
      envelope: SignalEnvelope
    }
  | {
      kind: 'tableWindow'
      data: TableWindowSignalData
      envelope: SignalEnvelope
    }
  | {
      kind: 'tableWindowRefused'
      data: TableWindowRefusedSignalData
      envelope: SignalEnvelope
    }
  | {
      kind: 'tableViewportFrozen'
      data: TableViewportFrozenSignalData
      envelope: SignalEnvelope
    }
  | {
      kind: 'tableViewportDelta'
      data: TableViewportDeltaSignalData
      envelope: SignalEnvelope
    }
  | {
      kind: 'tableViewportCount'
      data: TableViewportCountSignalData
      envelope: SignalEnvelope
    }
  | {
      kind: 'tableFacetCounts'
      data: TableFacetCountsSignalData
      envelope: SignalEnvelope
    }
  | {
      kind: 'tableViewportAppend'
      data: TableViewportAppendSignalData
      envelope: SignalEnvelope
    }
  | {
      kind: 'tableViewportOwnCreate'
      data: TableViewportOwnCreateSignalData
      envelope: SignalEnvelope
    }
  | {
      kind: 'tableViewportAnnounce'
      data: TableViewportAnnounceSignalData
      envelope: SignalEnvelope
    }
  | {
      kind: 'tableViewportUnannounce'
      data: TableViewportUnannounceSignalData
      envelope: SignalEnvelope
    }
  | {
      kind: 'tableProgress'
      data: TableProgressSignalData
      envelope: SignalEnvelope
    }
  | {
      kind: 'tableBulkReport'
      data: TableBulkReportSignalData
      envelope: SignalEnvelope
    }
  | { kind: 'project'; type: string; data: unknown; envelope: SignalEnvelope }
  | { kind: 'unknown'; type: string; envelope: SignalEnvelope }

export type HandshakeSignal = Extract<ParsedSignal, { kind: 'handshake' }>
export type PageResubscribeSignal = Extract<
  ParsedSignal,
  { kind: 'pageResubscribe' }
>
export type SessionRotateSignal = Extract<
  ParsedSignal,
  { kind: 'sessionRotate' }
>
export type ConnectionMoveSignal = Extract<
  ParsedSignal,
  { kind: 'connectionMove' }
>
export type ProtectedModeSignal = Extract<
  ParsedSignal,
  { kind: 'protectedMode' }
>
export type RtStalenessSignal = Extract<ParsedSignal, { kind: 'rtStaleness' }>
export type ActionSuccessSignal = Extract<
  ParsedSignal,
  { kind: 'actionSuccess' }
>
export type ActionErrorSignal = Extract<ParsedSignal, { kind: 'actionError' }>
export type TableWindowSignal = Extract<ParsedSignal, { kind: 'tableWindow' }>
export type TableWindowRefusedSignal = Extract<
  ParsedSignal,
  { kind: 'tableWindowRefused' }
>
export type TableViewportFrozenSignal = Extract<
  ParsedSignal,
  { kind: 'tableViewportFrozen' }
>
export type TableViewportDeltaSignal = Extract<
  ParsedSignal,
  { kind: 'tableViewportDelta' }
>
export type TableViewportCountSignal = Extract<
  ParsedSignal,
  { kind: 'tableViewportCount' }
>

export type TableFacetCountsSignal = Extract<
  ParsedSignal,
  { kind: 'tableFacetCounts' }
>
export type TableViewportAppendSignal = Extract<
  ParsedSignal,
  { kind: 'tableViewportAppend' }
>
export type TableViewportOwnCreateSignal = Extract<
  ParsedSignal,
  { kind: 'tableViewportOwnCreate' }
>
export type TableViewportAnnounceSignal = Extract<
  ParsedSignal,
  { kind: 'tableViewportAnnounce' }
>
export type TableViewportUnannounceSignal = Extract<
  ParsedSignal,
  { kind: 'tableViewportUnannounce' }
>
export type TableProgressSignal = Extract<
  ParsedSignal,
  { kind: 'tableProgress' }
>
export type TableBulkReportSignal = Extract<
  ParsedSignal,
  { kind: 'tableBulkReport' }
>
export type ProjectSignal = Extract<ParsedSignal, { kind: 'project' }>
export type UnknownSignal = Extract<ParsedSignal, { kind: 'unknown' }>

/**
 * A frame that failed the parse boundary. The connection survives every
 * failure — the server is authoritative and a bad frame is reported, never
 * fatal client-side.
 */
export type ParseFailure =
  | { kind: 'non-text-frame' }
  | { kind: 'malformed-json'; raw: string }
  | { kind: 'invalid-envelope'; message: string }
  | { kind: 'invalid-signal-data'; type: string; message: string }

export type ParseResult =
  { ok: true; signal: ParsedSignal } | { ok: false; failure: ParseFailure }

/**
 * Parse one raw WebSocket frame into a typed signal.
 *
 * Framework signal types (`handshake`, `protected_mode`, `hilos_session_rotate`,
 * `connection_move`, `action_success`, `action_error`) are
 * owned by the core and parse to their own kind ahead of any project schema —
 * the two action replies surfacing the envelope's `requestId` for correlation.
 * A `type` with a
 * project schema validates against it and parses as `kind: 'project'`. Unknown
 * signal `type` values parse successfully as `kind: 'unknown'` — tolerated and
 * observable; only frames violating the envelope contract or a declared schema
 * come back as failures.
 *
 * @param raw The raw frame payload off the socket.
 * @param projectSchemas Project-declared concrete signal schemas by `type`.
 */
export function parseSignal(
  raw: unknown,
  projectSchemas?: ProjectSignalSchemas,
): ParseResult {
  if (typeof raw !== 'string') {
    return { ok: false, failure: { kind: 'non-text-frame' } }
  }

  let json: unknown
  try {
    json = JSON.parse(raw)
  } catch {
    return { ok: false, failure: { kind: 'malformed-json', raw } }
  }

  return parseSignalValue(json, projectSchemas)
}

/**
 * Narrow a decoded frame through the same envelope and concrete schemas as text.
 * Transport wrappers are never domain signals, including inside another delivery.
 *
 * @param value A decoded inner frame or bare envelope.
 * @param projectSchemas Project-declared concrete signal schemas by `type`.
 */
export function parseSignalValue(
  value: unknown,
  projectSchemas?: ProjectSignalSchemas,
): ParseResult {
  const envelope = signalEnvelopeSchema.safeParse(value)
  if (!envelope.success) {
    return {
      ok: false,
      failure: { kind: 'invalid-envelope', message: envelope.error.message },
    }
  }

  switch (envelope.data.type) {
    case SIGNAL_TYPE_SIGNAL_BATCH:
      return {
        ok: false,
        failure: {
          kind: 'invalid-signal-data',
          type: SIGNAL_TYPE_SIGNAL_BATCH,
          message: 'A signal batch cannot be used as an inner signal.',
        },
      }
    case SIGNAL_TYPE_PAGE_RESUBSCRIBE: {
      const data = pageResubscribeSignalDataSchema.safeParse(envelope.data.data)
      if (!data.success) {
        return {
          ok: false,
          failure: {
            kind: 'invalid-signal-data',
            type: SIGNAL_TYPE_PAGE_RESUBSCRIBE,
            message: data.error.message,
          },
        }
      }
      return {
        ok: true,
        signal: {
          kind: 'pageResubscribe',
          data: data.data,
          envelope: envelope.data,
        },
      }
    }
    case SIGNAL_TYPE_HANDSHAKE: {
      const data = handshakeSignalDataSchema.safeParse(envelope.data.data)
      if (!data.success) {
        return {
          ok: false,
          failure: {
            kind: 'invalid-signal-data',
            type: SIGNAL_TYPE_HANDSHAKE,
            message: data.error.message,
          },
        }
      }

      return {
        ok: true,
        signal: {
          kind: 'handshake',
          build: data.data.build,
          sessionCookieName: data.data.sessionCookieName,
          sessionCookieDomain: data.data.sessionCookieDomain ?? undefined,
          projectTimeZone: data.data.projectTimeZone,
          analyticsEnabled: data.data.analyticsEnabled === true,
          protectedMode: toProtectedModeStatus(data.data.protectedMode),
          envelope: envelope.data,
        },
      }
    }

    case SIGNAL_TYPE_SESSION_ROTATE: {
      // Rejected rather than tolerated, for the same reason as the protected-mode push:
      // this frame IS the message. A rotation nobody can read is a session about to be
      // lost, and saying so as a parse failure is how that becomes visible instead of
      // silent.
      const data = sessionRotateSignalDataSchema.safeParse(envelope.data.data)
      if (!data.success) {
        return {
          ok: false,
          failure: {
            kind: 'invalid-signal-data',
            type: SIGNAL_TYPE_SESSION_ROTATE,
            message: data.error.message,
          },
        }
      }

      return {
        ok: true,
        signal: {
          kind: 'sessionRotate',
          ticket: data.data.ticket,
          envelope: envelope.data,
        },
      }
    }

    case SIGNAL_TYPE_CONNECTION_MOVE: {
      // Rejected like the rotation above: this frame IS the message, and a limit made up
      // here would hide a server that sent none. The socket stays open either way.
      const data = connectionMoveSignalDataSchema.safeParse(envelope.data.data)
      if (!data.success) {
        return {
          ok: false,
          failure: {
            kind: 'invalid-signal-data',
            type: SIGNAL_TYPE_CONNECTION_MOVE,
            message: data.error.message,
          },
        }
      }

      return {
        ok: true,
        signal: {
          kind: 'connectionMove',
          waitMs: data.data.waitMs,
          envelope: envelope.data,
        },
      }
    }

    case SIGNAL_TYPE_PROTECTED_MODE: {
      // Unlike the welcome's tolerated block, this frame IS the message: one that
      // cannot be read would leave the client guessing whether it is frozen, so it
      // is rejected outright and the state stays whatever the client last knew.
      const data = protectedModeBlockSchema.safeParse(envelope.data.data)
      if (!data.success) {
        return {
          ok: false,
          failure: {
            kind: 'invalid-signal-data',
            type: SIGNAL_TYPE_PROTECTED_MODE,
            message: data.error.message,
          },
        }
      }

      return {
        ok: true,
        signal: {
          kind: 'protectedMode',
          state: toProtectedModeStatus(data.data),
          envelope: envelope.data,
        },
      }
    }

    case SIGNAL_TYPE_RT_STALENESS: {
      // Read exactly as the freeze above is: the frame IS the message, and one that
      // cannot be read would leave the client showing the wrong answer about how old
      // its data is - so it is rejected and the state stays whatever was last known.
      const data = rtStalenessBlockSchema.safeParse(envelope.data.data)
      if (!data.success) {
        return {
          ok: false,
          failure: {
            kind: 'invalid-signal-data',
            type: SIGNAL_TYPE_RT_STALENESS,
            message: data.error.message,
          },
        }
      }

      return {
        ok: true,
        signal: {
          kind: 'rtStaleness',
          state: toRtStalenessStatus(data.data),
          envelope: envelope.data,
        },
      }
    }

    case SIGNAL_TYPE_ACTION_SUCCESS: {
      const data = actionSuccessSignalDataSchema.safeParse(envelope.data.data)
      if (!data.success) {
        return {
          ok: false,
          failure: {
            kind: 'invalid-signal-data',
            type: SIGNAL_TYPE_ACTION_SUCCESS,
            message: data.error.message,
          },
        }
      }

      return {
        ok: true,
        signal: {
          kind: 'actionSuccess',
          action: data.data.action,
          message: data.data.message,
          reply: data.data.reply,
          requestId: envelope.data.requestId,
          envelope: envelope.data,
        },
      }
    }

    case SIGNAL_TYPE_ACTION_ERROR: {
      const data = actionErrorSignalDataSchema.safeParse(envelope.data.data)
      if (!data.success) {
        return {
          ok: false,
          failure: {
            kind: 'invalid-signal-data',
            type: SIGNAL_TYPE_ACTION_ERROR,
            message: data.error.message,
          },
        }
      }

      return {
        ok: true,
        signal: {
          kind: 'actionError',
          action: data.data.action,
          reason: data.data.reason,
          errorCode: data.data.errorCode,
          errorType: data.data.errorType,
          errorDetail: data.data.errorDetail,
          requestId: envelope.data.requestId,
          envelope: envelope.data,
        },
      }
    }

    case SIGNAL_TYPE_TABLE_WINDOW: {
      const data = tableWindowSignalDataSchema.safeParse(envelope.data.data)
      if (!data.success) {
        return {
          ok: false,
          failure: {
            kind: 'invalid-signal-data',
            type: SIGNAL_TYPE_TABLE_WINDOW,
            message: data.error.message,
          },
        }
      }

      return {
        ok: true,
        signal: {
          kind: 'tableWindow',
          data: data.data,
          envelope: envelope.data,
        },
      }
    }

    case SIGNAL_TYPE_TABLE_WINDOW_REFUSED: {
      const data = tableWindowRefusedSignalDataSchema.safeParse(
        envelope.data.data,
      )
      if (!data.success) {
        return {
          ok: false,
          failure: {
            kind: 'invalid-signal-data',
            type: SIGNAL_TYPE_TABLE_WINDOW_REFUSED,
            message: data.error.message,
          },
        }
      }

      return {
        ok: true,
        signal: {
          kind: 'tableWindowRefused',
          data: data.data,
          envelope: envelope.data,
        },
      }
    }

    case SIGNAL_TYPE_TABLE_VIEWPORT_FROZEN: {
      const data = tableViewportFrozenSignalDataSchema.safeParse(
        envelope.data.data,
      )
      if (!data.success) {
        return {
          ok: false,
          failure: {
            kind: 'invalid-signal-data',
            type: SIGNAL_TYPE_TABLE_VIEWPORT_FROZEN,
            message: data.error.message,
          },
        }
      }

      return {
        ok: true,
        signal: {
          kind: 'tableViewportFrozen',
          data: data.data,
          envelope: envelope.data,
        },
      }
    }

    case SIGNAL_TYPE_TABLE_VIEWPORT_DELTA: {
      const data = tableViewportDeltaSignalDataSchema.safeParse(
        envelope.data.data,
      )
      if (!data.success) {
        return {
          ok: false,
          failure: {
            kind: 'invalid-signal-data',
            type: SIGNAL_TYPE_TABLE_VIEWPORT_DELTA,
            message: data.error.message,
          },
        }
      }

      return {
        ok: true,
        signal: {
          kind: 'tableViewportDelta',
          data: data.data,
          envelope: envelope.data,
        },
      }
    }

    case SIGNAL_TYPE_TABLE_VIEWPORT_COUNT: {
      const data = tableViewportCountSignalDataSchema.safeParse(
        envelope.data.data,
      )
      if (!data.success) {
        return {
          ok: false,
          failure: {
            kind: 'invalid-signal-data',
            type: SIGNAL_TYPE_TABLE_VIEWPORT_COUNT,
            message: data.error.message,
          },
        }
      }

      return {
        ok: true,
        signal: {
          kind: 'tableViewportCount',
          data: data.data,
          envelope: envelope.data,
        },
      }
    }

    case SIGNAL_TYPE_TABLE_FACET_COUNTS: {
      const data = tableFacetCountsSignalDataSchema.safeParse(
        envelope.data.data,
      )
      if (!data.success) {
        return {
          ok: false,
          failure: {
            kind: 'invalid-signal-data',
            type: SIGNAL_TYPE_TABLE_FACET_COUNTS,
            message: data.error.message,
          },
        }
      }

      return {
        ok: true,
        signal: {
          kind: 'tableFacetCounts',
          data: data.data,
          envelope: envelope.data,
        },
      }
    }

    case SIGNAL_TYPE_TABLE_VIEWPORT_ANNOUNCE: {
      const data = tableViewportAnnounceSignalDataSchema.safeParse(
        envelope.data.data,
      )
      if (!data.success) {
        return {
          ok: false,
          failure: {
            kind: 'invalid-signal-data',
            type: SIGNAL_TYPE_TABLE_VIEWPORT_ANNOUNCE,
            message: data.error.message,
          },
        }
      }

      return {
        ok: true,
        signal: {
          kind: 'tableViewportAnnounce',
          data: data.data,
          envelope: envelope.data,
        },
      }
    }

    case SIGNAL_TYPE_TABLE_VIEWPORT_UNANNOUNCE: {
      const data = tableViewportUnannounceSignalDataSchema.safeParse(
        envelope.data.data,
      )
      if (!data.success) {
        return {
          ok: false,
          failure: {
            kind: 'invalid-signal-data',
            type: SIGNAL_TYPE_TABLE_VIEWPORT_UNANNOUNCE,
            message: data.error.message,
          },
        }
      }

      return {
        ok: true,
        signal: {
          kind: 'tableViewportUnannounce',
          data: data.data,
          envelope: envelope.data,
        },
      }
    }

    case SIGNAL_TYPE_TABLE_PROGRESS: {
      const data = tableProgressSignalDataSchema.safeParse(envelope.data.data)
      if (!data.success) {
        return {
          ok: false,
          failure: {
            kind: 'invalid-signal-data',
            type: SIGNAL_TYPE_TABLE_PROGRESS,
            message: data.error.message,
          },
        }
      }

      return {
        ok: true,
        signal: {
          kind: 'tableProgress',
          data: data.data,
          envelope: envelope.data,
        },
      }
    }

    case SIGNAL_TYPE_TABLE_BULK_REPORT: {
      const data = tableBulkReportSignalDataSchema.safeParse(envelope.data.data)
      if (!data.success) {
        return {
          ok: false,
          failure: {
            kind: 'invalid-signal-data',
            type: SIGNAL_TYPE_TABLE_BULK_REPORT,
            message: data.error.message,
          },
        }
      }

      return {
        ok: true,
        signal: {
          kind: 'tableBulkReport',
          data: data.data,
          envelope: envelope.data,
        },
      }
    }

    case SIGNAL_TYPE_TABLE_VIEWPORT_APPEND: {
      const data = tableViewportAppendSignalDataSchema.safeParse(
        envelope.data.data,
      )
      if (!data.success) {
        return {
          ok: false,
          failure: {
            kind: 'invalid-signal-data',
            type: SIGNAL_TYPE_TABLE_VIEWPORT_APPEND,
            message: data.error.message,
          },
        }
      }

      return {
        ok: true,
        signal: {
          kind: 'tableViewportAppend',
          data: data.data,
          envelope: envelope.data,
        },
      }
    }

    case SIGNAL_TYPE_TABLE_VIEWPORT_OWN_CREATE: {
      const data = tableViewportOwnCreateSignalDataSchema.safeParse(
        envelope.data.data,
      )
      if (!data.success) {
        return {
          ok: false,
          failure: {
            kind: 'invalid-signal-data',
            type: SIGNAL_TYPE_TABLE_VIEWPORT_OWN_CREATE,
            message: data.error.message,
          },
        }
      }

      return {
        ok: true,
        signal: {
          kind: 'tableViewportOwnCreate',
          data: data.data,
          envelope: envelope.data,
        },
      }
    }

    default: {
      const schema = projectSchemas?.[envelope.data.type]
      if (schema) {
        const data = schema.safeParse(envelope.data.data)
        if (!data.success) {
          return {
            ok: false,
            failure: {
              kind: 'invalid-signal-data',
              type: envelope.data.type,
              message: data.error.message,
            },
          }
        }

        return {
          ok: true,
          signal: {
            kind: 'project',
            type: envelope.data.type,
            data: data.data,
            envelope: envelope.data,
          },
        }
      }

      return {
        ok: true,
        signal: {
          kind: 'unknown',
          type: envelope.data.type,
          envelope: envelope.data,
        },
      }
    }
  }
}
