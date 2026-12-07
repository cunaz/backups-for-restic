<?php
/**
 * What memory kept a check from verifying.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Jobs\Maintenance;

use BackupsForRestic\Support\Decoded;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the sampled packs that memory kept a check from verifying, and the blobs in them that
 * were not opened, from the check's result (ADR 0022). The dashboard, Site Health, the command
 * line and the notice say them apart from the other warnings, because they call for action: such
 * a check did not find those packs sound, it could not look.
 */
final class CheckUnverified {

	/**
	 * The packs and blobs that memory kept a check from verifying. A check recorded before its
	 * result counted them (2026-12) still has the counts of its findings, one pack_memory or
	 * pack_header_memory for each such pack; how many blobs were not opened is not known for it.
	 *
	 * @param array<mixed> $result Result of a check job, or of the last check as recorded.
	 * @param array<mixed> $counts Counts of the recorded check's findings by severity and code.
	 * @return array{packs: int, blobs: int|null} Packs not verified, and blobs not opened in them; null where not known.
	 */
	public static function of( array $result, array $counts = [] ): array {
		$packs = $result['packs_unverified_memory'] ?? null;
		$blobs = $result['blobs_unverified_memory'] ?? null;
		return [
			'packs' => max( 0, is_int( $packs ) ? $packs : Decoded::int( $counts['warning:pack_memory'] ?? null ) + Decoded::int( $counts['warning:pack_header_memory'] ?? null ) ),
			'blobs' => is_int( $blobs ) ? max( 0, $blobs ) : null,
		];
	}

	/**
	 * The packs and blobs that memory kept the last check from verifying, as it was recorded
	 * (MaintenanceSteps::record()).
	 *
	 * @param array<mixed> $last The recorded last check; empty if none ran.
	 * @return array{packs: int, blobs: int|null} Packs not verified, and blobs not opened in them; null where not known.
	 */
	public static function recorded( array $last ): array {
		return self::of( is_array( $last['result'] ?? null ) ? $last['result'] : [], is_array( $last['counts'] ?? null ) ? $last['counts'] : [] );
	}
}
