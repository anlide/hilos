import { HilosIntegrationsPage } from '@hilos/react/admin/integrations'
import { scopes } from '../../../bootstrap/session.js'

const context = { scopes }

export default function Integrations() {
  return <HilosIntegrationsPage context={context} />
}
