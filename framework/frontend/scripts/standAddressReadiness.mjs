import https from 'node:https'

import { standAddresses } from './standAddresses.mjs'
import {
  READY_TIMEOUT_MS,
  probeStatic,
  probeWebSocketUpgrade,
  waitUntilReady,
} from './standReady.mjs'

/**
 * Wait until every address declared by the e2e runner serves the built frontend
 * and answers the WebSocket upgrade through `/ws`.
 *
 * Uses one plain Node `https.Agent` tolerating the stand's self-signed
 * certificate and one shared readiness deadline across the primary and
 * additional addresses in declared order.
 *
 * @returns {Promise<void>}
 */
export async function waitForStandAddresses() {
  const { primary, additional } = standAddresses()
  const agent = new https.Agent({ rejectUnauthorized: false })
  const deadline = Date.now() + READY_TIMEOUT_MS

  for (const address of [primary, ...additional]) {
    await waitUntilReady(`App at ${address}`, deadline, () =>
      probeStatic(address, agent),
    )
    await waitUntilReady(`WebSocket at ${address}/ws`, deadline, () =>
      probeWebSocketUpgrade(address, agent),
    )
  }
}
