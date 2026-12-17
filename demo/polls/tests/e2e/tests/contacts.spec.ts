import { expect, test as base } from '../test.js'
import { registerContactsScenarios } from '../../../../../framework/frontend/e2e/contactsScenarios.js'
import {
  cleanupFixtures,
  type TestCleanup,
} from '../../../../../framework/frontend/e2e/index.js'
import {
  contactsFixtures,
  type ContactsFixtureScope,
} from '../../../../../framework/frontend/scripts/contactsFixtures.mjs'

const test = base.extend<{
  contacts: ContactsFixtureScope
  cleanup: TestCleanup
}>({
  contacts: contactsFixtures,
  cleanup: cleanupFixtures,
})

// The scenarios share one live daemon and the Contacts section.
test.describe.configure({ mode: 'default' })
test.use({ colorScheme: 'light' })

registerContactsScenarios(test, expect)
