import { expect, test } from '../test.js'

import {
  ROWS,
  SERVICE_KEYS_PATH,
  TABLE,
  borrowOAuthProvider,
  cleanupFixtures,
  clickSubmit,
  createTestAdmin,
  expectServiceKeySource,
  expectTableTotal,
  gotoPage,
  openIntegrationsFromDashboard,
  readServiceKeysTile,
  serviceKeyRow,
  showAnnouncedRows,
  shownByTestId,
  tableTotal,
  typeInto,
  watchClientDocument,
  watchSocketFrames,
  type TestCleanup,
} from '../../../../../framework/frontend/e2e/index.js'
import { resolveHilosPath } from '../../../../../framework/frontend/core/src/routing/hilosAdmin.js'
import { HilosPages } from '../../../../../framework/frontend/core/src/routing/hilosPages.js'

test.use({ timezoneId: 'Atlantic/Azores' })

test('an admin opens Integrations from the dashboard and reads service-key counts', async ({
  page,
}) => {
  await createTestAdmin(expect, page)
  await gotoPage(expect, page, '/hilos')
  await openIntegrationsFromDashboard(expect, page)
  const { count, notSet } = await readServiceKeysTile(expect, page)
  expect(Number.isInteger(count)).toBe(true)
  expect(count).toBeGreaterThanOrEqual(1)
  expect(Number.isInteger(notSet)).toBe(true)
  expect(notSet).toBeLessThanOrEqual(count)
})

// Keep the synthetic secret typed in the editor out of trace artifacts.
const serviceKeysTest = test.extend<{ cleanup: TestCleanup }>({
  cleanup: cleanupFixtures,
  trace: 'off',
})

serviceKeysTest(
  'lists the service keys with their sources, sends no secret to the browser, and redraws a key changed in another tab',
  async ({ page, cleanup }) => {
    const github = 'oauth:github'
    const replacement = 'integrations-e2e-secret'

    await createTestAdmin(expect, page)
    await borrowOAuthProvider(cleanup, github)

    const frames: string[] = []
    const wire = watchSocketFrames(page, ({ raw }) => {
      if (raw !== undefined) frames.push(raw)
    })
    try {
      await gotoPage(expect, page, SERVICE_KEYS_PATH)
      const rows = page.getByTestId(TABLE).locator(ROWS)
      for (const code of [github, 'oauth:google']) {
        await expect(
          serviceKeyRow(page, code).getByTestId(
            'integrations-service-key-value',
          ),
        ).toHaveText('Set')
        await expectServiceKeySource(expect, page, code, 'From env')
      }
      await expect(
        serviceKeyRow(page, 'MAIL_SMTP_PASSWORD').getByTestId(
          'integrations-service-key-code',
        ),
      ).toHaveText('MAIL_SMTP_PASSWORD')
      await expect(
        rows.getByRole('button', { includeHidden: true }),
      ).toHaveCount(0)

      const total = await tableTotal(expect, page)
      const filter = page.getByTestId('hilos-table-filter-source')
      const toggle = filter.getByTestId('hilos-dropdown-toggle')
      await toggle.click()
      await filter.getByRole('option', { name: /^From env(?:\s|$)/ }).click()
      await expect
        .poll(async () => {
          const sources = await rows
            .getByTestId('integrations-service-key-source')
            .allTextContents()
          return (
            sources.length > 0 &&
            sources.length === (await rows.count()) &&
            sources.every((source) => source.trim() === 'From env')
          )
        })
        .toBe(true)
      await expectServiceKeySource(expect, page, github, 'From env')
      await toggle.click()
      await filter.getByRole('option', { name: /^Any(?:\s|$)/ }).click()
      await expectTableTotal(expect, page, total)

      await toggle.click()
      await filter.getByRole('option', { name: /^Set here(?:\s|$)/ }).click()
      await expect(shownByTestId(page, 'hilos-table-no-matches')).toContainText(
        'Source: Set here',
      )
      await expect(rows).toHaveCount(0)

      const document = await watchClientDocument(page)
      try {
        const provider = await page.context().newPage()
        await gotoPage(
          expect,
          provider,
          resolveHilosPath(HilosPages.SECURITY_OAUTH_PROVIDER, {
            providerId: 'github',
          }),
        )
        await shownByTestId(
          provider,
          'hilos-oauth-field-edit-client_secret',
        ).click()
        await typeInto(
          provider.getByTestId('hilos-oauth-field-input'),
          replacement,
        )
        await clickSubmit(
          expect,
          provider.getByTestId('hilos-oauth-field-save'),
        )
        await expect(provider.getByTestId('modal')).toHaveCount(0)

        await showAnnouncedRows(expect, page)
        await expectServiceKeySource(expect, page, github, 'Set here')
        await expectTableTotal(expect, page, 1)
        await document.unchanged()
      } finally {
        await document.dispose()
      }

      const secrets = [
        'stand-github-secret',
        'stand-google-secret',
        replacement,
      ]
      const dom = await page.content()
      expect(
        secrets.some((secret) => dom.includes(secret)),
        'secret in DOM',
      ).toBe(false)
      expect(frames.length).toBeGreaterThan(0)
      expect(
        frames.some((frame) =>
          secrets.some((secret) => frame.includes(secret)),
        ),
        'secret in a received WebSocket frame',
      ).toBe(false)
    } finally {
      wire.stop()
    }
  },
)
