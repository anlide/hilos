import type { Page } from '@playwright/test'
import { test as base, expect } from '../test.js'

import {
  clearCustomSetting,
  cleanupFixtures,
  type TestCleanup,
  setCustomSetting,
  typeInto,
  gotoPage,
  grantAdminToSelf,
} from '../../../../../framework/frontend/e2e/index.js'
import { walkLogStore } from '../../../../../framework/frontend/scripts/standLogs.mjs'
import {
  dictateModelAnswer,
  forgetModelKey,
  modelKey,
} from '../../../../../framework/frontend/scripts/standModel.mjs'
import {
  activateBot,
  type ActivatedBot,
  answerBotNow,
  restoreBot,
  watchBotSearch,
} from '../helpers/bots.js'

// spec-owner: demo — chat's live bot agents and the replies they publish

const test = base.extend<{ cleanup: TestCleanup }>({ cleanup: cleanupFixtures })

test.use({ viewport: { width: 1440, height: 1000 }, colorScheme: 'light' })

/** Open the settings table with one key in its live window. */
async function openSetting(page: Page, key: string): Promise<void> {
  await gotoPage(expect, page, '/hilos/settings')
  await typeInto(page.getByTestId('hilos-table-search'), key)
  await expect(page.getByTestId(`hilos-table-row-${key}`)).toBeVisible()
}

test('a saved invalid bot model logs an error and a later request uses the restored model', async ({
  page,
  cleanup,
}) => {
  // One leader and no chat message: each request is the test-only command that
  // sends the bot to the model now, past its delay and its chance to decline.
  const windows = await watchBotSearch(page)
  await grantAdminToSelf(expect, page)
  const settingKey = 'chat_bot_model'
  const botKey = modelKey()
  const answer = `bot recovered ${botKey}`
  cleanup.defer(() => forgetModelKey(botKey))
  const activated: ActivatedBot[] = []
  cleanup.defer(async () => {
    for (const bot of activated.reverse()) {
      await restoreBot(page, bot, windows)
    }
  })

  await openSetting(page, settingKey)
  let settingCleared = false
  cleanup.defer(async () => {
    if (settingCleared) return
    await openSetting(page, settingKey)
    await clearCustomSetting(page, settingKey)
  })
  // The stand model accepts every nonempty name. A saved empty name makes the
  // real Ollama client refuse before it could consume this dictated answer.
  await setCustomSetting(page, settingKey, '')
  await dictateModelAnswer(botKey, answer)

  const botId = await activateBot(page, 'Marcus', botKey, activated, windows)
  await answerBotNow(botId)

  await gotoPage(expect, page, '/hilos/logs')
  const error = page
    .getByTestId('hilos-logs-recent-row')
    .filter({ hasText: 'Model is required for Ollama' })
    .filter({ hasText: 'agent-bot_' })
  // The command is accepted before the bot reaches the model, and a line
  // reaches this screen by the walk of the log store: walk before each probe.
  await expect
    .poll(async () => {
      await walkLogStore()
      return error.first().isVisible()
    })
    .toBe(true)
  await gotoPage(expect, page, '/')
  await expect(
    page.getByTestId('event-text').filter({ hasText: answer }),
  ).toHaveCount(0)

  await openSetting(page, settingKey)
  await clearCustomSetting(page, settingKey)
  settingCleared = true

  await answerBotNow(botId)
  await gotoPage(expect, page, '/')
  await expect(
    page.getByTestId('event-text').filter({ hasText: answer }),
  ).toHaveCount(1)
})
