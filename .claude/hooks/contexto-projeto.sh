#!/usr/bin/env bash
# SessionStart: injects where the project stands (progress notes, board, git) into the session.
set -u
cd "${CLAUDE_PROJECT_DIR:-$(dirname "$0")/../..}" || exit 0

andamento=docs/andamento.md

{
  echo "# Project context (generated at session start)"
  echo
  if [ -f "$andamento" ]; then
    cat "$andamento"
    echo
  fi
  echo "## Board"
  timeout 15 scripts/board status 2>&1 || echo "board unavailable (offline?)"
  echo
  echo "## Git"
  echo "Branch: $(git branch --show-current 2>/dev/null)"
  echo "Last commits:"
  git log --oneline -5 2>/dev/null | sed 's/^/- /'
  echo "Uncommitted changes:"
  st=$(git status --short 2>/dev/null)
  if [ -n "$st" ]; then echo "$st" | sed 's/^/- /'; else echo "- none"; fi
}
