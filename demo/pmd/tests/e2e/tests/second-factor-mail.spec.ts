// Mandatory removal notice of two-step verification rides notification delivery.
import type { Browser, Page } from '@playwright/test'
import { test, expect } from '../test.js'

import {
  PASSWORD,
  connectFirstApp,
  enableEmailChannel,
  clickSubmit,
  gotoAuthReturn,
  gotoPage,
  createTestUser,
  grantAdminToSelf,
} from '../../../../../framework/frontend/e2e/index.js'
import { standAddresses } from '../../../../../framework/frontend/scripts/standAddresses.mjs'
import { waitForMailTo } from '../../../../../framework/frontend/scripts/standMailbox.mjs'

/** The subject of the notice that a removal was asked for. */
const RESET_REQUESTED_SUBJECT = 'Removal of two-step verification requested'

/** The "it was not me" link in that notice. */
const CANCEL_LINK_PATTERN =
  /(?:^|\s)(https?:\/\/\S+\/auth\/second-factor\/cancel\?token=\S+)/

/**
 * A page in a browser of its own: no cookie, so no trust either.
 *
 * @param browser The test's browser.
 */
async function freshPage(browser: Browser): Promise<Page> {
  return (await browser.newContext()).newPage()
}

test('announces a removal by mail, and its link cancels it without signing in', async ({
  page,
  browser,
}) => {
  // The notice is mandatory, yet it still rides only a channel the stand has
  // switched on, to an address the person has proven there.
  const admin = await freshPage(browser)
  await grantAdminToSelf(expect, admin)
  await gotoPage(expect, admin, '/hilos/communications')
  await enableEmailChannel(admin)
  const user = await createTestUser(expect, page)
  await gotoPage(expect, page, '/profile/security')
  await connectFirstApp(page, PASSWORD)

  await clickSubmit(expect, page.getByTestId('profile-2fa-reset-request'))
  await clickSubmit(expect, page.getByTestId('profile-2fa-reset-submit'))
  await expect(page.getByTestId('profile-2fa-reset-pending')).toBeVisible()

  const mail = await waitForMailTo(user.email, RESET_REQUESTED_SUBJECT)
  const link = CANCEL_LINK_PATTERN.exec(mail.text)?.[1] ?? ''
  const token = /\?token=([0-9a-fA-F]{64})$/.exec(link)?.[1]
  expect(token).toBeDefined()
  const { primary } = standAddresses()
  expect(link).toBe(`${primary}/auth/second-factor/cancel?token=${token}`)

  const stranger = await freshPage(browser)
  await gotoAuthReturn(expect, stranger, link, 'auth-second-factor-cancel')
  await expect(
    stranger.getByTestId('auth-second-factor-cancel-done'),
  ).toBeVisible()

  // The owner's open profile hears of it by itself.
  await expect(page.getByTestId('profile-2fa-reset-pending')).toHaveCount(0)
  await expect(page.getByTestId('profile-2fa-reset-request')).toBeVisible()
})
