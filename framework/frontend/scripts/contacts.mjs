import { createStandCommandChannel } from './standCommand.mjs'

// The caller's wait: a hand-kept copy of CommandChannelWindows::CALLER_WAIT_SECONDS.
const REPLY_TIMEOUT_MS = 15_000
const sendCommand = createStandCommandChannel({ timeoutMs: REPLY_TIMEOUT_MS })

/** Settings key for the Contacts section-level intro line (`ContactsSettingsCatalog::INTRO_LINE_KEY`). */
export const CONTACTS_INTRO_LINE_KEY = 'contacts.intro_line'

/**
 * @typedef {object} CreatedContactBlockFixture
 * @property {number} id Committed contact block primary id.
 * @property {string} title Normalized block title.
 * @property {string | null} description Normalized block description, or null.
 * @property {number} position Committed display position (>= 1).
 */

/**
 * @typedef {object} CreatedContactFixture
 * @property {number} id Committed contact primary id.
 * @property {number} blockId Owning contact block primary id.
 * @property {string} type Contact type key.
 * @property {string | null} label Normalized contact label, or null.
 * @property {string} value Normalized contact value.
 * @property {number} position Committed display position inside the block (>= 1).
 * @property {boolean} visible Whether the contact is visible on the public page.
 */

/**
 * Create a contact block precondition through the live contacts library.
 *
 * @param {object} options Block fields.
 * @param {string} options.title Block title.
 * @param {string | null} [options.description=null] Optional block description.
 * @param {number | null} [options.position=null] Optional display position (>= 1); appends when null.
 * @returns {Promise<CreatedContactBlockFixture>} Committed contact block row.
 * @throws {Error} When the stand endpoint is misconfigured or the library refuses the command.
 */
export async function createContactBlock({
  title,
  description = null,
  position = null,
}) {
  return /** @type {Promise<CreatedContactBlockFixture>} */ (
    sendCommand('test:contacts:block:create', {
      title,
      description,
      position,
    })
  )
}

/**
 * Clear an owned contact block and its contacts by primary id; an absent row is already clean.
 *
 * @param {number} id Positive integer contact block primary id.
 * @returns {Promise<{deletedIds: number[]}>} Deleted block ids (empty when already absent).
 * @throws {Error} When id is not a positive integer, the stand endpoint is misconfigured, or the library refuses.
 */
export async function clearContactBlock(id) {
  if (!Number.isInteger(id) || id < 1) {
    throw new Error('Contact block id must be a positive integer.')
  }

  return /** @type {Promise<{deletedIds: number[]}>} */ (
    sendCommand('test:contacts:block:clear', { id })
  )
}

/**
 * Clear contact blocks matching an exact title and their contacts; an absent title is already clean.
 *
 * @param {string} title Non-empty exact block title reserved by the test.
 * @returns {Promise<{deletedIds: number[]}>} Deleted block ids (empty when none match).
 * @throws {Error} When title is not a non-empty string, the stand endpoint is misconfigured, or the library refuses.
 */
export async function clearContactBlocksByTitle(title) {
  if (typeof title !== 'string' || title.trim() === '') {
    throw new Error('Contact block title must be a non-empty string.')
  }

  return /** @type {Promise<{deletedIds: number[]}>} */ (
    sendCommand('test:contacts:block:clear', { title })
  )
}

/**
 * Create a contact precondition inside an existing block through the live contacts library.
 *
 * @param {object} options Contact fields.
 * @param {number} options.blockId Owning contact block primary id.
 * @param {string} options.type Contact type key.
 * @param {string} options.value Contact value to validate and normalize on the server.
 * @param {string | null} [options.label=null] Optional contact label.
 * @param {boolean} [options.visible=true] Initial visibility on the public page.
 * @param {number | null} [options.position=null] Optional display position (>= 1); appends when null.
 * @returns {Promise<CreatedContactFixture>} Committed contact row.
 * @throws {Error} When the stand endpoint is misconfigured or the library refuses the command.
 */
export async function createContact({
  blockId,
  type,
  value,
  label = null,
  visible = true,
  position = null,
}) {
  return /** @type {Promise<CreatedContactFixture>} */ (
    sendCommand('test:contacts:contact:create', {
      blockId,
      type,
      value,
      label,
      visible,
      position,
    })
  )
}

/**
 * Clear one owned contact by primary id; an absent row is already clean.
 *
 * @param {number} id Positive integer contact primary id.
 * @returns {Promise<{id: number, deleted: boolean}>} Target contact id and whether a row was deleted.
 * @throws {Error} When id is not a positive integer, the stand endpoint is misconfigured, or the library refuses.
 */
export async function clearContact(id) {
  if (!Number.isInteger(id) || id < 1) {
    throw new Error('Contact id must be a positive integer.')
  }

  return /** @type {Promise<{id: number, deleted: boolean}>} */ (
    sendCommand('test:contacts:contact:clear', { id })
  )
}

/**
 * Write the Contacts section intro-line setting through the live settings library.
 *
 * @param {string} value Intro-line text (may be empty to clear it).
 * @returns {Promise<void>} Resolves once the settings library commits the value.
 * @throws {Error} When value is not a string, the stand endpoint is misconfigured, or the library refuses.
 */
export async function setContactsIntroLine(value) {
  if (typeof value !== 'string') {
    throw new Error('Contacts intro line must be a string.')
  }

  await sendCommand('settings:set', {
    key: CONTACTS_INTRO_LINE_KEY,
    value,
  })
}
