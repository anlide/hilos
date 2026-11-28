import type { Page } from '@playwright/test'
import { watchSocketFrames } from './socket.js'

/** One handshake response, retaining the tab language as sent and its text. */
export interface TabLanguageFrameLog {
  socket: number
  tabLanguage: unknown
  raw: string
}

/**
 * Observe handshake tab languages before navigation, including later sockets.
 * A malformed handshake stays in the log so an assertion cannot overlook it.
 */
export function watchTabLanguages(page: Page): TabLanguageFrameLog[] {
  const frames: TabLanguageFrameLog[] = []
  watchSocketFrames(page, (frame) => {
    if (frame.raw === undefined) return
    const wire = frame.wire
    if (wire === null || typeof wire !== 'object' || !('type' in wire)) {
      if (wire !== undefined) return
      if (frame.raw.match(/"type"\s*:\s*"handshake_response"/)) {
        frames.push({
          socket: frame.socket,
          tabLanguage: undefined,
          raw: frame.raw,
        })
      }
      return
    }
    if (wire.type === 'handshake_response') {
      // The response object is the signal's data. Its tabLanguage is on
      // that object's own data section, beside the other handshake fields.
      const payload = 'data' in wire ? wire.data : undefined
      const section =
        payload !== null &&
        typeof payload === 'object' &&
        'data' in payload &&
        payload.data !== null &&
        typeof payload.data === 'object'
          ? payload.data
          : undefined
      const tabLanguage =
        section !== undefined && 'tabLanguage' in section
          ? section.tabLanguage
          : undefined
      frames.push({
        socket: frame.socket,
        tabLanguage,
        raw: frame.raw,
      })
    }
  })
  return frames
}
