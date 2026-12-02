import { HilosIntegrationsSecretsPage } from '@hilos/react/admin/integrations'
import { actions, connection } from '../../../bootstrap/connection.js'
import { scopes } from '../../../bootstrap/session.js'

const context = { scopes, connection, actions }

export default function IntegrationsSecrets() {
  return <HilosIntegrationsSecretsPage context={context} />
}
