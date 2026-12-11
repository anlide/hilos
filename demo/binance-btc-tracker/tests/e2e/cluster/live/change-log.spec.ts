import type { Page } from '@playwright/test'
import { expect, test } from '../../test.js'

import {
  advanceTableToRow,
  CHANGE_LOG_ARCHIVE_PATH,
  createTestUser,
  CHANGE_LOG_BLOCK_ACTION,
  CHANGE_LOG_FEED_PATH,
  DAEMON_ROOT_PATH,
  chooseChangeLogFeedTable,
  cleanupFixtures,
  deliveryObject,
  dismissToasts,
  expectChangeLogArchive,
  expectChangeLogFeed,
  expectChangeLogFeedRow,
  expectChangeLogReceiptOpen,
  expectChangeLogReceiptWriter,
  expectChangeLogValues,
  expectClusterDaemonNodePage,
  expectDaemonWorkerAgent,
  expectDocumentUnchanged,
  expectFreshChangeLogReceiptWriter,
  leaveMonthInArchive,
  markDocument,
  readMonopolisticWorker,
  reportDaemonNode,
  watchOpenedSockets,
  watchSocketFrames,
  type MonopolisticWorker,
  type SocketFrame,
  type TestCleanup,
  clickSubmit,
  typeInto,
  gotoPage,
  createTestAdmin,
} from '../../../../../../framework/frontend/e2e/index.js'
import { setAdmin } from '../../../../../../framework/frontend/scripts/adminGrant.mjs'
import {
  CHANGE_LOG_TRANSFER_RULE,
  readArchiveState,
} from '../../../../../../framework/frontend/scripts/changeLogArchive.mjs'
import { fireCronRule } from '../../../../../../framework/frontend/scripts/daemonMoments.mjs'
import {
  CLUSTER_FOLLOWER,
  CLUSTER_NODE_NAMES,
  CLUSTER_LEADER,
  CLUSTER_MASTERS,
  CLUSTER_SLAVES,
  clusterInspect,
  expectLeaderUnmoved,
  newMasterPage,
  nodeHost,
  onMaster,
  placementNode,
  type ClusterView,
} from '../../helpers/cluster.js'

const archiveTest = test.extend<{ cleanup: TestCleanup }>({
  cleanup: cleanupFixtures,
})

interface ReceiptRead {
  master: string
  status: 'notRun' | 'reading' | 'passed'
  receipt?: { rowKey: string; receiptId: string }
  entryId?: string | null
  headerText?: string
}

// FIXME(F-016, 2026-10-18): parked on the owner's word (HOTFIX), without a diagnosis.
// Red in 2 of the 6 full runs since 1268 (1271, 1277, both on seven lanes) and passed only
// on its retry in 1274; green alone on the same sha each time (1272, 1275, 1278). Every
// failure is a browser sign-up after the daemon phase lost the leader and recreated s1: the
// code is accepted, the registration never completes. On 1274 and 1277 the auth throttle
// also went silent for 8-9 s and refused the first registration. Node journals:
// runs/<n>/steps/artifacts/binance-btc-tracker-cluster-e2e/nodes/ on the shared test box.
test(
  'cluster change log: one remote block receipt reads the same through every master',
  { tag: '@quarantine:F-016' },
  async ({ browser }) => {
    // Two registrations, a remote writer and three fresh reads outlive the base cap.
    test.slow()
    const before = await clusterInspect(CLUSTER_FOLLOWER)
    await expectLeaderUnmoved(before)
    const adminPage = await newMasterPage(browser, CLUSTER_FOLLOWER)
    let personPage: Page | undefined
    let beforeBlock: ClusterView | undefined
    let afterBlock: ClusterView | undefined
    const bootstrapFrames: SocketFrame[] = []
    const bootstrapObserver = watchSocketFrames(adminPage, (frame) => {
      const wire = frame.wire
      if (
        wire !== null &&
        typeof wire === 'object' &&
        'data' in wire &&
        wire.data !== null &&
        typeof wire.data === 'object' &&
        'page' in wire.data &&
        wire.data.page === 'hilos_daemon_workers'
      ) {
        bootstrapFrames.push(frame)
      }
    })
    const bootstrap: {
      nodeId: string
      reportKnown: boolean
      agentReported: boolean
      freshWorkersRead: boolean
      worker?: MonopolisticWorker
    } = {
      nodeId: CLUSTER_LEADER,
      reportKnown: false,
      agentReported: false,
      freshWorkersRead: false,
    }
    let writerId: string | undefined
    let writerNode: string | undefined
    let settledWriterNode: string | undefined
    let failure: string | undefined
    const firstRead: ReceiptRead = {
      master: CLUSTER_FOLLOWER,
      status: 'notRun',
    }
    const masterReads: ReceiptRead[] = CLUSTER_MASTERS.map((master) => ({
      master,
      status: 'notRun',
    }))
    try {
      const adminId = await createTestAdmin(expect, adminPage)
      const actorLabel = await adminPage.getByTestId('self-user').innerText()
      const workersPath = `${DAEMON_ROOT_PATH}/node/${CLUSTER_LEADER}/workers`
      await gotoPage(expect, adminPage, workersPath)
      await expect(adminPage).toHaveURL(workersPath)
      await expect(adminPage.getByRole('heading', { level: 1 })).toHaveText(
        CLUSTER_NODE_NAMES[CLUSTER_LEADER],
      )
      const processReports = () =>
        bootstrapFrames
          .filter(
            (frame) => deliveryObject(frame.wire).type === 'page_response',
          )
          .map((frame) => {
            expect(frame.failure).toBeUndefined()
            return deliveryObject(
              deliveryObject(deliveryObject(frame.wire).data).payload,
            ).data
          })
      // The subscribed page is known to the master: one leader report brought
      // to now carries its roster, and the fan-out is an ordinary wait. The
      // runner's default command host is the follower, so the leader is named.
      const leaderHost = nodeHost(CLUSTER_LEADER)
      await reportDaemonNode({ host: leaderHost })
      await expect
        .poll(() => processReports().at(-1))
        .toMatchObject({
          node: { clustered: true, state: 'leader', role: 'master' },
          processesReported: true,
        })
      bootstrap.reportKnown = true
      // An initially unknown roster has no previous window to return to.
      // Read Workers once afresh after its independent node report is known.
      if (deliveryObject(processReports()[0]).processesReported !== true) {
        await gotoPage(expect, adminPage, workersPath)
        bootstrap.freshWorkersRead = true
      }
      await expectClusterDaemonNodePage(expect, adminPage, {
        pageKey: 'hilos_daemon_workers',
        nodeId: CLUSTER_LEADER,
        nodeName: CLUSTER_NODE_NAMES[CLUSTER_LEADER],
      })
      await expectDaemonWorkerAgent(expect, adminPage, 'hilos_change_log', {
        host: leaderHost,
      })
      bootstrap.agentReported = true
      bootstrap.worker = await readMonopolisticWorker(
        adminPage,
        'hilos_change_log',
        (page) => gotoPage(expect, page, workersPath),
        async (predicate) => {
          await expect.poll(predicate).toBe(true)
        },
        { host: leaderHost },
      )

      personPage = await newMasterPage(browser, CLUSTER_FOLLOWER)
      const person = await createTestUser(expect, personPage)
      // Address the lazy owner without changing this normal account's admin flag (P-612).
      await setAdmin(person.userId, false)
      writerId = `hilos_user:${person.userId}`

      await gotoPage(expect, adminPage, `/hilos/user/${person.userId}`)
      // hilos_index has LEADER placement and no POLICY placement row.
      const pageHost = await clusterInspect(CLUSTER_LEADER)
      await expectLeaderUnmoved(pageHost)
      const pageHostLeaderId = pageHost.leaderId
      // Placements are the leader's view; a follower always reports an empty list.
      await expect
        .poll(async () => {
          beforeBlock = await clusterInspect(CLUSTER_LEADER)
          return beforeBlock.placements.some(
            (row) => row.agentId === writerId && row.state === 'started',
          )
        })
        .toBe(true)
      expect(beforeBlock).toMatchObject({
        leaderId: before.leaderId,
        term: before.term,
      })
      writerNode = await placementNode(writerId)
      expect(CLUSTER_SLAVES).toContain(writerNode)
      expect(writerNode).not.toBe(pageHostLeaderId)

      await clickSubmit(expect, adminPage.getByTestId('hilos-user-block-open'))
      await expect(adminPage.getByTestId('modal')).toBeVisible()
      await clickSubmit(
        expect,
        adminPage.getByTestId('hilos-user-lifecycle-confirm'),
      )
      await expect(adminPage.getByTestId('modal')).toBeHidden()

      await expect
        .poll(async () => {
          afterBlock = await clusterInspect(CLUSTER_LEADER)
          return afterBlock.placements.some(
            (row) => row.agentId === writerId && row.state === 'started',
          )
        })
        .toBe(true)
      expect(afterBlock).toMatchObject({
        leaderId: before.leaderId,
        term: before.term,
      })
      settledWriterNode = await placementNode(writerId)
      expect(CLUSTER_SLAVES).toContain(settledWriterNode)
      expect(settledWriterNode).not.toBe(pageHostLeaderId)
      await dismissToasts(adminPage)

      await readBlockReceipt(
        adminPage,
        adminId,
        actorLabel,
        person.userId,
        firstRead,
      )
      for (const read of masterReads) {
        await onMaster(adminPage, read.master)
        await adminPage.reload()
        await expect(adminPage.getByTestId('conn-state')).toHaveText(
          'connected',
        )
        await readBlockReceipt(
          adminPage,
          adminId,
          actorLabel,
          person.userId,
          read,
          firstRead,
        )
      }
    } catch (error) {
      failure = String(error)
      throw error
    } finally {
      const finalInspect = await clusterInspect(CLUSTER_LEADER).catch(
        (inspectionError: unknown) => ({ error: String(inspectionError) }),
      )
      try {
        const lastReceiptDetail = await adminPage
          .getByTestId('hilos-change-log-detail')
          .allTextContents()
          .catch((error: unknown) => [String(error)])
        await test.info().attach('change-log-cluster-evidence', {
          body: JSON.stringify(
            {
              bootstrap,
              bootstrapFrames,
              before,
              beforeBlock,
              afterBlock,
              finalInspect,
              writerId,
              writerNode,
              settledWriterNode,
              firstRead,
              masterReads,
              lastReceiptDetail,
              failure,
            },
            null,
            2,
          ),
          contentType: 'application/json',
        })
      } finally {
        bootstrapObserver.stop()
        try {
          await Promise.all([
            adminPage.context().close(),
            personPage?.context().close(),
          ])
        } finally {
          expect(finalInspect).toMatchObject({
            leaderId: before.leaderId,
            term: before.term,
          })
          await expectLeaderUnmoved(before)
        }
      }
    }
  },
)

// FIXME(F-160, 2026-12-11): Open tab does not update the admin flag after admin:grant · own · attempt 1 · HIL-2385
archiveTest(
  'cluster change log: a month moves to the archive once, and its return through one master is seen through every master',
  { tag: '@quarantine:F-160' },
  async ({ browser, cleanup }) => {
    // The nightly transfer, return and fresh reads through all masters share one budget.
    archiveTest.slow()
    const before = await clusterInspect(CLUSTER_FOLLOWER)
    await expectLeaderUnmoved(before)
    const { month, receiptId } = await leaveMonthInArchive(cleanup, expect, {
      host: nodeHost(CLUSTER_LEADER),
    })
    const nodes = [...CLUSTER_MASTERS, ...CLUSTER_SLAVES]
    const file = `${month}.v1.jsonl.gz`
    for (const node of nodes) {
      const host = nodeHost(node)
      const { batches, liveMonths } = await readArchiveState({ host })
      expect(batches, node).toEqual([
        { month, state: 'archived', protectedFromNight: false, file },
      ])
      expect(liveMonths, node).not.toContain(month)
      if (node !== CLUSTER_LEADER) {
        await expect(
          fireCronRule(CHANGE_LOG_TRANSFER_RULE, { host }),
          node,
        ).rejects.toThrow(
          new Error(
            'test:cron:fire failed: No agent hilos_change_log_archiver runs on this node.',
          ),
        )
      }
    }

    const observerMaster = CLUSTER_MASTERS.find(
      (node) => node !== CLUSTER_LEADER && node !== CLUSTER_FOLLOWER,
    )
    if (!observerMaster)
      throw new Error('The archive test needs two follower masters')
    const adminPage = await newMasterPage(browser, observerMaster)
    try {
      const table = (page: Page) =>
        page.getByRole('table', { name: 'Change Log', exact: true })
      const batch = (page: Page) =>
        table(page).getByTestId(`hilos-table-row-${month}`)
      await createTestAdmin(expect, adminPage)
      const observerSockets = watchOpenedSockets(adminPage)
      await gotoPage(expect, adminPage, CHANGE_LOG_ARCHIVE_PATH)
      await expectChangeLogArchive(expect, adminPage)
      await expect(batch(adminPage)).toContainText('In the archive')
      await markDocument(adminPage)
      const socketCount = observerSockets.length
      expect(socketCount).toBeGreaterThan(0)

      await onMaster(adminPage, CLUSTER_FOLLOWER)
      const actorPage = await adminPage.context().newPage()
      await gotoPage(expect, actorPage, CHANGE_LOG_ARCHIVE_PATH)
      await batch(actorPage)
        .getByTestId(`hilos-change-log-batch-return-${month}`)
        .click()
      const dialog = actorPage.getByRole('dialog').filter({
        has: actorPage.getByTestId('hilos-change-log-batch-return'),
      })
      await expect(dialog).toBeVisible()
      await clickSubmit(
        expect,
        dialog.getByTestId('hilos-change-log-batch-return-confirm'),
      )
      await expect(dialog).toBeHidden()
      await expect(
        actorPage
          .getByTestId('hilos-toast-success')
          .getByText(`Month ${month} is returning to the database`, {
            exact: true,
          }),
      ).toBeVisible()
      await expect(batch(actorPage)).toContainText('Returned to the database')
      await expect(batch(adminPage)).toContainText('Returned to the database')
      expect(observerSockets).toHaveLength(socketCount)
      await expectDocumentUnchanged(expect, adminPage)

      await onMaster(actorPage, CLUSTER_LEADER)
      await gotoPage(expect, actorPage, CHANGE_LOG_ARCHIVE_PATH)
      await expectChangeLogArchive(expect, actorPage)
      await expect(batch(actorPage)).toContainText('Returned to the database')

      const rowKey = `receipt:${receiptId}`
      for (const master of CLUSTER_MASTERS) {
        await onMaster(actorPage, master)
        await gotoPage(expect, actorPage, CHANGE_LOG_FEED_PATH)
        await expectChangeLogFeed(expect, actorPage)
        await advanceTableToRow(expect, actorPage, rowKey)
        const receipt = table(actorPage).getByTestId(
          `hilos-table-row-${rowKey}`,
        )
        await expect(receipt).toBeVisible()
        if (master === CLUSTER_LEADER) {
          await receipt.getByTestId(`hilos-change-log-open-${rowKey}`).click()
          await expectChangeLogReceiptOpen(expect, actorPage, String(receiptId))
        }
      }
      for (const node of nodes) {
        const { batches, liveMonths } = await readArchiveState({
          host: nodeHost(node),
        })
        expect(batches, node).toEqual([
          { month, state: 'returned', protectedFromNight: true, file },
        ])
        expect(liveMonths, node).toContain(month)
      }
      await expectLeaderUnmoved(before)
    } finally {
      await adminPage.context().close()
    }
  },
)

/** Read one block receipt afresh through the current master's socket. */
async function readBlockReceipt(
  page: Page,
  adminId: number,
  actorLabel: string,
  userId: number,
  read: ReceiptRead,
  pinned?: ReceiptRead,
): Promise<void> {
  read.status = 'reading'
  await gotoPage(expect, page, CHANGE_LOG_FEED_PATH)
  await chooseChangeLogFeedTable(page, 'hilos_user')
  await typeInto(page.getByTestId('hilos-table-search'), `#${adminId}`)
  read.receipt = await expectChangeLogFeedRow(
    expect,
    page,
    `hilos_user #${userId} · updated`,
    CHANGE_LOG_BLOCK_ACTION,
  )
  if (pinned !== undefined) expect(read.receipt).toEqual(pinned.receipt)
  const { rowKey, receiptId } = read.receipt
  await expectFreshChangeLogReceiptWriter(
    expect,
    page,
    rowKey,
    receiptId,
    `hilos_user:${userId}`,
  )
  read.headerText = await expectChangeLogReceiptWriter(
    expect,
    page,
    actorLabel,
    CHANGE_LOG_BLOCK_ACTION,
    `hilos_user:${userId}`,
  )
  const entry = page.getByTestId(/^hilos-change-log-entry-[0-9]+$/)
  await expect(entry).toHaveCount(1)
  read.entryId = await entry.getAttribute('data-id')
  await expectChangeLogValues(expect, page, 'block', '0', '1')
  if (pinned !== undefined) {
    expect(read.entryId).toBe(pinned.entryId)
    expect(read.headerText).toBe(pinned.headerText)
  }
  read.status = 'passed'
}
