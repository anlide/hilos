// The framework Contacts section (/hilos/contacts): the SDK page owns the
// intro line, the blocks and their contacts with their live lists; the project
// binds its page scope and action lifecycle.
import { HilosContactsPage } from '@hilos/react/admin/contacts'
import { actions } from '../../../bootstrap/connection.js'
import { scopes } from '../../../bootstrap/session.js'

const context = { scopes, actions }

export default function Contacts() {
  return <HilosContactsPage context={context} />
}
