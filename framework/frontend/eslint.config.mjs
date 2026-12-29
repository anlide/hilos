// ESLint flat config for the Hilos frontend SDK workspace (@hilos/core + the
// @hilos/vue, @hilos/react, and @hilos/angular view adapters).
//
// Minimal baseline: the recommended presets from ESLint, typescript-eslint, and
// eslint-plugin-vue, with eslint-config-prettier last so all formatting defers to
// Prettier. Spec-specific rules (no-CSS, frontend-validation bans, ...) are added
// as the code that needs them lands.

import js from '@eslint/js'
import tseslint from 'typescript-eslint'
import pluginVue from 'eslint-plugin-vue'
import configPrettier from 'eslint-config-prettier'

import { createE2eImportRules } from './scripts/e2e-import-rules.mjs'

export default tseslint.config(
  {
    ignores: [
      '**/dist/**',
      '**/dist-pack/**',
      '**/.angular/**',
      'stands/e2e/test-results/**',
      'stands/e2e/playwright-report/**',
    ],
  },
  js.configs.recommended,
  // As of PhpStorm 2026.1, the IDE type inspection falsely flags the next line —
  // it rejects typescript-eslint's CompatibleConfigArray for config()'s parameter,
  // which tsc, vue-tsc and eslint all accept (typescript-eslint#11519, closed wontfix).
  ...tseslint.configs.recommended,
  // eslint-plugin-vue ships some Vue-idiom rules unscoped (e.g.
  // prefer-import-from-vue, which is exactly wrong for the agnostic core — it
  // imports the standalone @vue/reactivity and must never import vue). Confine
  // those to the Vue adapter package and the Vue component stands; entries the
  // plugin already scopes to *.vue files override the default with their own
  // pattern.
  ...pluginVue.configs['flat/recommended'].map((config) => ({
    files: ['vue/**', 'stands/vue/**'],
    ...config,
  })),
  {
    files: ['**/*.vue'],
    languageOptions: {
      parserOptions: { parser: tseslint.parser },
    },
    // typescript-eslint disables core no-undef for the TS it parses because the
    // type-checker already reports undefined names; the *.vue script block is
    // type-checked by vue-tsc the same way, so disable it here too — otherwise
    // DOM globals used as types (e.g. MouseEvent) are false-flagged.
    rules: { 'no-undef': 'off' },
  },
  // framework/frontend/e2e is loaded by every demo's Playwright runner, which
  // carries its own installed Playwright. A value import of @playwright/test
  // here resolves this workspace's copy instead, a second one, and the runner
  // refuses it for every demo at once. `import type` is erased before that and
  // stays allowed (docs/agents/frontend/testing-strategy.md, "The shared toolbox").
  // Runtime needs arrive through the Page, and a check's expect through its
  // first parameter from the spec.
  {
    files: ['e2e/**'],
    rules: {
      '@typescript-eslint/no-restricted-imports': [
        'error',
        {
          paths: [
            {
              name: '@playwright/test',
              allowTypeImports: true,
              message:
                'Only `import type` here: each demo suite runs its own installed Playwright, a value import loads a second copy from the SDK workspace, and the runner refuses it (Requiring @playwright/test second time) for the e2e of every demo at once. Take runtime needs from the Page — or the expect — the helper is handed.',
            },
          ],
        },
      ],
    },
  },
  { ...createE2eImportRules('stands/e2e/test.js'), basePath: 'stands/e2e' },
  // An edit window is the core row-edit session, not a copy of its merge: the
  // snapshot, the live row, the step, the one verdict "can save" and the one
  // door of the send live once in core/src/conflict/rowEditSession.ts, and a
  // view layer takes a window's factory or createHilosRowEdit. A value import
  // of the four merge functions in a view layer is the old shape coming back
  // (docs/agents/frontend/conflict-resolution.md, "The row-edit session");
  // `import type` of their types stays allowed. The core — the session and its
  // tests — is not under this block, nor are the view layers' tests, which spy
  // on the core through a namespace import rather than build an edit window.
  {
    files: ['vue/**', 'react/**', 'angular/**'],
    ignores: ['**/*.test.ts', '**/*.test.tsx', '**/test/**'],
    rules: {
      '@typescript-eslint/no-restricted-imports': [
        'error',
        {
          paths: [
            {
              name: '@hilos/core/base',
              importNames: [
                'openRowEdit',
                'resolveRowEdit',
                'keepMineRowEdit',
                'takeTheirsRowEdit',
              ],
              allowTypeImports: true,
              message:
                'An edit window takes the core row-edit session (createHilosRowEdit or its window factory) and never assembles one from the merge helper: the rules of an edit window live in one place (docs/agents/frontend/conflict-resolution.md, "The row-edit session").',
            },
          ],
        },
      ],
    },
  },
  configPrettier,
)
