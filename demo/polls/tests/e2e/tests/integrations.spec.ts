import type { Page } from '@playwright/test'
import { expect, test as base } from '../test.js'

import {
  ROWS,
  SERVICE_KEYS_PATH,
  borrowOAuthProvider,
  cleanupFixtures,
  clickSubmit,
  dismissToasts,
  expectPageReady,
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
  tableRowKeys,
  tableTotal,
  typeInto,
  watchClientDocument,
  watchSocketFrames,
  type TestCleanup,
} from '../../../../../framework/frontend/e2e/index.js'
import { SERVICE_KEY_FILTER_SOURCE } from '../../../../../framework/frontend/core/src/admin/integrations/hilosIntegrationsServiceKeys.js'
import { resolveHilosPath } from '../../../../../framework/frontend/core/src/routing/hilosAdmin.js'
import { HilosPages } from '../../../../../framework/frontend/core/src/routing/hilosPages.js'
import { captureOAuthProvider } from '../../../../../framework/frontend/scripts/oauthProviders.mjs'

const github = 'oauth:github'
const fixtureProvider = 'oauth:integrations-test'

// Keep the values typed into the secret editor out of traces.
const test = base.extend<{ cleanup: TestCleanup }>({
  cleanup: cleanupFixtures,
  trace: 'off',
})

test.use({ colorScheme: 'light' })
// Each scenario borrows and restores its own state before the next can run.
test.describe.configure({ mode: 'default' })

test('reads Integrations counts and filters, then applies a key change from another tab', async ({
  page,
  cleanup,
}) => {
  const secret = 'integrations-tab-secret'
  const watchTab = (tab: typeof page, name: string) => {
    let incomingFrames = 0
    let secretInIncomingFrame = false
    const wire = watchSocketFrames(tab, ({ raw }) => {
      if (raw === undefined) return
      incomingFrames++
      secretInIncomingFrame ||= raw.includes(secret)
    })

    return {
      stop: wire.stop,
      frameCount: () => incomingFrames,
      async expectNoEcho(framesBeforeWrite: number) {
        expect(
          incomingFrames,
          `${name} received frames after the write`,
        ).toBeGreaterThan(framesBeforeWrite)
        expect(secretInIncomingFrame, `secret in ${name} incoming frames`).toBe(
          false,
        )
        expect(
          (await tab.content()).includes(secret),
          `secret in ${name} DOM`,
        ).toBe(false)
      },
    }
  }

  const observerWire = watchTab(page, 'observer tab')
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
        .filter({ hasNotText: /^\s*From env\s*$/ }),
    ).toHaveCount(0)

    await selectSource('here')
    await expect(shownByTestId(page, 'hilos-table-no-matches')).toContainText(
      'Source: Set here',
    )
    await expect(rows).toHaveCount(0)

    const editor = await page.context().newPage()
    const editorWire = watchTab(editor, 'editor tab')
    const document = await watchClientDocument(page)
    try {
      await gotoPage(expect, editor, SERVICE_KEYS_PATH)
      await expectServiceKeySource(expect, editor, github, 'From env')
      const observerFramesBeforeWrite = observerWire.frameCount()
      const editorFramesBeforeWrite = editorWire.frameCount()
      const modal = editor.getByTestId('modal')
      await serviceKeyRow(editor, github)
        .getByTestId('integrations-service-key-set')
        .click()
      await typeInto(
        modal.getByTestId('integrations-service-key-input'),
        secret,
      )
      await clickSubmit(
        expect,
        modal.getByTestId('integrations-service-key-submit'),
      )
      await expect(modal).toHaveCount(0)
      await expectServiceKeySource(expect, editor, github, 'Set here')

      await expect(page.getByTestId('hilos-table-announce-show')).toBeVisible()
      await expect(serviceKeyRow(page, github)).toHaveCount(0)
      await showAnnouncedRows(expect, page)
      await expectServiceKeySource(expect, page, github, 'Set here')
      await expectTableTotal(expect, page, 1)
      await document.unchanged()
      await observerWire.expectNoEcho(observerFramesBeforeWrite)
      await editorWire.expectNoEcho(editorFramesBeforeWrite)
    } finally {
      editorWire.stop()
      await editor.close()
      await document.dispose()
    }
  } finally {
    observerWire.stop()
  }
})

test('sets and replaces GitHub without echoing its secret, then resets to the environment value', async ({
  page,
  cleanup,
}) => {
  const replacement = 'integrations-github-next'
  const localSecrets = ['integrations-github-first', replacement]
  const observedSecrets = ['stand-github-secret', ...localSecrets]
  const containsSecret = (text: string) =>
    observedSecrets.some((secret) => text.includes(secret))

  await grantAdminToSelf(expect, page)
  await borrowOAuthProvider(cleanup, github)

  let incomingFrames = 0
  let secretInIncomingFrame = false
  const wire = watchSocketFrames(page, ({ raw }) => {
    if (raw === undefined) return
    incomingFrames++
    secretInIncomingFrame ||= containsSecret(raw)
  })
  try {
    await gotoPage(expect, page, SERVICE_KEYS_PATH)
    await expectServiceKeySource(expect, page, github, 'From env')
    const row = serviceKeyRow(page, github)
    const value = row.getByTestId('integrations-service-key-value')
    const modal = page.getByTestId('modal')
    const input = modal.getByTestId('integrations-service-key-input')
    const edit = row.getByTestId('integrations-service-key-set')
    const submit = modal.getByTestId('integrations-service-key-submit')
    const framesBeforeWrites = incomingFrames

    for (const secret of localSecrets) {
      await dismissToasts(page)
      await edit.click()
      await expect(input).toHaveAttribute('type', 'password')
      await expect
        .poll(async () => (await input.inputValue()) === '', {
          message: 'the GitHub secret editor opens with an empty draft',
        })
        .toBe(true)
      await typeInto(input, secret)
      await clickSubmit(expect, submit)

      await expect(modal).toHaveCount(0)
      await expectServiceKeySource(expect, page, github, 'Set here')
      await expect(value).toHaveText('Set')
      expect(containsSecret(await page.content()), 'secret in DOM').toBe(false)
    }
    const saved = await captureOAuthProvider(github)
    expect(
      saved.row?.clientSecret === replacement,
      'GitHub stores the replacement',
    ).toBe(true)

    await dismissToasts(page)
    const reset = row.getByTestId('integrations-service-key-reset')
    const dialog = modal.getByTestId('integrations-service-key-reset-dialog')
    await reset.click()
    await expect(dialog.getByText('From env', { exact: true })).toBeVisible()
    await expect(dialog).not.toContainText('will no longer be offered')
    await clickSubmit(
      expect,
      modal.getByTestId('integrations-service-key-reset-confirm'),
    )
    await expect(modal).toHaveCount(0)
    await expectServiceKeySource(expect, page, github, 'From env')
    await expect(value).toHaveText('Set')
    await expect(reset).toBeDisabled()

    await row.getByTestId('integrations-service-key-reset-info').click()
    await expect(dialog).toContainText(
      'This key comes from the environment. No local override is stored.',
    )
    await modal.getByTestId('integrations-service-key-reset-close').click()
    await expect(modal).toHaveCount(0)
    expect(containsSecret(await page.content()), 'secret in DOM').toBe(false)
    expect(incomingFrames).toBeGreaterThan(framesBeforeWrites)
    expect(secretInIncomingFrame, 'secret in a received WebSocket frame').toBe(
      false,
    )
  } finally {
    wire.stop()
  }
})

test('warns before resetting a key and withdraws its sign-in method from an open guest page', async ({
  page,
  browser,
  cleanup,
}) => {
  await grantAdminToSelf(expect, page)
  await borrowOAuthProvider(cleanup, fixtureProvider)
  await gotoPage(expect, page, SERVICE_KEYS_PATH)
  await expectServiceKeySource(expect, page, fixtureProvider, 'Not set')

  const guestContext = await browser.newContext()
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

test('sets, replaces and resets the OpenAI-compatible key on the live row', async ({
  page,
  cleanup,
}) => {
  const code = 'LLM_EXTERNAL_API_KEY'
  // The HTML report also includes source snippets for the steps below.
  const keyPrefix = 'polls-compatible-key'
  await grantAdminToSelf(expect, page)
  await gotoPage(expect, page, SERVICE_KEYS_PATH)
  await expectServiceKeySource(expect, page, code, 'Not set')

  const row = serviceKeyRow(page, code)
  const modal = page.getByTestId('modal')
  const input = modal.getByTestId('integrations-service-key-input')
  const keyboard = await page.context().newCDPSession(page)
  cleanup.defer(() => keyboard.detach())
  const reset = async () => {
    await dismissToasts(page)
    await row.getByTestId('integrations-service-key-reset').click()
    await clickSubmit(
      expect,
      modal.getByTestId('integrations-service-key-reset-confirm'),
    )
    await expect(modal).toHaveCount(0)
    await expectServiceKeySource(expect, page, code, 'Not set')
  }

  let overridePending = false
  cleanup.defer(async () => {
    if (!overridePending) return
    await gotoPage(expect, page, SERVICE_KEYS_PATH)
    const source = row.getByTestId('integrations-service-key-source')
    await expect(source).toHaveText(/^(Not set|Set here)$/)
    if ((await source.textContent())?.trim() === 'Set here') {
      await reset()
    }
  })

  const edit = async (value: string) => {
    await dismissToasts(page)
    await row.getByTestId('integrations-service-key-set').click()
    await expect
      .poll(async () => (await input.inputValue()) === '', {
        message: 'the OpenAI-compatible key editor opens with an empty draft',
      })
      .toBe(true)
    await input.focus()
    // Chromium delivers the input event without putting the text in the report's step title.
    await keyboard.send('Input.insertText', { text: value })
    overridePending = true
    await clickSubmit(
      expect,
      modal.getByTestId('integrations-service-key-submit'),
    )
    await expect(modal).toHaveCount(0)
    await expectServiceKeySource(expect, page, code, 'Set here')
  }

  await test.step('set the key', async () => {
    await edit(`${keyPrefix}-first`)
  })
  await test.step('replace the key through an empty editor', async () => {
    await edit(`${keyPrefix}-next`)
  })
  await test.step('confirm reset and see the original source', async () => {
    await reset()
    overridePending = false
  })
})

/**
 * Observe the first Settings table rows painted after an in-place navigation
 * to `/hilos/settings`, ignoring any departing page rows still leaving the DOM.
 *
 * @param page The page navigating to Settings.
 */
async function observeSettingsFirstRows(page: Page) {
  const handle = await page.evaluateHandle(() => {
    let firstWindowKeys: string[] | null = null
    const seenOutsideModeration: string[] = []
    const record = () => {
      if (window.location.pathname !== '/hilos/settings') return
      const heading = document.querySelector('h1')?.textContent?.trim()
      if (heading !== 'Settings') return
      const rows = [
        ...document.querySelectorAll(
          'tbody tr[data-id^="hilos-table-row-"]:not([data-id^="hilos-table-row-detail-"])',
        ),
      ]
        .filter(
          (element) =>
            element.closest('[data-id="hilos-page-departure"]') === null &&
            element.querySelector('[data-id^="integrations-service-key-"]') ===
              null,
        )
        .map((element) =>
          (element.getAttribute('data-id') ?? '').slice(
            'hilos-table-row-'.length,
          ),
        )
      if (rows.length === 0) return
      if (firstWindowKeys === null) {
        firstWindowKeys = rows
      }
      for (const key of rows) {
        if (
          !key.startsWith('moderation.') &&
          !seenOutsideModeration.includes(key)
        ) {
          seenOutsideModeration.push(key)
        }
      }
    }
    const observer = new MutationObserver(record)
    observer.observe(document.body, {
      childList: true,
      subtree: true,
      attributes: true,
      attributeFilter: ['data-id'],
    })
    record()
    return {
      read: () => ({ firstWindowKeys, seenOutsideModeration }),
      stop: () => observer.disconnect(),
    }
  })

  return {
    read: () => handle.evaluate((watch) => watch.read()),
    dispose: async () => {
      await handle.evaluate((watch) => watch.stop())
      await handle.dispose()
    },
  }
}

test('opens Settings filtered to moderation from model service keys without changing the URL', async ({
  page,
  cleanup,
}) => {
  const settingsPath = resolveHilosPath(HilosPages.SETTINGS)
  const dashboardPath = resolveHilosPath(HilosPages.DASHBOARD)
  const modelServiceKeys = [
    'LLM_CLAUDE_API_KEY',
    'LLM_OPENAI_API_KEY',
    'LLM_EXTERNAL_API_KEY',
  ] as const
  const expectedModerationKeys = [
    'moderation.check_timeout_sec',
    'moderation.image.external_url',
    'moderation.image.model',
    'moderation.image.provider',
    'moderation.image.timeout_sec',
    'moderation.image.url',
    'moderation.text.external_url',
    'moderation.text.model',
    'moderation.text.provider',
    'moderation.text.timeout_sec',
    'moderation.text.url',
  ] as const
  const expectedImageModerationKeys = [
    'moderation.image.external_url',
    'moderation.image.model',
    'moderation.image.provider',
    'moderation.image.timeout_sec',
    'moderation.image.url',
  ] as const
  const secret = 'polls-model-link-secret'
  const observedSecrets = ['stand-github-secret', secret]
  const containsSecret = (text: string) =>
    observedSecrets.some((value) => text.includes(value))

  let incomingFrames = 0
  let secretInIncomingFrame = false
  const wire = watchSocketFrames(page, ({ raw }) => {
    if (raw === undefined) return
    incomingFrames++
    secretInIncomingFrame ||= containsSecret(raw)
  })
  cleanup.defer(() => wire.stop())

  const expectModerationWindow = async (
    targetPage: Page,
    query: string,
    expectedKeys: readonly string[],
    requiredVisibleKeys: readonly string[],
  ) => {
    await expect(targetPage).toHaveURL('/hilos/settings')
    await expectPageReady(expect, targetPage)
    await expect(targetPage.getByRole('heading', { level: 1 })).toHaveText(
      'Settings',
    )
    await expect(targetPage.getByTestId('hilos-table-search')).toHaveValue(
      query,
    )
    await expectTableTotal(expect, targetPage, expectedKeys.length)
    await expect
      .poll(async () => {
        const keys = await tableRowKeys(targetPage)
        return (
          keys.length > 0 &&
          keys.every((key) => expectedKeys.includes(key)) &&
          requiredVisibleKeys.every((key) => keys.includes(key))
        )
      })
      .toBe(true)
    expect(await targetPage.evaluate(() => window.history.state)).toEqual({
      search: query,
    })
  }

  const expectFullSettingsWindow = async (
    targetPage: Page,
    expectedTotal: number,
  ) => {
    await expect(targetPage).toHaveURL('/hilos/settings')
    await expectPageReady(expect, targetPage)
    await expect(targetPage.getByRole('heading', { level: 1 })).toHaveText(
      'Settings',
    )
    await expect(targetPage.getByTestId('hilos-table-search')).toHaveValue('')
    await expect(
      targetPage.getByTestId('hilos-table-search-clear'),
    ).toHaveCount(0)
    await expectTableTotal(expect, targetPage, expectedTotal)
    await expect
      .poll(async () =>
        (await tableRowKeys(targetPage)).some(
          (key) => !key.startsWith('moderation.'),
        ),
      )
      .toBe(true)
    expect(await targetPage.evaluate(() => window.history.state)).toBeNull()
  }

  await grantAdminToSelf(expect, page)

  let fullTotal = 0
  await test.step('direct entry and admin navigation open the full Settings catalog with empty search', async () => {
    await gotoPage(expect, page, settingsPath)
    await expect(page).toHaveURL('/hilos/settings')
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Settings')
    await expect(page.getByTestId('hilos-table-search')).toHaveValue('')
    expect(await page.evaluate(() => window.history.state)).toBeNull()
    fullTotal = await tableTotal(expect, page)
    expect(fullTotal).toBeGreaterThan(expectedModerationKeys.length)
    await expect
      .poll(async () =>
        (await tableRowKeys(page)).some(
          (key) => !key.startsWith('moderation.'),
        ),
      )
      .toBe(true)

    await page.getByTestId('hilos-breadcrumb-hilos').click()
    await expect(page).toHaveURL(dashboardPath)
    await expectPageReady(expect, page)
    await page.getByTestId(`dashboard-card-${HilosPages.SETTINGS}`).click()
    await expectFullSettingsWindow(page, fullTotal)
  })

  const externalCode = 'LLM_EXTERNAL_API_KEY'
  const modal = page.getByTestId('modal')
  const keyboard = await page.context().newCDPSession(page)
  cleanup.defer(() => keyboard.detach())
  const resetExternalKey = async () => {
    await dismissToasts(page)
    await serviceKeyRow(page, externalCode)
      .getByTestId('integrations-service-key-reset')
      .click()
    await clickSubmit(
      expect,
      modal.getByTestId('integrations-service-key-reset-confirm'),
    )
    await expect(modal).toHaveCount(0)
    await expectServiceKeySource(expect, page, externalCode, 'Not set')
  }

  let overridePending = false
  cleanup.defer(async () => {
    if (!overridePending) return
    await gotoPage(expect, page, SERVICE_KEYS_PATH)
    const source = serviceKeyRow(page, externalCode).getByTestId(
      'integrations-service-key-source',
    )
    await expect(source).toHaveText(/^\s*(Not set|Set here)\s*$/)
    if ((await source.textContent())?.trim() === 'Set here') {
      await resetExternalKey()
    }
  })

  await test.step('sets a model key secret so leak checks cover a stored value', async () => {
    await gotoPage(expect, page, SERVICE_KEYS_PATH)
    await expectServiceKeySource(expect, page, externalCode, 'Not set')
    await serviceKeyRow(page, externalCode)
      .getByTestId('integrations-service-key-set')
      .click()
    const input = modal.getByTestId('integrations-service-key-input')
    await expect
      .poll(async () => (await input.inputValue()) === '', {
        message: 'the model key editor opens with an empty draft',
      })
      .toBe(true)
    await input.focus()
    await keyboard.send('Input.insertText', { text: secret })
    overridePending = true
    await clickSubmit(
      expect,
      modal.getByTestId('integrations-service-key-submit'),
    )
    await expect(modal).toHaveCount(0)
    await expectServiceKeySource(expect, page, externalCode, 'Set here')
  })

  const requiredModerationVisibleKeys = [
    'moderation.text.provider',
    'moderation.text.model',
    'moderation.image.provider',
    'moderation.image.model',
  ] as const

  const framesBeforeNavigation = incomingFrames

  await test.step('each model service key opens Settings in place with moderation. from the first shown window', async () => {
    const document = await watchClientDocument(page)
    try {
      for (const [index, code] of modelServiceKeys.entries()) {
        const link = serviceKeyRow(page, code)
          .getByTestId('integrations-service-key-section')
          .getByRole('link', { name: 'Settings' })
        await expect(link).toHaveAttribute('href', '/hilos/settings')

        const firstRows = await observeSettingsFirstRows(page)
        try {
          await link.click()
          await expectModerationWindow(
            page,
            'moderation.',
            expectedModerationKeys,
            requiredModerationVisibleKeys,
          )
          const observed = await firstRows.read()
          expect(
            observed.firstWindowKeys,
            `${code} painted a Settings window`,
          ).not.toBeNull()
          expect(
            observed.firstWindowKeys?.every((key) =>
              key.startsWith('moderation.'),
            ),
            `${code} first shown window contains only moderation settings`,
          ).toBe(true)
          expect(
            observed.seenOutsideModeration,
            `${code} never painted non-moderation settings`,
          ).toEqual([])
        } finally {
          await firstRows.dispose()
        }

        await document.unchanged()
        expect(
          containsSecret(await page.content()),
          `secret in DOM after ${code} link`,
        ).toBe(false)

        if (index < modelServiceKeys.length - 1) {
          await page.goBack()
          await expect(page).toHaveURL(SERVICE_KEYS_PATH)
          await expectPageReady(expect, page)
          await expect(serviceKeyRow(page, code)).toBeVisible()
          await document.unchanged()
        }
      }
    } finally {
      await document.dispose()
    }
  })

  await test.step('keeps moderation. across reload and browser Back navigation', async () => {
    await page.reload()
    await expectModerationWindow(
      page,
      'moderation.',
      expectedModerationKeys,
      requiredModerationVisibleKeys,
    )

    await page.getByTestId('hilos-breadcrumb-hilos').click()
    await expect(page).toHaveURL(dashboardPath)
    await expectPageReady(expect, page)

    await page.goBack()
    await expectModerationWindow(
      page,
      'moderation.',
      expectedModerationKeys,
      requiredModerationVisibleKeys,
    )
  })

  await test.step('editing and clearing the search persist across reload and Back', async () => {
    await typeInto(page.getByTestId('hilos-table-search'), 'moderation.image.')
    await expectModerationWindow(
      page,
      'moderation.image.',
      expectedImageModerationKeys,
      expectedImageModerationKeys,
    )

    await page.reload()
    await expectModerationWindow(
      page,
      'moderation.image.',
      expectedImageModerationKeys,
      expectedImageModerationKeys,
    )

    await page.getByTestId('hilos-breadcrumb-hilos').click()
    await expect(page).toHaveURL(dashboardPath)
    await expectPageReady(expect, page)

    await page.goBack()
    await expectModerationWindow(
      page,
      'moderation.image.',
      expectedImageModerationKeys,
      expectedImageModerationKeys,
    )

    await page.getByTestId('hilos-table-search-clear').click()
    await expectFullSettingsWindow(page, fullTotal)

    await page.reload()
    await expectFullSettingsWindow(page, fullTotal)

    await page.getByTestId('hilos-breadcrumb-hilos').click()
    await expect(page).toHaveURL(dashboardPath)
    await expectPageReady(expect, page)

    await page.goBack()
    await expectFullSettingsWindow(page, fullTotal)
  })

  await test.step('opening a model key Settings link in a new tab shows the full catalog with empty search', async () => {
    await gotoPage(expect, page, SERVICE_KEYS_PATH)
    const link = serviceKeyRow(page, 'LLM_CLAUDE_API_KEY')
      .getByTestId('integrations-service-key-section')
      .getByRole('link', { name: 'Settings' })
    await expect(link).toHaveAttribute('href', '/hilos/settings')

    const [newTab] = await Promise.all([
      page.context().waitForEvent('page'),
      link.click({ modifiers: ['Control'] }),
    ])
    try {
      await expectFullSettingsWindow(newTab, fullTotal)
      expect(
        containsSecret(await newTab.content()),
        'secret in new tab DOM',
      ).toBe(false)
    } finally {
      await newTab.close()
    }
  })

  await test.step('resets the model key and confirms no secrets leaked on wire or DOM', async () => {
    await resetExternalKey()
    overridePending = false
    expect(incomingFrames).toBeGreaterThan(framesBeforeNavigation)
    expect(secretInIncomingFrame, 'secret in incoming WebSocket frames').toBe(
      false,
    )
    expect(containsSecret(await page.content()), 'secret in DOM').toBe(false)
  })
})
