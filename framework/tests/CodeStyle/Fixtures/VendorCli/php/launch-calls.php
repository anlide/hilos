<?php

declare(strict_types=1);

use Hilos\Core\Process;

// Every line below is one hit.
exec('claude -p "summarize the diff"', $output);
$answer = shell_exec("codex exec {$task}");
system('/usr/local/bin/gemini --prompt hi');
passthru('timeout 60 agy run');
$process = proc_open(['cursor-agent', '-p', 'review'], [], $pipes);
$grokProcess = proc_open(['grok', '-p', 'review'], [], $pipes);
$handle = popen('npx -y @anthropic-ai/claude-code -p hi', 'r');
pcntl_exec('/usr/bin/env', ['codex', 'exec']);
$version = `claude --version`;
$child = new Process('gemini', ['-p', 'hi']);
$remote = exec('docker run --rm image claude -p hi');
