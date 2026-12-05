import { expect, test } from '../test.js'
import { setAdminViewMode } from '../../../../../framework/frontend/scripts/adminViewMode.mjs'
import { HilosPages } from '../../../../../framework/frontend/core/src/routing/hilosPages.js'

import {
  createTestUser,
  createTestAdmin,
  grantAdminToSelf,
  CHANGE_LOG_BLOCK_ACTION,
  CHANGE_LOG_ARCHIVE_PATH,
  CHANGE_LOG_FEED_PATH,
  CHANGE_LOG_PATH,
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

archiveTest.describe('Change Log archive', () => {
  // Both scenarios borrow the same archive and retention setting.
  archiveTest.describe.configure({ mode: 'default' })

  archiveTest(
    'saves a finite term and then keeps new entries forever while the archived month stays readable',
    async ({ page, cleanup }) => {
      const { month } = await leaveMonthInArchive(cleanup, expect)
      await grantAdminToSelf(expect, page)
      await gotoPage(expect, page, CHANGE_LOG_PATH)
      const rule = page.getByTestId('hilos-change-log-retention-rule')
      const success = page.getByTestId('hilos-toast-success')

      await setChangeLogRetention(expect, page, '1 year')
      await expect(rule).toHaveText(
        'Keep in the database for 1 year; older batches go to the archive',
      )
      await expect(
        success.getByText('Rule saved — the transfer runs tonight.', {
          exact: true,
        }),
      ).toBeVisible()

      await setChangeLogRetention(expect, page, 'Forever — the default')
      await expect(rule).toHaveText('Keep forever')
      await expect(
        success.getByText('Rule saved — nothing more moves to the archive.', {
          exact: true,
        }),
      ).toBeVisible()
      await dismissToasts(page)
      await page.getByTestId('hilos-change-log-link-archive').click()
      await expectChangeLogArchive(expect, page)
      await expect(page.getByTestId(`hilos-table-row-${month}`)).toContainText(
        'In the archive',
      )
    },
  )

  archiveTest(
    'lets a viewer read the archived month and inspect its return and retention dialogs',
    async ({ page, cleanup }) => {
      const { month } = await leaveMonthInArchive(cleanup, expect)
      cleanup.defer(() => setAdminViewMode(false))
      await setAdminViewMode(true)
      await gotoPage(expect, page, CHANGE_LOG_ARCHIVE_PATH)
      await expectChangeLogArchive(expect, page)
      await expect(page.getByTestId('view-mode-banner')).toBeVisible()
      const batch = page.getByTestId(`hilos-table-row-${month}`)
      await expect(batch).toContainText('In the archive')
      await batch.getByTestId(`hilos-change-log-batch-return-${month}`).click()
      const modal = page.getByRole('dialog')
      await expect(modal).toBeVisible()
      await expect(
        modal.getByTestId('hilos-change-log-batch-return-confirm'),
      ).toBeDisabled()
      await modal.getByTestId('hilos-change-log-batch-return-cancel').click()
      await expect(modal).toBeHidden()

      await page.getByTestId(`hilos-page-tab-${HilosPages.CHANGE_LOG}`).click()
      await page.getByTestId('hilos-change-log-retention-edit').click()
      await expect(modal).toBeVisible()
      const current = modal.getByTestId('hilos-change-log-retention-current')
      await expect(current).toBeVisible()
      await expect(current).toHaveText('Currently: 3 months')
      await expect(
        modal.getByTestId('hilos-change-log-retention-option-3'),
      ).toBeChecked()
      const oneYear = modal.getByTestId('hilos-change-log-retention-option-12')
      await oneYear.check()
      await expect(oneYear).toBeChecked()
      await expect(
        modal.getByTestId('hilos-change-log-retention-save'),
      ).toBeDisabled()
    },
  )
})
