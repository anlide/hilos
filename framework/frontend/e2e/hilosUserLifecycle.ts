import type { Expect, Page } from '@playwright/test'

/**
 * Asserts that the block confirmation modal is closed and the card shows
 * the expected block button label.
 *
 * @param expect The test runner's assertion function.
 * @param page The page viewing the user card.
 * @param blocked Whether the user is expected to be blocked.
 */
export async function expectHilosUserBlockSettled(
  expect: Expect,
  page: Page,
  blocked: boolean,
): Promise<void> {
  await expect(page.getByTestId('modal')).toBeHidden()
  await expect(page.getByTestId('hilos-user-block-open')).toHaveText(
    blocked ? 'Lift the block' : 'Block',
  )
}

/**
 * Check that a change from another tab leaves the confirmation open until Cancel.
 *
 * @param expect The test runner's assertion function.
 * @param page The page with the idle confirmation.
 * @param blocked Whether the user is expected to be blocked.
 */
export async function expectHilosUserBlockStale(
  expect: Expect,
  page: Page,
  blocked: boolean,
): Promise<void> {
  await expect(page.getByTestId('modal')).toBeVisible()
  await expect(page.getByTestId('hilos-user-lifecycle-notice')).toContainText(
    'This action is no longer available.',
  )
  await expect(page.getByTestId('hilos-user-lifecycle-confirm')).toBeDisabled()
  await page.getByTestId('hilos-user-lifecycle-cancel').click()
  await expectHilosUserBlockSettled(expect, page, blocked)
}
