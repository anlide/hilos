// The public /contacts page (HilosPages.PUBLIC_CONTACTS). The framework owns the
// page: the route, the heading, the intro line and the live list of visible
// contacts grouped by block; the project binds its page scope only.
import { HilosContactsPage } from '@hilos/react/base'

import { scopes } from '../../bootstrap/session.js'

export default function Contacts() {
  return <HilosContactsPage scopes={scopes} />
}
