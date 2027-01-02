#!/bin/sh
# grok -p in a comment is not code
set -eu
echo "grok"
Grok Build
grok-helper --help
bash -lc "grok --print"
