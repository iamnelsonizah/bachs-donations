#!/usr/bin/env bash
# Run every suite at the same time.
# Usage: tests/run.sh /path/to/test-site [suite ...]
set -u
site="${1:?Give the path of the site made by tests/setup.sh}"
shift
here="$(cd "$(dirname "$0")" && pwd)"
suites=("$@")
[ ${#suites[@]} -eq 0 ] && suites=(payments monthly donors receipts admin upgrade)
logs="$(mktemp -d)"
failed=0
# Update the tables once, before the suites start together.
php "$(command -v wp)" --path="$site" eval '' >/dev/null 2>&1
pids=()
for suite in "${suites[@]}"; do
	php -d memory_limit=512M "$(command -v wp)" --path="$site" eval-file "$here/$suite.php" >"$logs/$suite" 2>&1 &
	pids+=($!)
done
for i in "${!suites[@]}"; do
	wait "${pids[$i]}" || failed=1
	# Leave out the plugin's own log lines, and notes WP-CLI causes on the newest PHP.
	grep -v '^\(PHP \)\{0,1\}Deprecated' "$logs/${suites[$i]}" | grep -v '^$' | grep -v '^\[Bachs Donations\]'
done
rm -rf "$logs"
exit $failed
