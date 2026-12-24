import type { HilosStatusContext } from '@hilos/core/admin/status'
import { actions, connection } from '../../../bootstrap/connection.js'
import { scopes } from '../../../bootstrap/session.js'

/** The website binding shared by the Status pages. */
export const hilosStatusContext: HilosStatusContext = {
  scopes,
  connection,
  actions,
}
