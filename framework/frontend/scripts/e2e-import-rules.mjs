// Plain flat config: each demo supplies its own ESLint and TypeScript plugin.
export function createE2eImportRules(entry) {
  return {
    files: ['**/*.{ts,tsx,mts,cts,js,mjs,cjs}'],
    ignores: ['test.ts'],
    rules: {
      '@typescript-eslint/no-restricted-imports': [
        'error',
        {
          paths: [
            {
              name: '@playwright/test',
              importNames: ['test', 'default'],
              allowTypeImports: true,
              message: `Import test from the local ${entry} entry (using its relative path) so the adaptive-timeout fixture runs. Only that entry may bind the Playwright base test. You can still import expect, defineConfig, devices and types from @playwright/test.`,
            },
          ],
        },
      ],
    },
  }
}

export const e2eImportRules = createE2eImportRules('tests/e2e/test.js')
