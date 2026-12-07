#!/bin/sh
# claude -p in a comment is not code
set -eu
echo "run claude yourself"
claude -p "summarize"
if true; then codex exec "task"; fi
AGENT=/usr/local/bin/gemini
timeout 60 agy run
npx -y @openai/codex exec
bash -lc "cursor-agent --print"
ls .claude/skills
result="$(claude --version)"
