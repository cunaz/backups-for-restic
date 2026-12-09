<?php
/**
 * The tree decoder that reads a tree as a whole, as it was done before trees were decoded node by node.
 *
 * @package BackupsForRestic\Tests
 */

declare( strict_types=1 );

namespace BackupsForRestic\Tests\Support;

use BackupsForRestic\Exception\FormatException;
use BackupsForRestic\Exception\InvalidArgument;
use BackupsForRestic\Format\Tree\Node;
use BackupsForRestic\Format\Tree\TreeCodec;

/**
 * Decodes a tree blob in one go, with PHP's JSON decoder over the whole text, as restic reads a
 * tree into its struct: the outermost value must be an object and its node list a list, while
 * each node is the array that PHP's decoder makes of it. It needs several times the memory of
 * TreeCodec::decode() and exists as the reference that the node-by-node decoder is compared
 * with, in unit tests and by the fuzzer: for every input both must give the same nodes, or both
 * must refuse it.
 *
 * The structure is decoded into objects, as in WholeIndexDecoder: as arrays, {} and [] are the
 * same value and so are {"0":{…}} and [{…}]. The nodes are then taken from a second decoding
 * into arrays, which is what the node-by-node decoder makes of each node's text.
 *
 * A text that PHP's validator refuses is refused first. PHP's decoder with JSON_BIGINT_AS_STRING
 * takes an integer beyond 64 bits where an object's name belongs, as it reads such an integer as
 * a string: that is no JSON, Go's decoder and so restic refuse it, and so does the node-by-node
 * decoder, which checks the whole text with the validator. The decoding as a whole took it until
 * then (the fuzzer found the difference, tests/Fixtures/fuzz/tree/).
 */
final class WholeTreeDecoder {

	/** The nesting GoJson::decode() accepts. */
	private const int MAX_DEPTH = 64;

	/**
	 * Decodes a tree blob.
	 *
	 * @param string $blob Tree blob.
	 * @return list<Node> Nodes.
	 * @throws FormatException If the blob is not a tree or its names are not strictly ordered.
	 */
	public static function decode( string $blob ): array {
		// PHP has no property whose name begins with a NUL character and refuses such a key in an
		// object, which Go and the array decoder accept as any other unknown member. The structure
		// is read with that character replaced; the nodes come from the text as it is.
		if ( ! json_validate( $blob, self::MAX_DEPTH ) ) {
			FormatException::raise( 'Repository object is not valid JSON.', [ 'json_error' => json_last_error_msg() ] );
		}
		try {
			$document = json_decode( str_replace( '"\\u0000', '"\\u0001', $blob ), false, self::MAX_DEPTH, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING );
			$arrays   = json_decode( $blob, true, self::MAX_DEPTH, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING );
		} catch ( \JsonException $exception ) {
			FormatException::raise( 'Repository object is not valid JSON.', [ 'json_error' => $exception->getMessage() ], $exception );
		}
		if ( ! $document instanceof \stdClass || ! is_array( $arrays ) ) {
			throw new FormatException( 'Repository object is not a JSON object.' );
		}
		$list = get_object_vars( $document )['nodes'] ?? null;
		if ( null !== $list && ! is_array( $list ) ) {
			throw new FormatException( 'Tree blob has no node list.' );
		}
		$result   = [];
		$previous = null;
		foreach ( null === $list ? [] : $arrays['nodes'] as $node ) {
			if ( ! is_array( $node ) ) {
				throw new FormatException( 'Tree blob contains an invalid node.' );
			}
			$decoded = Node::from_array( $node );
			if ( null !== $previous && strcmp( $decoded->name, $previous ) <= 0 ) {
				throw new FormatException( 'Tree nodes must be sorted by name and unique.' );
			}
			$previous = $decoded->name;
			$result[] = $decoded;
		}
		return $result;
	}

	/**
	 * Decodes a tree blob both ways and compares the outcomes.
	 *
	 * @param string $blob Tree blob.
	 * @return list<Node> What both decoders gave.
	 * @throws FormatException|InvalidArgument If both decoders refuse the input.
	 * @throws \LogicException If one decoder accepts what the other refuses, or they give different nodes.
	 */
	public static function compare( string $blob ): array {
		try {
			$whole = self::decode( $blob );
		} catch ( FormatException | InvalidArgument $refused ) {
			$whole = $refused;
		}
		try {
			$by_node = TreeCodec::decode( $blob );
		} catch ( FormatException | InvalidArgument $refused ) {
			if ( $whole instanceof \Throwable ) {
				throw $refused;
			}
			throw new \LogicException( 'The node-by-node decoder refuses a tree that is valid: ' . $refused->getMessage(), 0, $refused );
		}
		if ( $whole instanceof \Throwable ) {
			throw new \LogicException( 'The node-by-node decoder accepts a tree that is invalid: ' . $whole->getMessage(), 0, $whole );
		}
		if ( $whole != $by_node ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- Nodes are equal when their properties are.
			throw new \LogicException( 'The node-by-node decoder gives other nodes than the whole-document decoder.' );
		}
		return $by_node;
	}
}
