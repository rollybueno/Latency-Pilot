#!/usr/bin/env bash
# Latency Pilot overhead benchmark. See docs/07-benchmarking.md.
#
# Usage: benchmarks/run.sh <base-url> <wp-path> <out-dir>
# Requires: ab (apache2-utils), wp-cli, a DISPOSABLE WordPress install whose
# wp-config.php honours an "latency-pilot-kill" marker file (defines LATENCY_PILOT_DISABLED).
set -euo pipefail

BASE="$1"
WP="$2"
OUT="$3"
RUNS="${RUNS:-3}"
N="${N:-2000}"
C="${C:-8}"
mkdir -p "$OUT"

declare -A PAGES=(
	[page]="/hello-latency-pilot/"
	[rest]="/wp-json/wp/v2/posts"
	[http]="/?lp_http=1"
)

scenario() {
	case "$1" in
	inactive)
		rm -f "$WP/latency-pilot-kill"
		wp --path="$WP" plugin deactivate latency-pilot --quiet ;;
	defaults)
		rm -f "$WP/latency-pilot-kill"
		wp --path="$WP" plugin activate latency-pilot --quiet
		wp --path="$WP" eval 'LatencyPilot\Config::load()->save( array( "sample_rate" => 1, "trace_sample_rate" => 0.01, "max_traces_per_minute" => 30 ) );' ;;
	alltraces)
		rm -f "$WP/latency-pilot-kill"
		wp --path="$WP" plugin activate latency-pilot --quiet
		wp --path="$WP" eval 'LatencyPilot\Config::load()->save( array( "sample_rate" => 1, "trace_sample_rate" => 1, "max_traces_per_minute" => 100000 ) );' ;;
	killswitch)
		wp --path="$WP" plugin activate latency-pilot --quiet
		touch "$WP/latency-pilot-kill" ;;
	esac
}

echo "scenario,page,run,rps,mean_ms,p50_ms,p95_ms,p99_ms,failed" > "$OUT/results.csv"
for run in $(seq 1 "$RUNS"); do
	for s in inactive defaults alltraces killswitch; do
		scenario "$s"
		for p in page rest http; do
			url="$BASE${PAGES[$p]}"
			n="$N"
			[ "$p" = http ] && n=$(( N / 2 ))
			ab -q -n 200 -c "$C" "$url" > /dev/null 2>&1 || true
			ab -q -n "$n" -c "$C" -e "$OUT/$s-$p-$run.pct" "$url" > "$OUT/$s-$p-$run.txt" 2>&1
			rps=$(awk '/Requests per second/ {print $4}' "$OUT/$s-$p-$run.txt")
			mean=$(awk '/Time per request:.*\(mean\)$/ {print $4}' "$OUT/$s-$p-$run.txt")
			failed=$(awk '/Failed requests/ {print $3}' "$OUT/$s-$p-$run.txt")
			p50=$(awk -F, '$1==50 {print $2}' "$OUT/$s-$p-$run.pct")
			p95=$(awk -F, '$1==95 {print $2}' "$OUT/$s-$p-$run.pct")
			p99=$(awk -F, '$1==99 {print $2}' "$OUT/$s-$p-$run.pct")
			echo "$s,$p,$run,$rps,$mean,$p50,$p95,$p99,$failed" | tee -a "$OUT/results.csv"
		done
	done
done
rm -f "$WP/latency-pilot-kill"
wp --path="$WP" plugin activate latency-pilot --quiet
