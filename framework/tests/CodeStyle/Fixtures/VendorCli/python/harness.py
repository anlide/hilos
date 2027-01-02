"""Runs Claude Code skills against the stand."""
import subprocess

AGENT = "claude"
# subprocess.run(["codex"]) in a comment is not code
LABEL = "Claude Code"
TARGET = ".claude/skills"


def review(task):
    subprocess.run(["codex", "exec", task], check=True)
    os.system("gemini -p hi")
    return subprocess.check_output(AGENT)


STEP = {"command": "cursor-agent -p"}
GROK_STEP = {"command": "grok -p"}
