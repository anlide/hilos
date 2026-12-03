import { type HilosIntegrationsServiceKeysContext } from '@hilos/core/admin/integrations'

import { actions, connection } from '../../../bootstrap/connection.js'
import { scopes } from '../../../bootstrap/session.js'

/** This project's context for the Integrations Service keys page. */
export const hilosIntegrationsSecretsContext: HilosIntegrationsServiceKeysContext =
  {
    connection,
    scopes,
    actions,
  }
