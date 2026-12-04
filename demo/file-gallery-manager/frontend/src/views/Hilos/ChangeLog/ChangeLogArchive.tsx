// Mount the framework Archive page with this project's context.
import { HilosChangeLogArchivePage } from '@hilos/react/admin/change-log'

import { hilosChangeLogContext } from './hilosChangeLogContext.js'

export default function ChangeLogArchive() {
  return <HilosChangeLogArchivePage context={hilosChangeLogContext} />
}
