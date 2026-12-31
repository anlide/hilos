import { randomUUID } from 'node:crypto'
import type { Page } from '@playwright/test'

import { expect, test as base } from '../../test.js'
import {
  PAGE_ADMIN_PRODUCT,
  PAGE_ADMIN_PRODUCT_STOCK,
} from '../../../../frontend/src/pages/keys.js'
import {
  SIGNAL_TYPE_PAGE_MOVED,
  SIGNAL_TYPE_PAGE_RESPONSE,
  SIGNAL_TYPE_PAGE_SUBSCRIBE,
  SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR,
} from '../../../../../../framework/frontend/core/src/protocol/constants.js'
import {
  cleanupFixtures,
  clusterCommandChannel,
  clusterPlacementNode,
  deliveryObject,
  expectPageReady,
  gotoPage,
  navigateByHistory,
  PAGE_READY,
  readClusterBrowserStand,
  sessionToken,
  type DeliveryFrameLog,
  type TestCleanupScope,
} from '../../../../../../framework/frontend/e2e/index.js'
import {
  createClusterPageGate,
  pageGateSessionHash,
} from '../../../../../../framework/frontend/scripts/clusterPageGate.mjs'
import {
  markCatalogWindow,
  openCatalogAdmin,
  productStockRow,
  stockFailoverFixture,
  watchCatalogPage,
} from '../catalog.js'

// spec-owner: demo — the shop's product Stock page and seeded warehouse row.

const test = base.extend<{ cleanup: TestCleanupScope }>({
  cleanup: cleanupFixtures,
})
const stand = readClusterBrowserStand()
const { productId, warehouseId, seededUnits } = stockFailoverFixture
const overviewPath = `/hilos/product/${productId}`
const stockPath = `${overviewPath}/stock`

// The administrator's session cookie and sign-in traffic stay out of traces.
test.use({ trace: 'off' })

function stockLink(page: Page) {
  return page
    .getByTestId(`hilos-page-tab-${PAGE_ADMIN_PRODUCT_STOCK}`)
    .and(page.getByRole('link', { name: 'Stock', exact: true }))
}

async function expectStock(page: Page) {
  await expect(page).toHaveURL(stockPath)
  await expect(
    productStockRow(page, warehouseId).getByRole('cell', {
      name: String(seededUnits),
      exact: true,
    }),
  ).toBeVisible()
}

/** Match the page's answers on the socket and after the tracked opening. */
function stockReplies(
  delivery: DeliveryFrameLog,
  socket: number | undefined,
  since: number,
) {
  return delivery.packets
    .filter((packet) => packet.socket === socket && packet.at >= since)
    .flatMap(({ at, frames }) =>
      frames.flatMap(({ wire }) => {
        const { type, data } = deliveryObject(wire)
        return deliveryObject(data).page === PAGE_ADMIN_PRODUCT_STOCK &&
          (type === SIGNAL_TYPE_PAGE_RESPONSE ||
            type === SIGNAL_TYPE_PAGE_SUBSCRIPTION_ERROR ||
            type === SIGNAL_TYPE_PAGE_MOVED)
          ? [{ type, at }]
          : []
      }),
    )
}

test('the page gate holds only the selected tab and releases its Stock response', async ({
  browser,
  cleanup,
}) => {
  const nodeId = await clusterPlacementNode(expect, stand, 'products_library')
  const master = nodeId === stand.leader ? stand.follower : stand.leader
  const first = await openCatalogAdmin(browser, stand, master, cleanup)
  const firstStayedConnected = await markCatalogWindow(first)
  await navigateByHistory(expect, first.page, overviewPath, PAGE_READY)
  await firstStayedConnected()

  const target = {
    token: randomUUID(),
    page: PAGE_ADMIN_PRODUCT_STOCK,
    kind: SIGNAL_TYPE_PAGE_SUBSCRIBE,
    nodeId,
  } as const
  const gate = createClusterPageGate(
    clusterCommandChannel(stand, master),
    target,
  )
  cleanup.defer(gate.cancel)
  const sessionHash = pageGateSessionHash(
    await sessionToken(first.page, stand.baseURL),
  )
  await cleanup.run(() => gate.arm(sessionHash))

  const second = await watchCatalogPage(
    await first.page.context().newPage(),
    stand,
    master,
    cleanup,
  )
  await gotoPage(expect, second.page, overviewPath)
  const secondStayedConnected = await markCatalogWindow(second)
  const secondSocket = second.delivery.connections.at(-1)?.socket
  expect(
    pageGateSessionHash(await sessionToken(second.page, stand.baseURL)) ===
      sessionHash,
    'Both tabs use the session selected at arm',
  ).toBe(true)

  const readSecondStock = async () => {
    const since = performance.now()
    await stockLink(second.page).click()
    await expect
      .poll(() => stockReplies(second.delivery, secondSocket, since)[0]?.type)
      .toBe(SIGNAL_TYPE_PAGE_RESPONSE)
    await expectStock(second.page)
    await secondStayedConnected()
  }

  await test.step('the second tab opens Stock while the gate is armed', async () => {
    await readSecondStock()
    expect(await gate.status()).toMatchObject({ phase: 'armed' })
    await second.page
      .getByTestId(`hilos-page-tab-${PAGE_ADMIN_PRODUCT}`)
      .and(second.page.getByRole('link', { name: 'Overview', exact: true }))
      .click()
    await expect(second.page).toHaveURL(overviewPath)
    await expectPageReady(expect, second.page)
  })

  const sentBeforeStock = first.delivery.sent.length
  const originalSocket = first.delivery.connections.at(-1)?.socket
  const openings = () =>
    first.delivery.sent
      .slice(sentBeforeStock)
      .flatMap(({ wire, socket, at }) => {
        const { type, page } = deliveryObject(wire)
        return type === target.kind && page === target.page
          ? [{ socket, at }]
          : []
      })

  await stockLink(first.page).click()
  await expect.poll(async () => (await gate.status()).phase).toBe('held')
  const [opening] = openings()
  expect(openings()).toEqual([
    { socket: originalSocket, at: expect.any(Number) },
  ])
  const replies = () => stockReplies(first.delivery, opening.socket, opening.at)
  const held = await gate.status()
  expect(held).toMatchObject({
    ...target,
    phase: 'held',
    deliveryId: expect.any(String),
  })

  await test.step('the second tab reads Stock while the first opening is held', async () => {
    await readSecondStock()
    expect(await gate.status()).toEqual(held)
    expect(replies(), 'The held Stock opening has no answer yet').toEqual([])
  })

  await test.step('release returns a normal Stock response on the original connection', async () => {
    const releaseStarted = performance.now()
    expect(await cleanup.run(gate.release)).toEqual({
      ...held,
      phase: 'released',
    })
    await expectStock(first.page)
    await firstStayedConnected()
    expect(openings()).toEqual([opening])
    const answers = replies()
    expect(answers.map(({ type }) => type)).toEqual([SIGNAL_TYPE_PAGE_RESPONSE])
    const [answer] = answers
    expect(answer?.at).toBeGreaterThanOrEqual(releaseStarted)
  })
})
