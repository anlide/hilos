// Shared Integrations checks. Navigation and the scenario stay in the spec.
import type { Expect, Locator, Page } from '@playwright/test'

import { ROW_PREFIX } from './table.js'

/** Address of the Integrations section. */
export const INTEGRATIONS_PATH = '/hilos/integrations'

/** Address of the Service keys tab. */
export const SERVICE_KEYS_PATH = '/hilos/integrations/secrets'

/**
 * An integer as the region writes it. Grouping marks are not digits, and the
 * tile writes whole counts, so the text has no decimal separator.
 *
 * @param text One figure from the Service keys tile.
 */
function formattedInteger(text: string): number | undefined {
  const digits = text.replace(/\D/gu, '')
  if (digits === '') return undefined
  const value = Number(digits)
  return Number.isSafeInteger(value) ? value : undefined
}

/**
 * Count and keys without a value, read from the tile, or undefined while the
 * overview has not arrived. "All set" means every declared key has a value.
 *
 * @param text The tile's visible text.
 */
function serviceKeysFromText(
  text: string,
): { readonly count: number; readonly notSet: number } | undefined {
  const lines = text
    .replaceAll('\u00a0', ' ')
    .split('\n')
    .map((line) => line.trim())
    .filter((line) => line !== '')
  const valueLine = lines.find((line) => /^[\d\s.,]+$/u.test(line))
  const noteLine = lines.find(
    (line) => line === 'All set' || line.endsWith(' not set'),
  )
  if (valueLine === undefined || noteLine === undefined) return undefined
  const count = formattedInteger(valueLine)
  const notSet = noteLine === 'All set' ? 0 : formattedInteger(noteLine)
  if (count === undefined || notSet === undefined) return undefined
  return { count, notSet }
}

/**
 * Open Integrations from its dashboard card and wait for the section address
 * and the one page heading.
 *
 * @param expect The spec's expect.
 * @param page The admin dashboard.
 */
export async function openIntegrationsFromDashboard(
  expect: Expect,
  page: Page,
): Promise<void> {
  await page.getByTestId('dashboard-card-hilos_integrations').click()
  await expect(page).toHaveURL(INTEGRATIONS_PATH)
  const heading = page.getByRole('heading', { level: 1 })
  await expect(heading).toHaveCount(1)
  await expect(heading).toHaveText('Integrations')
}

/**
 * Read the Service keys tile once its counts are on screen.
 *
 * @param expect The spec's expect.
 * @param page The open Integrations section.
 * @returns Declared key count, and how many of them have no value.
 */
export async function readServiceKeysTile(
  expect: Expect,
  page: Page,
): Promise<{ count: number; notSet: number }> {
  const tile = page.getByTestId('integrations-overview-service-keys')
  await expect(tile).toBeVisible()
  const counts = serviceKeysFromText(await tile.innerText())
  if (counts === undefined) {
    throw new Error(
      'Service keys tile did not show a count and a not-set note.',
    )
  }
  return counts
}

/**
 * Locate a Service keys row by its catalog code.
 *
 * @param page The Service keys page.
 * @param code The key's catalog code.
 */
export function serviceKeyRow(page: Page, code: string): Locator {
  return page.getByTestId(`${ROW_PREFIX}${code}`)
}

/**
 * Wait for a Service keys row to show its expected value source.
 *
 * @param expect The spec's expect.
 * @param page The Service keys page.
 * @param code The key's catalog code.
 * @param source The visible source label.
 */
export async function expectServiceKeySource(
  expect: Expect,
  page: Page,
  code: string,
  source: 'Set here' | 'From env' | 'Not set',
): Promise<void> {
  await expect(
    serviceKeyRow(page, code).getByTestId('integrations-service-key-source'),
  ).toHaveText(source)
}
