import { randomBytes } from 'node:crypto'
import type { Page } from '@playwright/test'
import { expect, test } from '../test.js'

import {
  shownByTestId,
  watchTableModalFocus,
  watchTableSearch,
  clickSubmit,
  typeInto,
  gotoPage,
  tableRowKeyByText,
  type TestCleanup,
} from '../../../../../framework/frontend/e2e/index.js'
import {
  cancelCronPause,
  pauseCronRule,
} from '../../../../../framework/frontend/scripts/daemonMoments.mjs'
import { createStandCommandChannel } from '../../../../../framework/frontend/scripts/standCommand.mjs'
import {
  forgetModelKey,
  modelKey,
} from '../../../../../framework/frontend/scripts/standModel.mjs'

// A bot's own reaction waits a random delay and draws a chance. A spec that
// needs a bot's answer asks Chat's test-only command to send that bot to the
// model now, and then waits for the outcome over the socket.

const BOT_ANSWER_NOW_COMMAND = 'test:chat:bot-answer-now'
const BOT_EXTRAS_CREATE_COMMAND = 'test:chat:bot-extras-create'
const BOT_EXTRAS_DELETE_COMMAND = 'test:chat:bot-extras-delete'

const command = createStandCommandChannel({ timeoutMs: 5_000 })

/** Observe every document before a seeded-bot search starts. */
export function watchBotSearch(page: Page) {
  return watchTableSearch(page, { page: 'admin_bots', tableKey: 'bots' })
}

/**
 * Find one seeded name, consume its final window, then open its actual occurrence.
 *
 * @returns The row key of the opened bot, which is its id.
 */
export async function openBotEdit(
  page: Page,
  name: string,
  windows: Awaited<ReturnType<typeof watchBotSearch>>,
): Promise<string> {
  await gotoPage(expect, page, '/hilos/bots')
  const mark = await windows.mark()
  let target: Awaited<ReturnType<typeof watchTableModalFocus>> | undefined
  const event: Record<string, unknown> = { name, mark }
  try {
    await typeInto(page.getByTestId('hilos-table-search'), name)
    // A semantic seeded-name lookup addresses the record. The searched window
    // must contain exactly this one key, with every typing reply processed.
    const rowKey = await tableRowKeyByText(expect, page, name)
    await windows.settled(expect, mark, name, [rowKey])
    const trigger = shownByTestId(page, `admin-bots-edit-${rowKey}`)
    target = await watchTableModalFocus(trigger)
    event.before = await target.read()
    expect(event.before).toMatchObject({
      openerConnected: true,
      sameTrigger: true,
      visibleTriggers: 1,
    })
    await clickSubmit(expect, trigger)
    await expect(page.getByTestId('admin-bots-name')).toHaveValue(name)
    event.opened = await target.read()
    expect(event.opened).toMatchObject({
      openerConnected: true,
      sameTrigger: true,
      inDialog: true,
    })

    return rowKey
  } finally {
    await test.info().attach(`bot-search-${name}`, {
      body: JSON.stringify(
        { event, frames: await windows.read(), target: await target?.read() },
        null,
        2,
      ),
      contentType: 'application/json',
    })
    await target?.dispose()
  }
}

/** A seeded bot's state before activation. */
export interface ActivatedBot {
  name: string
  description: string
  active: boolean
}

/**
 * Activate a leader and put a unique key in the prompt it will send to the model.
 *
 * @returns The activated bot's id.
 */
export async function activateBot(
  page: Page,
  name: string,
  key: string,
  activated: ActivatedBot[],
  windows: Awaited<ReturnType<typeof watchBotSearch>>,
): Promise<number> {
  const id = Number(await openBotEdit(page, name, windows))
  const description = page.getByTestId('admin-bots-description')
  const active = page.getByTestId('admin-bots-active')
  const originalDescription = await description.inputValue()
  activated.push({
    name,
    description: originalDescription,
    active: await active.isChecked(),
  })
  await typeInto(description, `${originalDescription} ${key}`)
  await active.check()
  await clickSubmit(expect, page.getByTestId('admin-bots-save'))
  await expect(page.getByTestId('admin-bots-save')).toHaveCount(0)

  return id
}

/** Restore a seeded bot so another spec sees its original fixture. */
export async function restoreBot(
  page: Page,
  bot: ActivatedBot,
  windows: Awaited<ReturnType<typeof watchBotSearch>>,
): Promise<void> {
  await openBotEdit(page, bot.name, windows)
  await typeInto(page.getByTestId('admin-bots-description'), bot.description)
  await page.getByTestId('admin-bots-active').setChecked(bot.active)
  await clickSubmit(expect, page.getByTestId('admin-bots-save'))
  await expect(page.getByTestId('admin-bots-save')).toHaveCount(0)
}

/**
 * Prepare a unique model key and pause history cleanup for a bot-answer test.
 *
 * Registers cron-pause cancellation first and model-key cleanup second so LIFO
 * teardown forgets the key before resuming history cleanup. Callers register
 * their own bot deactivation or restoration afterwards and call
 * `dictateModelAnswer` with the returned key.
 *
 * @param cleanup The test-scoped, awaited cleanup owner.
 * @returns The fresh model key reserved for this test.
 * @throws {Error} When pausing `daemon/cleanup_history` fails.
 */
export async function prepareBotAnswer(cleanup: TestCleanup): Promise<string> {
  const key = modelKey()
  const { pauseId } = await pauseCronRule('daemon/cleanup_history')
  cleanup.defer(() => cancelCronPause(pauseId))
  cleanup.defer(() => forgetModelKey(key))

  return key
}

/**
 * Have one active bot go to the model now.
 *
 * Chat's library hands the bot's agent the answer-now signal and accepts at
 * once, without waiting for the model: the agent's next free tick goes to the
 * model past the reaction delay, the chance, the pause after its own message
 * and the topic. The production values do not change. A stopped or unknown
 * bot is refused here and now rather than later as an answer that never comes.
 *
 * @param botId The active bot that answers now.
 * @throws {Error} When the command is refused or answers for another bot.
 */
export async function answerBotNow(botId: number): Promise<void> {
  const reply = await command(BOT_ANSWER_NOW_COMMAND, { botId })
  if (
    !reply ||
    typeof reply !== 'object' ||
    Array.isArray(reply) ||
    Object.keys(reply).join() !== 'botId' ||
    reply.botId !== botId
  )
    throw new Error(`Invalid ${BOT_ANSWER_NOW_COMMAND} reply for bot ${botId}`)
}

/**
 * Create inactive extras and reserve their marker's cleanup before sending.
 *
 * @param cleanup The test-scoped, awaited cleanup owner.
 * @param count The number of surrounding rows to prepare.
 * @returns The ids of the created bots, in creation order.
 * @throws {Error} When the command fails or returns an invalid id list.
 */
export async function createBotExtras(
  cleanup: TestCleanup,
  count: number,
): Promise<number[]> {
  const marker = randomBytes(8).toString('hex')
  cleanup.defer(() => command(BOT_EXTRAS_DELETE_COMMAND, { marker }))
  const reply = await command(BOT_EXTRAS_CREATE_COMMAND, { marker, count })
  if (
    !reply ||
    typeof reply !== 'object' ||
    Array.isArray(reply) ||
    Object.keys(reply).join() !== 'botIds' ||
    !Array.isArray(reply.botIds) ||
    reply.botIds.length !== count ||
    !reply.botIds.every((id) => Number.isInteger(id) && id > 0)
  )
    throw new Error(
      `Invalid ${BOT_EXTRAS_CREATE_COMMAND} reply for ${count} bots`,
    )

  return reply.botIds
}
