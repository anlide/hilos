import { defineConfig } from 'vitest/config'

export default defineConfig({
  resolve: { dedupe: ['react', 'react-dom'] },
  server: {
    // The money cases table lives in demo/ecommerce-shop/tests, outside the frontend root.
    fs: { allow: ['..'] },
  },
  test: {
    name: 'ecommerce-shop',
    environment: 'node',
    include: ['test/**/*.test.{ts,tsx}'],
    // On a loaded host (a full run on seven lanes, load 90 to 99) rendering React
    // cases took 5.3 to 7.9 s against the default 5 s (2026-12-03), while a green
    // run of the same step takes 0.4 to 2.2 s per case. The value matches the one
    // of the @hilos/react test project.
    testTimeout: 15_000,
  },
})
