import { defineConfig, devices } from '@playwright/test'
import process from 'node:process'

import { STAND_SDKS } from '../../scripts/componentStands.mjs'
import { scaledTimeouts } from '../../scripts/timeout-scale.mjs'
// Validate the built page list even when the selection loads no local spec.
import './stand.js'

const address = process.env.BASE_URL
const baseURL = address && URL.parse(address)
if (
  !baseURL ||
  baseURL.protocol !== 'https:' ||
  baseURL.href !== `${baseURL.origin}/`
) {
  throw new Error(
    'BASE_URL must be an HTTPS root URL, such as https://localhost/',
  )
}

const timeouts = scaledTimeouts()
const timezoneBySdk = {
  vue: 'Atlantic/Cape_Verde',
  react: 'America/Iqaluit',
  angular: 'Asia/Magadan',
} as const

export default defineConfig({
  testDir: './tests',
  outputDir: './test-results',
  timeout: timeouts.test,
  metadata: { hilosTimeoutScale: timeouts.scale },
  expect: { timeout: timeouts.expect },
  fullyParallel: true,
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 2 : 0,
  workers: process.env.CI ? 1 : undefined,
  reporter: [
    ['list'],
    ['html', { open: 'never', outputFolder: './playwright-report' }],
    ['../../scripts/unstable-reporter.mjs', { includeProject: true }],
  ],
  use: {
    ...devices['Desktop Chrome'],
    baseURL: baseURL.href,
    colorScheme: 'light',
    testIdAttribute: 'data-id',
    ignoreHTTPSErrors: true,
    trace: 'on-first-retry',
    actionTimeout: timeouts.action,
    navigationTimeout: timeouts.navigation,
  },
  projects: [
    ...STAND_SDKS.map((sdk) => ({
      name: sdk,
      testMatch: `**/stands/e2e/tests/${sdk}/*/*.spec.ts`,
      use: { timezoneId: timezoneBySdk[sdk] },
    })),
    {
      name: 'catalog',
      testMatch: '**/stands/e2e/tests/catalog.spec.ts',
      // The catalog shows no time, so it needs no zone of its own.
      use: { timezoneId: timezoneBySdk.vue },
    },
  ],
})
