import { expect, test } from '../test.js'
import { HilosPages } from '../../../../../framework/frontend/core/src/routing/hilosPages.js'
import { CHANGE_LOG_TRANSFER_RULE } from '../../../../../framework/frontend/scripts/changeLogArchive.mjs'
import { fireCronRule } from '../../../../../framework/frontend/scripts/daemonMoments.mjs'

import {
  createTestUser,
  createTestAdmin,
  grantAdminToSelf,
  CHANGE_LOG_BLOCK_ACTION,
  CHANGE_LOG_FEED_PATH,
  CHANGE_LOG_PATH,
  advanceTableToRow,
  chooseChangeLogFeedTable,
  cleanupFixtures,
  dismissToasts,
  expectChangeLogArchive,
  expectChangeLogDashboardCard,
  expectChangeLogFeedRow,
  expectChangeLogOverview,
  expectChangeLogFeed,
  expectChangeLogReceiptOpen,
  expectChangeLogValues,
  expectRegistrationFeedRow,
  expectRegistrationHistory,
  expectRegistrationReceiptFacts,
  expectTrackedTableRecord,
  shownByTestId,
  clickSubmit,
  typeInto,
  gotoPage,
  leaveMonthInArchive,
  setChangeLogRetention,
  signUpAdmin,
  type TestCleanup,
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
  await expectTrackedTableRecord(expect, page, 'hilos_user', String(userId), 15)
  const receiptId = await expectRegistrationHistory(expect, page)
  await gotoPage(expect, page, CHANGE_LOG_FEED_PATH)
  const rowKey = await expectRegistrationFeedRow(expect, page, receiptId)
  await shownByTestId(page, `hilos-change-log-open-${rowKey}`).click()
  await expectChangeLogReceiptOpen(expect, page, receiptId)
  await expectRegistrationReceiptFacts(expect, page, userId)
  await page.getByTestId('hilos-change-log-detail-close').click()
  await expect(page.getByTestId('modal')).toHaveCount(0)
})

archiveTest(
  'returns, sends back, and keeps an archive month from Change Log',
  async ({ page, cleanup }) => {
    const { month, receiptId, entries } = await leaveMonthInArchive(
      cleanup,
      expect,
    )
    await grantAdminToSelf(expect, page)
    await gotoPage(expect, page, CHANGE_LOG_PATH)
    const archiveCount = page.getByTestId('hilos-change-log-tile-archive')
    const retentionRule = page.getByTestId('hilos-change-log-retention-rule')
    const archiveLink = page.getByTestId('hilos-change-log-link-archive')
    await expect(archiveCount).toHaveText('1 batch')
    await expect(retentionRule).toHaveText(
      'Keep in the database for 3 months; older batches go to the archive',
    )

    const table = page.getByRole('table', { name: 'Change Log', exact: true })
    const batch = table.getByTestId(`hilos-table-row-${month}`)
    const success = page.getByTestId('hilos-toast-success')

    await test.step('returns the archived month and reads its receipt in Feed', async () => {
      await archiveLink.click()
      await expectChangeLogArchive(expect, page)
      await expect(batch).toContainText('In the archive')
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
        success.getByText(`Month ${month} is returning to the database`, {
          exact: true,
        }),
      ).toBeVisible()
      await expect(batch).toContainText('Returned to the database')

      await page
        .getByTestId(`hilos-page-tab-${HilosPages.CHANGE_LOG_FEED}`)
        .click()
      await expectChangeLogFeed(expect, page)
      const rowKey = `receipt:${receiptId}`
      await advanceTableToRow(expect, page, rowKey)
      await table
        .getByTestId(`hilos-table-row-${rowKey}`)
        .getByTestId(`hilos-change-log-open-${rowKey}`)
        .click()
      await expectChangeLogReceiptOpen(expect, page, String(receiptId))
      const modal = page.getByTestId('modal')
      await expect(
        modal.getByTestId('hilos-change-log-changes-heading'),
      ).toBeVisible()
      await expect(
        modal.getByRole('heading', { name: /^hilos_setting #\d+/ }),
      ).toHaveCount(entries)
      await modal.getByTestId('hilos-change-log-detail-close').click()
      await expect(modal).toBeHidden()
      await dismissToasts(page)
    })

    await test.step('sends the returned month back on the next transfer', async () => {
      await page
        .getByTestId(`hilos-page-tab-${HilosPages.CHANGE_LOG_ARCHIVE}`)
        .click()
      await expectChangeLogArchive(expect, page)
      await batch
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
        success.getByText(`Month ${month} leaves for the archive tonight`, {
          exact: true,
        }),
      ).toBeVisible()
      await expect(
        batch.getByTestId(`hilos-change-log-batch-sent-back-${month}`),
      ).toBeVisible()

      await fireCronRule(CHANGE_LOG_TRANSFER_RULE)
      await expect(batch).toContainText('In the archive')
    })

    await test.step('keeps new journal entries forever and the existing archive month', async () => {
      await page.getByTestId(`hilos-page-tab-${HilosPages.CHANGE_LOG}`).click()
      await setChangeLogRetention(expect, page, 'Forever — the default')
      await expect(
        success.getByText('Rule saved — nothing more moves to the archive.', {
          exact: true,
        }),
      ).toBeVisible()
      await expect(retentionRule).toHaveText('Keep forever')
      await expect(archiveCount).toHaveText('1 batch')
      await dismissToasts(page)
      await archiveLink.click()
      await expectChangeLogArchive(expect, page)
      await expect(batch).toContainText('In the archive')
    })
  },
)
