import { randomBytes } from 'node:crypto'
import type { Expect } from '@playwright/test'

import {
  ageReceipts,
  CHANGE_LOG_TRANSFER_RULE,
  forgetArchiveMonth,
  readArchiveState,
} from '../scripts/changeLogArchive.mjs'
import {
  cancelCronPause,
  fireCronRule,
  pauseCronRule,
} from '../scripts/daemonMoments.mjs'
import {
  cleanupNotification,
  emitNotification,
  inspectNotification,
  type EmittedNotification,
  type NotificationDraft,
  type NotificationInspection,
} from '../scripts/notifications.mjs'
import { captureSetting, restoreSetting } from '../scripts/settings.mjs'
import {
  writeSettings,
  writeSettingsUnderReceipt,
} from '../scripts/settingsWrites.mjs'
import {
  captureOAuthProvider,
  restoreOAuthProvider,
} from '../scripts/oauthProviders.mjs'
import { StandCommandEndpointError } from '../scripts/standCommand.mjs'
import type { TestCleanup, TestCleanupScope } from './cleanupFixtures.js'

const RETENTION_MONTHS = 3
// The youngest month wholly older than the minimum finite retention.
const MONTHS_AGO = RETENTION_MONTHS + 1

/**
 * Capture raw state and register restoration before the caller changes a setting.
 *
 * @param cleanup Scenario's test-scoped cleanup fixture.
 * @param key Setting to borrow.
 */
export async function borrowSetting(cleanup: TestCleanup, key: string) {
  const snapshot = await captureSetting(key)
  cleanup.defer(() => restoreSetting(snapshot))
  return snapshot
}

/**
 * Borrow a setting for command writes whose completion must precede restoration.
 *
 * @param cleanup Fixture that closes and drains command calls before restoration.
 * @param key Setting to borrow.
 */
export async function borrowSettingForWrites(
  cleanup: TestCleanupScope,
  key: string,
) {
  let writeOutcomeUnknown = false
  const snapshot = await cleanup.run(() =>
    borrowSetting(
      {
        defer(restore) {
          cleanup.defer(async () => {
            try {
              await restore()
            } catch {
              throw new Error(
                writeOutcomeUnknown
                  ? 'Test setting restoration failed and the write outcome is unknown'
                  : 'Test setting restoration failed',
              )
            }
            if (writeOutcomeUnknown) {
              throw new Error(
                'Test setting cleanup could not establish whether the write finished before restoration',
              )
            }
          })
        },
      },
      key,
    ).catch(() => {
      throw new Error('Test setting snapshot failed')
    }),
  )

  return {
    snapshot,
    write: (value: string, host: string) =>
      cleanup.run(async () => {
        try {
          await writeSettings([{ key, value }], { host })
        } catch (error) {
          // A lost or invalid reply leaves the command's outcome open.
          if (!(error instanceof StandCommandEndpointError)) {
            writeOutcomeUnknown = true
          }
          throw error
        }
      }),
  }
}

/**
 * Leave one month in an empty archive, with a receipt and its entries split
 * across adjacent UTC months. Keep finite retention and pause scheduled
 * transfers for the scenario.
 *
 * @param cleanup Scenario's test-scoped cleanup fixture.
 * @param expect The demo runner's own assertion instance.
 * @param options Where to send the fixture's node-specific commands.
 * @param options.host Command host of the archiver's node. Defaults to COMMAND_HOST.
 * @returns The archived month, its entries' month, and the receipt's identity and size.
 */
export async function leaveMonthInArchive(
  cleanup: TestCleanup,
  expect: Expect,
  { host }: { host?: string } = {},
): Promise<{
  month: string
  changesMonth: string
  receiptId: number
  entries: number
}> {
  // The daemon may already be in the next UTC month when it handles aging.
  const latestFixtureMonth = offsetUtcMonth(new Date(), 1 - MONTHS_AGO)
  const { batches: initialBatches, liveMonths } = await readArchiveState({
    host,
  })
  if (initialBatches.length > 0) {
    throw new Error(
      `The journal archive must be empty before the archived-month fixture; it holds ${initialBatches.map(({ month }) => month).join(', ')}`,
    )
  }
  const occupiedMonths = liveMonths.filter(
    (month) => month <= latestFixtureMonth,
  )
  if (occupiedMonths.length > 0) {
    throw new Error(
      `The journal must hold no operations in ${latestFixtureMonth} or earlier before the archived-month fixture; it holds ${occupiedMonths.join(', ')}`,
    )
  }

  const { pauseId } = await pauseCronRule(CHANGE_LOG_TRANSFER_RULE, { host })
  cleanup.defer(() => cancelCronPause(pauseId, { host }))

  const text = await borrowSetting(cleanup, 'example_string')
  const integer = await borrowSetting(cleanup, 'example_integer')
  const retention = await borrowSetting(cleanup, 'change_log.retention_months')
  let textValue = `Archived month fixture ${randomBytes(4).toString('hex')}`
  if (textValue === text.rawValue) {
    textValue = textValue.slice(0, -1) + (textValue.endsWith('0') ? '1' : '0')
  }
  const integerValue = Number(integer.rawValue) === 1 ? '2' : '1'
  const { receiptId } = await writeSettingsUnderReceipt(
    [
      { key: text.key, value: textValue },
      { key: integer.key, value: integerValue },
    ],
    { host },
  )
  if (receiptId === null) {
    throw new Error('The journal is not enabled on this stand')
  }

  const age = () =>
    ageReceipts([receiptId], { monthsAgo: MONTHS_AGO, split: true }, { host })
  const stillOpen = `test:change-log:age failed: Journal receipt ${receiptId} is still open`
  let pendingAge: ReturnType<typeof ageReceipts> | undefined
  let pendingTransferRetry: ReturnType<typeof fireCronRule> | undefined
  let canRetryTransfer = true
  cleanup.defer(async () => {
    canRetryTransfer = false
    if (pendingTransferRetry) await pendingTransferRetry.catch(() => undefined)
    if (!pendingAge) return
    // A timed-out poll can leave its last command in flight.
    let result = await pendingAge.catch(() => undefined)
    if (!result) {
      try {
        result = await age()
      } catch (error) {
        const message = error instanceof Error ? error.message : String(error)
        if (message === stillOpen) return
        throw new Error(
          `Cannot locate the archived-month fixture's receipt ${receiptId}: ${message}`,
          { cause: error },
        )
      }
    }

    const { month: ownedMonth } = result
    await forgetArchiveMonth(ownedMonth, { host })
    const remaining = await readArchiveState({ host })
    if (remaining.batches.some(({ month }) => month === ownedMonth)) {
      throw new Error(
        `The archived-month fixture left ${ownedMonth} in the archive`,
      )
    }
    if (remaining.liveMonths.includes(ownedMonth)) {
      throw new Error(
        `The archived-month fixture left ${ownedMonth} in the journal`,
      )
    }
  })

  let aged: Awaited<ReturnType<typeof ageReceipts>> | undefined
  await expect
    .poll(
      async () => {
        pendingAge = age()
        try {
          aged = await pendingAge
        } catch (error) {
          if (error instanceof Error && error.message === stillOpen)
            return false
          throw error
        }
        return true
      },
      { message: `Journal receipt ${receiptId} must close before aging` },
    )
    .toBe(true)

  const receipt = aged?.receipts.find(({ id }) => id === receiptId)
  if (
    !aged ||
    !receipt ||
    receipt.entries !== 2 ||
    aged.changesMonth !==
      offsetUtcMonth(new Date(`${aged.month}-01T00:00:00Z`), 1)
  ) {
    throw new Error(
      `Invalid split aging for journal receipt ${receiptId}: ${JSON.stringify(aged)}`,
    )
  }
  const { month, changesMonth } = aged

  await restoreSetting({
    ...retention,
    exists: true,
    rawValue: String(RETENTION_MONTHS),
    valueSource: 'override',
  })
  await fireCronRule(CHANGE_LOG_TRANSFER_RULE, { host })
  let batches: Awaited<ReturnType<typeof readArchiveState>>['batches'] = []
  try {
    await expect
      .poll(
        async () => {
          if (!canRetryTransfer) return false
          const { batches: reportedBatches } = await readArchiveState({ host })
          // A report can arrive after the poll has stopped waiting for it.
          if (!canRetryTransfer) return false
          batches = reportedBatches
          if (batches.length === 0) {
            pendingTransferRetry = fireCronRule(CHANGE_LOG_TRANSFER_RULE, {
              host,
            })
            await pendingTransferRetry
          }
          return batches.some(
            (batch) => batch.month === month && batch.state === 'archived',
          )
        },
        { message: `The nightly transfer must archive ${month}` },
      )
      .toBe(true)
  } finally {
    canRetryTransfer = false
  }
  if (batches.length !== 1) {
    throw new Error(
      `The nightly transfer moved more than the fixture's month: ${batches.map((batch) => batch.month).join(', ')}`,
    )
  }
  return { month, changesMonth, receiptId, entries: receipt.entries }
}

/**
 * @param date Date in the starting month. Its UTC day is reset before shifting.
 * @param months Signed number of months to move.
 * @returns The shifted UTC month as YYYY-MM.
 */
function offsetUtcMonth(date: Date, months: number): string {
  date.setUTCDate(1)
  date.setUTCMonth(date.getUTCMonth() + months)
  return date.toISOString().slice(0, 7)
}

/**
 * Capture a provider and reserve exact cleanup before the caller's first mutation.
 * The raw snapshot stays inside this Node closure.
 *
 * @param cleanup Scenario's test-scoped cleanup fixture.
 * @param providerKey External provider directory key.
 */
export async function borrowOAuthProvider(
  cleanup: TestCleanup,
  providerKey: string,
): Promise<void> {
  const snapshot = await captureOAuthProvider(providerKey)
  cleanup.defer(async () => {
    const current = await captureOAuthProvider(providerKey)
    await restoreOAuthProvider(snapshot, current.row?.id ?? null)
  })
}

/**
 * Register a recipient and exact title before a UI action with a fixed title.
 * The scenario must supply its own recipient for that title.
 *
 * @param cleanup Scenario's test-scoped cleanup fixture.
 * @param userId Scenario's own recipient.
 * @param title Exact product title.
 * @param expect The demo runner's own assertion instance.
 */
export function ownNotificationSubject(
  cleanup: TestCleanup,
  userId: number,
  title: string,
  expect: Expect,
): void {
  deferNotification(cleanup, userId, title, expect)
}

/**
 * Reserve a unique title before emitting once; a failed reply remains a failure.
 *
 * @param cleanup Scenario's test-scoped cleanup fixture.
 * @param userId Recipient id.
 * @param draft Notification fields, with a title to suffix before sending.
 * @param expect The demo runner's own assertion instance.
 * @returns Persisted id, queued channels and the exact reserved title.
 */
export async function emitOwnedNotification(
  cleanup: TestCleanup,
  userId: number,
  draft: NotificationDraft,
  expect: Expect,
): Promise<EmittedNotification & { title: string }> {
  const title = `${draft.title} ${randomBytes(8).toString('hex')}`
  const owned = deferNotification(cleanup, userId, title, expect)
  try {
    owned.expected = await emitNotification(userId, { ...draft, title })
  } catch (failure) {
    if (failure instanceof StandCommandEndpointError) {
      owned.notSent = true
      throw failure
    }
    try {
      await inspectNotification(userId, title)
    } catch (inspectionFailure) {
      throw new AggregateError(
        [failure, inspectionFailure],
        'Notification emit failed and its exact subject could not be inspected.',
        { cause: inspectionFailure },
      )
    }
    throw failure
  }
  assertEmission(await inspectNotification(userId, title), owned.expected)
  return { ...owned.expected, title }
}

/** State belongs to the scenario's cleanup closure. */
interface OwnedNotification {
  expected?: EmittedNotification
  notSent: boolean
}

/**
 * Register cleanup before the action and observe only this exact subject.
 *
 * @param cleanup Scenario's test-scoped cleanup fixture.
 * @param userId Recipient id.
 * @param title Exact title fixed before sending.
 * @param expect The demo runner's own assertion instance.
 * @returns The emission expectation kept by this cleanup closure.
 */
function deferNotification(
  cleanup: TestCleanup,
  userId: number,
  title: string,
  expect: Expect,
): OwnedNotification {
  const owned: OwnedNotification = { notSent: false }
  cleanup.defer(async () => {
    if (owned.notSent) return
    let observed: NotificationInspection | undefined
    await expect
      .poll(
        async () => {
          observed = await inspectNotification(userId, title)
          return (
            observed.notificationId !== null &&
            observed.deliveries.every(
              (delivery) => delivery.status !== 'pending',
            )
          )
        },
        {
          message: `Notification cleanup needs a terminal subject for ${userId}: ${title}`,
        },
      )
      .toBe(true)
    if (!observed || observed.notificationId === null) {
      throw new Error(
        'Notification cleanup could not resolve its exact subject.',
      )
    }
    const result = await cleanupNotification(userId, title)
    if (!result.deleted) {
      throw new Error(
        'Notification cleanup did not delete its observed subject.',
      )
    }
    if (owned.expected) assertEmission(observed, owned.expected)
  })
  return owned
}

/**
 * @param observed Exact subject read through the owner.
 * @param emitted Successful emit response to match.
 */
function assertEmission(
  observed: NotificationInspection,
  emitted: EmittedNotification,
): void {
  if (
    observed.notificationId !== emitted.notificationId ||
    JSON.stringify([...observed.queuedChannels].sort()) !==
      JSON.stringify([...emitted.queuedChannels].sort())
  ) {
    throw new Error(
      'Notification inspection does not match the successful emit reply.',
    )
  }
}
