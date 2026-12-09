import { expect, test as base } from '../test.js'

import {
  CHANGE_LOG_FEED_PATH,
  CHANGE_LOG_TABLES_PATH,
  chooseChangeLogFeedTable,
  cleanupFixtures,
  type TestCleanup,
  dismissToasts,
  expectChangeLogFeedRow,
  expectChangeLogReceiptOpen,
  expectChangeLogValues,
  expectFreshChangeLogReceiptWriter,
  expectTrackedTableRecord,
  shownByTestId,
  clickSubmit,
  typeInto,
  gotoPage,
  tableRowKeyByText,
  createTestAdmin,
} from '../../../../../framework/frontend/e2e/index.js'
import {
  cancelCronPause,
  pauseCronRule,
} from '../../../../../framework/frontend/scripts/daemonMoments.mjs'
import {
  dictateModelAnswer,
  modelKey,
} from '../../../../../framework/frontend/scripts/standModel.mjs'
import { answerBotNow, openBotEdit, watchBotSearch } from '../helpers/bots.js'

// spec-owner: demo — chat's bots supply journaled long text and custom-trigger writes; chat's bot message counter is the only custom trigger in a Vue demo

const test = base.extend<{ cleanup: TestCleanup }>({ cleanup: cleanupFixtures })

// Only chat's bot description supplies long text to prove full receipt values
// and their omission from record history. The common change-log*.spec.ts
// scenarios exercise the section through account blocking.
test("keeps a bot description's full old and new values in its receipt and leaves them out of its record's history", async ({
  page,
}) => {
  const userId = await createTestAdmin(expect, page)
  const name = `AAA journal ${Date.now()}`
  // The bot form trims boundary whitespace before saving. Keep the inputs in
  // that saved form so the journal assertions below remain byte-for-byte.
  const before =
    'Before: a saved description.\n' +
    'The full old value stays in the journal. '.repeat(6).trimEnd()
  const after =
    'After: the complete new description.\n' +
    'The receipt renders every word and line. '.repeat(6).trimEnd()
  await gotoPage(expect, page, '/hilos/bots')
  await page.getByTestId('hilos-table-main-action').click()
  await typeInto(page.getByTestId('admin-bots-name'), name)
  await typeInto(page.getByTestId('admin-bots-description'), before)
  await page.getByTestId('admin-bots-active').uncheck()
  await clickSubmit(expect, page.getByTestId('admin-bots-save'))
  await expect(page.getByTestId('admin-bots-save')).toHaveCount(0)
  const botKey = await tableRowKeyByText(expect, page, name)
  await dismissToasts(page)
  await shownByTestId(page, `admin-bots-edit-${botKey}`).click()
  await typeInto(page.getByTestId('admin-bots-description'), after)
  await clickSubmit(expect, page.getByTestId('admin-bots-save'))
  await expect(page.getByTestId('admin-bots-save')).toHaveCount(0)
  await dismissToasts(page)

  await gotoPage(expect, page, CHANGE_LOG_FEED_PATH)
  await chooseChangeLogFeedTable(page, 'bot')
  await typeInto(page.getByTestId('hilos-table-search'), `#${userId}`)
  const { rowKey, receiptId } = await expectChangeLogFeedRow(
    expect,
    page,
    `bot #${botKey} · updated`,
    'bot_update',
  )
  await shownByTestId(page, `hilos-change-log-open-${rowKey}`).click()
  await expectChangeLogReceiptOpen(expect, page, receiptId)
  await expectChangeLogValues(expect, page, 'description', before, after)
  const detail = page.getByTestId('hilos-change-log-detail')
  const oldValue = detail.getByTestId(
    /^hilos-change-log-value-\d+-description-old$/,
  )
  const newValue = detail.getByTestId(
    /^hilos-change-log-value-\d+-description-new$/,
  )
  expect(await oldValue.textContent()).toBe(before)
  expect(await newValue.textContent()).toBe(after)

  const record = detail.getByTestId(/^hilos-change-log-receipt-record-\d+$/)
  await expect(record).toHaveText(`bot #${botKey}`)
  await record.click()
  await expect(page.getByTestId('modal')).toHaveCount(0)
  await expectTrackedTableRecord(expect, page, 'bot', botKey)
  const editKey = await tableRowKeyByText(expect, page, 'updated')
  const edit = shownByTestId(page, `hilos-table-row-${editKey}`)
  await expect(edit).toContainText(`#${botKey}`)
  await expect(edit).toContainText('description')
  await expect(edit).toContainText('long text changed')
  await expect(edit).not.toContainText(before)
  await expect(edit).not.toContainText(after)
  await expect(edit).toContainText('Web')
})

test("a bot's new message raises its message count under the message's receipt, marked by the custom trigger that wrote it", async ({
  page,
  cleanup,
}) => {
  const { pauseId } = await pauseCronRule('daemon/cleanup_history')
  cleanup.defer(() => cancelCronPause(pauseId))
  const key = modelKey()
  const name = `AAA journal ${key}`
  const answer = `A journaled bot reply ${key}`
  const botSearch = await watchBotSearch(page)
  await createTestAdmin(expect, page)

  await gotoPage(expect, page, '/hilos/bots')
  await page.getByTestId('hilos-table-main-action').click()
  await typeInto(page.getByTestId('admin-bots-name'), name)
  await typeInto(page.getByTestId('admin-bots-description'), key)
  await page.getByTestId('admin-bots-active').check()
  cleanup.defer(async () => {
    await openBotEdit(page, name, botSearch)
    await page.getByTestId('admin-bots-active').uncheck()
    await clickSubmit(expect, page.getByTestId('admin-bots-save'))
    await expect(page.getByTestId('admin-bots-save')).toHaveCount(0)
  })
  await clickSubmit(expect, page.getByTestId('admin-bots-save'))
  await expect(page.getByTestId('admin-bots-save')).toHaveCount(0)
  const botKey = await tableRowKeyByText(expect, page, name)

  await dictateModelAnswer(key, answer)
  await answerBotNow(Number(botKey))
  await gotoPage(expect, page, '/')
  await expect(
    page.getByTestId('event-text').filter({ hasText: answer }),
  ).toHaveText(answer)

  await gotoPage(expect, page, CHANGE_LOG_FEED_PATH)
  await chooseChangeLogFeedTable(page, 'bot')
  const action = 'bot_message'
  const record = `bot #${botKey}`
  const { rowKey, receiptId } = await expectChangeLogFeedRow(
    expect,
    page,
    `${record} · updated`,
    action,
  )
  await expectFreshChangeLogReceiptWriter(
    expect,
    page,
    rowKey,
    receiptId,
    'chat',
  )
  const detail = page.getByTestId('hilos-change-log-detail')
  const header = detail.locator(':scope > dl').first()
  await expect(
    header
      .locator('dt')
      .filter({ hasText: /^Source$/ })
      .locator('+ dd'),
  ).toHaveText(`bot:${botKey}`)
  await expect(detail.getByText(action, { exact: true })).toBeVisible()
  const entry = detail
    .getByTestId(/^hilos-change-log-entry-\d+$/)
    .filter({ has: page.getByText(record, { exact: true }) })
  const oldValue = entry.getByTestId(
    /^hilos-change-log-value-\d+-message_count-old$/,
  )
  const newValue = entry.getByTestId(
    /^hilos-change-log-value-\d+-message_count-new$/,
  )
  await expect(oldValue).toHaveText(/^\d+$/)
  await expect(newValue).toHaveText(/^\d+$/)
  const before = Number(await oldValue.textContent())
  const after = Number(await newValue.textContent())
  expect(after - before).toBe(1)
  await expect(
    entry.getByTestId(/^hilos-change-log-custom-trigger-\d+-message_count$/),
  ).toHaveText('Custom trigger chat_bot_message_count')
})

test('opens an untracked table from Tracked tables when a custom trigger hangs on it', async ({
  page,
}) => {
  await createTestAdmin(expect, page)
  await gotoPage(expect, page, CHANGE_LOG_TABLES_PATH)

  const search = page.getByTestId('hilos-table-search')
  await typeInto(search, 'event_message')
  const messageRow = shownByTestId(page, 'hilos-table-row-event_message')
  await expect(
    messageRow.getByRole('cell', { name: 'on 1', exact: true }),
  ).toBeVisible()

  await typeInto(search, 'bot')
  const botRow = shownByTestId(page, 'hilos-table-row-bot')
  await expect(
    botRow.getByRole('cell', { name: 'into 2', exact: true }),
  ).toBeVisible()

  await typeInto(search, 'event')
  const attachmentRow = shownByTestId(page, 'hilos-table-row-event_attachment')
  await expect(attachmentRow).toBeVisible()
  await expect(
    attachmentRow.getByTestId('hilos-change-log-open-table-event_attachment'),
  ).toHaveCount(0)

  await shownByTestId(page, 'hilos-change-log-open-table-event_message').click()
  const heading = page.getByRole('heading', { level: 1 })
  await expect(heading).toHaveText('event_message')
  await shownByTestId(page, 'hilos-change-log-table-link-triggers').click()
  await expect(
    page.getByTestId('hilos-change-log-table-triggers').getByRole('table'),
  ).toContainText('chat_bot_message_count')
})
