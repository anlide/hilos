// The file imports no child_process: neither call below starts a process.
const match = /^(\w+)/.exec('claude -p hi')
const binaries = ['claude', 'codex']

export function spawn(command: string): string {
  return command
}

spawn('gemini -p')
