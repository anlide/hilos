// The asking half of a stand's move to another primary address (HIL-2818). The
// primary address is the first entry of HILOS_ORIGINS, which a daemon reads at its
// start, so moving a stand is recreating the daemon's container - and only the
// host can do that. The runner of an address-move cycle shares a directory with
// the host command that started it (scripts/stand-address-move.php): a request is
// one file there, its answer another. A request carries the name of an operation
// and nothing else about the stand.
//
// Node only. The browser's half is framework/frontend/e2e/standAddressMove.ts.

import { readFile, rename, unlink, writeFile } from 'node:fs/promises'
import { join } from 'node:path'
import process from 'node:process'
import { setTimeout as delay } from 'node:timers/promises'

/** The runner's variable naming the shared directory. */
const CONTROL_DIR_VAR = 'STAND_ADDRESS_MOVE_CONTROL_DIR'

/** The runner's variable naming the run whose requests the host answers. */
const RUN_ID_VAR = 'STAND_ADDRESS_MOVE_RUN_ID'

/** Pause between two looks for the answer, in milliseconds. */
const ANSWER_POLL_MS = 50

/**
 * What the stand is asked for: its other primary address, or its own one back.
 *
 * @typedef {'move' | 'restore'} StandAddressMoveOperation
 */

/**
 * What an operation left.
 *
 * @typedef {object} StandAddressMoveResult
 * @property {string[]} origins The addresses of the installation, the primary one first.
 */

/**
 * Open the channel to the host command of this run.
 *
 * It has no deadline of its own: an operation is waited for as long as the test
 * lives, and the host command answers with an error when the stand did not come up.
 *
 * @returns {{ request: (operation: StandAddressMoveOperation) => Promise<StandAddressMoveResult> }}
 *   `request` resolves once the stand is in the asked layout. Requests are made one
 *   at a time: one sent while another is unanswered waits for its turn.
 * @throws {Error} When this runner was not started by the address-move cycle.
 */
export function standAddressMoveControl() {
  const directory = process.env[CONTROL_DIR_VAR]
  const runId = process.env[RUN_ID_VAR]
  if (!directory || !runId) {
    throw new Error('the address move needs its run-scoped fixture')
  }

  /** @type {Promise<unknown>} */
  let previous = Promise.resolve()

  return {
    request(operation) {
      // A test that ran out of time leaves its request unanswered, and the
      // restore after it would otherwise read that answer as its own.
      const answered = previous.then(() =>
        exchange(directory, runId, operation),
      )
      previous = answered.catch(() => {})

      return answered
    },
  }
}

/**
 * Leave one request in the shared directory and wait for its answer.
 *
 * @param {string} directory The shared directory.
 * @param {string} runId The run the request belongs to.
 * @param {StandAddressMoveOperation} operation The operation to ask for.
 * @returns {Promise<StandAddressMoveResult>} What the operation left.
 * @throws {Error} When the host refused, failed, or answered another request.
 */
async function exchange(directory, runId, operation) {
  // The host counts the requests of the whole run, while every test opens a
  // channel of its own, after a red one in a new worker process. So the last
  // number sent is kept in the directory that lives exactly as long as the run.
  const lastSent = join(directory, 'sequence.json')
  const sequence = JSON.parse((await readIfPresent(lastSent)) ?? '0') + 1

  // Renamed into place, so that the host never reads half a request.
  const draft = join(directory, 'request.tmp')
  await writeFile(draft, JSON.stringify({ runId, sequence, operation }))
  await rename(draft, join(directory, 'request.json'))
  await writeFile(lastSent, JSON.stringify(sequence))

  const answer = join(directory, 'response.json')
  let response = await takeAnswer(answer)
  if (response.sequence === sequence - 1) {
    // Left for a worker process that ended while the host was still at work.
    response = await takeAnswer(answer)
  }
  if (response.sequence !== sequence) {
    throw new Error(
      `the stand answered address-move request ${response.sequence} instead of ${sequence}`,
    )
  }
  if (response.error !== undefined) {
    throw new Error(`the stand could not ${operation}: ${response.error}`)
  }

  return response.result
}

/**
 * Wait for an answer and take it out of the shared directory.
 *
 * @param {string} path The file the host leaves an answer in.
 * @returns {Promise<{ sequence: number, result: StandAddressMoveResult, error?: string }>} The answer.
 */
async function takeAnswer(path) {
  let text = await readIfPresent(path)
  while (text === undefined) {
    await delay(ANSWER_POLL_MS)
    text = await readIfPresent(path)
  }
  await unlink(path)

  return JSON.parse(text)
}

/**
 * @param {string} path The file to read.
 * @returns {Promise<string | undefined>} Its text, or undefined while there is no such file.
 */
async function readIfPresent(path) {
  try {
    return await readFile(path, 'utf8')
  } catch (error) {
    if (/** @type {NodeJS.ErrnoException} */ (error).code === 'ENOENT') {
      return undefined
    }
    throw error
  }
}
