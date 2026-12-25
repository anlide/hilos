import type { HilosChangeLogReceiptContext } from '@hilos/core/admin/change-log'
import { actions, connection } from '../../../bootstrap/connection.js'
import { scopes } from '../../../bootstrap/session.js'

/** The website binding shared by the Change Log pages. */
export const hilosChangeLogContext: HilosChangeLogReceiptContext = {
  scopes,
  connection,
  actions,
}
