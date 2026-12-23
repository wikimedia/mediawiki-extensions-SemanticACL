<?php
/**
 * SemanticACL extension - list of the grouped mode of the changes lists
 * leaving out the changes to pages the user cannot read.
 *
 * @file
 * @ingroup Extensions
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\SemanticACL;

use MediaWiki\RecentChanges\EnhancedChangesList;

/**
 * Provided by SemanticACL::onFetchChangesList().
 */
class SemanticACLEnhancedChangesList extends EnhancedChangesList {
	/**
	 * Add a change to the list, unless it is about a page the user cannot
	 * read.
	 *
	 * Returning false, as for a line dropped in the default mode, keeps the
	 * change out of its group, and the special page then takes the next one
	 * instead, so the list still shows as many changes as asked for when
	 * there are enough.
	 *
	 * @param \MediaWiki\RecentChanges\RecentChange &$rc
	 * @param bool $watched
	 * @param int|null $linenumber
	 * @return string|false
	 */
	public function recentChangesLine( &$rc, $watched = false, $linenumber = null ) {
		if ( !SemanticACL::canReadRecentChange( $rc, $this->getUser() ) ) {
			return false;
		}
		return parent::recentChangesLine( $rc, $watched, $linenumber );
	}
}
