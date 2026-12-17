import { expect, test as base } from '../../test.js'
import {
  availableLanguagesSchema,
  HilosPages,
  LANGUAGES_GROUP,
  resolveHilosPath,
  SIGNAL_LANGUAGES_STATE,
  SIGNAL_TYPE_GROUP_RESPONSE,
  SIGNAL_TYPE_PAGE_RESPONSE,
  SIGNAL_TYPE_PAGE_RESUBSCRIBE,
  SIGNAL_TYPE_PAGE_SUBSCRIBE,
} from '../../../../../../framework/frontend/core/src/base/index.js'
import {
  HILOS_I18N_LANGUAGES_TABLE,
  resolveHilosI18nLanguageRow,
} from '../../../../../../framework/frontend/core/src/admin/i18n/hilosI18nLanguages.js'
import { HILOS_I18N_LANGUAGE_SWITCH_OFF_ACTION } from '../../../../../../framework/frontend/core/src/admin/i18n/hilosI18nLanguageSwitch.js'
import {
  SIGNAL_TYPE_GROUP_SUBSCRIBE,
  SIGNAL_TYPE_TABLE_VIEWPORT,
  SIGNAL_TYPE_TABLE_VIEWPORT_DELTA,
  SIGNAL_TYPE_TABLE_WINDOW,
} from '../../../../../../framework/frontend/core/src/protocol/constants.js'
import { tableViewportDeltaSignalDataSchema } from '../../../../../../framework/frontend/core/src/protocol/envelope.js'
import {
  cleanupFixtures,
  clickSubmit,
  clusterPlacementNode,
  confirmClusterAgentLoss,
  deliveryObject,
  emulateBrowserLanguages,
  expectClusterSingleAgents,
  gotoPage,
  i18nLossFixtures,
  inspectClusterNode,
  newClusterMasterPage,
  readClusterBrowserStand,
  requestClusterAgentLoss,
  trackedActionReplies,
  type DeliveryFrameLog,
  type TestCleanup,
} from '../../../../../../framework/frontend/e2e/index.js'
import type { I18nFixtureScope } from '../../../../../../framework/frontend/scripts/i18nFixtures.mjs'
import {
  markCatalogWindow,
  openCatalogAdmin,
  saveCatalogEdit,
  watchCatalogPage,
} from '../catalog.js'

const test = base.extend<{
  cleanup: TestCleanup
  i18n: Pick<I18nFixtureScope, 'language'>
}>({
  cleanup: cleanupFixtures,
  i18n: i18nLossFixtures,
})
test.describe.configure({ retries: 0 })

const stand = readClusterBrowserStand()
const agentId = 'hilos_i18n_library'
const languagePage = HilosPages.I18N_LANGUAGES

function receivedOn(log: DeliveryFrameLog, socket: number, since = 0) {
  return log.packets.slice(since).flatMap(({ at, frames }) =>
    frames
      .filter((frame) => frame.socket === socket)
      .map(({ wire }) => {
        const { type, data } = deliveryObject(wire)
        return { at, type, data: deliveryObject(data) }
      }),
  )
}

function languageCodes(payload: unknown): string[] {
  const parsed = availableLanguagesSchema.safeParse(payload)
  return parsed.success ? parsed.data.languages.map(({ code }) => code) : []
}

function isDisabledLanguageDelta(data: unknown, languageId: number): boolean {
  const parsed = tableViewportDeltaSignalDataSchema.safeParse(data)
  if (!parsed.success) return false
  const delta = parsed.data
  if (
    delta.page !== languagePage ||
    delta.tableKey !== HILOS_I18N_LANGUAGES_TABLE ||
    delta.kind !== 'row_updated' ||
    String(delta.rowKey) !== String(languageId) ||
    delta.row === undefined
  ) {
    return false
  }
  const row = resolveHilosI18nLanguageRow({
    ...delta.row,
    rowKey: String(delta.row.rowKey),
  })
  return row.languageId === languageId && !row.enabled
}

test('the open Languages list and guest menu keep receiving changes after the library moves', async ({
  browser,
  cleanup,
  i18n,
}, info) => {
  expect(info.project.retries, 'The i18n-loss project has no retries').toBe(0)
  expect(info.project.repeatEach, 'The i18n-loss project runs once').toBe(1)
  expect(info.retry, 'Only the first attempt can request a node stop').toBe(0)
  expect(info.repeatEachIndex).toBe(0)

  // Allow the host's one failover deadline on top of the ordinary browser work.
  const timeout = Number(process.env.CLUSTER_FAILOVER_TIMEOUT_MS)
  expect(timeout).toBeGreaterThan(0)
  test.setTimeout(info.timeout + timeout)

  const { id: languageId, code } = await i18n.language({
    code: 'de',
    nativeName: 'Deutsch',
    enabled: true,
  })
  const observer = await openCatalogAdmin(
    browser,
    stand,
    stand.follower,
    cleanup,
  )
  const guestPage = await newClusterMasterPage(browser, stand, stand.leader)
  cleanup.defer(() => guestPage.context().close())
  const guest = await watchCatalogPage(guestPage, stand, stand.leader, cleanup)
  await emulateBrowserLanguages(guestPage.context(), ['en-US', code])

  const enabled = observer.page
    .getByTestId(`i18n-languages-enabled-${code}`)
    .filter({ visible: true })
  const menu = guestPage.getByTestId('nav-language')
  const english = guestPage.getByTestId('nav-language-option-en')
  const german = guestPage.getByTestId(`nav-language-option-${code}`)

  await test.step('the list and guest menu receive the enabled language on different masters', async () => {
    await gotoPage(expect, observer.page, resolveHilosPath(languagePage))
    await expect(enabled).toBeVisible()
    await expect(enabled).toBeChecked()
    await gotoPage(expect, guestPage, '/')
    await menu.click()
    await expect(english).toBeVisible()
    await expect(english).toHaveAttribute('aria-checked', 'true')
    await expect(german).toBeVisible()
  })

  const listUnchanged = await markCatalogWindow(observer)
  const guestUnchanged = await markCatalogWindow(guest)
  const listSocket = observer.delivery.connections.at(-1)!.socket
  const guestSocket = guest.delivery.connections.at(-1)!.socket
  await expect
    .poll(() =>
      receivedOn(observer.delivery, listSocket).some(
        ({ type, data }) =>
          type === SIGNAL_TYPE_PAGE_RESPONSE && data.page === languagePage,
      ),
    )
    .toBe(true)
  await expect
    .poll(() =>
      receivedOn(guest.delivery, guestSocket).some(
        ({ type, data }) =>
          type === SIGNAL_TYPE_GROUP_RESPONSE &&
          data.group === LANGUAGES_GROUP &&
          languageCodes(data.payload).includes(code),
      ),
    )
    .toBe(true)

  const leader = await inspectClusterNode(stand, stand.leader)
  await expectClusterSingleAgents(expect, stand, [agentId])
  const owner = await clusterPlacementNode(expect, stand, agentId)
  const listBeforeLoss = {
    received: observer.delivery.packets.length,
    sent: observer.delivery.sent.length,
  }
  const guestBeforeLoss = {
    received: guest.delivery.packets.length,
    sent: guest.delivery.sent.length,
  }

  const result =
    await test.step('the library moves and the original list subscription recovers', async () => {
      const result = await requestClusterAgentLoss(expect, stand, owner)
      // The killed worker can leave an unmatched start in its journal.
      const nodeLogs = Object.fromEntries(
        Object.entries(stand.nodeLogs).filter(
          ([node]) => node !== result.stopped,
        ),
      )
      await expectClusterSingleAgents(expect, { ...stand, nodeLogs }, [agentId])
      expect(await clusterPlacementNode(expect, stand, agentId)).toBe(
        result.startedOn,
      )
      await expect
        .poll(
          () => {
            const received = receivedOn(
              observer.delivery,
              listSocket,
              listBeforeLoss.received,
            ).filter(({ data }) => data.page === languagePage)
            const resubscribe = received.find(
              ({ type }) => type === SIGNAL_TYPE_PAGE_RESUBSCRIBE,
            )
            if (!resubscribe) return false
            const subscribe = observer.delivery.sent
              .slice(listBeforeLoss.sent)
              .find(({ socket, at, wire }) => {
                const { type, page } = deliveryObject(wire)
                return (
                  socket === listSocket &&
                  at > resubscribe.at &&
                  type === SIGNAL_TYPE_PAGE_SUBSCRIBE &&
                  page === languagePage
                )
              })
            return (
              subscribe !== undefined &&
              received.some(
                ({ at, type }) =>
                  at > subscribe.at && type === SIGNAL_TYPE_PAGE_RESPONSE,
              )
            )
          },
          {
            message:
              'The original list socket resubscribes and receives its page response',
          },
        )
        .toBe(true)
      await expect(enabled).toBeVisible()
      await expect(enabled).toBeChecked()
      await expect(german).toBeVisible()
      await expect(english).toHaveAttribute('aria-checked', 'true')
      return result
    })

  await test.step('another administrator switches off the language and both open windows update', async () => {
    const author = await openCatalogAdmin(browser, stand, stand.leader, cleanup)
    expect(author.userId).not.toBe(observer.userId)
    await gotoPage(
      expect,
      author.page,
      resolveHilosPath(HilosPages.I18N_LANGUAGE, {
        languageId: String(languageId),
      }),
    )
    await clickSubmit(
      expect,
      author.page.getByTestId('language-card-switch-off'),
    )
    const confirm = author.page.getByTestId('language-card-switch-off-confirm')
    const beforeAction = author.delivery.sent.length
    const listBeforeEdit = {
      received: observer.delivery.packets.length,
      sent: observer.delivery.sent.length,
    }
    await saveCatalogEdit(
      author,
      confirm,
      HILOS_I18N_LANGUAGE_SWITCH_OFF_ACTION,
    )
    const [{ request }] = trackedActionReplies(
      author.delivery,
      HILOS_I18N_LANGUAGE_SWITCH_OFF_ACTION,
      beforeAction,
    )
    expect(deliveryObject(request.wire).data).toEqual({ languageId })
    await expect(confirm).toHaveCount(0)
    await expect(author.page.getByTestId('language-card-enabled')).toHaveText(
      'Language switched off',
    )

    await expect
      .poll(
        () =>
          receivedOn(
            observer.delivery,
            listSocket,
            listBeforeEdit.received,
          ).some(
            ({ at, type, data }) =>
              at > request.at &&
              type === SIGNAL_TYPE_TABLE_VIEWPORT_DELTA &&
              isDisabledLanguageDelta(data, languageId),
          ),
        {
          message:
            'The original Languages window receives the disabled row live',
        },
      )
      .toBe(true)
    await expect(enabled).toBeVisible()
    await expect(enabled).not.toBeChecked()
    await expect
      .poll(() =>
        receivedOn(guest.delivery, guestSocket, guestBeforeLoss.received).some(
          ({ at, type, data }) => {
            if (at <= request.at || type !== SIGNAL_LANGUAGES_STATE)
              return false
            const codes = languageCodes(data)
            return codes.includes('en') && !codes.includes(code)
          },
        ),
      )
      .toBe(true)
    await expect(menu).toHaveAttribute('aria-expanded', 'true')
    await expect(english).toBeVisible()
    await expect(english).toHaveAttribute('aria-checked', 'true')
    await expect(german).toHaveCount(0)
    expect(
      guest.delivery.sent
        .slice(guestBeforeLoss.sent)
        .map(({ wire }) => deliveryObject(wire)),
    ).not.toContainEqual(
      expect.objectContaining({
        type: SIGNAL_TYPE_GROUP_SUBSCRIBE,
        group: LANGUAGES_GROUP,
      }),
    )
    await listUnchanged()
    await guestUnchanged()
    await Promise.all([observer.upgrades.assert(), guest.upgrades.assert()])
    const [currentLeader, currentFollower] = await Promise.all([
      inspectClusterNode(stand, stand.leader),
      inspectClusterNode(stand, stand.follower),
    ])
    expect(currentLeader).toMatchObject({
      consensusRole: 'leader',
      hasQuorum: true,
      leaderId: stand.leader,
      term: leader.term,
    })
    expect(currentFollower).toMatchObject({
      consensusRole: 'follower',
      hasQuorum: true,
      leaderId: stand.leader,
      term: leader.term,
    })

    expect(
      observer.delivery.sent
        .slice(listBeforeEdit.sent)
        .filter(({ socket, wire }) => {
          const { type, page, tableKey } = deliveryObject(wire)
          return (
            socket === listSocket &&
            page === languagePage &&
            (type === SIGNAL_TYPE_PAGE_SUBSCRIBE ||
              (type === SIGNAL_TYPE_TABLE_VIEWPORT &&
                tableKey === HILOS_I18N_LANGUAGES_TABLE))
          )
        }),
      'The original Languages window sends no fresh page or table request during the edit',
    ).toEqual([])
    expect(
      receivedOn(observer.delivery, listSocket, listBeforeEdit.received).filter(
        ({ type, data }) =>
          data.page === languagePage &&
          (type === SIGNAL_TYPE_PAGE_RESPONSE ||
            (type === SIGNAL_TYPE_TABLE_WINDOW &&
              data.tableKey === HILOS_I18N_LANGUAGES_TABLE)),
      ),
      'No fresh page or table snapshot can supply the disabled row',
    ).toEqual([])
  })

  confirmClusterAgentLoss(result)
})
