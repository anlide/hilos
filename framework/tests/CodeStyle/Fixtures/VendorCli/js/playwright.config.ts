export default {
  webServer: {
    command: 'npx @anthropic-ai/claude-code -p "serve"',
    url: 'http://localhost:4173',
  },
  projects: [{ name: 'gemini' }],
}

export const step = { 'command': 'codex exec', label: 'claude' }
