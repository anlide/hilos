import { defineConfig } from 'vitest/config'

export default defineConfig({
  resolve: {
    conditions: ['development'],
    dedupe: ['vitest'],
  },
  server: {
    fs: { allow: ['../../..'] },
  },
  test: {
    name: 'polls',
    environment: 'node',
    include: ['test/**/*.test.ts'],
  },
})
