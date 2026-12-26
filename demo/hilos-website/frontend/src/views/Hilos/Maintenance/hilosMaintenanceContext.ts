import type { HilosMaintenanceContext } from '@hilos/core/admin/maintenance'
import { actions, connection } from '../../../bootstrap/connection.js'
import { scopes } from '../../../bootstrap/session.js'

/** The website binding shared by the Maintenance pages. */
export const hilosMaintenanceContext: HilosMaintenanceContext = {
  connection,
  scopes,
  actions,
}
