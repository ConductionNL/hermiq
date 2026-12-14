#!/bin/bash
# Question A: N = 1, 2, 4, 8, five repetitions each, against headroom C tokens.
#   run-a.sh <nextcloud root> <C> [reps]
# Needs the stub (stub-ollama.php) on 127.0.0.1:11434 and hermiq's llm set to it (README).
# W = 8 `php cron.php` loops run the queued DelegatedRunJobs in separate processes, as production cron does.
set -u
nc=$1; ceiling=$2; reps=${3:-5}
here=$(cd "$(dirname "$0")" && pwd)
cd "$nc" || exit 1
php occ background:cron >/dev/null
stop=$(mktemp -u); pids=()
for w in 1 2 3 4 5 6 7 8; do
	( while [ ! -e "$stop" ]; do php cron.php >/dev/null 2>&1; sleep 0.2; done ) &
	pids+=($!)
done
for n in 1 2 4 8; do
	for r in $(seq 1 "$reps"); do
		printf '{"rep":%d,' "$r"; php "$here/measure-a.php" "$nc" "$n" "$ceiling" | sed 's/^{//'
	done
done
touch "$stop"; for p in "${pids[@]}"; do wait "$p"; done; rm -f "$stop"
