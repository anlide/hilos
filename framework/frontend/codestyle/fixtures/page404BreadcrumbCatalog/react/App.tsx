import { HilosView } from '@hilos/react/base'
import { HilosPages, lazyPage } from '@hilos/core/base'
import { PAGE_PRODUCT as key } from './keys.js'
import { Summary } from './views.js'

const pages = {
  [key]: lazyPage(() => import('./views.js').then((views) => views.Details)),
  [HilosPages.HOME]: lazyPage(() =>
    import('./views.js').then((views) => views.Details),
  ),
  section: Summary,
}

export const App = () => <HilosView pages={pages} />
