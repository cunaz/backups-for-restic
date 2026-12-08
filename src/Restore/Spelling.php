<?php
/**
 * What a folder's listing says of one spelling of a name.
 *
 * @package BackupsForRestic
 */

declare( strict_types=1 );

namespace BackupsForRestic\Restore;

defined( 'ABSPATH' ) || exit;

/**
 * What the names that a folder lists say of one spelling of a name, compared by their exact
 * bytes and by simple case folding (ApplyPlan::fold()). A file system can take still other
 * spellings for the same name; whether it does, only the file system can tell (ApplyPlan).
 */
enum Spelling {

	/** The folder lists an entry with exactly these bytes and no other spelling of the name. */
	case Exact;

	/** The folder lists neither an entry with these bytes nor another spelling of the name. */
	case Absent;

	/**
	 * The folder lists another spelling of the name, or a review could not read its names and
	 * answers that one may be there.
	 */
	case Other;
}
