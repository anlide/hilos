import { createHilosConnection } from '@hilos/core/base'

import { GARDEN_SIGNAL_SCHEMAS } from './garden'

export const connection = createHilosConnection({
  url: '/ws',
  projectSchemas: { ...GARDEN_SIGNAL_SCHEMAS },
})
