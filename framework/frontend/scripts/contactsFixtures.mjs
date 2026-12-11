import * as commands from './contacts.mjs'
import * as settings from './settings.mjs'

/** @typedef {ReturnType<typeof createContactsFixtureScope>} ContactsFixtureScope */

/**
 * Create one test's Contacts fixture operations and awaited LIFO teardown stack.
 *
 * Declare blocks before their contacts so contacts and borrowed settings clear
 * before blocks. This stack belongs only to one test's span of work; no other
 * worker or node reads it.
 *
 * @returns An independent scope; use contactsFixtures for Playwright-owned teardown.
 */
export function createContactsFixtureScope() {
  /** @type {Array<() => Promise<unknown>>} */
  const teardowns = []

  /**
   * Register test-local teardown awaited during cleanup in LIFO order.
   *
   * @param {() => Promise<unknown>} teardown Action awaited during cleanup.
   * @returns {void}
   */
  function defer(teardown) {
    teardowns.push(teardown)
  }

  /**
   * Attempt every registered teardown in LIFO order, then report all refusals together.
   * Consumed actions are not run again on a second cleanup call.
   *
   * @returns {Promise<void>}
   * @throws {AggregateError} After all actions run, if any failed.
   */
  async function cleanup() {
    const errors = []
    while (teardowns.length > 0) {
      const teardown = teardowns.pop()
      try {
        await teardown()
      } catch (error) {
        errors.push(error)
      }
    }
    if (errors.length > 0) {
      throw new AggregateError(errors, 'Contacts fixture cleanup failed')
    }
  }

  const scope = {
    defer,
    cleanup,

    /**
     * Create a contact block precondition and register its committed id for cleanup.
     *
     * Refusal registers no cleanup; mutating the returned row's id does not affect teardown.
     *
     * @param {Parameters<typeof commands.createContactBlock>[0]} options Block options.
     * @returns {Promise<import('./contacts.mjs').CreatedContactBlockFixture>}
     * @throws {Error} When block creation refuses.
     */
    async block(options) {
      const row = await commands.createContactBlock(options)
      const { id } = row
      defer(() => commands.clearContactBlock(id))
      return row
    },

    /**
     * Create a contact precondition and register its committed id for cleanup.
     *
     * Refusal registers no cleanup; mutating the returned row's id does not affect teardown.
     *
     * @param {Parameters<typeof commands.createContact>[0]} options Contact options.
     * @returns {Promise<import('./contacts.mjs').CreatedContactFixture>}
     * @throws {Error} When contact creation refuses.
     */
    async contact(options) {
      const row = await commands.createContact(options)
      const { id } = row
      defer(() => commands.clearContact(id))
      return row
    },

    /**
     * Reserve an explicitly test-owned block title before a UI creation step.
     *
     * Clears any leftover block with that exact title, arms cleanup before the
     * UI action, and returns the title without creating a row.
     *
     * @param {string} title Non-empty block title reserved by this test.
     * @returns {Promise<string>} The reserved title.
     * @throws {Error} When title is not a non-empty string or the initial clear refuses.
     */
    async ownBlockTitle(title) {
      if (typeof title !== 'string' || title.trim() === '') {
        throw new Error('Contact block title must be a non-empty string.')
      }
      await commands.clearContactBlocksByTitle(title)
      defer(() => commands.clearContactBlocksByTitle(title))
      return title
    },

    /**
     * Borrow the Contacts section intro line for this test and restore its original snapshot.
     *
     * Registers snapshot restoration immediately after capture so a failed or
     * ambiguous write still restores the original setting state on teardown.
     *
     * @param {string} value Intro-line text to write.
     * @returns {Promise<void>}
     * @throws {Error} When capturing the snapshot or writing the setting fails.
     */
    async introLine(value) {
      const snapshot = await settings.captureSetting(
        commands.CONTACTS_INTRO_LINE_KEY,
      )
      defer(() => settings.restoreSetting(snapshot))
      await commands.setContactsIntroLine(value)
    },
  }

  return scope
}

/* eslint-disable no-empty-pattern -- Playwright parses this pattern to discover fixture dependencies; an unused name or rest pattern is refused. */
/**
 * Playwright test-scoped fixture: bind as
 * `base.extend<{ contacts: ContactsFixtureScope }>({ contacts: contactsFixtures })`
 * in the spec that imports its own Playwright value.
 * Playwright retains test failures itself while use resolves at teardown; a
 * cleanup refusal is thrown separately for the runner to report as well.
 * If use itself rejects, preserve it together with every cleanup failure.
 *
 * @param {object} _fixtures No browser or session dependencies.
 * @param {(scope: ContactsFixtureScope) => Promise<void>} use Test's use callback.
 * @returns {Promise<void>}
 * @throws {AggregateError} Cleanup failures, with a rejected use's error first.
 */
export async function contactsFixtures({}, use) {
  /* eslint-enable no-empty-pattern */
  const scope = createContactsFixtureScope()
  let useFailed = false
  /** @type {unknown[]} */
  const errors = []
  try {
    await use(scope)
  } catch (error) {
    useFailed = true
    errors.push(error)
  } finally {
    try {
      await scope.cleanup()
    } catch (error) {
      if (error instanceof AggregateError) {
        errors.push(...error.errors)
      } else {
        errors.push(error)
      }
    }
  }
  if (useFailed && errors.length === 1) {
    throw errors[0]
  }
  if (errors.length > 0) {
    throw new AggregateError(errors, 'Contacts fixture teardown failed', {
      cause: errors[0],
    })
  }
}
