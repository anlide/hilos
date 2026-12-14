import { expect, test } from '../test.js'

import {
  ROWS,
  SERVICE_KEYS_PATH,
  borrowOAuthProvider,
  borrowSetting,
  cleanupFixtures,
  clickSubmit,
  createTestAdmin,
  expectServiceKeySource,
  expectTableTotal,
  gotoPage,
  openIntegrationsFromDashboard,
  openSignInOnPage,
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
import { createStandCommandChannel } from '../../../../../framework/frontend/scripts/standCommand.mjs'
import {
  credentialId,
  dictateExternalModerationVerdict,
  forgetExternalModelKey,
  readExternalModelRequests,
} from '../../../../../framework/frontend/scripts/standExternalModel.mjs'
import { modelKey } from '../../../../../framework/frontend/scripts/standModel.mjs'
import { endSendPause } from '../helpers/sendPause.js'

// spec-owner: demo — Chat sends messages through moderation to check the active provider key.

const standGitHubSecret = 'stand-github-secret'

test.use({ timezoneId: 'Atlantic/Azores' })
// Run in order so the scenarios can borrow and restore providers independently.
test.describe.configure({ mode: 'default' })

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
      for (const [code, value, source] of [
        [github, 'Set', 'From env'],
        ['oauth:google', 'Not set', 'Not set'],
      ] as const) {
        await expect(
          serviceKeyRow(page, code).getByTestId(
            'integrations-service-key-value',
          ),
        ).toHaveText(value)
        await expectServiceKeySource(expect, page, code, source)
      }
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

      const total = await tableTotal(expect, page)
      const rows = page.locator(ROWS)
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
        const otherTab = await page.context().newPage()
        await gotoPage(expect, otherTab, SERVICE_KEYS_PATH)
        await expectServiceKeySource(expect, otherTab, github, 'From env')
        const modal = otherTab.getByTestId('modal')
        await serviceKeyRow(otherTab, github)
          .getByTestId('integrations-service-key-set')
          .click()
        await typeInto(
          modal.getByTestId('integrations-service-key-input'),
          replacement,
        )
        await clickSubmit(
          expect,
          modal.getByTestId('integrations-service-key-submit'),
        )
        await expect(modal).toHaveCount(0)

        await showAnnouncedRows(expect, page)
        await expectServiceKeySource(expect, page, github, 'Set here')
        await expectTableTotal(expect, page, 1)
        await document.unchanged()
      } finally {
        await document.dispose()
      }

      const secrets = [standGitHubSecret, 'stand-google-secret', replacement]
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

serviceKeysTest(
  'sets, replaces, and resets the GitHub secret to env in Integrations without reloading or exposing its values',
  async ({ page, cleanup }) => {
    const github = 'oauth:github'
    const localValues = [
      'integrations-github-first',
      'integrations-github-next',
    ]
    const secrets = [standGitHubSecret, ...localValues]
    const containsSecret = (text: string) =>
      secrets.some((secret) => text.includes(secret))

    await createTestAdmin(expect, page)
    await borrowOAuthProvider(cleanup, github)

    let sawIncomingFrame = false
    let secretInIncomingFrame = false
    const wire = watchSocketFrames(page, ({ raw }) => {
      if (raw === undefined) return
      sawIncomingFrame = true
      secretInIncomingFrame ||= containsSecret(raw)
    })
    try {
      await gotoPage(expect, page, SERVICE_KEYS_PATH)
      await expectServiceKeySource(expect, page, github, 'From env')

      const row = serviceKeyRow(page, github)
      const edit = row.getByTestId('integrations-service-key-set')
      const modal = page.getByTestId('modal')
      const input = modal.getByTestId('integrations-service-key-input')
      const submit = modal.getByTestId('integrations-service-key-submit')
      const openEmptyEditor = async () => {
        await edit.click()
        await expect
          .poll(async () => (await input.inputValue()) === '', {
            message: 'the GitHub secret editor opens with an empty draft',
          })
          .toBe(true)
      }

      const document = await watchClientDocument(page)
      try {
        for (const value of localValues) {
          await openEmptyEditor()
          await typeInto(input, value)
          await clickSubmit(expect, submit)

          await expect(modal).toHaveCount(0)
          await expectServiceKeySource(expect, page, github, 'Set here')
          await expect(
            row.getByTestId('integrations-service-key-value'),
          ).toHaveText('Set')
          await document.unchanged()
          expect(containsSecret(await page.content()), 'secret in DOM').toBe(
            false,
          )
        }

        await openEmptyEditor()
        await modal.getByTestId('integrations-service-key-cancel').click()
        await expect(modal).toHaveCount(0)

        await test.step('reset GitHub to its environment value', async () => {
          const reset = row.getByTestId('integrations-service-key-reset')
          const dialog = modal.getByTestId(
            'integrations-service-key-reset-dialog',
          )
          await reset.click()
          await expect(
            dialog.getByText('From env', { exact: true }),
          ).toBeVisible()
          await expect(dialog).not.toContainText('will no longer be offered')
          await clickSubmit(
            expect,
            modal.getByTestId('integrations-service-key-reset-confirm'),
          )
          await expect(modal).toHaveCount(0)
          await expectServiceKeySource(expect, page, github, 'From env')
          await expect(
            row.getByTestId('integrations-service-key-value'),
          ).toHaveText('Set')
          await expect(reset).toBeDisabled()

          await row.getByTestId('integrations-service-key-reset-info').click()
          await expect(dialog).toContainText(
            'This key comes from the environment. No local override is stored.',
          )
          await modal
            .getByTestId('integrations-service-key-reset-close')
            .click()
          await expect(modal).toHaveCount(0)
          await document.unchanged()
          expect(containsSecret(await page.content()), 'secret in DOM').toBe(
            false,
          )
        })
      } finally {
        await document.dispose()
      }

      expect(sawIncomingFrame).toBe(true)
      expect(
        secretInIncomingFrame,
        'secret in a received WebSocket frame',
      ).toBe(false)
    } finally {
      wire.stop()
    }
  },
)

serviceKeysTest(
  'warns before resetting the Google secret and withdraws Google sign-in from an open guest page',
  async ({ page, browser, cleanup }) => {
    const google = 'oauth:google'
    await createTestAdmin(expect, page)
    await borrowOAuthProvider(cleanup, google)
    await gotoPage(expect, page, SERVICE_KEYS_PATH)
    await expectServiceKeySource(expect, page, google, 'Not set')

    const guestContext = await browser.newContext()
    try {
      const guest = await guestContext.newPage()
      await openSignInOnPage(
        expect,
        guest,
        resolveHilosPath(HilosPages.PROFILE),
      )
      const signIn = guest.getByTestId('auth-surface')
      const googleSignIn = signIn.getByTestId('auth-icon-oauth-google')
      await expect(googleSignIn).toHaveCount(0)

      const guestDocument = await watchClientDocument(guest)
      try {
        const row = serviceKeyRow(page, google)
        const value = row.getByTestId('integrations-service-key-value')
        const modal = page.getByTestId('modal')
        await row.getByTestId('integrations-service-key-set').click()
        await typeInto(
          modal.getByTestId('integrations-service-key-input'),
          'integrations-google-secret',
        )
        await clickSubmit(
          expect,
          modal.getByTestId('integrations-service-key-submit'),
        )
        await expect(modal).toHaveCount(0)
        await expectServiceKeySource(expect, page, google, 'Set here')
        await expect(value).toHaveText('Set')
        await expect(googleSignIn).toBeVisible()
        await guestDocument.unchanged()

        const reset = row.getByTestId('integrations-service-key-reset')
        const dialog = modal.getByTestId(
          'integrations-service-key-reset-dialog',
        )
        await reset.click()
        await expect(dialog).toContainText('Not set')
        await expect(dialog).toContainText(
          'Sign-in with Google will no longer be offered.',
        )
        await clickSubmit(
          expect,
          modal.getByTestId('integrations-service-key-reset-confirm'),
        )
        await expect(modal).toHaveCount(0)
        await expectServiceKeySource(expect, page, google, 'Not set')
        await expect(value).toHaveText('Not set')
        await expect(googleSignIn).toHaveCount(0)
        await expect(signIn).toBeVisible()
        await guestDocument.unchanged()
        await expect(reset).toBeDisabled()

        await row.getByTestId('integrations-service-key-reset-info').click()
        await expect(dialog).toContainText('This key has no configured value.')
        await modal.getByTestId('integrations-service-key-reset-close').click()
        await expect(modal).toHaveCount(0)
      } finally {
        await guestDocument.dispose()
      }
    } finally {
      await guestContext.close()
    }
  },
)

serviceKeysTest(
  'replaces a moderation provider key and resets only the confirmed override',
  async ({ page, cleanup }) => {
    const openAI = 'LLM_OPENAI_API_KEY'
    const external = 'LLM_EXTERNAL_API_KEY'
    const openAIOverride = 'integrations-openai-override'
    const firstExternalKey = 'integrations-external-first'
    const replacementExternalKey = 'integrations-external-next'
    const warning =
      'Moderation checks configured to use OpenAI-compatible service will become unavailable.'
    const textProvider = 'moderation.text.provider'
    const sendCommand = createStandCommandChannel({ timeoutMs: 15_000 })
    const setTextProvider = (value: 'external' | 'local') =>
      sendCommand('settings:set', { key: textProvider, value })

    const userId = await createTestAdmin(expect, page)
    await borrowSetting(cleanup, textProvider)

    const secrets = [
      'stand-openai-key',
      openAIOverride,
      firstExternalKey,
      replacementExternalKey,
    ]
    let sawIncomingFrame = false
    let leakedKey = false
    const wire = watchSocketFrames(page, ({ raw }) => {
      if (raw === undefined) return
      sawIncomingFrame = true
      leakedKey ||= secrets.some((secret) => raw.includes(secret))
    })
    cleanup.defer(() => wire.stop())
    await gotoPage(expect, page, SERVICE_KEYS_PATH)

    const modal = page.getByTestId('modal')
    const input = modal.getByTestId('integrations-service-key-input')
    const dialog = modal.getByTestId('integrations-service-key-reset-dialog')
    const confirm = modal.getByTestId('integrations-service-key-reset-confirm')
    const close = modal.getByTestId('integrations-service-key-reset-close')
    const reset = (code: string) =>
      serviceKeyRow(page, code).getByTestId('integrations-service-key-reset')
    const pendingOverrides = new Set<string>()

    for (const [code, initialSource] of [
      [openAI, 'From env'],
      [external, 'Not set'],
    ] as const) {
      await expectServiceKeySource(expect, page, code, initialSource)
      cleanup.defer(async () => {
        if (!pendingOverrides.has(code)) return
        await gotoPage(expect, page, SERVICE_KEYS_PATH)
        const source = serviceKeyRow(page, code).getByTestId(
          'integrations-service-key-source',
        )
        await expect(source).toHaveText(
          initialSource === 'From env'
            ? /^(From env|Set here)$/
            : /^(Not set|Set here)$/,
        )
        if ((await source.textContent())?.trim() === 'Set here') {
          await reset(code).click()
          await clickSubmit(expect, confirm)
          await expect(modal).toHaveCount(0)
        }
        await expectServiceKeySource(expect, page, code, initialSource)
      })
    }

    const editKey = async (code: string, value: string) => {
      await serviceKeyRow(page, code)
        .getByTestId('integrations-service-key-set')
        .click()
      await expect(input).toHaveValue('')
      await typeInto(input, value)
      pendingOverrides.add(code)
      await clickSubmit(
        expect,
        modal.getByTestId('integrations-service-key-submit'),
      )
      await expect(modal).toHaveCount(0)
      await expectServiceKeySource(expect, page, code, 'Set here')
    }
    const openExternalReset = async () => {
      await reset(external).click()
      await expect(dialog.getByText('Set here', { exact: true })).toBeVisible()
      await expect(dialog).toContainText('Not set')
      await expect(dialog).toContainText(warning)
    }

    await test.step('set both keys and replace the OpenAI-compatible key', async () => {
      await editKey(openAI, openAIOverride)
      await editKey(external, firstExternalKey)
      await setTextProvider('external')
      await editKey(external, replacementExternalKey)
    })

    const chat = await page.context().newPage()
    await gotoPage(expect, chat, '/')
    const message = chat.getByTestId('message-input')
    const send = chat.getByTestId('message-send')

    await test.step('send the first message with the replacement credential', async () => {
      const key = modelKey()
      cleanup.defer(() => forgetExternalModelKey(key))
      await dictateExternalModerationVerdict(key, true, 'ok')
      const text = `A message after replacing the provider key ${key}`
      await typeInto(message, text)
      await clickSubmit(expect, send)
      await expect(
        chat.getByTestId('event-text').filter({ hasText: key }),
      ).toHaveText(text)
      expect(await readExternalModelRequests(key)).toMatchObject([
        {
          destination: 'compatible',
          credential: credentialId(replacementExternalKey),
        },
      ])
    })

    await test.step('decline a stale Reset, cancel a fresh one, then reset the compatible key', async () => {
      await openExternalReset()
      await setTextProvider('local')
      await clickSubmit(expect, confirm)
      await expect(
        modal.getByTestId('integrations-service-key-reset-error'),
      ).toHaveText('This key has changed. Check the reset details again.')
      await expectServiceKeySource(expect, page, external, 'Set here')
      await close.click()
      await expect(modal).toHaveCount(0)

      await setTextProvider('external')
      await openExternalReset()
      await close.click()
      await expect(modal).toHaveCount(0)
      await expectServiceKeySource(expect, page, external, 'Set here')

      await openExternalReset()
      await clickSubmit(expect, confirm)
      await expect(modal).toHaveCount(0)
      await expectServiceKeySource(expect, page, external, 'Not set')
      pendingOverrides.delete(external)
      await expectServiceKeySource(expect, page, openAI, 'Set here')
    })

    await test.step('keep the next message as a draft without calling the provider', async () => {
      await endSendPause(userId)
      const key = modelKey()
      cleanup.defer(() => forgetExternalModelKey(key))
      await dictateExternalModerationVerdict(key, true, 'ok')
      const text = `A message after resetting the provider key ${key}`
      await typeInto(message, text)
      await clickSubmit(expect, send)
      await expect(chat.getByTestId('moderation-text')).toHaveText(
        'Moderation is unavailable right now. Your message is still here.',
      )
      await expect(message).toHaveValue(text)
      await expect(
        chat.getByTestId('event-text').filter({ hasText: key }),
      ).toHaveCount(0)
      expect(await readExternalModelRequests(key)).toEqual([])
    })

    await test.step('reset OpenAI to its environment key without a warning', async () => {
      await reset(openAI).click()
      await expect(dialog.getByText('Set here', { exact: true })).toBeVisible()
      await expect(dialog.getByText('From env', { exact: true })).toBeVisible()
      await expect(dialog).not.toContainText('will become unavailable')
      await clickSubmit(expect, confirm)
      await expect(modal).toHaveCount(0)
      await expectServiceKeySource(expect, page, openAI, 'From env')
      pendingOverrides.delete(openAI)
    })

    const dom = await page.content()
    expect(
      secrets.some((secret) => dom.includes(secret)),
      'key in DOM',
    ).toBe(false)
    expect(sawIncomingFrame).toBe(true)
    expect(leakedKey, 'key in a received WebSocket frame').toBe(false)
  },
)
