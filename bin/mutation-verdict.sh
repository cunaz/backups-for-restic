#!/usr/bin/env bash
# Holds a mutation gate that ran in parts to the floors of its configuration, as one run of the
# whole gate would be held: the database gate runs as two jobs, each with half of the source
# files, and the job that keeps the gate's name runs this script on their Infection summaries
# (database-mutation.yml, docs/04 §5.6).
#
# Usage: bin/mutation-verdict.sh --configuration=<file> <summary log> [<summary log> ...]
#
# Each part ran bin/mutation-gate.sh with Infection's floors at 0, so that a part whose own score
# lies below the floors does not fail by itself; the checks of its mutant processes and of its
# servers failed that part where they did not hold, and the workflow requires every part to have
# passed. Here every count of the summaries is added up, and the sum is held:
# - to Infection's own check: the MSI and the covered code MSI, as Infection 0.35.10 computes them
#   (detected are the mutants killed by the tests or by static analysis, errored, syntax errors
#   and timed out; of the total less those skipped and ignored, and less those not covered as well
#   for the covered code MSI; rounded half up to hundredths), must not lie below minMsi and
#   minCoveredMsi;
# - to bin/mutation-gate.sh's bound: where more than 5 percent of the mutant processes timed out
#   or Infection skipped a mutant, the scores with those counted as not detected, and the skipped
#   ones as tested, must meet both floors as well;
# - to a total of at least one mutant, and to counts that add up to it in each summary.
# The floors are read from the configuration with the same code and the same limits as
# bin/mutation-gate.sh reads them (MutationVerdictTest compares the two): a floor that is set once,
# a number with at most two decimals, in a file that is JSON apart from its comments. There are no
# floors on the command line, as the parts set theirs to 0 there.
set -euo pipefail

config=""
summaries=()
previous=""
for argument in "$@"; do
	if [[ "$previous" == --configuration || "$previous" == -c ]]; then
		config="$argument"
	elif [[ "$argument" == --configuration=* ]]; then
		config="${argument#--configuration=}"
	elif [[ "$argument" == --configuration || "$argument" == -c ]]; then
		:
	elif [[ "$argument" == -* ]]; then
		echo "::error::$argument: the verdict takes the configuration and the summary logs of the parts, and the floors only from the configuration."
		exit 1
	else
		summaries+=("$argument")
	fi
	previous="$argument"
done
if [[ -z "$config" || ! -f "$config" ]]; then
	echo "::error::The Infection configuration ${config:-(none given)} cannot be read, so its floors cannot be held."
	exit 1
fi
if ((${#summaries[@]} == 0)); then
	echo "::error::No summary log of a part was given, so nothing was measured."
	exit 1
fi

# What the configuration gives a floor, as bin/mutation-gate.sh reads it (the same code).
configured() {
	php -n -d display_errors=stderr -- "$config" "$1" << 'PHP' || true
<?php
[ , $file, $name ] = $argv;
$plain = (string) preg_replace_callback(
	'~"(?:[^"\\\\]|\\\\.)*+"|\'(?:[^\'\\\\]|\\\\.)*+\'|//[^\n]*|/\*.*?\*/~s',
	static fn ( array $found ): string => '/' === $found[0][0] ? ' ' : $found[0],
	is_file( $file ) ? (string) file_get_contents( $file ) : ''
);
$read = json_decode( $plain, true );
if ( ! is_array( $read ) ) {
	fwrite( STDERR, "The $name of $file cannot be read: the file is not JSON once its comments are taken out (" . json_last_error_msg() . ").\n" );
	exit( 1 );
}
// In JSON only the name of a member stands before a colon, so these are the names, at any depth.
preg_match_all( '~("(?:[^"\\\\]|\\\\.)*+")\s*:~', $plain, $names );
$times = count( array_keys( array_map( 'json_decode', $names[1] ), $name, true ) );
if ( $times > 1 ) {
	echo "set $times times";
} elseif ( array_key_exists( $name, $read ) ) {
	echo json_encode( $read[ $name ] );
}
PHP
}
min_msi="$(configured minMsi)"
min_covered="$(configured minCoveredMsi)"
# A percentage with at most two decimals, in hundredths: 80 is 8000, 80.5 is 8050.
hundredths() {
	[[ "$1" =~ ^([0-9]{1,3})(\.([0-9]{1,2}))?$ ]] || return 1
	local decimals="${BASH_REMATCH[3]}00"
	echo $((10#${BASH_REMATCH[1]} * 100 + 10#${decimals:0:2}))
}
if ! msi_floor="$(hundredths "$min_msi")" || ! covered_floor="$(hundredths "$min_covered")" || ((msi_floor > 10000 || covered_floor > 10000)); then
	echo "::error::The floors of $config cannot be read (minMsi \"$min_msi\", minCoveredMsi \"$min_covered\"): each must be a number that is set once, a percentage with at most two decimals, in a configuration that is JSON apart from its comments, or the sum of the parts could not be held to them."
	exit 1
fi

# The counts of each summary, as bin/mutation-gate.sh reads them, added up.
names=('Killed by Test Framework' 'Killed by Static Analysis' 'Errored' 'Syntax Errors' 'Escaped' 'Timed Out' 'Skipped' 'Ignored' 'Not Covered')
declare -A sum=()
sum[Total]=0
for name in "${names[@]}"; do
	sum[$name]=0
done
for summary in "${summaries[@]}"; do
	if [[ ! -f "$summary" ]]; then
		echo "::error::The summary $summary of a part does not exist: that part measured nothing, or its log was not passed on."
		exit 1
	fi
	parts=0
	for counted in Total "${names[@]}"; do
		value="$(sed -n "s/^$counted: \([0-9][0-9]*\)\$/\1/p" "$summary" | head -n 1)"
		if [[ -z "$value" ]]; then
			echo "::error::The summary $summary has no line \"$counted: N\", so the counts of that part are unknown."
			exit 1
		fi
		if [[ "$counted" == Total ]]; then
			total_here=$((10#$value))
		else
			parts=$((parts + 10#$value))
		fi
		sum[$counted]=$((${sum[$counted]} + 10#$value))
	done
	if ((parts != total_here)); then
		echo "::error::The counts of $summary add up to $parts, not to its total of $total_here, so the summary cannot be trusted."
		exit 1
	fi
	echo "$summary: $total_here mutants."
done
total=${sum[Total]}
killed=${sum['Killed by Test Framework']}
static=${sum['Killed by Static Analysis']}
errored=${sum[Errored]}
syntax=${sum['Syntax Errors']}
escaped=${sum[Escaped]}
timed=${sum['Timed Out']}
skipped=${sum[Skipped]}
ignored=${sum[Ignored]}
uncovered=${sum['Not Covered']}
echo "The sum of the ${#summaries[@]} parts:"
echo "Total: $total"
for name in "${names[@]}"; do
	echo "$name: ${sum[$name]}"
done
if ((total == 0)); then
	echo "::error::The parts mutated nothing: no score was measured."
	exit 1
fi

# Infection 0.35.10's own check of the floors, with its arithmetic in floating point.
infection="$(
	php -n -d display_errors=stderr -- "$((killed + static + errored + syntax + timed))" "$((total - skipped - ignored))" "$uncovered" "$min_msi" "$min_covered" << 'PHP'
<?php
[ , $detected, $tested, $uncovered, $min_msi, $min_covered ] = array_map( 'floatval', $argv );
$msi     = 0.0 !== $tested ? round( 100 * $detected / $tested, 2, PHP_ROUND_HALF_UP ) : 0.0;
$covered = 0.0 !== $tested - $uncovered ? round( 100 * $detected / ( $tested - $uncovered ), 2, PHP_ROUND_HALF_UP ) : 0.0;
$failed  = '';
if ( 0.0 === $min_msi && 0.0 === $min_covered ) {
	$failed = '';
} elseif ( $min_msi > 0 && $msi < $min_msi ) {
	$failed = 'MSI';
} elseif ( $min_covered > 0 && $covered < $min_covered ) {
	$failed = 'covered code MSI';
}
printf( '%s|%.2f|%.2f', $failed, $msi, $covered );
PHP
)"
IFS='|' read -r failed msi covered <<< "$infection"
percent() {
	printf '%d.%02d %%' $(($1 / 100)) $(($1 % 100))
}
echo "MSI $msi %, covered code MSI $covered %, against the floors $(percent "$msi_floor") and $(percent "$covered_floor")."
status=0
if [[ -n "$failed" ]]; then
	echo "::error::The $failed of the parts together lies below its floor: Infection would fail one run of the whole gate with these counts."
	status=1
fi

# bin/mutation-gate.sh's bound, with its arithmetic in hundredths (the same code from here on).
processes=$((killed + errored + syntax + escaped + timed))
score() {
	if (($2 > 0)); then echo $(((20000 * $1 + $2) / (2 * $2))); else echo 0; fi
}
if ((timed * 20 > processes || skipped > 0)); then
	tested=$((total - skipped - ignored))
	detected=$((killed + static + errored + syntax))
	low=$((detected + timed))
	reason=""
	counted=""
	if ((timed * 20 > processes)); then
		low=$detected
		reason="$timed of the $processes mutant processes timed out, more than 5 percent, and Infection counts a timed-out mutant as detected"
		counted="Counted as not detected, the timed-out mutants"
	fi
	if ((skipped > 0)); then
		reason="${reason:+$reason, and }Infection skipped $skipped mutants whose covering tests took at least the configured timeout, and leaves them out of the scores"
		counted="${counted:+$counted and, as tested, the skipped ones}"
		counted="${counted:-Counted as tested and not detected, the skipped mutants}"
	fi
	msi_low="$(score "$low" $((total - ignored)))"
	msi_high="$(score $((detected + timed)) "$tested")"
	covered_low="$(score "$low" $((total - ignored - uncovered)))"
	covered_high="$(score $((detected + timed)) $((tested - uncovered)))"
	bounds="MSI between $(percent "$msi_low") and $(percent "$msi_high"), covered code MSI between $(percent "$covered_low") and $(percent "$covered_high"), against the floors $(percent "$msi_floor") and $(percent "$covered_floor")"
	if ((msi_low >= msi_floor && covered_low >= covered_floor)); then
		echo "::notice::$reason: $bounds. $counted still leave both scores at their floors, so the run counts."
	else
		echo "::error::$reason: $bounds. $counted leave a score below its floor, so the score cannot be trusted on this machine: run the gate again on a faster one."
		status=1
	fi
fi
exit "$status"
