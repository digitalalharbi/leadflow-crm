#!/usr/bin/env bash
# Fails when this worktree's PHP or JS dependencies resolve outside this tree.
#
# Why: a symlinked backend/vendor makes Composer's autoloader map `App\` to the
# backend of whichever worktree owns the vendor directory, so PHPUnit can run
# another session's code and pass or fail for the wrong reason.
#
# Usage: scripts/check-worktree-isolation.sh [--deep]
#   --deep also boots the autoloader and checks where App\Models\Lead is loaded from.
set -u
root="$(cd "${ISOLATION_ROOT:-$(dirname "${BASH_SOURCE[0]}")/..}" && pwd -P)"
bad=0
fail() { echo "ISOLATION FAIL: $*" >&2; bad=1; }

inside() { case "$1" in "$root"/*) return 0 ;; *) return 1 ;; esac; }

if [ -e "$root/backend/vendor" ]; then
  real="$(cd "$root/backend/vendor" && pwd -P)"
  inside "$real" || fail "backend/vendor resolves to $real (outside $root)"
  if [ -L "$root/backend/vendor" ]; then
    fail "backend/vendor is a symlink; give this worktree its own vendor (composer install)"
  fi
else
  echo "note: backend/vendor absent, PHP tests cannot run here"
fi

# Composer writes absolute paths into the generated autoload files when it was run from another tree.
if [ -d "$root/backend/vendor/composer" ]; then
  other="$(grep -lE "/wt/[A-Za-z0-9._-]+/backend" "$root"/backend/vendor/composer/autoload_*.php 2>/dev/null | head -1 || true)"
  if [ -n "$other" ] && grep -E "/wt/[A-Za-z0-9._-]+/backend" "$other" | grep -vF "$root/backend" | grep -q .; then
    fail "$other names another worktree's backend; run composer dump-autoload inside this tree"
  fi
fi

# Shared node_modules is a warning only: the packages are identical, the risk is PHP.
if [ -L "$root/frontend/node_modules" ]; then
  real="$(cd "$root/frontend/node_modules" && pwd -P)"
  inside "$real" || echo "warn: frontend/node_modules links to $real" >&2
fi

if [ "${1:-}" = "--deep" ] && [ -f "$root/backend/vendor/autoload.php" ]; then
  file="$(cd "$root/backend" && php -r 'require "vendor/autoload.php"; echo (new ReflectionClass("App\\Models\\Lead"))->getFileName();' 2>/dev/null || true)"
  if [ -z "$file" ]; then
    fail "could not load App\\Models\\Lead through the autoloader"
  else
    inside "$(dirname "$file")" || fail "App\\Models\\Lead loads from $file (outside $root)"
  fi
fi

if [ "$bad" -eq 0 ]; then echo "ISOLATION OK: $root"; fi
exit "$bad"
