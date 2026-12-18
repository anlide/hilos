// Test-only journal archive commands, answered by the journal and archive owners.
import { createStandCommandChannel } from './standCommand.mjs'

const REPLY_TIMEOUT_MS = 10_000
const BATCHES_COMMAND = 'test:change-log:batches'
const AGE_COMMAND = 'test:change-log:age'
const FORGET_COMMAND = 'test:change-log:forget'
/** The archive owner's refusal of a forget while another process holds the archive boundary. */
const BOUNDARY_HELD_REFUSAL = 'Change log archive boundary is held; try again'
/** How long a forget keeps asking while the archive boundary is held. */
const BOUNDARY_HELD_WAIT_MS = 10_000
/** Pause between two forget requests behind a held boundary. */
const BOUNDARY_HELD_PAUSE_MS = 250

/** A forget refused because another process holds the archive boundary: nothing was removed. */
class ArchiveBoundaryHeldError extends Error {}

export const CHANGE_LOG_TRANSFER_RULE =
  'hilos_change_log_archiver/hilos_change_log_transfer'

/**
 * @typedef {object} ArchiveBatch
 * @property {string} month UTC receipt month.
 * @property {'transferring' | 'archived' | 'returning' | 'returned'} state Batch lifecycle state.
 * @property {boolean} protectedFromNight Whether the nightly rule skips this batch.
 * @property {string | null} file Versioned archive file, if present.
 */

/**
 * @typedef {object} AgedReceipt
 * @property {number} id Journal receipt id.
 * @property {number} createdAt New receipt moment in epoch milliseconds.
 * @property {number} entries Number of journal entries aged with the receipt.
 */

/**
 * Read the archive owner's batches and past UTC months still in the journal.
 *
 * @param {object} [options] Where to send the command.
 * @param {string} [options.host] Explicit cluster host instead of COMMAND_HOST.
 * @returns {Promise<{batches: ArchiveBatch[], liveMonths: string[]}>} The two lists in month order.
 */
export async function readArchiveState({ host } = {}) {
  const reply = await createStandCommandChannel({
    timeoutMs: REPLY_TIMEOUT_MS,
    host,
  })(BATCHES_COMMAND, {})
  if (
    !isRecord(reply) ||
    !Array.isArray(reply.batches) ||
    !reply.batches.every(isArchiveBatch) ||
    !Array.isArray(reply.liveMonths) ||
    !reply.liveMonths.every(isMonth)
  ) {
    throw invalidReply(BATCHES_COMMAND, reply)
  }
  const { batches, liveMonths } = reply
  return { batches, liveMonths }
}

/**
 * Age named receipts and their entries into past UTC months.
 *
 * @param {number[]} receiptIds Receipts to age.
 * @param {{monthsAgo: number, split: boolean}} age UTC month offset and whether to split at month end.
 * @param {object} [options] Where to send the command.
 * @param {string} [options.host] Explicit cluster host instead of COMMAND_HOST.
 * @returns {Promise<{month: string, changesMonth: string, receipts: AgedReceipt[]}>} The resulting months and receipts.
 */
export async function ageReceipts(
  receiptIds,
  { monthsAgo, split },
  { host } = {},
) {
  const reply = await createStandCommandChannel({
    timeoutMs: REPLY_TIMEOUT_MS,
    host,
  })(AGE_COMMAND, { receiptIds, monthsAgo, split })
  if (
    !isRecord(reply) ||
    !isMonth(reply.month) ||
    !isMonth(reply.changesMonth) ||
    !Array.isArray(reply.receipts) ||
    !reply.receipts.every(isAgedReceipt)
  ) {
    throw invalidReply(AGE_COMMAND, reply)
  }
  const { month, changesMonth, receipts } = reply
  return { month, changesMonth, receipts }
}

/**
 * Forget the journal rows, archive files and batch for one test-owned past UTC month.
 *
 * A full backup may hold the archive boundary while it takes the journal's SQL; the owner then
 * refuses the forget before removing anything, and it is asked again for a few seconds.
 *
 * @param {string} month UTC receipt month to forget.
 * @param {object} [options] Where to send the command.
 * @param {string} [options.host] Explicit cluster host instead of COMMAND_HOST.
 * @returns {Promise<{month: string, entries: number, files: number, batch: boolean}>} What the owner removed.
 */
export async function forgetArchiveMonth(month, { host } = {}) {
  const send = createStandCommandChannel({
    timeoutMs: REPLY_TIMEOUT_MS,
    host,
    refuse: (message) =>
      message.endsWith(BOUNDARY_HELD_REFUSAL)
        ? new ArchiveBoundaryHeldError(message)
        : new Error(message),
  })
  const reply = await forgetBehindBoundary(send, month)
  if (
    !isRecord(reply) ||
    !isMonth(reply.month) ||
    reply.month !== month ||
    !isCount(reply.entries) ||
    !isCount(reply.files) ||
    typeof reply.batch !== 'boolean'
  ) {
    throw invalidReply(FORGET_COMMAND, reply)
  }
  const { entries, files, batch } = reply
  return { month, entries, files, batch }
}

/**
 * Asks for the forget again while the archive boundary is held, until the wait runs out.
 *
 * @param {(command: string, payload: Record<string, unknown>) => Promise<Record<string, unknown>>} send Stand command request.
 * @param {string} month UTC receipt month to forget.
 * @returns {Promise<Record<string, unknown>>} The owner's reply.
 * @throws {ArchiveBoundaryHeldError} When the boundary is still held after the wait.
 */
async function forgetBehindBoundary(send, month) {
  const deadline = Date.now() + BOUNDARY_HELD_WAIT_MS
  for (;;) {
    try {
      return await send(FORGET_COMMAND, { month })
    } catch (error) {
      if (
        !(error instanceof ArchiveBoundaryHeldError) ||
        Date.now() >= deadline
      ) {
        throw error
      }
    }
    await new Promise((resolve) =>
      globalThis.setTimeout(resolve, BOUNDARY_HELD_PAUSE_MS),
    )
  }
}

/**
 * @param {unknown} value Candidate batch.
 * @returns {value is ArchiveBatch} Whether the batch has the command's shape.
 */
function isArchiveBatch(value) {
  return (
    isRecord(value) &&
    isMonth(value.month) &&
    (value.state === 'transferring' ||
      value.state === 'archived' ||
      value.state === 'returning' ||
      value.state === 'returned') &&
    typeof value.protectedFromNight === 'boolean' &&
    (value.file === null ||
      (typeof value.file === 'string' &&
        value.file.startsWith(value.month) &&
        /^\.v[1-9]\d*\.jsonl\.gz$/.test(value.file.slice(value.month.length))))
  )
}

/**
 * @param {unknown} value Candidate receipt.
 * @returns {value is AgedReceipt} Whether the receipt has the command's shape.
 */
function isAgedReceipt(value) {
  return (
    isRecord(value) &&
    isCount(value.id) &&
    value.id > 0 &&
    isCount(value.createdAt) &&
    value.createdAt > 0 &&
    isCount(value.entries)
  )
}

/**
 * @param {unknown} value Candidate command object.
 * @returns {value is Record<string, unknown>} Whether the value is a non-array object.
 */
function isRecord(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value)
}

/**
 * @param {unknown} value Candidate UTC month.
 * @returns {value is string} Whether the value has YYYY-MM form.
 */
function isMonth(value) {
  return typeof value === 'string' && /^\d{4}-(0[1-9]|1[0-2])$/.test(value)
}

/**
 * @param {unknown} value Candidate count.
 * @returns {value is number} Whether the value is a nonnegative safe integer.
 */
function isCount(value) {
  return typeof value === 'number' && Number.isSafeInteger(value) && value >= 0
}

/**
 * @param {string} command Command that returned the malformed reply.
 * @param {unknown} reply Received payload.
 * @returns {Error} Error that identifies the command and its reply.
 */
function invalidReply(command, reply) {
  return new Error(`Invalid ${command} reply: ${JSON.stringify(reply)}`)
}
