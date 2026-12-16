import { type HilosContactsAdminContext } from '@hilos/core/admin/contacts'

import { actions } from '../../../bootstrap/connection.js'
import { scopes } from '../../../bootstrap/session.js'

/** This project's context for the framework Contacts section. */
export const hilosContactsContext: HilosContactsAdminContext = {
  scopes,
  actions,
}
