import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

import { standEntries } from '../../scripts/componentStands.mjs'

// Every React stand page in one build: an entry per page, shared chunks in
// dist/react/assets. The command clears dist before the first view layer builds,
// so this build must not empty it (scripts/build-component-stands.mjs).
export default defineConfig({
  root: import.meta.dirname,
  base: './',
  plugins: [react()],
  resolve: { dedupe: ['react', 'react-dom'] },
  publicDir: false,
  build: {
    outDir: '../dist/react',
    emptyOutDir: false,
    rollupOptions: { input: standEntries(import.meta.dirname) },
  },
})
