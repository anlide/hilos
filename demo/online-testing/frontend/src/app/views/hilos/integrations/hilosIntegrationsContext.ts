import { type HilosIntegrationsOverviewContext } from '@hilos/core/admin/integrations'

import { scopes } from '../../../bootstrap/session.js'

/** This project's context for the Integrations overview page. */
export const hilosIntegrationsContext: HilosIntegrationsOverviewContext = {
  scopes,
}
