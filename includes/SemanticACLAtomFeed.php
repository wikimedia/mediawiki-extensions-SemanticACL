<?php
/**
 * SemanticACL extension - Atom feed leaving out the items about pages the
 * reader cannot read.
 *
 * @file
 * @ingroup Extensions
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\SemanticACL;

use MediaWiki\Feed\AtomFeed;

/**
 * Replaces the Atom feed of MediaWiki in $wgFeedClasses, see
 * SemanticACL::onRegistration().
 */
class SemanticACLAtomFeed extends AtomFeed {
	/**
	 * Output an item, unless it is about a page the reader cannot read.
	 *
	 * @param \MediaWiki\Feed\FeedItem $item
	 */
	public function outItem( $item ) {
		if ( SemanticACL::canReadFeedItem( $item ) ) {
			parent::outItem( $item );
		}
	}
}
