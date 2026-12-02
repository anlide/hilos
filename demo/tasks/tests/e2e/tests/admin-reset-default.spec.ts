import { expect, test as base } from '../test.js'

import {
  SERVICE_KEYS_PATH,
  dismissToasts,
  shownByTestId,
  clickSubmit,
  typeInto,
  gotoPage,
  grantAdminToSelf,
  borrowOAuthProvider,
  borrowSetting,
  cleanupFixtures,
  expectServiceKeySource,
  serviceKeyRow,
  watchClientDocument,
  type TestCleanup,
} from '../../../../../framework/frontend/e2e/index.js'
import { resolveHilosPath } from '../../../../../framework/frontend/core/src/routing/hilosAdmin.js'
import { HilosPages } from '../../../../../framework/frontend/core/src/routing/hilosPages.js'

const test = base.extend<{ cleanup: TestCleanup }>({ cleanup: cleanupFixtures })
const secretTest = test.extend({ trace: 'off' })

test.use({ timezoneId: 'America/Asuncion' })

test('channel reset applies the env value shown in Back to', async ({
  page,
}) => {
  await grantAdminToSelf(expect, page)
  await gotoPage(
    expect,
    page,
    '/hilos/communications/channel/email/configuration',
  )

  const row = shownByTestId(
    page,
    'hilos-table-row-notifications.channel.email.smtp_host',
  )
  const reset = shownByTestId(page, 'hilos-channel-field-reset-smtp_host')
  await shownByTestId(page, 'hilos-channel-field-edit-smtp_host').click()
  await typeInto(
    page.getByTestId('hilos-channel-edit-value'),
    'override.example',
  )
  await clickSubmit(expect, page.getByTestId('hilos-channel-edit-save'))
  await expect(page.getByTestId('modal')).toHaveCount(0)
  await expect(row).toContainText('override.example')
  await expect(reset).toBeEnabled()

  await dismissToasts(page)
  await reset.click()
  const back = page.getByTestId('hilos-channel-reset-default')
  await expect(back).toHaveText('tasks-mailpit-test From env')
  await expect(back.locator('.badge')).toHaveText('From env')
  const preview = (await back.innerText()).replace('From env', '').trim()
  await expect(page.getByTestId('hilos-channel-reset-now')).toHaveText(
    'override.example',
  )
  await clickSubmit(expect, page.getByTestId('hilos-channel-reset-confirm'))
  await expect(page.getByTestId('modal')).toHaveCount(0)
  await expect(row).toContainText(preview)
  await expect(row.locator(':scope > td > .badge')).toHaveText('From env')
  await expect(reset).toBeDisabled()
  await expect(row).not.toContainText('override.example')
})

secretTest(
  'OAuth and callback resets restore their fallbacks',
  async ({ page, cleanup }) => {
    const github = 'oauth:github'
    await grantAdminToSelf(expect, page)
    await borrowOAuthProvider(cleanup, github)
    await borrowSetting(cleanup, 'oauth_redirect_uri')
    await test.step('provider resets apply the env client ID and recipe scope', async () => {
      await gotoPage(
        expect,
        page,
        resolveHilosPath(HilosPages.SECURITY_OAUTH_PROVIDER, {
          providerId: 'github',
        }),
      )

      for (const field of [
        {
          key: 'client_id',
          override: 'reset-override-client',
          fallback: 'stand-github-client',
          source: 'From env',
        },
        {
          key: 'scope',
          override: 'repo',
          fallback: 'read:user user:email',
          source: 'Default',
        },
      ]) {
        await dismissToasts(page)
        const value = shownByTestId(
          page,
          `hilos-oauth-field-value-${field.key}`,
        )
        const reset = shownByTestId(
          page,
          `hilos-oauth-field-reset-${field.key}`,
        )
        await shownByTestId(page, `hilos-oauth-field-edit-${field.key}`).click()
        await typeInto(
          page.getByTestId('hilos-oauth-field-input'),
          field.override,
        )
        await clickSubmit(expect, page.getByTestId('hilos-oauth-field-save'))
        await expect(page.getByTestId('modal')).toHaveCount(0)
        await expect(value).toHaveText(field.override)
        await expect(reset).toBeEnabled()

        await dismissToasts(page)
        await reset.click()
        const back = page.getByTestId('hilos-oauth-field-reset-default')
        await expect(back).toHaveText(`${field.fallback} ${field.source}`)
        await expect(back.locator('.badge')).toHaveText(field.source)
        const preview = (await back.innerText())
          .replace(field.source, '')
          .trim()
        // The invisible twin reserves room; only this stable node is a warning.
        await expect(
          page.getByTestId('hilos-oauth-field-reset-signin'),
        ).toHaveCount(0)
        await clickSubmit(
          expect,
          page.getByTestId('hilos-oauth-field-reset-confirm'),
        )
        await expect(page.getByTestId('modal')).toHaveCount(0)
        await expect(value).toHaveText(preview)
        await expect(reset).toBeDisabled()
      }
    })
    await test.step('Integrations previews and restores the env secret without exposing it', async () => {
      const override = 'reset-override-secret'
      const secrets = ['stand-github-secret', override]
      const containsSecret = (text: string) =>
        secrets.some((secret) => text.includes(secret))

      await dismissToasts(page)
      await shownByTestId(
        page,
        'hilos-oauth-field-integrations-client_secret',
      ).click()
      await expect(page).toHaveURL(SERVICE_KEYS_PATH)
      await expectServiceKeySource(expect, page, github, 'From env')

      const row = serviceKeyRow(page, github)
      const value = row.getByTestId('integrations-service-key-value')
      const reset = row.getByTestId('integrations-service-key-reset')
      const modal = page.getByTestId('modal')
      const dialog = modal.getByTestId('integrations-service-key-reset-dialog')
      const document = await watchClientDocument(page)
      try {
        await row.getByTestId('integrations-service-key-set').click()
        await typeInto(
          modal.getByTestId('integrations-service-key-input'),
          override,
        )
        await clickSubmit(
          expect,
          modal.getByTestId('integrations-service-key-submit'),
        )
        await expect(modal).toHaveCount(0)
        await expectServiceKeySource(expect, page, github, 'Set here')
        await expect(value).toHaveText('Set')
        await expect(reset).toBeEnabled()

        await dismissToasts(page)
        await reset.click()
        await expect(
          dialog.getByText('From env', { exact: true }),
        ).toBeVisible()
        await expect(dialog).not.toContainText('will no longer be offered')
        expect(
          containsSecret(await page.content()),
          'secret in reset preview',
        ).toBe(false)
        await clickSubmit(
          expect,
          modal.getByTestId('integrations-service-key-reset-confirm'),
        )
        await expect(modal).toHaveCount(0)
        await expectServiceKeySource(expect, page, github, 'From env')
        await expect(value).toHaveText('Set')
        await expect(reset).toBeDisabled()
        expect(containsSecret(await page.content()), 'secret after reset').toBe(
          false,
        )

        await row.getByTestId('integrations-service-key-reset-info').click()
        await expect(dialog).toContainText(
          'This key comes from the environment. No local override is stored.',
        )
        await modal.getByTestId('integrations-service-key-reset-close').click()
        await expect(modal).toHaveCount(0)
        await document.unchanged()
      } finally {
        await document.dispose()
      }
    })
    await test.step('return address reset applies the env address shown in Back to', async () => {
      await gotoPage(expect, page, resolveHilosPath(HilosPages.SECURITY_OAUTH))

      const value = page.getByTestId('hilos-oauth-redirect-value')
      const reset = page.getByTestId('hilos-oauth-redirect-reset')
      await page.getByTestId('hilos-oauth-redirect-edit').click()
      await typeInto(
        page.getByTestId('hilos-oauth-redirect-input'),
        'https://override.example/auth/callback',
      )
      await clickSubmit(expect, page.getByTestId('hilos-oauth-redirect-save'))
      await expect(page.getByTestId('modal')).toHaveCount(0)
      await expect(value).toHaveText('https://override.example/auth/callback')
      await expect(reset).toBeEnabled()

      await dismissToasts(page)
      await reset.click()
      const back = page.getByTestId('hilos-oauth-redirect-reset-default')
      await expect(back).toHaveText(
        'https://tasks-nginx-test/auth/callback From env',
      )
      await expect(back.locator('.badge')).toHaveText('From env')
      const preview = (await back.innerText()).replace('From env', '').trim()
      await clickSubmit(
        expect,
        page.getByTestId('hilos-oauth-redirect-reset-confirm'),
      )
      await expect(page.getByTestId('modal')).toHaveCount(0)
      await expect(value).toHaveText(preview)
      await expect(reset).toBeDisabled()
    })
  },
)
