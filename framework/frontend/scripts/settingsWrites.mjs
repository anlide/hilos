// Test-only settings writes: a batch of example settings keys written by the
// settings library one write per pair, so a spec drives a real settings source
// at the pace it needs instead of through the edit modal.
import { createStandCommandChannel } from './standCommand.mjs'

// The settings library writes every pair of a batch in one turn, one short
// transaction each; at most 32 pairs stay well below the caller's wait.
const REPLY_TIMEOUT_MS = 5_000

const WRITE_COMMAND = 'test:settings:write'

/**
 * @typedef {{key: string, value: string}} SettingWrite
 * @typedef {SettingWrite & {acceptedAt: number}} AcceptedSettingWrite
 */

/**
 * Writes example settings keys through the settings library, one write per pair
 * and in the given order, the way the settings screen writes them.
 *
 * The library answers once, after the last write; the first refused pair ends
 * the batch with a refusal, and the pairs before it stay written.
 *
 * @param {SettingWrite[]} writes Pairs to write, 1 to 32 of them.
 * @param {object} [options] Where to send the command.
 * @param {string} [options.host] Explicit cluster host instead of COMMAND_HOST.
 * @returns {Promise<AcceptedSettingWrite[]>} Every
 *   written pair in order, with the moment the library accepted it in epoch milliseconds.
 * @throws {Error} When the command refuses or its reply does not hand back the pairs sent.
 */
export async function writeSettings(writes, { host } = {}) {
  return (await requestSettingsWrite(writes, host)).writes
}

/**
 * Write a batch of example settings and return its shared journal receipt.
 *
 * @param {SettingWrite[]} writes Pairs to write, 1 to 32 of them.
 * @param {object} [options] Where to send the command.
 * @param {string} [options.host] Explicit cluster host instead of COMMAND_HOST.
 * @returns {Promise<{writes: AcceptedSettingWrite[], receiptId: number | null}>}
 *   Accepted writes and their receipt, or null when the journal is disabled.
 * @throws {Error} When the command refuses or returns an invalid reply.
 */
export async function writeSettingsUnderReceipt(writes, { host } = {}) {
  const accepted = await requestSettingsWrite(writes, host)
  if (accepted.receiptId !== null && !isPositiveInteger(accepted.receiptId)) {
    throw new Error(`Invalid ${WRITE_COMMAND} receiptId`)
  }
  return { writes: accepted.writes, receiptId: accepted.receiptId }
}

/**
 * @param {SettingWrite[]} writes Pairs in the requested order.
 * @param {string | undefined} host Explicit stand host, if supplied.
 * @returns {Promise<{writes: AcceptedSettingWrite[], receiptId: unknown}>} Checked writes and the raw receipt field.
 */
async function requestSettingsWrite(writes, host) {
  const reply = await createStandCommandChannel({
    timeoutMs: REPLY_TIMEOUT_MS,
    host,
  })(WRITE_COMMAND, {
    writes: writes.map(({ key, value }) => ({ key, value })),
  })
  const accepted = reply?.writes
  if (!Array.isArray(accepted) || accepted.length !== writes.length) {
    throw new Error(`Invalid ${WRITE_COMMAND} reply`)
  }

  const acceptedWrites = writes.map(({ key, value }, index) => {
    const write = accepted[index]
    if (
      write === null ||
      typeof write !== 'object' ||
      write.key !== key ||
      write.value !== value ||
      !isPositiveInteger(write.acceptedAt)
    ) {
      throw new Error(`Invalid ${WRITE_COMMAND} reply`)
    }

    return { key, value, acceptedAt: write.acceptedAt }
  })
  return { writes: acceptedWrites, receiptId: reply.receiptId }
}

/**
 * Validate a receipt id or an epoch-millisecond moment.
 *
 * @param {unknown} value Reply value to check.
 * @returns {value is number} Whether the value is a positive safe integer.
 */
function isPositiveInteger(value) {
  return typeof value === 'number' && Number.isSafeInteger(value) && value > 0
}
