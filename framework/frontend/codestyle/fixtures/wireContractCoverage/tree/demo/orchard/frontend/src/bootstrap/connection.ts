import { createHilosConnection } from '@hilos/core/base'

export const connection = createHilosConnection({ url: '/ws' })

export const spare = createHilosConnection()
