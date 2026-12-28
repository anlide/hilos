import type { Page } from '@playwright/test'
import { expect, test } from '../../test.js'

import {
  PASSWORD,
  uniqueEmail,
  login,
  openSignIn,
  waitAnalyticsBrowserSession,
  analyticsBrowserSessionPath,
  analyticsSessionLink,
  expectAnalyticsActionRows,
  expectAnalyticsActionsInOrder,
  expectAnalyticsActionsOnPage,
  expectAnalyticsPersonSession,
  expectAnalyticsSessionFrames,
  expectAnalyticsSessionHeader,
  expectNoAnalyticsBodies,
  expectNoAnalyticsPersonSession,
  expectOtherAnalyticsSession,
  watchAnalyticsFrames,
  ANALYTICS_WRITER,
  armSocketDrop,
  borrowSettingForWrites,
  cleanupFixtures,
  clusterCommandChannel,
  clusterNodeHost,
  clusterPlacementNode,
  clusterSettingsReplicaCount,
  dropSocket,
  expectAnalyticsBrowserEntrySent,
  expectClusterAnalyticsAgents,
  expectClusterLeaderUnchanged,
  expectDocumentUnchanged,
  gotoChromiumPageWithPrivateUrl,
  inspectClusterNode,
  markDocument,
  newClusterMasterPage,
  readClusterBrowserStand,
  setClusterMaster,
  waitAnalyticsBrowserEntry,
  waitClusterAnalyticsDelivery,
  watchAnalyticsBrowserEntries,
  watchClusterMasterUpgrades,
  watchPageReplies,
  type ClusterInspection,
  type TestCleanupScope,
  expectPageReady,
  gotoPage,
} from '../../../../../../framework/frontend/e2e/index.js'
import { setAdmin } from '../../../../../../framework/frontend/scripts/adminGrant.mjs'
import {
  countAnalyticsSettingChanges,
  sendAnalyticsSessionlessRequest,
} from '../../../../../../framework/frontend/scripts/analyticsCluster.mjs'
import { seedTestUser } from '../../../../../../framework/frontend/scripts/testUser.mjs'
import { AUTH_ACTION_LOGIN } from '../../../../../../framework/frontend/core/src/auth/authProtocol.js'
import { PAGE_MAIN } from '../../../../frontend/src/app/pages/keys.js'
import {
  guestLandingUrl,
  guestSettings,
  guestSource,
} from '../guestAnalyticsInputs.js'

const stand = readClusterBrowserStand()
const sendCommand = clusterCommandChannel(stand, stand.follower)
const journals = Object.keys(stand.nodeLogs)
  .sort()
  .map((node) => clusterCommandChannel(stand, node))

for (const [index, sourceNode] of stand.masters.entries()) {
  const viewerNode = stand.masters[(index + 1) % stand.masters.length]
  const title = `an action through ${sourceNode} is shown on the session page through ${viewerNode}`

  // FIXME(F-166, 2026-12-17): The open m2 tab can miss nav-admin after a successful admin:grant.
  const details =
    sourceNode === 'm1' && viewerNode === 'm2'
      ? { tag: '@quarantine:F-166' }
      : {}
  test(title, details, async ({ browser }) => {
    const before = (await sendCommand(
      'test:cluster:inspect',
      {},
    )) as unknown as ClusterInspection
    await expectClusterLeaderUnchanged(expect, stand, before)
    await expectClusterAnalyticsAgents(expect, stand)
    const source = await newClusterMasterPage(browser, stand, sourceNode)
    let admin: Page | undefined
    let sourceUpgrades:
      Awaited<ReturnType<typeof watchClusterMasterUpgrades>> | undefined
    let viewerUpgrades:
      Awaited<ReturnType<typeof watchClusterMasterUpgrades>> | undefined
    try {
      admin = await newClusterMasterPage(browser, stand, viewerNode)
      sourceUpgrades = await watchClusterMasterUpgrades(
        expect,
        source,
        stand,
        sourceNode,
      )
      viewerUpgrades = await watchClusterMasterUpgrades(
        expect,
        admin,
        stand,
        viewerNode,
      )
      const frames = watchAnalyticsFrames(admin)

      const user = await seedTestUser({ email: uniqueEmail() })
      await gotoPage(expect, source, '/')
      await openSignIn(expect, source)
      await login(expect, source, user.email, PASSWORD)
      const userId = user.userId
      expect(Number.isSafeInteger(userId)).toBe(true)
      expect(userId).toBeGreaterThan(0)
      const browserMajor = await source.evaluate(
        () => navigator.userAgent.match(/Chrome\/(\d+)/)?.[1],
      )
      expect(browserMajor).toBeDefined()
      const bodies = [user.email, PASSWORD]
      await sourceUpgrades.assert()

      const { userId: adminId, email: adminEmail } = await seedTestUser({
        email: uniqueEmail(),
      })
      await gotoPage(expect, admin, '/')
      await openSignIn(expect, admin)
      await login(expect, admin, adminEmail, PASSWORD)
      expect(Number.isSafeInteger(adminId)).toBe(true)
      expect(adminId).toBeGreaterThan(0)
      await setAdmin(adminId, true)
      await expect(admin.getByTestId('nav-admin')).toHaveAttribute(
        'data-access',
        'full',
      )
      bodies.push(adminEmail)
      await viewerUpgrades.assert()

      const userSession = await waitAnalyticsBrowserSession(
        expect,
        sendCommand,
        user.userId,
        AUTH_ACTION_LOGIN,
        journals,
      )
      const adminSession = await waitAnalyticsBrowserSession(
        expect,
        sendCommand,
        adminId,
        AUTH_ACTION_LOGIN,
        journals,
      )
      expect(userSession.browserSessionId).not.toBeNull()
      expect(adminSession.browserSessionId).not.toBeNull()
      expect(userSession.browserSessionId).not.toBe(
        adminSession.browserSessionId,
      )

      // The way in: the person's admin card, then their sessions in Analytics.
      await gotoPage(expect, admin, `/hilos/user/${user.userId}`)
      await admin.getByTestId('hilos-user-analytics-link').click()
      await expect(admin).toHaveURL(
        new RegExp(`/hilos/analytics/person/${user.userId}$`),
      )
      await expectPageReady(expect, admin)
      await expectAnalyticsPersonSession(
        expect,
        admin,
        user,
        userSession,
        browserMajor!,
      )
      await expectNoAnalyticsPersonSession(
        expect,
        admin,
        adminSession.browserSessionId!,
      )

      await analyticsSessionLink(admin, userSession.browserSessionId!).click()
      await expect(admin).toHaveURL(
        new RegExp(
          `${analyticsBrowserSessionPath(userSession.browserSessionId!)}$`,
        ),
      )
      await expectPageReady(expect, admin)
      await expectAnalyticsSessionHeader(
        expect,
        admin,
        userSession.browserSessionId!,
        user,
        browserMajor!,
      )
      const ascending = await expectAnalyticsActionsInOrder(
        expect,
        admin,
        userSession.actionNames,
      )
      // Both real logins ran on the main page: every action stands on it.
      await expectAnalyticsActionsOnPage(expect, admin, 'main')

      await expectAnalyticsSessionFrames(
        expect,
        admin,
        frames,
        userSession.browserSessionId!,
        user,
        ascending,
      )

      await admin.getByTestId('hilos-table-sort-createdTs').click()
      await expectAnalyticsActionRows(expect, admin, [...ascending].reverse())

      // The observer is on the admin's analytics page only: the sign-in
      // screens legitimately carried these bodies earlier, in the other context.
      await expectNoAnalyticsBodies(expect, admin, frames, bodies)

      await gotoPage(
        expect,
        admin,
        analyticsBrowserSessionPath(adminSession.browserSessionId!),
      )
      await expectOtherAnalyticsSession(
        expect,
        admin,
        adminSession,
        adminId,
        ascending,
      )
      await sourceUpgrades.assert()
      await viewerUpgrades.assert()
      await expectClusterAnalyticsAgents(expect, stand)
      await expectClusterLeaderUnchanged(expect, stand, before)
    } finally {
      try {
        await Promise.all([sourceUpgrades?.stop(), viewerUpgrades?.stop()])
      } finally {
        await Promise.all([source.context().close(), admin?.context().close()])
      }
    }
  })
}

const guestTest = test.extend<{ cleanup: TestCleanupScope }>({
  cleanup: cleanupFixtures,
  // The network trace can contain the tagged landing URL and the analytics frames.
  trace: 'off',
})
const SETTINGS_LIBRARY = 'hilos_settings_library'
const HTTP_STATUS_PORT = 8090
const guestLanding = guestLandingUrl(stand.baseURL)

async function withoutAnalyticsDetails<T>(
  operation: () => Promise<T>,
  failure: string,
): Promise<T> {
  try {
    return await operation()
  } catch {
    throw new Error(failure)
  }
}

guestTest(
  'guest analytics reach the writer once across a master reconnect',
  async ({ page, cleanup, navigationTimeout }, { retry }) => {
    const before = await inspectClusterNode(stand, stand.leader)
    await expectClusterLeaderUnchanged(expect, stand, before)
    await expectClusterAnalyticsAgents(expect, stand)
    const writer = await clusterPlacementNode(expect, stand, ANALYTICS_WRITER)
    const entrances = stand.masters.filter((node) => node !== writer)
    expect(
      entrances,
      'Two guest entrances outside the analytics writer',
    ).toHaveLength(2)
    const [first, second] = entrances
    const reader = clusterCommandChannel(stand, stand.leader)

    const setting = guestSettings[retry]
    if (!setting) throw new Error('No guest analytics setting for this attempt')
    const borrowed = await borrowSettingForWrites(cleanup, setting.key)
    const settingsOwner = await clusterPlacementNode(
      expect,
      stand,
      SETTINGS_LIBRARY,
    )
    const peers = stand.masters.filter((node) => node !== settingsOwner)
    expect(peers, 'Two settings replica receivers').toHaveLength(2)
    cleanup.defer(() => page.close())

    const source = guestSource
    await setClusterMaster(page, stand, first)
    await armSocketDrop(page)
    const pageReplies = watchPageReplies(page)
    cleanup.defer(() => pageReplies.stop())
    const log = watchAnalyticsBrowserEntries(page)
    cleanup.defer(() => log.stop())
    let firstUpgrades:
      Awaited<ReturnType<typeof watchClusterMasterUpgrades>> | undefined
    const firstChannel = clusterCommandChannel(stand, first)
    await guestTest.step(
      'open the guest landing page through the first master',
      async () => {
        const upgrades = await watchClusterMasterUpgrades(
          expect,
          page,
          stand,
          first,
        )
        firstUpgrades = upgrades
        cleanup.defer(() => firstUpgrades?.stop())
        await withoutAnalyticsDetails(
          () =>
            gotoChromiumPageWithPrivateUrl(
              expect,
              page,
              guestLanding,
              navigationTimeout,
            ),
          'Guest navigation did not reach the ready main page',
        )
        await markDocument(page)
        await waitAnalyticsBrowserEntry(
          expect,
          (command, payload) =>
            withoutAnalyticsDetails(
              () => firstChannel(command, payload),
              `Analytics command failed: ${command}`,
            ),
          log,
          source,
          1,
          { requireRotationReply: true },
        )
        await upgrades.assert()
        await upgrades.stop()
        firstUpgrades = undefined
      },
    )

    const { upgrades, sockets } = await guestTest.step(
      'reconnect the same guest document through the second master',
      async () => {
        await setClusterMaster(page, stand, second)
        const upgrades = await watchClusterMasterUpgrades(
          expect,
          page,
          stand,
          second,
        )
        cleanup.defer(() => upgrades.stop())
        const sockets =
          log.sockets.filter((socket) => socket.admitted === true).length + 1
        const previousSockets = pageReplies.sockets()
        await dropSocket(page)
        await expect
          .poll(
            () =>
              pageReplies.replies.some(
                (reply) =>
                  reply.socket > previousSockets &&
                  reply.page === PAGE_MAIN &&
                  reply.type === 'page_response',
              ),
            { message: 'A new socket returned a valid main page response' },
          )
          .toBe(true)
        await upgrades.assert()
        await expectAnalyticsBrowserEntrySent(expect, log, source, sockets)
        await expectPageReady(expect, page)
        await expectDocumentUnchanged(expect, page)
        return { upgrades, sockets }
      },
    )

    const sendRequest = (node: string) =>
      sendAnalyticsSessionlessRequest({
        nodeIp: stand.nodeIps[node],
        host: new URL(stand.baseURL).host,
        port: HTTP_STATUS_PORT,
      })
    const request = await guestTest.step(
      'send one sessionless GET to the second master',
      () => sendRequest(second),
    )

    const currentValue = borrowed.snapshot.rawValue ?? setting.defaultValue
    const value = setting.values.find(
      (candidate) => candidate !== currentValue,
    )!
    const write = () =>
      withoutAnalyticsDetails(
        () => borrowed.write(value, clusterNodeHost(stand, settingsOwner)),
        'Analytics setting write failed',
      )
    const settingBefore = await countAnalyticsSettingChanges(
      reader,
      setting.key,
    )
    const replicas = await Promise.all(
      peers.map(async (node) => {
        const read = async () =>
          clusterSettingsReplicaCount(await inspectClusterNode(stand, node))
        return { before: await read(), read }
      }),
    )
    await guestTest.step('write one setting through its owner', write)
    await guestTest.step(
      'verify delivery, repeat the write and recheck after all three controls load',
      () =>
        waitClusterAnalyticsDelivery(expect, {
          journals,
          reader,
          browserEntry: { log, source, sockets, alreadyLoaded: true },
          request,
          setting: { key: setting.key, before: settingBefore, replicas },
          async sendControlRequests() {
            await write()
            return Promise.all(stand.masters.map(sendRequest))
          },
        }),
    )

    await expectClusterAnalyticsAgents(expect, stand)
    expect(await clusterPlacementNode(expect, stand, ANALYTICS_WRITER)).toBe(
      writer,
    )
    expect(await clusterPlacementNode(expect, stand, SETTINGS_LIBRARY)).toBe(
      settingsOwner,
    )
    await expectClusterLeaderUnchanged(expect, stand, before)
    await expectAnalyticsBrowserEntrySent(expect, log, source, sockets)
    await upgrades.assert()
    await expectPageReady(expect, page)
    await expectDocumentUnchanged(expect, page)
  },
)
