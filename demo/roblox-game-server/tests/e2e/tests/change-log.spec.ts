import type { Page } from '@playwright/test'
import { expect, test } from '../test.js'
import { fireCronRule } from '../../../../../framework/frontend/scripts/daemonMoments.mjs'
import { CHANGE_LOG_TRANSFER_RULE } from '../../../../../framework/frontend/scripts/changeLogArchive.mjs'

import {
  borrowSetting,
  setChangeLogRetention,
  CHANGE_LOG_BLOCK_ACTION,
  CHANGE_LOG_PATH,
  CHANGE_LOG_ARCHIVE_PATH,
  CHANGE_LOG_NOISY_PATH,
  CHANGE_LOG_FEED_PATH,
  CHANGE_LOG_TABLES_PATH,
  advanceTableToRow,
  chooseChangeLogFeedTable,
  cleanupFixtures,
  dismissToasts,
  expectChangeLogDashboardCard,
  expectChangeLogSectionHead,
  expectChangeLogNoisyColumns,
  expectChangeLogArchive,
  expectTrackedTablesPage,
  expectChangeLogFeedRow,
  expectChangeLogOverview,
  expectChangeLogFeed,
  expectChangeLogReceiptOpen,
  expectChangeLogReceiptMoment,
  expectChangeLogTimes,
  expectTimeZoneEnvironment,
  expectChangeLogValues,
  expectRegistrationFeedRow,
  expectRegistrationHistory,
  expectRegistrationReceiptFacts,
  expectTrackedTableRecord,
  forwardSessionTimeZone,
  shownByTestId,
  watchChangeLogDisplay,
  watchSocketFrames,
  expectPageReady,
  clickSubmit,
  leaveMonthInArchive,
  type TestCleanup,
  typeInto,
  deliveryObject,
  gotoPage,
  signUpAdmin,
  createTestAdmin,
  createTestUser,
  grantAdminToSelf,
} from '../../../../../framework/frontend/e2e/index.js'

const archiveTest = test.extend<{ cleanup: TestCleanup }>({
  cleanup: cleanupFixtures,
})

test('opens Change Log from the admin dashboard with its overview and feed', async ({
  page,
}) => {
  await grantAdminToSelf(expect, page)
  await gotoPage(expect, page, '/hilos')

  await expectChangeLogDashboardCard(expect, page)
  await page.getByTestId('dashboard-card-hilos_change_log').click()
  await expectChangeLogOverview(expect, page)
  await gotoPage(expect, page, CHANGE_LOG_FEED_PATH)
  await expectChangeLogFeed(expect, page)
})

const SECTION = [
  { key: 'hilos_change_log', label: 'Overview', path: CHANGE_LOG_PATH },
  { key: 'hilos_change_log_feed', label: 'Feed', path: CHANGE_LOG_FEED_PATH },
  {
    key: 'hilos_change_log_tables',
    label: 'Tracked tables',
    path: CHANGE_LOG_TABLES_PATH,
  },
  {
    key: 'hilos_change_log_noisy',
    label: 'Noisy columns',
    path: CHANGE_LOG_NOISY_PATH,
  },
  {
    key: 'hilos_change_log_archive',
    label: 'Archive',
    path: CHANGE_LOG_ARCHIVE_PATH,
  },
] as const

/** Observe the real first answer, including a missing payload as failed evidence. */
function watchSectionReplies(page: Page) {
  const replies: Array<{ socket: number; page: string; payload: unknown }> = []
  const observer = watchSocketFrames(page, ({ socket, wire }) => {
    const message = wire as
      | { type?: unknown; data?: { page?: unknown; payload?: unknown } }
      | undefined
    if (
      message?.type === 'page_response' &&
      typeof message.data?.page === 'string'
    ) {
      replies.push({
        socket,
        page: message.data.page,
        payload: message.data.payload,
      })
    }
  })
  return { replies, sockets: observer.sockets, stop: observer.stop }
}

/** The first response carries the whole section identity and that page's own data. */
function expectFirstSectionReply(
  replies: ReturnType<typeof watchSectionReplies>['replies'],
  key: string,
): void {
  const first = replies.find((reply) => reply.page === key)
  expect(first).toBeDefined()
  const data = deliveryObject(deliveryObject(first!.payload).data)
  expect(Object.hasOwn(deliveryObject(data.pageHeadOwner), 'icon')).toBe(false)
  expect(first!.payload).toMatchObject({
    data: {
      pageHeadOwner: {
        page: 'hilos_change_log',
        label: 'Change Log',
        lead: 'Who changed what in the tracked tables, and through which action.',
      },
      pageBreadcrumb: [
        { page: 'hilos', label: 'Hilos' },
        { page: 'hilos_change_log', label: 'Change Log' },
      ],
      pageTabs: SECTION.map(({ key, label }) => ({ page: key, label })),
      pageChildren: [],
    },
  })
  if (key === 'hilos_change_log' || key === 'hilos_change_log_feed') {
    expect(first!.payload).toMatchObject({
      data: {
        changeLogOverview: {
          journalEntries: expect.any(Number),
          journalBytes: expect.any(Number),
          journaledTables: expect.arrayContaining(['hilos_user']),
          liveTables: expect.any(Number),
        },
      },
    })
  }
  if (key === 'hilos_change_log') {
    expect(first!.payload).toMatchObject({
      data: {
        changeLogOverview: {
          archive: {
            batchCount: 0,
            databaseBytes: 0,
            fileBytes: null,
            oldestMonth: null,
          },
          retentionMonths: 0,
        },
      },
    })
  }
  const table =
    key === 'hilos_change_log_feed'
      ? 'hilosChangeLogFeed'
      : key === 'hilos_change_log_tables'
        ? 'hilosChangeLogTables'
        : key === 'hilos_change_log_noisy'
          ? 'hilosChangeLogNoisyColumns'
          : undefined
  if (table) {
    expect(first!.payload).toMatchObject({
      windows: {
        [table]: { rows: expect.any(Array), totalCount: expect.any(Number) },
      },
    })
  }
  if (key === 'hilos_change_log_noisy') {
    expect(first!.payload).toMatchObject({
      data: {
        changeLogNoisyColumns: expect.arrayContaining([
          expect.objectContaining({
            table: 'hilos_user',
            column: 'last_activity',
          }),
        ]),
      },
    })
  }
  if (key === 'hilos_change_log_archive') {
    const windows = deliveryObject(deliveryObject(first!.payload).windows)
    expect(Object.keys(windows)).toEqual(['hilosChangeLogBatches'])
    expect(windows.hilosChangeLogBatches).toMatchObject({
      rows: expect.any(Array),
      totalCount: expect.any(Number),
    })
  }
}

test('shows the empty archive and default retention on Overview and navigates its tiles and section tabs with Back', async ({
  page,
}) => {
  const observed = watchSectionReplies(page)
  try {
    await grantAdminToSelf(expect, page)
    await gotoPage(expect, page, CHANGE_LOG_PATH)
    await expectChangeLogOverview(expect, page)
    expectFirstSectionReply(observed.replies, SECTION[0].key)
    await expect(page.getByTestId('hilos-change-log-tile-archive')).toHaveText(
      'Empty',
    )
    const retention = page.getByTestId('hilos-change-log-retention-rule')
    await expect(retention).toHaveText('Keep forever')
    const archive = page.getByTestId('hilos-change-log-link-archive')
    await expect(archive).toHaveRole('link')
    await expect(archive).toHaveAccessibleName('In archive')
    await expect(archive).toHaveAttribute('href', CHANGE_LOG_ARCHIVE_PATH)
    await archive.click()
    await expectChangeLogArchive(expect, page)
    expectFirstSectionReply(observed.replies, SECTION[4].key)
    await page.goBack()
    await expectPageReady(expect, page)
    await expectChangeLogOverview(expect, page)

    const feed = page.getByTestId('hilos-change-log-link-feed')
    await expect(feed).toHaveRole('link')
    await expect(feed).toHaveAttribute('href', CHANGE_LOG_FEED_PATH)
    await feed.click()
    await expectChangeLogFeed(expect, page)
    await page.goBack()
    await expectPageReady(expect, page)
    await expectChangeLogOverview(expect, page)
    const tables = page.getByTestId('hilos-change-log-link-tables')
    await expect(tables).toHaveRole('link')
    await expect(tables).toHaveAttribute('href', CHANGE_LOG_TABLES_PATH)
    await tables.click()
    await expectTrackedTablesPage(expect, page)
    for (const section of [
      SECTION[3],
      SECTION[0],
      SECTION[1],
      SECTION[2],
      SECTION[4],
    ]) {
      const repliesBeforeTab = observed.replies.length
      await page.getByTestId(`hilos-page-tab-${section.key}`).click()
      await expectPageReady(expect, page)
      await expect(page).toHaveURL(new RegExp(`${section.path}$`))
      await expectChangeLogSectionHead(expect, page, section.key)
      const replies =
        section.key === SECTION[4].key
          ? observed.replies.slice(repliesBeforeTab)
          : observed.replies
      expectFirstSectionReply(replies, section.key)
    }
    expect(observed.replies.some((reply) => reply.page === 'hilos')).toBe(false)
  } finally {
    observed.stop()
  }
})

archiveTest(
  'the administrator changes the retention on Overview and the rule says the new term',
  async ({ page, cleanup }) => {
    await borrowSetting(cleanup, 'change_log.retention_months')
    await grantAdminToSelf(expect, page)
    await gotoPage(expect, page, CHANGE_LOG_PATH)
    await expectChangeLogOverview(expect, page)

    await setChangeLogRetention(expect, page, '1 year')
    await expect(
      page
        .getByTestId('hilos-toasts')
        .getByText('Rule saved — the transfer runs tonight.'),
    ).toBeVisible()
    await expect(
      page.getByTestId('hilos-change-log-retention-rule'),
    ).toHaveText(
      'Keep in the database for 1 year; older batches go to the archive',
    )
  },
)

archiveTest(
  'shows a month the nightly transfer moved on Overview and the Archive tab',
  async ({ page, cleanup }) => {
    const { month, entries, receiptId } = await leaveMonthInArchive(
      cleanup,
      expect,
    )
    await grantAdminToSelf(expect, page)
    await gotoPage(expect, page, CHANGE_LOG_PATH)
    await expect(page.getByTestId('hilos-change-log-tile-archive')).toHaveText(
      '1 batch',
    )
    await expect(
      page.getByTestId('hilos-change-log-retention-rule'),
    ).toHaveText(
      'Keep in the database for 3 months; older batches go to the archive',
    )

    await page.getByTestId('hilos-change-log-link-archive').click()
    await expectChangeLogArchive(expect, page)
    const archiveTable = page.getByRole('table', {
      name: 'Change Log',
      exact: true,
    })
    const batch = archiveTable.getByTestId(`hilos-table-row-${month}`)
    await expect(batch).toContainText('In the archive')
    const records = archiveTable.getByRole('columnheader', {
      name: 'Records',
      exact: true,
    })
    const recordsColumn = await records.evaluate(
      (header) => (header as HTMLTableCellElement).cellIndex,
    )
    await expect(batch.getByRole('cell').nth(recordsColumn)).toHaveText(
      String(entries),
    )

    await test.step('returns the archived month and opens its receipt in Feed', async () => {
      await batch.getByTestId(`hilos-change-log-batch-return-${month}`).click()
      const dialog = page.getByRole('dialog').filter({
        has: page.getByTestId('hilos-change-log-batch-return'),
      })
      await expect(dialog).toBeVisible()
      await clickSubmit(
        expect,
        dialog.getByTestId('hilos-change-log-batch-return-confirm'),
      )
      await expect(dialog).toBeHidden()
      await expect(
        page
          .getByTestId('hilos-toast-success')
          .getByText(`Month ${month} is returning to the database`, {
            exact: true,
          }),
      ).toBeVisible()
      await expect(batch).toContainText('Returned to the database')

      await page.getByTestId(`hilos-page-tab-${SECTION[1].key}`).click()
      await expectChangeLogFeed(expect, page)
      const rowKey = `receipt:${receiptId}`
      await advanceTableToRow(expect, page, rowKey)
      const receipt = page
        .getByRole('table', { name: 'Change Log', exact: true })
        .getByTestId(`hilos-table-row-${rowKey}`)
      await receipt.getByTestId(`hilos-change-log-open-${rowKey}`).click()
      await expectChangeLogReceiptOpen(expect, page, String(receiptId))
      await expect(
        page
          .getByTestId('modal')
          .getByTestId('hilos-change-log-changes-heading'),
      ).toBeVisible()
    })

    await test.step('sends the returned month back to the archive overnight', async () => {
      await page.getByTestId('hilos-change-log-detail-close').click()
      await expect(page.getByTestId('modal')).toHaveCount(0)
      await dismissToasts(page)

      await page.getByTestId(`hilos-page-tab-${SECTION[4].key}`).click()
      await expectChangeLogArchive(expect, page)

      const archiveRow = page
        .getByRole('table', { name: 'Change Log', exact: true })
        .getByTestId(`hilos-table-row-${month}`)
      await archiveRow
        .getByTestId(`hilos-change-log-batch-send-back-${month}`)
        .click()
      const dialog = page.getByRole('dialog').filter({
        has: page.getByTestId('hilos-change-log-batch-send-back'),
      })
      await expect(dialog).toBeVisible()
      await clickSubmit(
        expect,
        dialog.getByTestId('hilos-change-log-batch-send-back-confirm'),
      )
      await expect(dialog).toBeHidden()
      await expect(
        page
          .getByTestId('hilos-toast-success')
          .getByText(`Month ${month} leaves for the archive tonight`, {
            exact: true,
          }),
      ).toBeVisible()

      await fireCronRule(CHANGE_LOG_TRANSFER_RULE)
      await expect(archiveRow).toContainText('In the archive')
    })
  },
)

for (const section of [SECTION[1], SECTION[3], SECTION[4]]) {
  test(`opens ${section.label} directly with its first complete answer and keeps it through F5`, async ({
    page,
  }) => {
    const observed = watchSectionReplies(page)
    try {
      await grantAdminToSelf(expect, page)
      await gotoPage(expect, page, section.path)
      if (section.key === 'hilos_change_log_feed')
        await expectChangeLogFeed(expect, page)
      else if (section.key === 'hilos_change_log_noisy')
        await expectChangeLogNoisyColumns(expect, page)
      else await expectChangeLogArchive(expect, page)
      expectFirstSectionReply(observed.replies, section.key)
      expect(
        observed.replies.some(
          (reply) =>
            reply.page === 'hilos' || reply.page === 'hilos_change_log',
        ),
      ).toBe(false)
      const socketsBeforeReload = observed.sockets()
      await page.reload()
      await expectPageReady(expect, page)
      await expectChangeLogSectionHead(expect, page, section.key)
      if (section.key === 'hilos_change_log_feed')
        await expectChangeLogFeed(expect, page)
      else if (section.key === 'hilos_change_log_noisy')
        await expectChangeLogNoisyColumns(expect, page)
      else {
        await expectChangeLogArchive(expect, page)
        expectFirstSectionReply(
          observed.replies.filter(({ socket }) => socket > socketsBeforeReload),
          section.key,
        )
      }
      expect(
        observed.replies.filter((reply) => reply.page === section.key),
      ).toHaveLength(2)
    } finally {
      observed.stop()
    }
  })
}

test('opens a block receipt with old and new values and returns keyboard focus', async ({
  browser,
  page,
}) => {
  const { baseURL, ignoreHTTPSErrors } = test.info().project.use
  const personContext = await browser.newContext({
    baseURL,
    ignoreHTTPSErrors,
  })
  const personPage = await personContext.newPage()
  try {
    const adminId = await createTestAdmin(expect, page)
    const person = await createTestUser(expect, personPage)
    await gotoPage(expect, page, `/hilos/user/${person.userId}`)
    await clickSubmit(expect, page.getByTestId('hilos-user-block-open'))
    await expect(page.getByTestId('modal')).toBeVisible()
    await clickSubmit(expect, page.getByTestId('hilos-user-lifecycle-confirm'))
    await expect(page.getByTestId('modal')).toBeHidden()
    await dismissToasts(page)

    await gotoPage(expect, page, CHANGE_LOG_FEED_PATH)
    await chooseChangeLogFeedTable(page, 'hilos_user')
    await typeInto(page.getByTestId('hilos-table-search'), `#${adminId}`)
    const { rowKey, receiptId } = await expectChangeLogFeedRow(
      expect,
      page,
      `hilos_user #${person.userId} · updated`,
      CHANGE_LOG_BLOCK_ACTION,
    )

    const opener = shownByTestId(page, `hilos-change-log-open-${rowKey}`)
    await expect(opener).toHaveAccessibleName(`View receipt #${receiptId}`)
    await opener.focus()
    await page.keyboard.press('Enter')
    await expectChangeLogReceiptOpen(expect, page, receiptId)
    const modal = page.getByTestId('modal')
    await expect(modal).toBeFocused()
    const detail = page.getByTestId('hilos-change-log-detail')
    await expect(detail).toContainText(`hilos_user #${person.userId}`)
    await expect(detail).toContainText(CHANGE_LOG_BLOCK_ACTION)
    await expectChangeLogValues(expect, page, 'block', '0', '1')
    await page.keyboard.press('Escape')
    await expect(modal).toHaveCount(0)
    await expect(opener).toBeFocused()
  } finally {
    await personContext.close()
  }
})

test('its registration receipt shows person and identity creation as facts without personal values', async ({
  page,
}) => {
  const userId = await signUpAdmin(expect, page)
  // The zone the browser names at sign-up rides the registration's receipt, so
  // the feed sums the person's entries without a key: the history names it.
  await gotoPage(
    expect,
    page,
    `/hilos/change-log/table/hilos_user/history/${userId}`,
  )
  await expectTrackedTableRecord(expect, page, 'hilos_user', String(userId), 17)
  const receiptId = await expectRegistrationHistory(expect, page)
  await gotoPage(expect, page, CHANGE_LOG_FEED_PATH)
  const rowKey = await expectRegistrationFeedRow(expect, page, receiptId)
  await shownByTestId(page, `hilos-change-log-open-${rowKey}`).click()
  await expectChangeLogReceiptOpen(expect, page, receiptId)
  await expectRegistrationReceiptFacts(expect, page, userId)
  await page.getByTestId('hilos-change-log-detail-close').click()
  await expect(page.getByTestId('modal')).toHaveCount(0)
})

test.describe('Change Log reader time zone', () => {
  test.use({ timezoneId: 'Indian/Kerguelen' })

  test('renders the delivered own zone and returns the same receipt and feed to Automatic', async ({
    page,
  }) => {
    // This proves display of an existing session contract. The real daemon
    // still supplies the receipt and feed; backend zone writes are HIL-1580.
    const socket = await forwardSessionTimeZone(page, 'Europe/Kyiv')
    try {
      const userId = await signUpAdmin(expect, page)
      await expectTimeZoneEnvironment(expect, page, socket.frames, {
        browserTimeZone: 'Indian/Kerguelen',
        projectTimeZone: 'Europe/Warsaw',
      })
      await gotoPage(
        expect,
        page,
        `/hilos/change-log/table/hilos_user/history/${userId}`,
      )
      const receiptId = await expectRegistrationHistory(expect, page)
      await gotoPage(expect, page, CHANGE_LOG_FEED_PATH)
      const rowKey = await expectRegistrationFeedRow(expect, page, receiptId)
      await shownByTestId(page, `hilos-change-log-open-${rowKey}`).click()
      await expectChangeLogReceiptOpen(expect, page, receiptId)
      await expect(
        page.getByTestId('hilos-change-log-receipt-time'),
      ).toBeVisible()
      const createdAt = expectChangeLogReceiptMoment(
        expect,
        socket.frames,
        receiptId,
      )
      const ownTime = await expectChangeLogTimes(
        expect,
        page,
        receiptId,
        createdAt,
        'Europe/Kyiv',
      )
      const display = await watchChangeLogDisplay(expect, page, receiptId)
      const session = socket.sessions.at(-1)
      expect(session).toMatchObject({
        data: {
          entities: { currentUser: { id: userId, timeZone: 'Europe/Kyiv' } },
        },
      })
      const sockets = socket.sockets()

      socket.replay(null)
      const automaticTime = await expectChangeLogTimes(
        expect,
        page,
        receiptId,
        createdAt,
        'Indian/Kerguelen',
      )
      expect(automaticTime).not.toBe(ownTime)
      expect(socket.sessions.at(-1)).toMatchObject({
        data: { entities: { currentUser: { id: userId, timeZone: null } } },
      })
      expect(socket.sockets()).toBe(sockets)
      expect(
        expectChangeLogReceiptMoment(expect, socket.frames, receiptId),
      ).toBe(createdAt)
      await display.unchanged()
      await display.dispose()
    } finally {
      socket.dispose()
    }
  })
})
