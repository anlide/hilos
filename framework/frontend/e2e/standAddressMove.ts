import https from 'node:https'
import type { Browser, Page } from '@playwright/test'

import { standAddresses } from '../scripts/standAddresses.mjs'
import { standAddressMoveControl } from '../scripts/standAddressMove.mjs'
import {
  READY_TIMEOUT_MS,
  probeStatic,
  probeWebSocketUpgrade,
  waitUntilReady,
} from '../scripts/standReady.mjs'
import { cleanupFixtures } from './cleanupFixtures.js'
import { openFirstPage } from './page.js'

/** The stand's move to another primary address, as a scenario makes it. */
export interface AddressMove {
  /**
   * Bring the stand to its own addresses, whatever an earlier move left: the state
   * every scenario starts from. The fixture calls it before the test.
   */
  prepare(): Promise<void>
  /**
   * Move the stand: another of its addresses becomes the primary one, and the
   * former primary stays an address of the installation. The daemon restarts, so
   * every open page loses its socket.
   *
   * @returns The new primary address and the former one, both origins.
   */
  move(): Promise<{ primary: string; former: string }>
}

/**
 * A test that moves the stand's primary address, with the stand back on its own
 * addresses before the test and after it, a failed or timed-out one included. Only
 * a run started by the address-move cycle has the channel to the host this takes.
 *
 * @param fixtures The test's own fixtures.
 * @param fixtures.browser The test's browser, which the ready stand is opened in first.
 * @param fixtures.page The test's page, alive until the stand is back.
 * @param use Hands the move to the test.
 * @throws {Error} When the stand is not on the addresses an operation should leave.
 */
export async function addressMoveFixtures(
  { browser, page }: { browser: Browser; page: Page },
  use: (addressMove: AddressMove) => Promise<void>,
): Promise<void> {
  const control = standAddressMoveControl()
  const own = standAddresses().primary

  const restore = async () => {
    const { origins } = await control.request('restore')
    if (origins[0] !== own) {
      throw new Error(
        `the restored stand has the primary address ${origins[0]} instead of ${own}`,
      )
    }
  }
  const addressMove: AddressMove = {
    async prepare() {
      await restore()
      await addressReady(browser, own)
    },
    async move() {
      const [primary] = (await control.request('move')).origins
      if (primary === undefined || primary === own) {
        throw new Error(`the moved stand still has the primary address ${own}`)
      }
      await addressReady(browser, primary)

      return { primary, former: own }
    },
  }

  await cleanupFixtures({ page }, async (cleanup) => {
    cleanup.defer(restore)
    await addressMove.prepare()
    await use(addressMove)
  })
}

/**
 * Wait until an address serves the built frontend, leads a socket to the daemon
 * and answers a page. The last is what a scenario needs: a recreated daemon takes
 * sockets seconds before its agents are up, and holds every frame for them till then.
 *
 * @param browser The browser to open the page in; its own contexts are left alone.
 * @param address The origin to ask.
 */
async function addressReady(browser: Browser, address: string): Promise<void> {
  const agent = new https.Agent({ rejectUnauthorized: false })
  const deadline = Date.now() + READY_TIMEOUT_MS
  await waitUntilReady(`App at ${address}`, deadline, () =>
    probeStatic(address, agent),
  )
  await waitUntilReady(`WebSocket at ${address}/ws`, deadline, () =>
    probeWebSocketUpgrade(address, agent),
  )

  const context = await browser.newContext({ ignoreHTTPSErrors: true })
  try {
    await openFirstPage(await context.newPage(), address)
  } finally {
    await context.close()
  }
}
