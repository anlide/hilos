import { randomUUID } from 'node:crypto'

import type { Browser, Locator, Page, TestInfo } from '@playwright/test'

import { expect } from '../test.js'
import {
  activeClusterAgents,
  clickSubmit,
  clusterCommandChannel,
  clusterPlacementNode,
  deliveryObject,
  expectClusterLeaderUnchanged,
  expectClusterSingleAgents,
  expectDocumentUnchanged,
  gotoPage,
  grantAdminToSelf,
  inspectClusterNode,
  markDocument,
  newClusterMasterPage,
  prepareSubmit,
  trackedActionReplies,
  typeInto,
  watchClusterMasterUpgrades,
  watchDeliveryFrames,
  type ClusterBrowserStand,
  type ClusterInspection,
  type TestCleanup,
  type TestCleanupScope,
} from '../../../../../framework/frontend/e2e/index.js'

export const productsAgent = 'products_library'

// The failover phases use a seeded stock row separate from the catalog edit.
export const stockFailoverFixture = {
  agentId: 'stock_library',
  productId: 18,
  warehouseId: 1,
  seededUnits: 24,
  unitsBeforeLoss: 25,
  unitsAfterLoss: 26,
  seededTotals: { productCount: 19, unitCount: 546 },
  totalsBeforeLoss: { productCount: 19, unitCount: 547 },
  totalsAfterLoss: { productCount: 19, unitCount: 548 },
  unchangedWarehouses: [
    { id: 2, totals: { productCount: 16, unitCount: 361 } },
    { id: 3, totals: { productCount: 11, unitCount: 174 } },
  ],
}

/** Take one started copy of each stock reader and writer on different workers. */
export async function inspectCatalogLibraryWorkers(
  stand: ClusterBrowserStand,
  leader: ClusterInspection,
) {
  const stockAgent = stockFailoverFixture.agentId
  await expectClusterSingleAgents(expect, stand, [productsAgent, stockAgent])
  const productsNode = await clusterPlacementNode(expect, stand, productsAgent)
  const stockNode = await clusterPlacementNode(expect, stand, stockAgent)
  expect(stand.slaves).toContain(productsNode)
  expect(stand.slaves).toContain(stockNode)
  expect(productsNode, 'Products and Stock are on separate workers').not.toBe(
    stockNode,
  )
  await expectClusterLeaderUnchanged(expect, stand, leader)
  return { productsNode, stockNode }
}

/** Separate Products from Stock before opening any catalog windows. */
export async function prepareCatalogLibraryWorkers(
  stand: ClusterBrowserStand,
  leader: ClusterInspection,
  cleanup: TestCleanupScope,
  info: TestInfo,
) {
  const stockAgent = stockFailoverFixture.agentId
  await expectClusterSingleAgents(expect, stand, [productsAgent, stockAgent])
  const initialProductsNode = await clusterPlacementNode(
    expect,
    stand,
    productsAgent,
  )
  const stockNode = await clusterPlacementNode(expect, stand, stockAgent)
  if (initialProductsNode !== stockNode)
    return inspectCatalogLibraryWorkers(stand, leader)

  const command = clusterCommandChannel(stand, stand.leader)
  const probePrefix = `catalog-placement-${randomUUID()}`
  const probes = new Map<
    string,
    { agentType: string; agentIndex: string; cancelAccepted: boolean }
  >()
  const clearProbes = async () => {
    const results = await Promise.allSettled(
      [...probes].map(async ([agentId, probe]) => {
        const { agentType, agentIndex } = probe
        if (!probe.cancelAccepted) {
          try {
            await command('test:cluster:agent:cancel', {
              agentType,
              agentIndex,
            })
            probe.cancelAccepted = true
          } catch (error) {
            // A lost place reply may leave either a placement or no record.
            if (
              !(error instanceof Error) ||
              error.message !==
                'test:cluster:agent:cancel failed: No placement to cancel'
            )
              throw error
          }
        }

        // Inspect's working rows hide the cancellation before the host acks it.
        // The complete snapshot keeps that host until the stop is settled.
        await expect
          .poll(
            async () => {
              const view = await inspectClusterNode(stand, stand.leader)
              const snapshot = view.placementSnapshot
              const record = snapshot?.records.find(
                (row) =>
                  row.agentType === agentType && row.agentIndex === agentIndex,
              )
              const liveNodes = Object.entries(stand.nodeLogs)
                .filter(
                  ([, path]) => activeClusterAgents(path, [agentId]).length > 0,
                )
                .map(([node]) => node)
              return {
                leader: view.leaderId,
                term: view.term,
                snapshotLeader: snapshot?.leaderNodeId,
                snapshotTerm: snapshot?.term,
                liveNodes,
                record,
                released:
                  !view.placements.some((row) => row.agentId === agentId) &&
                  (record === undefined
                    ? !probe.cancelAccepted
                    : record.state === 'stopped' && record.nodeId === null),
              }
            },
            {
              message: `Catalog probe ${agentId} stopped and released its placement`,
            },
          )
          .toMatchObject({
            leader: stand.leader,
            term: leader.term,
            snapshotLeader: stand.leader,
            snapshotTerm: leader.term,
            liveNodes: [],
            released: true,
          })
        probes.delete(agentId)
      }),
    )
    const failures = results.flatMap((result) =>
      result.status === 'rejected' ? [result.reason] : [],
    )
    if (failures.length > 0) {
      throw new AggregateError(
        failures,
        'Catalog placement probes could not be canceled',
      )
    }
  }
  cleanup.defer(clearProbes)

  const slotLead = async () => {
    const view = await inspectClusterNode(stand, stand.leader)
    await expectClusterLeaderUnchanged(expect, stand, leader)
    return view.placements
      .filter(({ state }) => state === 'started' || state === 'placing')
      .reduce((lead, { nodeId }) => lead + (nodeId === stockNode ? 1 : -1), 0)
  }
  const placeProbe = async (agentType: string) => {
    const agentIndex = `${probePrefix}-${probes.size}`
    const agentId = `${agentType}:${agentIndex}`
    probes.set(agentId, { agentType, agentIndex, cancelAccepted: false })
    await command('test:cluster:agent:place', { agentType, agentIndex })
    await expect
      .poll(async () => {
        const view = await inspectClusterNode(stand, stand.leader)
        return view.placements.filter((row) => row.agentId === agentId)
      })
      .toMatchObject([{ state: 'started' }])
  }

  await cleanup.run(async () => {
    // Restart ranks workers with the Products slot removed. A tie favors the
    // first ID. Ballast adds RAM load, and fleet probes balance slot usage.
    const requiredLead = stockNode === [...stand.slaves].sort()[0] ? 2 : 1
    let lead = await slotLead()
    for (let ballast = 0; lead < requiredLead && ballast < 3; ballast++) {
      for (let missingSlots = -lead; missingSlots > 0; missingSlots--)
        await placeProbe('hilos_probe_fleet')
      await placeProbe('hilos_probe_ballast')
      lead = await slotLead()
    }
    expect(
      lead,
      'The stock host has enough load to move Products',
    ).toBeGreaterThanOrEqual(requiredLead)

    const restart = await command('agent:restart', {
      agentType: productsAgent,
      agentIndex: null,
      nodeId: initialProductsNode,
    })
    await info.attach('products-library-restart.json', {
      body: JSON.stringify({
        productsNode: initialProductsNode,
        stockNode,
        restart,
      }),
      contentType: 'application/json',
    })
    await expectClusterSingleAgents(expect, stand, [productsAgent, stockAgent])
    await clearProbes()
  })

  const placement = await inspectCatalogLibraryWorkers(stand, leader)
  expect(placement.stockNode).toBe(stockNode)
  return placement
}

/** Observe the selected master and physical sockets from before the first navigation. */
export async function watchCatalogPage(
  page: Page,
  stand: ClusterBrowserStand,
  master: string,
  cleanup: TestCleanup,
) {
  const delivery = watchDeliveryFrames(page)
  cleanup.defer(delivery.stop)
  const upgrades = await watchClusterMasterUpgrades(expect, page, stand, master)
  cleanup.defer(upgrades.stop)
  return { page, delivery, upgrades }
}

type CatalogPage = Awaited<ReturnType<typeof watchCatalogPage>>

/** Open an independent administrator on the selected master. */
export async function openCatalogAdmin(
  browser: Browser,
  stand: ClusterBrowserStand,
  master: string,
  cleanup: TestCleanup,
  screenshot?: { info: TestInfo; name: string },
) {
  const page = await newClusterMasterPage(browser, stand, master)
  cleanup.defer(() => page.context().close())
  if (screenshot) {
    cleanup.defer(async () =>
      screenshot.info.attach(screenshot.name, {
        body: await page.screenshot(),
        contentType: 'image/png',
      }),
    )
  }
  const admin = await watchCatalogPage(page, stand, master, cleanup)
  const userId = await grantAdminToSelf(expect, page)
  await admin.upgrades.assert()
  return { ...admin, userId }
}

/** Bookmark a subscribed window, then check the same live socket after delivery. */
export async function markCatalogWindow({
  page,
  delivery,
  upgrades,
}: CatalogPage) {
  await markDocument(page)
  await upgrades.assert()
  const original = delivery.connections.at(-1)
  expect(original, 'The subscribed window has an open socket').toBeDefined()
  expect(original?.closed).toBeUndefined()
  return async () => {
    await expectDocumentUnchanged(expect, page)
    expect(delivery.connections.at(-1)).toBe(original)
    expect(original?.closed, 'The original socket stayed open').toBeUndefined()
  }
}

/** Submit once and match the server reply to this form's request. */
export async function saveCatalogEdit(
  admin: CatalogPage,
  submit: Locator,
  action: string,
) {
  await admin.upgrades.assert()
  const since = admin.delivery.sent.length
  await clickSubmit(expect, submit)
  await expect
    .poll(() =>
      trackedActionReplies(admin.delivery, action, since).map(
        ({ frame }) => frame.type,
      ),
    )
    .toEqual(['action_success'])
}

export function warehouseRow(page: Page, warehouseId: number) {
  return page
    .getByTestId('admin-warehouses-table')
    .getByTestId(`hilos-table-row-${warehouseId}`)
}

export function productStockRow(page: Page, warehouseId: number) {
  return page
    .getByTestId('admin-product-stock-table')
    .getByTestId(`hilos-table-row-${warehouseId}`)
}

/** Check the Products and Units cells in the warehouse table's declared order. */
export async function expectWarehouseTotals(
  page: Page,
  warehouseId: number,
  totals: { productCount: number; unitCount: number },
) {
  const counts = warehouseRow(page, warehouseId)
    .getByRole('cell')
    .filter({ hasText: /^\d+$/ })
  await expect(counts).toHaveText([
    String(totals.productCount),
    String(totals.unitCount),
  ])
}

export async function setStockUnits(
  admin: CatalogPage,
  warehouseId: number,
  units: number,
  save = saveCatalogEdit,
) {
  const row = productStockRow(admin.page, warehouseId)
  await row.getByTestId('admin-product-stock-edit-open').click()
  const dialog = admin.page.getByRole('dialog', {
    name: 'Set stock',
    exact: true,
  })
  await typeInto(
    dialog.getByTestId('admin-product-stock-edit-units'),
    String(units),
  )
  await save(
    admin,
    dialog.getByTestId('admin-product-stock-edit-submit'),
    'product_stock_set_units',
  )
  await expect(dialog).toBeHidden()
  await expect(
    row.getByRole('cell', { name: String(units), exact: true }),
  ).toBeVisible()
}

type StockSubmission = {
  action: string
  since: number
  units: number
}

async function waitForStockOutcome(admin: CatalogPage, edit: StockSubmission) {
  const { action, since, units } = edit
  let outcome: unknown
  const observe = () => {
    const sent = admin.delivery.sent.slice(since).filter(({ wire }) => {
      const request = deliveryObject(wire)
      return request.type === 'action' && request.action === action
    })
    if (sent.length !== 1) return

    const replies = trackedActionReplies(admin.delivery, action, since)
    if (replies.length === 1) {
      outcome = replies[0].frame.type
      return true
    }
  }
  await expect
    .poll(observe, {
      message: `Stock write to ${units} has an unknown outcome`,
    })
    .toBe(true)
  return outcome
}

/** Own the phase's stock edits and restore the seeded row after they settle. */
export function deferStockFailoverRestore(
  admin: CatalogPage,
  cleanup: TestCleanup,
) {
  const { productId, warehouseId, seededUnits, seededTotals } =
    stockFailoverFixture
  let confirmedUnits = seededUnits
  let pending: StockSubmission | undefined
  let cleaningUp = false
  let restored = false

  const setUnits = async (units: number, duringCleanup = false) => {
    const assertActive = () => {
      if (cleaningUp && !duringCleanup)
        throw new Error('Stock failover cleanup has started')
    }
    let cleanupClick: Promise<void> | undefined
    assertActive()
    await setStockUnits(
      admin,
      warehouseId,
      units,
      async (_, submit, action) => {
        await admin.upgrades.assert()
        await prepareSubmit(expect, submit)
        assertActive()
        const edit = {
          action,
          since: admin.delivery.sent.length,
          units,
        }
        // Once clicking starts, rejection alone cannot settle the action.
        pending = edit
        const click = submit.click()
        if (duringCleanup) {
          // Check the reply and restored row before reporting a click failure.
          cleanupClick = click
          void click.catch(() => {})
        } else {
          await click
        }
        const outcome = await waitForStockOutcome(admin, edit)
        assertActive()
        expect(outcome).toBe('action_success')
        confirmedUnits = units
        pending = undefined
      },
    )
    await cleanupClick
    assertActive()
  }

  const restore = async () => {
    await setUnits(seededUnits)
    restored = true
  }
  cleanup.defer(async () => {
    cleaningUp = true
    if (restored) return

    // Keep the original socket until the writer has answered the pending edit.
    const edit = pending
    if (edit && (await waitForStockOutcome(admin, edit)) === 'action_success')
      confirmedUnits = edit.units

    // A new document clears any failed dialog. Require the confirmed units even
    // if the replacement subscription still shows the old row.
    await gotoPage(expect, admin.page, `/hilos/product/${productId}/stock`)
    const row = productStockRow(admin.page, warehouseId)
    await expect(
      row.getByRole('cell', { name: String(confirmedUnits), exact: true }),
    ).toBeVisible()
    if (confirmedUnits !== seededUnits) {
      await setUnits(seededUnits, true)
      await gotoPage(expect, admin.page, '/hilos/warehouses')
      await expectWarehouseTotals(admin.page, warehouseId, seededTotals)
    }
  })
  return { setUnits: (units: number) => setUnits(units), restore }
}
