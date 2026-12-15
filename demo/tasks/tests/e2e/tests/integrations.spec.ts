import { expect, test as base } from '../test.js'

import {
  ROWS,
  SERVICE_KEYS_PATH,
  borrowOAuthProvider,
  cleanupFixtures,
  clickSubmit,
  dismissToasts,
  expectServiceKeySource,
  expectTableTotal,
  gotoPage,
  grantAdminToSelf,
  openIntegrationsFromDashboard,
  openSignInOnPage,
  readServiceKeysTile,
  serviceKeyRow,
  showAnnouncedRows,
  shownByTestId,
  typeInto,
  watchClientDocument,
  watchSocketFrames,
  type SocketFrame,
  type TestCleanup,
} from '../../../../../framework/frontend/e2e/index.js'
import { SERVICE_KEY_FILTER_SOURCE } from '../../../../../framework/frontend/core/src/admin/integrations/hilosIntegrationsServiceKeys.js'
import { resolveHilosPath } from '../../../../../framework/frontend/core/src/routing/hilosAdmin.js'
import { HilosPages } from '../../../../../framework/frontend/core/src/routing/hilosPages.js'
import { captureOAuthProvider } from '../../../../../framework/frontend/scripts/oauthProviders.mjs'

const timezoneId = 'America/Asuncion'
const fixtureProvider = 'oauth:integrations-test'

// Keep the values typed into the secret editor out of traces.
const test = base.extend<{ cleanup: TestCleanup }>({
  cleanup: cleanupFixtures,
  trace: 'off',
})

test.use({ timezoneId })
test.describe.configure({ mode: 'default' })

test('reads and filters service keys, then sees a GitHub override from another tab', async ({
  page,
  cleanup,
}) => {
  const github = 'oauth:github'
  const firstSecret = 'integrations-github-first'
  const replacementSecret = 'integrations-github-next'
  const localSecrets = [firstSecret, replacementSecret]
  const secrets = [
    'stand-github-secret',
    'stand-google-secret',
    ...localSecrets,
  ]
  const containsSecret = (text: string) =>
    secrets.some((secret) => text.includes(secret))

  let sawIncomingFrame = false
  let secretInIncomingFrame = false
  const inspectFrame = ({ raw }: SocketFrame) => {
    if (raw === undefined) return
    sawIncomingFrame = true
    secretInIncomingFrame ||= containsSecret(raw)
  }

  const observerWire = watchSocketFrames(page, inspectFrame)
  try {
    await grantAdminToSelf(expect, page)
    await borrowOAuthProvider(cleanup, github)
    await gotoPage(expect, page, resolveHilosPath(HilosPages.DASHBOARD))
    await openIntegrationsFromDashboard(expect, page)
    const { count, notSet } = await readServiceKeysTile(expect, page)
    expect(notSet).toBeGreaterThan(0)
    expect(count).toBeGreaterThan(notSet)

    await page
      .getByTestId(`hilos-page-tab-${HilosPages.INTEGRATIONS_SECRETS}`)
      .click()
    await expect(page).toHaveURL(SERVICE_KEYS_PATH)
    await expectTableTotal(expect, page, count)
    await expectServiceKeySource(expect, page, github, 'From env')
    await expectServiceKeySource(expect, page, 'oauth:google', 'From env')
    await expectServiceKeySource(expect, page, fixtureProvider, 'Not set')
    await expect(
      serviceKeyRow(page, github).getByTestId('integrations-service-key-value'),
    ).toHaveText('Set')
    await expect(
      serviceKeyRow(page, 'MAIL_SMTP_PASSWORD').getByTestId(
        'integrations-service-key-code',
      ),
    ).toHaveText('MAIL_SMTP_PASSWORD')
    await expect(
      serviceKeyRow(page, 'MAIL_SMTP_PASSWORD').getByRole('button', {
        includeHidden: true,
      }),
    ).toHaveCount(0)

    const rows = page.locator(ROWS)
    const filter = page.getByTestId(
      `hilos-table-filter-${SERVICE_KEY_FILTER_SOURCE}`,
    )
    const selectSource = async (value: 'none' | 'env' | 'here') => {
      await filter.getByTestId('hilos-dropdown-toggle').click()
      await filter
        .getByRole('option')
        .filter({
          has: page.getByTestId(
            `hilos-table-facet-${SERVICE_KEY_FILTER_SOURCE}-${value}`,
          ),
        })
        .click()
    }

    await selectSource('none')
    await expectTableTotal(expect, page, notSet)
    await expectServiceKeySource(expect, page, fixtureProvider, 'Not set')
    await expect(serviceKeyRow(page, github)).toHaveCount(0)

    await selectSource('env')
    await expectTableTotal(expect, page, count - notSet)
    await expectServiceKeySource(expect, page, github, 'From env')
    await expect(serviceKeyRow(page, fixtureProvider)).toHaveCount(0)
    await expect(
      rows
        .getByTestId('integrations-service-key-source')
        .filter({ hasNotText: /^From env$/ }),
    ).toHaveCount(0)

    await selectSource('here')
    await expect(shownByTestId(page, 'hilos-table-no-matches')).toContainText(
      'Source: Set here',
    )
    await expect(rows).toHaveCount(0)

    const document = await watchClientDocument(page)
    const editor = await page.context().newPage()
    const editorWire = watchSocketFrames(editor, inspectFrame)
    try {
      await gotoPage(expect, editor, SERVICE_KEYS_PATH)
      await expectServiceKeySource(expect, editor, github, 'From env')
      const row = serviceKeyRow(editor, github)
      const modal = editor.getByTestId('modal')
      const input = modal.getByTestId('integrations-service-key-input')
      const value = row.getByTestId('integrations-service-key-value')
      const edit = row.getByTestId('integrations-service-key-set')
      const submit = modal.getByTestId('integrations-service-key-submit')

      for (const secret of localSecrets) {
        await dismissToasts(editor)
        await edit.click()
        await expect(input).toHaveAttribute('type', 'password')
        await expect
          .poll(async () => (await input.inputValue()) === '', {
            message: 'the GitHub secret editor opens with an empty draft',
          })
          .toBe(true)
        await typeInto(input, secret)
        expect(
          containsSecret(await modal.evaluate((dialog) => dialog.outerHTML)),
          'secret in open editor markup',
        ).toBe(false)
        await clickSubmit(expect, submit)
        await expect(modal).toHaveCount(0)
        await expectServiceKeySource(expect, editor, github, 'Set here')
        await expect(value).toHaveText('Set')
        expect(
          containsSecret(await editor.content()),
          'secret in editor DOM',
        ).toBe(false)
      }
      const saved = await captureOAuthProvider(github)
      expect(
        saved.row?.clientSecret === replacementSecret,
        'GitHub stores the replacement',
      ).toBe(true)

      await showAnnouncedRows(expect, page)
      await expectServiceKeySource(expect, page, github, 'Set here')
      await expectTableTotal(expect, page, 1)
      await document.unchanged()
      expect(
        containsSecret(await page.content()),
        'secret in observer DOM',
      ).toBe(false)
      expect(sawIncomingFrame).toBe(true)
      expect(
        secretInIncomingFrame,
        'secret in a received WebSocket frame',
      ).toBe(false)
    } finally {
      editorWire.stop()
      await editor.close()
      await document.dispose()
    }
  } finally {
    observerWire.stop()
  }
})

test('sets, replaces and resets the external model provider key', async ({
  page,
  cleanup,
}) => {
  const code = 'LLM_EXTERNAL_API_KEY'
  await grantAdminToSelf(expect, page)
  await gotoPage(expect, page, SERVICE_KEYS_PATH)
  await expectServiceKeySource(expect, page, code, 'Not set')

  const row = serviceKeyRow(page, code)
  const edit = row.getByTestId('integrations-service-key-set')
  const reset = row.getByTestId('integrations-service-key-reset')
  const modal = page.getByTestId('modal')
  const input = modal.getByTestId('integrations-service-key-input')
  const submit = modal.getByTestId('integrations-service-key-submit')
  const confirm = modal.getByTestId('integrations-service-key-reset-confirm')

  let overrideMayExist = false
  cleanup.defer(async () => {
    if (!overrideMayExist) return
    await gotoPage(expect, page, SERVICE_KEYS_PATH)
    const source = row.getByTestId('integrations-service-key-source')
    await expect(source).toHaveText(/^(Not set|Set here)$/)
    if ((await source.textContent())?.trim() === 'Set here') {
      await reset.click()
      await clickSubmit(expect, confirm)
      await expect(modal).toHaveCount(0)
    }
    await expectServiceKeySource(expect, page, code, 'Not set')
  })

  for (const secret of [
    'tasks-external-key-first',
    'tasks-external-key-next',
  ]) {
    await dismissToasts(page)
    await edit.click()
    await expect(input).toHaveAttribute('type', 'password')
    await expect(input).toHaveValue('')
    await typeInto(input, secret)
    overrideMayExist = true
    await clickSubmit(expect, submit)
    await expect(modal).toHaveCount(0)
    await expectServiceKeySource(expect, page, code, 'Set here')
  }

  await dismissToasts(page)
  await reset.click()
  const dialog = modal.getByTestId('integrations-service-key-reset-dialog')
  await expect(dialog.getByText('Set here', { exact: true })).toBeVisible()
  await expect(dialog).toContainText('Not set')
  await clickSubmit(expect, confirm)
  await expect(modal).toHaveCount(0)
  await expectServiceKeySource(expect, page, code, 'Not set')
  overrideMayExist = false
})

test('warns before reset and withdraws a sign-in method from an open guest page', async ({
  page,
  browser,
  baseURL,
  cleanup,
}) => {
  await grantAdminToSelf(expect, page)
  await borrowOAuthProvider(cleanup, fixtureProvider)
  await gotoPage(expect, page, SERVICE_KEYS_PATH)
  await expectServiceKeySource(expect, page, fixtureProvider, 'Not set')

  const guestContext = await browser.newContext({
    baseURL,
    ignoreHTTPSErrors: true,
    timezoneId,
  })
  try {
    const guest = await guestContext.newPage()
    await openSignInOnPage(expect, guest, resolveHilosPath(HilosPages.PROFILE))
    const signIn = guest.getByTestId('auth-surface')
    const fixtureSignIn = signIn.getByTestId(
      'auth-icon-oauth-integrations-test',
    )
    await expect(signIn.getByTestId('auth-icon-oauth-github')).toBeVisible()
    await expect(fixtureSignIn).toHaveCount(0)

    const document = await watchClientDocument(guest)
    try {
      const row = serviceKeyRow(page, fixtureProvider)
      const value = row.getByTestId('integrations-service-key-value')
      const modal = page.getByTestId('modal')
      await row.getByTestId('integrations-service-key-set').click()
      await typeInto(
        modal.getByTestId('integrations-service-key-input'),
        'integrations-fixture-secret',
      )
      await clickSubmit(
        expect,
        modal.getByTestId('integrations-service-key-submit'),
      )
      await expect(modal).toHaveCount(0)
      await expectServiceKeySource(expect, page, fixtureProvider, 'Set here')
      await expect(value).toHaveText('Set')
      await expect(fixtureSignIn).toBeVisible()
      await document.unchanged()

      await dismissToasts(page)
      const reset = row.getByTestId('integrations-service-key-reset')
      const dialog = modal.getByTestId('integrations-service-key-reset-dialog')
      await reset.click()
      await expect(dialog).toContainText('Not set')
      await expect(dialog).toContainText(
        'Sign-in with Integrations Test will no longer be offered.',
      )
      await clickSubmit(
        expect,
        modal.getByTestId('integrations-service-key-reset-confirm'),
      )
      await expect(modal).toHaveCount(0)
      await expectServiceKeySource(expect, page, fixtureProvider, 'Not set')
      await expect(value).toHaveText('Not set')
      await expect(fixtureSignIn).toHaveCount(0)
      await expect(signIn).toBeVisible()
      await document.unchanged()

      await expect(reset).toBeDisabled()
      await row.getByTestId('integrations-service-key-reset-info').click()
      await expect(dialog).toContainText('This key has no configured value.')
      await modal.getByTestId('integrations-service-key-reset-close').click()
      await expect(modal).toHaveCount(0)
    } finally {
      await document.dispose()
    }
  } finally {
    await guestContext.close()
  }
})
