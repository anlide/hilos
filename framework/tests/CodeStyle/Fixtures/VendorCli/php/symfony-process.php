<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

// Symfony's two doors: an argv array, and a whole line handed to a shell.
$argv = new Process(['agy', 'run']);
$shell = Process::fromShellCommandline('bunx @openai/codex exec');
