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
    name: 'tasks',
    environment: 'node',
    include: ['test/**/*.test.ts'],
  },
})
