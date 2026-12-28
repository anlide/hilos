import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vite'

import { standEntries } from '../../scripts/componentStands.mjs'

// Every Vue stand page in one build: an entry per page, shared chunks in
// dist/vue/assets. The command clears dist before the first view layer builds,
// so this build must not empty it (scripts/build-component-stands.mjs).
export default defineConfig({
  root: import.meta.dirname,
  base: './',
  plugins: [vue()],
  publicDir: false,
  build: {
    outDir: '../dist/vue',
    emptyOutDir: false,
    rollupOptions: { input: standEntries(import.meta.dirname) },
  },
})
