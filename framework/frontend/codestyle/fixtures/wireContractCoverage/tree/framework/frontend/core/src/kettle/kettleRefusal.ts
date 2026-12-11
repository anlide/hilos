import type { HilosConnection } from '../connection/HilosConnection.js'

/** No registry knows it: the listener below is its one declaration, and a React test covers it. */
const KETTLE_EMPTY_SIGNAL = 'kettle_empty'

/** No sample and no test names it. */
const KETTLE_REFUSED_SIGNAL = 'kettle_refused'

export function watchKettle(connection: HilosConnection, seen: string[]): void {
  connection.on('unknownSignal', (signal) => {
    if (signal.type === KETTLE_REFUSED_SIGNAL) seen.push(signal.type)
    if (KETTLE_EMPTY_SIGNAL === signal.type) seen.push(signal.type)
  })
}
