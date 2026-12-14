#!/usr/bin/env bash
# Runs the plugin's unit tests.
#
# Uses $PHP if set, otherwise `php` on PATH, otherwise the newest PHP that
# the Local app ships (handy on macOS where there may be no system PHP).
set -euo pipefail
cd "$(dirname "$0")/.."

if [[ -z "${PHP:-}" ]]; then
  if command -v php >/dev/null 2>&1; then
    PHP=php
  else
    PHP=$(ls -d "$HOME/Library/Application Support/Local/lightning-services"/php-*/bin/*/bin/php 2>/dev/null | sort -V | tail -1 || true)
  fi
fi
if [[ -z "${PHP:-}" ]]; then
  echo "No PHP found. Set PHP=/path/to/php" >&2
  exit 2
fi

"$PHP" -v | head -1
exec "$PHP" tests/run.php
