import type {
  Expect,
  Page,
  PlaywrightTestArgs,
  PlaywrightTestOptions,
  PlaywrightWorkerArgs,
  PlaywrightWorkerOptions,
  TestType,
} from '@playwright/test'

import { resolveHilosPath } from '../core/src/routing/hilosAdmin.js'
import { HilosPages } from '../core/src/routing/hilosPages.js'
import { waitForMailCode } from '../scripts/mail.mjs'

import { clickSubmit, typeInto } from './input.js'
import { gotoPage } from './page.js'
import { nameFromEmail, PASSWORD, uniqueEmail } from './session.js'
import { createTestUser } from './testUser.js'

interface AccountDeletionCases {
  keepAccount: [
    title: string,
    body: (args: Pick<PlaywrightTestArgs, 'page'>) => Promise<void>,
  ]
}

/** The subject AccountDeletionMailTemplate sends the code under. */
const SUBJECT = 'Confirm deleting your account'

/**
 * Schedule deletion through the password and address-code window.
 *
 * @param expect The demo's Playwright assertions.
 * @param page Signed-in browser page.
 * @param email Address receiving the deletion code.
 */
export async function scheduleDeletion(
  expect: Expect,
  page: Page,
  email: string,
): Promise<void> {
  await gotoPage(expect, page, resolveHilosPath(HilosPages.PROFILE))
  await clickSubmit(expect, page.getByTestId('account-deletion-open'))
  await typeInto(page.getByTestId('step-up-password'), PASSWORD)
  await clickSubmit(expect, page.getByTestId('account-deletion-confirm'))
  await expect(page.getByTestId('account-deletion-modal')).toContainText(
    '30 days',
  )
  await clickSubmit(expect, page.getByTestId('account-deletion-continue'))
  await typeInto(
    page.getByTestId('account-deletion-code'),
    await waitForMailCode(email, SUBJECT),
  )
  await clickSubmit(expect, page.getByTestId('account-deletion-start'))

  await expect(page.getByTestId('account-deletion-keep')).toBeVisible()
  await clickSubmit(expect, page.getByTestId('account-deletion-close'))
  await expect(page.getByTestId('account-deletion-scheduled')).toContainText(
    'days left',
  )
}

/** Share deletion and cancellation while each demo registers its own case. */
export function registerAccountDeletionScenarios<
  TestArgs extends PlaywrightTestArgs & PlaywrightTestOptions,
  WorkerArgs extends PlaywrightWorkerArgs & PlaywrightWorkerOptions,
>(
  test: TestType<TestArgs, WorkerArgs>,
  expect: Expect,
  register: (
    deletionTest: TestType<TestArgs, WorkerArgs>,
    cases: AccountDeletionCases,
  ) => void,
): void {
  register(test, {
    keepAccount: [
      'starts a deletion after the password and a code, then keeps the account',
      async ({ page }) => {
        const email = uniqueEmail()
        await createTestUser(expect, page, { email })
        await expect(page.getByTestId('self-user')).toHaveText(
          nameFromEmail(email),
        )
        await scheduleDeletion(expect, page, email)

        await clickSubmit(expect, page.getByTestId('account-deletion-manage'))
        await clickSubmit(expect, page.getByTestId('account-deletion-keep'))
        await expect(page.getByTestId('account-deletion-open')).toBeVisible()
      },
    ],
  })
}
