#!/usr/bin/env bash
# Records the zstd frames that restic writes at --compression max into
# tests/Fixtures/restic-<version>-zstd-max/ (ADR 0019, ADR 0023).
#
# Backs up content whose frames have many blocks, RLE blocks or no declared size into a
# repository of format 2, then stores every compressed data blob and the index file as the frame
# that restic wrote, without its encryption and encoding byte, named by the SHA-256 of what it
# decodes to: for a blob, its id. The tree and the snapshot are left out, as they name the user
# and the paths of the computer that records them. tests/Unit/Format/ZstdFrameTest.php and
# CompressionTest.php read the frames, and the fuzz target zstd-frame starts from them.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
RESTIC="${RESTIC:-$ROOT/.tools/bin/restic-0.20.0}"
VERSION="$("$RESTIC" version --json | php -r 'echo json_decode(stream_get_contents(STDIN))->version;')"
OUT="$ROOT/tests/Fixtures/restic-$VERSION-zstd-max"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

export RESTIC_PASSWORD="zstd vectors"
export RESTIC_REPOSITORY="$WORK/repo"

mkdir -p "$WORK/src"
# 9 MiB of 4 KiB of words, repeated: a chunk of 8 MiB, the largest restic cuts, in 64 blocks,
# and one of 1 MiB in 8.
php -r 'mt_srand(91); $words = ["index", "tree", "blob", "pack", "frame", "window", "block", "restic", "size", "data"]; $text = ""; while (strlen($text) < 4096) { $text .= $words[mt_rand(0, 9)] . (mt_rand(0, 7) > 0 ? " " : "\n"); } file_put_contents($argv[1], str_repeat(substr($text, 0, 4096), 2304));' "$WORK/src/repeated.txt"
# 1 MiB of zeros: two chunks of 512 KiB, one blob, in RLE blocks of a single segment.
head -c 1048576 /dev/zero > "$WORK/src/zeros.bin"
# Below 256 bytes restic declares no size.
printf 'a small file, stored without a declared size\n' > "$WORK/src/small.txt"

"$RESTIC" init --repository-version 2 --quiet
( cd "$WORK/src" && "$RESTIC" backup --quiet --compression max --host vectors . )

rm -rf "$OUT" && mkdir -p "$OUT"
php -r '
	define( "ABSPATH", $argv[1] . "/" );
	require $argv[1] . "/vendor/autoload.php";
	$backend    = new BackupsForRestic\Tests\Support\FileBackend( $argv[2] );
	$key        = BackupsForRestic\Engine\Repository::unlock( $backend, $argv[4], new BackupsForRestic\Crypto\SystemRandom() );
	$cipher     = BackupsForRestic\Engine\Repository::open( $backend, $key, new BackupsForRestic\Crypto\SystemRandom() )->cipher();
	$data       = BackupsForRestic\Backend\ObjectType::Data;
	$index      = BackupsForRestic\Backend\ObjectType::Index;
	foreach ( $backend->list( $data ) as $name => $size ) {
		$file   = $backend->load( $data, $name, 0, null );
		$length = BackupsForRestic\Format\Pack\PackReader::header_length( substr( $file, -4 ), $size );
		foreach ( BackupsForRestic\Format\Pack\PackReader::read_header( $cipher, substr( $file, -4 - $length, $length ), $size ) as $entry ) {
			if ( $entry->uncompressed_length > 0 && BackupsForRestic\Format\BlobType::Data === $entry->type ) {
				file_put_contents( $argv[3] . "/data-" . $entry->id->hex() . ".zst", $cipher->open( substr( $file, $entry->offset, $entry->length ) ) );
			}
		}
	}
	foreach ( $backend->list( $index ) as $name => $size ) {
		$frame = substr( $cipher->open( $backend->load( $index, $name, 0, null ) ), 1 );
		file_put_contents( $argv[3] . "/index-" . hash( "sha256", (string) zstd_uncompress( $frame ) ) . ".zst", $frame );
	}
' "$ROOT" "$WORK/repo" "$OUT" "$RESTIC_PASSWORD"
"$RESTIC" version > "$OUT/restic-version.txt"
echo "recorded zstd frames of restic $VERSION in $OUT"
