import { spawn, execSync } from 'node:child_process'
import * as cp from 'child_process'

const BIN = '/usr/local/bin/cursor-agent'
const GROK_BIN = '/usr/local/bin/grok'
// spawn('claude') in a comment is not code
const pattern = /claude -p/
const label = 'Claude Code'
const dir = '.claude/skills'

spawn('claude', ['-p', 'hi'])
execSync(`codex exec ${task}`)
cp.execFile('gemini', ['--prompt', 'x'])
spawn(BIN, [])
const ratio = total / 2 / count
