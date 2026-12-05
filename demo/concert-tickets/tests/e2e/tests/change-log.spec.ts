import { expect, test } from '../test.js'
import { HilosPages } from '../../../../../framework/frontend/core/src/routing/hilosPages.js'
import { CHANGE_LOG_TRANSFER_RULE } from '../../../../../framework/frontend/scripts/changeLogArchive.mjs'
import { fireCronRule } from '../../../../../framework/frontend/scripts/daemonMoments.mjs'

import {
  advanceTableToRow,
  borrowSetting,
  cleanupFixtures,
  createTestUser,
  grantAdminToSelf,
  CHANGE_LOG_BLOCK_ACTION,
  CHANGE_LOG_FEED_PATH,
  CHANGE_LOG_PATH,
  chooseChangeLogFeedTable,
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
  expectDocumentUnchanged,
  leaveMonthInArchive,
  markDocument,
  shownByTestId,
  type TestCleanup,
  clickSubmit,
  typeInto,
  gotoPage,
  signUpAdmin,
} from '../../../../../framework/frontend/e2e/index.js'

// The migration this demo journals hilos_user from: the header of its generated
// backend/Database/Migration/Triggers/hilos_cl_hilos_user_after_insert.sql.
const HILOS_USER_JOURNALED_SINCE = 17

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

archiveTest.describe('retention changes', () => {
  // Both scenarios borrow the same setting and must finish restoring it first.
  archiveTest.describe.configure({ mode: 'default' })

  archiveTest(
    'saves a new retention term and updates the Overview rule',
    async ({ page, cleanup }) => {
      await borrowSetting(cleanup, 'change_log.retention_months')
      await grantAdminToSelf(expect, page)
      await gotoPage(expect, page, CHANGE_LOG_PATH)

      const rule = page.getByTestId('hilos-change-log-retention-rule')
      await expect(rule).toHaveText('Keep forever')
      await clickSubmit(
        expect,
        page.getByTestId('hilos-change-log-retention-edit'),
      )
      const modal = page.getByTestId('modal')
      await expect(modal).toBeVisible()
      await modal.getByTestId('hilos-change-log-retention-option-12').check()
      await clickSubmit(
        expect,
        modal.getByTestId('hilos-change-log-retention-save'),
      )
      await expect(modal).toBeHidden()
      await expect(
        page
          .getByTestId('hilos-toast-success')
          .getByText('Rule saved — the transfer runs tonight.', {
            exact: true,
          }),
      ).toBeVisible()
      await expect(rule).toHaveText(
        'Keep in the database for 1 year; older batches go to the archive',
      )
    },
  )

  archiveTest(
    'returns a batch from Archive, reads its receipt, and sends the batch back',
    async ({ page, cleanup }) => {
      const { month, entries, receiptId } = await leaveMonthInArchive(
        cleanup,
        expect,
      )
      await grantAdminToSelf(expect, page)
      await gotoPage(expect, page, CHANGE_LOG_PATH)
      await expect(
        page.getByTestId('hilos-change-log-tile-archive'),
      ).toHaveText('1 batch')
      await page.getByTestId('hilos-change-log-link-archive').click()
      await expectChangeLogArchive(expect, page)

      const table = page.getByRole('table', { name: 'Change Log', exact: true })
      const batch = table.getByTestId(`hilos-table-row-${month}`)
      const modal = page.getByTestId('modal')
      const archiveTab = page.getByTestId(
        `hilos-page-tab-${HilosPages.CHANGE_LOG_ARCHIVE}`,
      )
      const feedTab = page.getByTestId(
        `hilos-page-tab-${HilosPages.CHANGE_LOG_FEED}`,
      )
      await expect(batch).toContainText('In the archive')
      await expect(
        batch.getByRole('cell', { name: String(entries), exact: true }),
      ).toBeVisible()

      await test.step('returns the archived month in the open viewport', async () => {
        await markDocument(page)
        await batch
          .getByTestId(`hilos-change-log-batch-return-${month}`)
          .click()
        await expect(modal).toBeVisible()
        await clickSubmit(
          expect,
          modal.getByTestId('hilos-change-log-batch-return-confirm'),
        )
        await expect(modal).toBeHidden()
        await expect(
          page
            .getByTestId('hilos-toast-success')
            .getByText(`Month ${month} is returning to the database`, {
              exact: true,
            }),
        ).toBeVisible()
        await expect(batch).toContainText('Returned to the database')
        await expectDocumentUnchanged(expect, page)
      })

      await test.step('reads the returned receipt in Feed', async () => {
        await dismissToasts(page)
        await feedTab.click()
        await expectChangeLogFeed(expect, page)
        const rowKey = `receipt:${receiptId}`
        await advanceTableToRow(expect, page, rowKey)
        await table
          .getByTestId(`hilos-table-row-${rowKey}`)
          .getByTestId(`hilos-change-log-open-${rowKey}`)
          .click()
        await expectChangeLogReceiptOpen(expect, page, String(receiptId))
        await expect(
          modal.getByTestId(/^hilos-change-log-entry-\d+$/),
        ).toHaveCount(entries)
        await modal.getByTestId('hilos-change-log-detail-close').click()
        await expect(modal).toBeHidden()
      })

      await test.step('sends the month back and sees the transfer in the open viewport', async () => {
        await archiveTab.click()
        await expectChangeLogArchive(expect, page)
        await markDocument(page)
        await batch
          .getByTestId(`hilos-change-log-batch-send-back-${month}`)
          .click()
        await expect(modal).toBeVisible()
        await clickSubmit(
          expect,
          modal.getByTestId('hilos-change-log-batch-send-back-confirm'),
        )
        await expect(modal).toBeHidden()
        await expect(
          page
            .getByTestId('hilos-toast-success')
            .getByText(`Month ${month} leaves for the archive tonight`, {
              exact: true,
            }),
        ).toBeVisible()
        await fireCronRule(CHANGE_LOG_TRANSFER_RULE)
        await expect(batch).toContainText('In the archive')
        await expectDocumentUnchanged(expect, page)
      })
    },
  )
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
    const adminId = await grantAdminToSelf(expect, page)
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
  await expectTrackedTableRecord(
    expect,
    page,
    'hilos_user',
    String(userId),
    HILOS_USER_JOURNALED_SINCE,
  )
  const receiptId = await expectRegistrationHistory(expect, page)
  await gotoPage(expect, page, CHANGE_LOG_FEED_PATH)
  const rowKey = await expectRegistrationFeedRow(expect, page, receiptId)
  await shownByTestId(page, `hilos-change-log-open-${rowKey}`).click()
  await expectChangeLogReceiptOpen(expect, page, receiptId)
  await expectRegistrationReceiptFacts(expect, page, userId)
  await page.getByTestId('hilos-change-log-detail-close').click()
  await expect(page.getByTestId('modal')).toHaveCount(0)
})
