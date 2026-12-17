import { expect, test as base } from '../test.js'
import { registerContactsScenarios } from '../../../../../framework/frontend/e2e/contactsScenarios.js'
import {
  PAGE_READY,
  cleanupFixtures,
  countSentFrames,
  gotoPage,
  holdSocketAction,
  trackedActionReplies,
  watchDeliveryFrames,
  type TestCleanup,
} from '../../../../../framework/frontend/e2e/index.js'
import { HILOS_CONTACTS_BLOCK_MOVE_ACTION } from '../../../../../framework/frontend/core/src/admin/contacts/hilosContactsMove.js'
import { SIGNAL_TYPE_ACTION_SUCCESS } from '../../../../../framework/frontend/core/src/protocol/constants.js'
import { resolveHilosPath } from '../../../../../framework/frontend/core/src/routing/hilosAdmin.js'
import { HilosPages } from '../../../../../framework/frontend/core/src/routing/hilosPages.js'
import {
  contactsFixtures,
  type ContactsFixtureScope,
} from '../../../../../framework/frontend/scripts/contactsFixtures.mjs'

const test = base.extend<{
  contacts: ContactsFixtureScope
  cleanup: TestCleanup
}>({
  contacts: contactsFixtures,
  cleanup: cleanupFixtures,
})

// The scenarios share one live daemon and the Contacts section.
test.describe.configure({ mode: 'default' })
test.use({ colorScheme: 'light' })

const admins = registerContactsScenarios(test, expect)

test('a pending block move leaves focus alone when the admin leaves its arrow', async ({
  browser,
  contacts,
  cleanup,
}) => {
  const sales = await contacts.block({ title: 'Sales order', position: 1 })
  const support = await contacts.block({ title: 'Support order', position: 2 })
  const pageContext = await browser.newContext({
    colorScheme: 'light',
    storageState: admins.primary(),
  })
  cleanup.defer(() => pageContext.close())
  const page = await pageContext.newPage()
  const gate = await holdSocketAction(page)
  const delivery = watchDeliveryFrames(page)
  cleanup.defer(delivery.stop)
  const moveCount = countSentFrames(page, HILOS_CONTACTS_BLOCK_MOVE_ACTION)
  await gotoPage(
    expect,
    page,
    resolveHilosPath(HilosPages.CONTACTS),
    PAGE_READY,
  )
  await expect(page.getByRole('heading', { level: 1 })).toHaveText('Contacts')

  const titles = page.getByRole('heading', {
    level: 3,
    name: /^(Sales|Support) order$/,
  })
  const down = page.getByTestId(`contacts-admin-block-move-down-${sales.id}`)
  const up = page.getByTestId(`contacts-admin-block-move-up-${sales.id}`)
  const body = page.locator('body')
  await expect(titles).toHaveText([sales.title, support.title])
  await expect(down).toBeEnabled()
  await down.focus()

  const since = delivery.sent.length
  gate.hold(HILOS_CONTACTS_BLOCK_MOVE_ACTION)
  try {
    await page.keyboard.press('Enter')
    await expect.poll(() => gate.captured.length).toBe(1)
    await expect(down).toHaveAttribute('aria-busy', 'true')
    await page.getByTestId('footer-build').click()
    await expect(body).toBeFocused()
    await expect(titles).toHaveText([sales.title, support.title])
  } finally {
    gate.release()
  }

  await expect
    .poll(() =>
      trackedActionReplies(
        delivery,
        HILOS_CONTACTS_BLOCK_MOVE_ACTION,
        since,
      ).map(({ frame }) => frame.type),
    )
    .toEqual([SIGNAL_TYPE_ACTION_SUCCESS])
  await expect(down).not.toHaveAttribute('aria-busy', 'true')
  await expect(down).toBeDisabled()
  await expect(up).toBeEnabled()
  await expect(titles).toHaveText([support.title, sales.title])
  await expect(body).toBeFocused()
  expect(moveCount()).toBe(1)
})

test('another admin moving the focused block transfers focus without sending a move from this page', async ({
  browser,
  contacts,
  cleanup,
}) => {
  const support = await contacts.block({ title: 'Support order', position: 1 })
  const sales = await contacts.block({ title: 'Sales order', position: 2 })
  const adminPath = resolveHilosPath(HilosPages.CONTACTS)
  const pageContext = await browser.newContext({
    colorScheme: 'light',
    storageState: admins.primary(),
  })
  cleanup.defer(() => pageContext.close())
  const page = await pageContext.newPage()
  const moveCount = countSentFrames(page, HILOS_CONTACTS_BLOCK_MOVE_ACTION)
  await gotoPage(expect, page, adminPath, PAGE_READY)
  await expect(page.getByRole('heading', { level: 1 })).toHaveText('Contacts')

  const otherContext = await browser.newContext({
    colorScheme: 'light',
    storageState: admins.secondary(),
  })
  cleanup.defer(() => otherContext.close())
  const other = await otherContext.newPage()
  const delivery = watchDeliveryFrames(other)
  cleanup.defer(delivery.stop)
  await gotoPage(expect, other, adminPath, PAGE_READY)

  const titles = page.getByRole('heading', {
    level: 3,
    name: /^(Sales|Support) order$/,
  })
  const upHook = `contacts-admin-block-move-up-${sales.id}`
  const up = page.getByTestId(upHook)
  const down = page.getByTestId(`contacts-admin-block-move-down-${sales.id}`)
  await expect(titles).toHaveText([support.title, sales.title])
  await expect(up).toBeEnabled()
  await page.bringToFront()
  await page.getByTestId(`contacts-admin-add-contact-${sales.id}`).focus()
  await page.keyboard.press('Tab')
  await expect(up).toBeFocused()

  const since = delivery.sent.length
  await other.getByTestId(upHook).click()
  await expect
    .poll(() =>
      trackedActionReplies(
        delivery,
        HILOS_CONTACTS_BLOCK_MOVE_ACTION,
        since,
      ).map(({ frame }) => frame.type),
    )
    .toEqual([SIGNAL_TYPE_ACTION_SUCCESS])
  await expect(up).toBeDisabled()
  await expect(down).toBeEnabled()
  await expect(down).toBeFocused()
  await expect(titles).toHaveText([sales.title, support.title])
  expect(moveCount()).toBe(0)
})
