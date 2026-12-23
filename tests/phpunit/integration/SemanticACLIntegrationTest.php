<?php

namespace MediaWiki\Extension\SemanticACL\Tests\Integration;

use MediaWiki\Api\ApiMain;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\RequestContext;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Exception\PermissionsError;
use MediaWiki\Extension\SemanticACL\SemanticACL;
use MediaWiki\Output\OutputPage;
use MediaWiki\Page\Article;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;
use SMW\DIWikiPage;
use SMW\MediaWiki\Deferred\CallableUpdate as SMWCallableUpdate;
use SMW\PropertyRegistry;
use SMW\Query\Language\NamespaceDescription;
use SMW\Query\Language\ValueDescription;
use SMW\Services\ServicesFactory as SMWServicesFactory;
use SMW\StoreFactory;
use SMWQuery;

/**
 * Subclass of SemanticACL used in integration tests.
 * Bypasses the CLI mode check in hasPermission(), which would otherwise
 * make all permission checks return true when running under PHPUnit
 * (MW_ENTRY_POINT is always 'cli' in that context).
 */
class TestableSemanticACL extends SemanticACL {
	protected static bool $ignoreCliMode = true;

	/**
	 * Expose the protected hasPermission() so caching-behaviour tests can
	 * exercise the $disableCaching = true path used by the file/bad-image
	 * and template checks (the permission hook passes false and manages
	 * caching itself).
	 */
	public static function checkPermission( $title, $action, $user, $disableCaching = true ) {
		return static::hasPermission( $title, $action, $user, $disableCaching );
	}
}

/**
 * Integration tests for the SemanticACL extension.
 * Requires SemanticMediaWiki to be installed.
 *
 * Pages are created with real SMW property annotations (e.g. [[Visible to::users]])
 * and SMW indexes them through its normal annotation path, giving tests the same code path
 * as production.
 *
 * Note on SMW indexing in tests: after editPage(), createPage() uses the same two-step
 * flush as SMW's own PageCreator: CallableUpdate::releasePendingUpdates() moves SMW's
 * queued DataUpdater jobs into MediaWiki's DeferredUpdates queue, then doUpdates() runs
 * the full chain (LinksUpdate → LinksUpdateComplete → DataUpdater → SQLStoreUpdater).
 *
 * @group semantic-mediawiki
 * @group Database
 * @group medium
 *
 * @covers \MediaWiki\Extension\SemanticACL\SemanticACL
 */
class SemanticACLIntegrationTest extends MediaWikiIntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();

		// Ensure NS_MAIN, NS_TEMPLATE, and NS_FILE are SMW-enabled so hasPermission() checks them.
		// These must be set BEFORE clearing ServicesFactory, so the new singleton picks them up.
		$GLOBALS['smwgNamespacesWithSemanticLinks'] = [
			NS_MAIN => true, NS_TALK => true, NS_TEMPLATE => true, NS_FILE => true,
		];

		// Enable cascading ACL so the ___CASCADE_PERMISSIONS property is
		// registered and cascade tests can function.
		$GLOBALS['wgSemanticACLEnableCascadingACL'] = true;

		// Disable deferred SMW updates so property indexing is synchronous
		// during editPage() calls, making test state predictable.
		$GLOBALS['smwgEnabledDeferredUpdate'] = false;

		// Disable parser cache so every editPage() call re-parses fresh content.
		// A stale ParserOutput retrieved from cache would not have smwdata set,
		// causing LinksUpdateComplete to see empty SemanticData and skip the store write.
		$GLOBALS['wgParserCacheType'] = CACHE_NONE;

		// Clear the ServicesFactory singleton so it re-reads the updated globals above
		// (especially smwgNamespacesWithSemanticLinks) when next accessed. Without this,
		// the stale Settings singleton would report NS_MAIN as not semantic-enabled, causing
		// DataUpdater::processSemantics to be false and skipping the store write entirely.
		SMWServicesFactory::clear();

		// Re-initialise SMW's property registry so SemanticACL's properties
		// (___VISIBLE, ___EDITABLE, etc.) are registered before pages are created.
		PropertyRegistry::clear();
		StoreFactory::clear();

		/* With SMW < 7.1, SMW registers LinksUpdateComplete and other handlers
		 * programmatically at boot via $hookContainer->register(); the fresh
		 * HookContainer created by overrideMwServices() inside parent::setUp()
		 * only inherits hooks declared in $wgHooks and extension.json, so those
		 * handlers must be re-registered or no data reaches the store when
		 * createPage() flushes deferred updates. SMW ≥ 7.1 declares its hooks
		 * in extension.json (HookHandlers) and deleted that class, and the
		 * fresh container inherits them natively. */
		if ( class_exists( \SMW\MediaWiki\Hooks::class ) ) {
			( new \SMW\MediaWiki\Hooks() )->register();
		}

		// Discard any SMW updates left over from a previous test.  SMW queues
		// DataUpdater jobs in a static CallableUpdate::$pendingUpdates array when
		// smwgEnabledDeferredUpdate is false but the update hasn't been released yet.
		// Leaving stale entries would bleed into the next test's flush.
		SMWCallableUpdate::clearPendingUpdates();
		DeferredUpdates::clearPendingUpdates();

		// Clear the permission cache before each test to prevent results
		// from one test leaking into the next via the static cache.
		TestableSemanticACL::resetPermissionCache();
	}

	// --- Helpers ---

	/**
	 * Create a wiki page and flush SMW deferred updates so annotations are queryable.
	 *
	 * Uses the same two-step flush as SMW's own test PageCreator:
	 *   1. CallableUpdate::releasePendingUpdates() — moves SMW writes queued during the
	 *      page save from the static pending list into MediaWiki's DeferredUpdates queue.
	 *   2. DeferredUpdates::doUpdates() — processes the full deferred chain including
	 *      LinksUpdate → LinksUpdateComplete → DataUpdater → SQLStoreUpdater.
	 *
	 * @param Title $title
	 * @param string $wikitext
	 * @param string $summary The summary of the edit.
	 * @param \MediaWiki\Permissions\Authority|null $performer The editor, a test user by default.
	 */
	private function createPage( Title $title, string $wikitext, string $summary = '', $performer = null ): void {
		$status = $this->editPage( $title, $wikitext, $summary, NS_MAIN, $performer );
		if ( !$status->isOK() ) {
			$this->fail( 'Could not create test page: ' . $status->getMessage()->text() );
		}
		SMWCallableUpdate::releasePendingUpdates();
		DeferredUpdates::doUpdates();
	}

	private function getAnonUser() {
		return $this->getServiceContainer()->getUserFactory()->newAnonymous();
	}

	// --- "Visible to" tests ---

	/**
	 * A page explicitly set to 'public' must be readable by anonymous users.
	 * Verifies that the 'public' specifier does not accidentally block anyone.
	 */
	public function testPublicPageIsAccessibleToAnonymous(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::public]] This page is public.' );

		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors( $title, $this->getAnonUser(), 'read', $result );

		$this->assertTrue( $result );
	}

	/**
	 * A page set to 'users' must block anonymous access via the permission hook.
	 * Both the hook return value and the $result reference should be false to
	 * signal MediaWiki to deny the request.
	 */
	public function testUsersOnlyPageDeniedToAnonymous(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::users]] Members only.' );

		$result = true;
		$hookResult = TestableSemanticACL::onGetUserPermissionsErrors(
			$title, $this->getAnonUser(), 'read', $result
		);

		$this->assertFalse( $hookResult );
		$this->assertFalse( $result );
	}

	/**
	 * ACLs are skipped in command line mode unless a script opts in with
	 * enforceInCliMode(), e.g. a sitemap generator checking what anonymous
	 * users can read through the PermissionManager.
	 */
	public function testEnforceInCliModeAppliesAclsToBaseClass(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::users]] Members only.' );
		$permissionManager = $this->getServiceContainer()->getPermissionManager();

		$this->assertTrue(
			$permissionManager->userCan( 'read', $this->getAnonUser(), $title ),
			'ACLs must be skipped in command line mode by default'
		);

		SemanticACL::enforceInCliMode( true );
		try {
			TestableSemanticACL::resetPermissionCache();
			$this->assertFalse(
				$permissionManager->userCan( 'read', $this->getAnonUser(), $title ),
				'ACLs must apply in command line mode once enforced'
			);
		} finally {
			SemanticACL::enforceInCliMode( false );
		}
	}

	/**
	 * The other side of 'users' visibility: a logged-in user must be allowed
	 * through. Verifies the hook returns true and leaves $result unchanged.
	 */
	public function testUsersOnlyPageAllowedForRegisteredUser(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::users]] Members only.' );

		$user = $this->getMutableTestUser()->getUser();
		$result = true;
		$hookResult = TestableSemanticACL::onGetUserPermissionsErrors( $title, $user, 'read', $result );

		$this->assertTrue( $hookResult );
		$this->assertTrue( $result );
	}

	// --- Talk page tests ---

	/**
	 * A talk page inherits the permissions of its subject page.  If the
	 * subject page is restricted to registered users, the talk page must
	 * also be denied to anonymous visitors.
	 */
	public function testTalkPageDeniedWhenSubjectPageRestricted(): void {
		$subjectTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $subjectTitle, '[[Visible to::users]] Members only.' );

		$talkTitle = $subjectTitle->getTalkPageIfDefined();
		$this->assertNotNull( $talkTitle, 'Subject page should have a talk page' );

		// The talk page does not need to exist — hasPermission() redirects
		// to the subject page's ACL regardless.
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$talkTitle, $this->getAnonUser(), 'read', $result
		);

		$this->assertFalse( $result, 'Talk page should be denied when subject page is restricted' );
	}

	/**
	 * A registered user who can read the subject page must also be able
	 * to read its talk page.
	 */
	public function testTalkPageAllowedWhenSubjectPageAllowed(): void {
		$subjectTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $subjectTitle, '[[Visible to::users]] Members only.' );

		$talkTitle = $subjectTitle->getTalkPageIfDefined();
		$user = $this->getMutableTestUser()->getUser();

		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$talkTitle, $user, 'read', $result
		);

		$this->assertTrue( $result, 'Talk page should be allowed when subject page is allowed' );
	}

	/**
	 * A talk page with its own ACL annotations must use those instead of
	 * inheriting from its subject page.  Here the subject page is public
	 * but the talk page is restricted to registered users.
	 *
	 * Note: the content model for NS_TALK must be wikitext (not flow-board)
	 * so that SMW can extract semantic annotations from the talk page.
	 */
	public function testTalkPageOwnAclOverridesSubjectPage(): void {
		// Remove NS_TALK from Flow content model so SMW can process
		// wikitext annotations.  On wikis where talk pages use Flow,
		// talk pages cannot carry their own semantic ACL annotations.
		unset( $GLOBALS['wgNamespaceContentModels'][NS_TALK] );

		$subjectTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $subjectTitle, '[[Visible to::public]] Public page.' );

		$talkTitle = $subjectTitle->getTalkPageIfDefined();
		$this->assertNotNull( $talkTitle );
		$this->createPage( $talkTitle, '[[Visible to::users]] Talk restricted to users.' );

		// Anonymous can read the subject page but not the talk page.
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$subjectTitle, $this->getAnonUser(), 'read', $result
		);
		$this->assertTrue( $result, 'Subject page should be public' );

		TestableSemanticACL::resetPermissionCache();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$talkTitle, $this->getAnonUser(), 'read', $result
		);
		$this->assertFalse( $result, 'Talk page with own ACL should deny anonymous' );

		// Registered user can read both.
		TestableSemanticACL::resetPermissionCache();
		$user = $this->getMutableTestUser()->getUser();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$talkTitle, $user, 'read', $result
		);
		$this->assertTrue( $result, 'Talk page with own ACL should allow registered user' );
	}

	/**
	 * A talk page that defines only visibility (no edit ACL) should fall
	 * back to the subject page's edit permissions for the edit action.
	 */
	public function testTalkPageIncompleteAclFallsBackToSubjectPage(): void {
		unset( $GLOBALS['wgNamespaceContentModels'][NS_TALK] );

		// Subject page restricts editing to registered users.
		$subjectTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $subjectTitle, '[[Editable by::users]] Subject edit restricted.' );

		// Talk page restricts visibility only — no Editable by annotation.
		$talkTitle = $subjectTitle->getTalkPageIfDefined();
		$this->assertNotNull( $talkTitle );
		$this->createPage( $talkTitle, '[[Visible to::users]] Talk visible to users only.' );

		$anon = $this->getAnonUser();

		// Read: talk page's own visibility denies anonymous.
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$talkTitle, $anon, 'read', $result
		);
		$this->assertFalse( $result, 'Talk page should deny anonymous read via own ACL' );

		// Edit: talk page has no Editable by → falls back to subject page
		// which restricts editing to users.
		TestableSemanticACL::resetPermissionCache();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$talkTitle, $anon, 'edit', $result
		);
		$this->assertFalse( $result, 'Talk page edit should fall back to subject page and deny anonymous' );

		// Registered user can both read and edit.
		$user = $this->getMutableTestUser()->getUser();

		TestableSemanticACL::resetPermissionCache();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$talkTitle, $user, 'read', $result
		);
		$this->assertTrue( $result, 'Talk page should allow registered user to read' );

		TestableSemanticACL::resetPermissionCache();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$talkTitle, $user, 'edit', $result
		);
		$this->assertTrue( $result, 'Talk page should allow registered user to edit via subject fallback' );
	}

	/**
	 * Cascading ACL must not apply to talk pages. A talk subpage with
	 * its own ACL should not inherit permissions from a parent talk page.
	 */
	public function testTalkPageDoesNotCascade(): void {
		unset( $GLOBALS['wgNamespaceContentModels'][NS_TALK] );

		// Create a subject parent that cascades and restricts visibility.
		$parentSubject = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $parentSubject,
			'[[Visible to::users]] [[Cascade permissions to subpages::true]] Restricted parent.' );

		// Create a talk subpage with its own public ACL.
		$talkSubpage = Title::newFromText( 'Talk:SemanticACLTest_' . __FUNCTION__ . '/Child' );
		$this->createPage( $talkSubpage, '[[Visible to::public]] Public talk subpage.' );

		// Anonymous should be able to read the talk subpage — cascading
		// from the parent should NOT override the talk page's own ACL.
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$talkSubpage, $this->getAnonUser(), 'read', $result
		);
		$this->assertTrue( $result, 'Talk subpage with own ACL should not cascade from parent' );
	}

	// --- Flow topic tests ---

	/**
	 * Create a Flow workflow row in the database linking a topic UUID to
	 * a board page, and return the topic title in NS_TOPIC.
	 *
	 * @param Title $boardTitle The board page the topic belongs to
	 * @return Title The topic title (in NS_TOPIC)
	 */
	private function createFlowTopic( Title $boardTitle ): Title {
		$uuid = \Flow\Model\UUID::create();
		$wiki = \MediaWiki\WikiMap\WikiMap::getCurrentWikiId();

		$this->getDb()->newInsertQueryBuilder()
			->insertInto( 'flow_workflow' )
			->row( [
				'workflow_id' => $uuid->getBinary(),
				'workflow_wiki' => $wiki,
				'workflow_namespace' => $boardTitle->getNamespace(),
				'workflow_page_id' => $boardTitle->getArticleID(),
				'workflow_title_text' => $boardTitle->getDBkey(),
				'workflow_name' => 'Topic',
				'workflow_last_update_timestamp' => wfTimestampNow(),
				'workflow_lock_state' => 0,
				'workflow_type' => 'topic',
			] )
			->caller( __METHOD__ )
			->execute();

		return Title::newFromText( $uuid->getAlphadecimal(), NS_TOPIC );
	}

	/**
	 * A Flow topic must inherit read restrictions from its board page.
	 * If the board is restricted to registered users, a topic on that
	 * board must also be denied to anonymous visitors.
	 */
	public function testFlowTopicDeniedWhenBoardRestricted(): void {
		if ( !defined( 'NS_TOPIC' ) ) {
			$this->markTestSkipped( 'Flow extension is not installed' );
		}

		$boardTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $boardTitle, '[[Visible to::users]] Restricted board.' );

		$topicTitle = $this->createFlowTopic( $boardTitle );

		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$topicTitle, $this->getAnonUser(), 'read', $result
		);

		$this->assertFalse( $result, 'Flow topic should be denied when board page is restricted' );
	}

	/**
	 * A registered user who can read the board must also be able to
	 * read its topics.
	 */
	public function testFlowTopicAllowedWhenBoardAllowed(): void {
		if ( !defined( 'NS_TOPIC' ) ) {
			$this->markTestSkipped( 'Flow extension is not installed' );
		}

		$boardTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $boardTitle, '[[Visible to::users]] Restricted board.' );

		$topicTitle = $this->createFlowTopic( $boardTitle );

		$user = $this->getMutableTestUser()->getUser();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$topicTitle, $user, 'read', $result
		);

		$this->assertTrue( $result, 'Flow topic should be allowed when board page is allowed' );
	}

	/**
	 * A Flow topic must inherit edit restrictions from its board page.
	 * If the board is editable only by sysops, editing a topic must be
	 * denied to a regular user.
	 */
	public function testFlowTopicEditDeniedWhenBoardEditRestricted(): void {
		if ( !defined( 'NS_TOPIC' ) ) {
			$this->markTestSkipped( 'Flow extension is not installed' );
		}

		$boardTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $boardTitle,
			'[[Visible to::public]][[Editable by::whitelist]][[Editable by group::sysop]]'
		);

		$topicTitle = $this->createFlowTopic( $boardTitle );

		// Not a sysop.
		$user = $this->getMutableTestUser()->getUser();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$topicTitle, $user, 'edit', $result
		);

		$this->assertFalse( $result, 'Flow topic should not be editable when board is sysop-only' );
	}

	// --- Whitelist tests ---

	/**
	 * A page set to 'whitelist' with group 'editors' must deny access to a
	 * regular logged-in user who is not a member of that group.
	 * Uses 'editors' rather than 'sysop' to avoid conflating group membership
	 * with the sacl-exempt right that sysops carry.
	 */
	public function testWhitelistGroupDeniedForNonMember(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::whitelist]][[Visible to group::editors]]' );

		// Plain user, not in 'editors'.
		$user = $this->getMutableTestUser()->getUser();
		$result = true;
		$hookResult = TestableSemanticACL::onGetUserPermissionsErrors( $title, $user, 'read', $result );

		$this->assertFalse( $hookResult );
		$this->assertFalse( $result );
	}

	/**
	 * A page set to 'whitelist' with group 'editors' must grant access to a
	 * user who is a member of that group.
	 * Uses 'editors' rather than 'sysop' so the access is granted purely through
	 * group membership in the whitelist, not through the sacl-exempt bypass.
	 */
	public function testWhitelistGroupAllowedForMember(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::whitelist]][[Visible to group::editors]]' );

		$user = $this->getMutableTestUser( [ 'editors' ] )->getUser();
		$result = true;
		$hookResult = TestableSemanticACL::onGetUserPermissionsErrors( $title, $user, 'read', $result );

		$this->assertTrue( $hookResult );
		$this->assertTrue( $result );
	}

	/**
	 * A page set to 'whitelist' with a specific user listed must grant access
	 * to exactly that user. Tests the per-user whitelist path (___VISIBLE_WL_USER).
	 * The annotation must use the "User:" namespace prefix so SemanticACL's
	 * Title::newFromDBkey() comparison resolves to NS_USER and matches getUserPage().
	 */
	public function testWhitelistUserAllowedForNamedUser(): void {
		$user = $this->getMutableTestUser()->getUser();
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title,
			'[[Visible to::whitelist]][[Visible to user::User:' . $user->getName() . ']]'
		);

		$result = true;
		$hookResult = TestableSemanticACL::onGetUserPermissionsErrors( $title, $user, 'read', $result );

		$this->assertTrue( $hookResult );
		$this->assertTrue( $result );
	}

	/**
	 * A page set to 'whitelist' must deny access to a user who is logged in
	 * but not on the whitelist. Verifies the whitelist does not grant access
	 * to all authenticated users.
	 */
	public function testWhitelistUserDeniedForOtherUser(): void {
		$whitelistedUser = $this->getMutableTestUser()->getUser();
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title,
			'[[Visible to::whitelist]][[Visible to user::User:' . $whitelistedUser->getName() . ']]'
		);

		$otherUser = $this->getMutableTestUser()->getUser();
		$result = true;
		$hookResult = TestableSemanticACL::onGetUserPermissionsErrors( $title, $otherUser, 'read', $result );

		$this->assertFalse( $hookResult );
		$this->assertFalse( $result );
	}

	// --- Edit-by-user whitelist tests ---

	/**
	 * A page editable only by a specific user must deny editing to other users.
	 */
	public function testEditByUserDeniedForOtherUser(): void {
		$allowedUser = $this->getMutableTestUser()->getUser();
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title,
			'[[Editable by::whitelist]][[Editable by user::User:' . $allowedUser->getName() . ']]'
		);

		$otherUser = $this->getMutableTestUser()->getUser();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors( $title, $otherUser, 'edit', $result );

		$this->assertFalse( $result, 'Other user should not be able to edit a user-whitelisted page' );
	}

	/**
	 * The whitelisted user must be allowed to edit.
	 */
	public function testEditByUserAllowedForWhitelistedUser(): void {
		$allowedUser = $this->getMutableTestUser()->getUser();
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title,
			'[[Editable by::whitelist]][[Editable by user::User:' . $allowedUser->getName() . ']]'
		);

		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors( $title, $allowedUser, 'edit', $result );

		$this->assertTrue( $result, 'Whitelisted user should be able to edit' );
	}

	// --- Cascading ACL tests ---

	/**
	 * A parent page with cascading permissions defines visibility, editability,
	 * and private link access.  A subpage without its own ACL annotations must
	 * inherit the parent's restrictions.  The subpage transcludes a template
	 * restricted to a different group.
	 *
	 * Scenario:
	 *   Parent page: visible to users + key, editable by 'editors' group,
	 *     cascade enabled.
	 *   Subpage: no own ACL → inherits parent's restrictions, transcludes
	 *     a template restricted to 'reviewers'.
	 *
	 * Checks:
	 *   1. Subpage denied to anonymous (inherits 'users' visibility)
	 *   2. Subpage readable by registered user (inherits 'users' visibility)
	 *   3. Subpage not editable by regular user (inherits 'editors' editability)
	 *   4. Subpage editable by editor
	 *   5. Template on subpage denied to non-reviewer via rendering pipeline
	 */
	public function testCascadingPermissionsOnSubpage(): void {
		$key = 'cascade_secret_key';

		// Template restricted to 'reviewers' via its own ACL.
		$tplTitle = Title::newFromText( 'SemanticACLTest_CascadeTpl', NS_TEMPLATE );
		$this->createPage( $tplTitle,
			'<noinclude>[[Visible to::whitelist]][[Visible to group::reviewers]]</noinclude>'
			. ' Reviewers-only template content.'
		);

		// Parent page with cascading permissions.
		$parentTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $parentTitle,
			'[[Visible to::users]][[Visible to::key]] '
			. '[[Editable by::whitelist]][[Editable by group::editors]] '
			. '[[Cascade permissions to subpages::true]] '
			. '{{#SEMANTICACL_PRIVATE_LINK:' . $key . '}} '
		);

		// Subpage with no own ACL — inherits from parent, transcludes template.
		$subTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '/Sub' );
		$this->createPage( $subTitle,
			'Subpage content. {{SemanticACLTest_CascadeTpl}}'
		);

		$anonUser = $this->getAnonUser();
		$regularUser = $this->getMutableTestUser()->getUser();
		$editorUser = $this->getMutableTestUser( [ 'editors' ] )->getUser();

		// 1. Subpage denied to anonymous.
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$subTitle, $anonUser, 'read', $result
		);
		$this->assertFalse( $result, 'Subpage should be denied to anonymous (cascading)' );

		// 2. Subpage readable by registered user.
		TestableSemanticACL::resetPermissionCache();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$subTitle, $regularUser, 'read', $result
		);
		$this->assertTrue( $result, 'Subpage should be readable by registered user (cascading)' );

		// 3. Subpage not editable by regular user (editors-only).
		TestableSemanticACL::resetPermissionCache();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$subTitle, $regularUser, 'edit', $result
		);
		$this->assertFalse( $result, 'Subpage should not be editable by non-editor (cascading)' );

		// 4. Subpage editable by editor.
		TestableSemanticACL::resetPermissionCache();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$subTitle, $editorUser, 'edit', $result
		);
		$this->assertTrue( $result, 'Subpage should be editable by editor (cascading)' );

		// 5. Template on subpage denied to non-reviewer via rendering pipeline.
		$this->enableBaseClassAcl();
		RequestContext::getMain()->setUser( $regularUser );
		RequestContext::getMain()->setRequest( new FauxRequest() );

		try {
			$parser = $this->getServiceContainer()->getParserFactory()->create();
			$parserOptions = \ParserOptions::newFromUser( $regularUser );
			$parserOutput = $parser->parse(
				'{{SemanticACLTest_CascadeTpl}}',
				$subTitle,
				$parserOptions
			);
			$html = $parserOutput->getText();

			$this->assertStringNotContainsString(
				'Reviewers-only template content',
				$html,
				'Template restricted to reviewers must not be visible to a regular user'
			);
			$this->assertStringContainsString(
				'cdx-message--error',
				$html,
				'An error box should replace the reviewers-only template'
			);
		} finally {
			$this->disableBaseClassAcl();
		}
	}

	/**
	 * Private link keys cascade to subpages.  When a parent page defines a
	 * private link key and has cascading permissions enabled, an anonymous
	 * user with the correct key must be able to read the subpage — the
	 * cascading code calls hasPermission() on the parent, which reads the
	 * parent's key and matches it against the request parameter.
	 */
	public function testCascadingPrivateLinkGrantsAccessOnSubpage(): void {
		$key = 'cascade_secret_key';

		$parentTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $parentTitle,
			'[[Visible to::users]][[Visible to::key]] '
			. '[[Cascade permissions to subpages::true]] '
			. '{{#SEMANTICACL_PRIVATE_LINK:' . $key . '}} '
		);

		$subTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '/Sub' );
		$this->createPage( $subTitle, 'Subpage content.' );

		$anonUser = $this->getAnonUser();
		$request = new FauxRequest( [ 'semanticacl-key' => $key ] );
		RequestContext::getMain()->setRequest( $request );
		RequestContext::getMain()->setUser( $anonUser );

		TestableSemanticACL::resetPermissionCache();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$subTitle, $anonUser, 'read', $result
		);
		$this->assertTrue( $result,
			'Subpage should be readable by anonymous with parent\'s private link key (cascading)'
		);
	}

	/**
	 * A page that combines a group whitelist and a private link key on the same
	 * page (as produced by the {{Protection d'une page}} template with both a
	 * group and a key) must grant access to an anonymous user presenting the
	 * correct key.  Multiple 'Visible to' specifiers are an OR: the whitelist
	 * denial must not override the key grant, regardless of the order in which
	 * the SMW store returns the values.
	 */
	public function testKeyGrantsAccessAlongsideWhitelistOnSamePage(): void {
		$key = 'whitelist_and_key_secret';

		// The 'key' specifier is annotated before the whitelist so that, in the
		// order the SMW store yields the values, a key match is computed before
		// the whitelist denial — the order that reproduces the original bug
		// where the whitelist denial overrode the key grant. (In production the
		// SMW store sorts the '___VISIBLE' values, returning 'key' before
		// 'whitelist' regardless of their order in the wikitext.)
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title,
			'[[Visible to::key]] '
			. '[[Visible to group::sysop]][[Visible to::whitelist]] '
			. '{{#SEMANTICACL_PRIVATE_LINK:' . $key . '}} '
		);

		$anonUser = $this->getAnonUser();
		$request = new FauxRequest( [ 'semanticacl-key' => $key ] );
		RequestContext::getMain()->setRequest( $request );
		RequestContext::getMain()->setUser( $anonUser );

		TestableSemanticACL::resetPermissionCache();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$title, $anonUser, 'read', $result
		);
		$this->assertTrue( $result,
			'Page should be readable by anonymous with the correct key even when a '
			. 'group whitelist is also set on the same page'
		);
	}

	// --- sacl-exempt right ---

	/**
	 * A user with the 'sacl-exempt' right must bypass all ACL checks regardless
	 * of the page's visibility setting. Sysops have this right per extension.json.
	 * Verifies the exemption mechanism is checked before property lookups.
	 */
	public function testSaclExemptUserBypassesACL(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::users]] Members only.' );

		$user = $this->getMutableTestUser( [ 'sysop' ] )->getUser();
		$result = true;
		$hookResult = TestableSemanticACL::onGetUserPermissionsErrors( $title, $user, 'read', $result );

		$this->assertTrue( $hookResult );
		$this->assertTrue( $result );
	}

	// --- Edit restriction tests ---

	/**
	 * The 'Editable by' property must restrict write access independently of
	 * read access. An anonymous user trying to edit a page with 'Editable by =
	 * users' must be denied, even if the page has no read restriction.
	 */
	public function testEditRestrictedPageDeniedForAnonymous(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Editable by::users]] Anyone can read, members can edit.' );

		$result = true;
		$hookResult = TestableSemanticACL::onGetUserPermissionsErrors(
			$title, $this->getAnonUser(), 'edit', $result
		);

		$this->assertFalse( $hookResult );
		$this->assertFalse( $result );
	}

	/**
	 * A page restricted with 'Visible to' but no explicit 'Editable by'
	 * must also deny editing to users who cannot read it.  If the page is
	 * not visible, it should not be editable either.
	 */
	public function testVisibilityRestrictionImpliesEditRestriction(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::users]] Members only, no explicit edit restriction.' );

		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$title, $this->getAnonUser(), 'edit', $result
		);

		$this->assertFalse( $result,
			'Anonymous user should not be able to edit a page they cannot read'
		);
	}

	/**
	 * A page can have different visibility and editability settings. This test
	 * verifies that when a page is visible to all logged-in users but only
	 * editable by the 'editors' group:
	 * - any logged-in user can read it
	 * - a non-editor logged-in user cannot edit it
	 * - a user in the 'editors' group can both read and edit it
	 *
	 * The permission cache is reset between calls because it is keyed by
	 * title + action + user ID, and multiple users are checked against the same
	 * page within one test.
	 */
	public function testPageVisibleToUsersButEditableOnlyByGroup(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title,
			'[[Visible to::users]][[Editable by::whitelist]][[Editable by group::editors]]'
		);

		$regularUser = $this->getMutableTestUser()->getUser();
		$editorUser  = $this->getMutableTestUser( [ 'editors' ] )->getUser();

		// Regular user can read.
		TestableSemanticACL::resetPermissionCache();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors( $title, $regularUser, 'read', $result );
		$this->assertTrue( $result, 'Regular logged-in user should be able to read' );

		// Regular user cannot edit.
		TestableSemanticACL::resetPermissionCache();
		$result = true;
		$hookResult = TestableSemanticACL::onGetUserPermissionsErrors( $title, $regularUser, 'edit', $result );
		$this->assertFalse( $hookResult, 'Regular logged-in user should not be able to edit' );
		$this->assertFalse( $result );

		// Editor can read.
		TestableSemanticACL::resetPermissionCache();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors( $title, $editorUser, 'read', $result );
		$this->assertTrue( $result, 'Editor should be able to read' );

		// Editor can edit.
		TestableSemanticACL::resetPermissionCache();
		$result = true;
		$hookResult = TestableSemanticACL::onGetUserPermissionsErrors( $title, $editorUser, 'edit', $result );
		$this->assertTrue( $hookResult, 'Editor should be able to edit' );
		$this->assertTrue( $result );
	}

	// --- Bad image (inline rendering) tests ---

	/**
	 * A file with 'Visible to = users' must be flagged as a "bad image" for
	 * anonymous users, preventing it from being rendered inline in wiki pages
	 * and galleries.
	 */
	public function testBadImageDeniedToAnonymous(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '.png', NS_FILE );
		$this->createPage( $title, '[[Visible to::users]] Restricted image.' );

		RequestContext::getMain()->setUser( $this->getAnonUser() );

		$bad = false;
		$hookResult = TestableSemanticACL::onBadImage( $title->getDBkey(), $bad );

		$this->assertTrue( $bad, 'Image should be marked as bad for anonymous user' );
		$this->assertFalse( $hookResult );
	}

	/**
	 * The same restricted file must NOT be flagged as "bad" for a logged-in
	 * user who satisfies the 'users' visibility requirement.
	 */
	public function testBadImageAllowedForRegisteredUser(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '.png', NS_FILE );
		$this->createPage( $title, '[[Visible to::users]] Restricted image.' );

		$user = $this->getMutableTestUser()->getUser();
		RequestContext::getMain()->setUser( $user );

		$bad = false;
		$hookResult = TestableSemanticACL::onBadImage( $title->getDBkey(), $bad );

		$this->assertFalse( $bad, 'Image should not be marked as bad for registered user' );
		$this->assertTrue( $hookResult );
	}

	/**
	 * A file page with ACL restrictions must also be denied via the
	 * permission hook (onGetUserPermissionsErrors), not just via onBadImage.
	 * This protects against direct access to the file description page.
	 */
	public function testFilePageDeniedToAnonymous(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '.png', NS_FILE );
		$this->createPage( $title, '[[Visible to::users]] Members only.' );

		$result = true;
		$hookResult = TestableSemanticACL::onGetUserPermissionsErrors(
			$title, $this->getAnonUser(), 'read', $result
		);

		$this->assertFalse( $hookResult );
		$this->assertFalse( $result );
	}

	// --- File category requirement tests ---

	/**
	 * When $wgSemanticACLPublicImagesCategory is configured, a file NOT in
	 * that category must be flagged as "bad" — even for logged-in users —
	 * unless the user has the 'view-non-categorized-media' right.
	 * This is a separate access-control mechanism from SMW properties:
	 * the file is blocked before any [[Visible to]] check runs.
	 */
	public function testUncategorizedImageDeniedWhenCategoryRequired(): void {
		$GLOBALS['wgSemanticACLPublicImagesCategory'] = 'Public images';

		// Revoke the right that bypasses the category check; it may be granted
		// to default groups in LocalSettings.php.
		$this->setGroupPermissions( [
			'*' => [ 'view-non-categorized-media' => false ],
			'user' => [ 'view-non-categorized-media' => false ],
			'autoconfirmed' => [ 'view-non-categorized-media' => false ],
		] );

		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '.png', NS_FILE );
		$this->createPage( $title, 'An uncategorized image.' );

		$user = $this->getMutableTestUser()->getUser();
		RequestContext::getMain()->setUser( $user );

		$bad = false;
		$hookResult = TestableSemanticACL::onBadImage( $title->getDBkey(), $bad );

		$this->assertTrue( $bad, 'Uncategorized image should be marked as bad' );
		$this->assertFalse( $hookResult );
	}

	/**
	 * A file that IS in the required public images category must pass the
	 * onBadImage check (assuming no other ACL restriction applies).
	 */
	public function testCategorizedImageAllowedWhenCategoryRequired(): void {
		$GLOBALS['wgSemanticACLPublicImagesCategory'] = 'Public images';

		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '.png', NS_FILE );
		$this->createPage( $title, '[[Category:Public images]] A properly categorized image.' );

		$user = $this->getMutableTestUser()->getUser();
		RequestContext::getMain()->setUser( $user );

		$bad = false;
		$hookResult = TestableSemanticACL::onBadImage( $title->getDBkey(), $bad );

		$this->assertFalse( $bad, 'Categorized image should not be marked as bad' );
		$this->assertTrue( $hookResult );
	}

	/**
	 * Another extension may swap the file page's Article for a plain one
	 * through the ArticleFromTitle hook (ApprovedRevs does for approvable
	 * pages), which has no getFile(). The category check must not depend on
	 * the Article class.
	 */
	public function testCategorizedImageCheckSurvivesArticleFromTitleOverride(): void {
		$GLOBALS['wgSemanticACLPublicImagesCategory'] = 'Public images';

		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '.png', NS_FILE );
		$this->createPage( $title, '[[Category:Public images]] A properly categorized image.' );

		$this->setTemporaryHook(
			'ArticleFromTitle',
			static function ( $hookTitle, &$article ) {
				$article = new Article( $hookTitle );
			}
		);

		$user = $this->getMutableTestUser()->getUser();
		RequestContext::getMain()->setUser( $user );

		$bad = false;
		$hookResult = TestableSemanticACL::onBadImage( $title->getDBkey(), $bad );

		$this->assertFalse( $bad, 'Categorized image should not be marked as bad' );
		$this->assertTrue( $hookResult );
	}

	// --- Template render denial tests ---

	/**
	 * When an anonymous user tries to transclude a template they cannot access,
	 * the hook must replace the template's revision record with a WikitextContent
	 * containing an mw-message-box error that includes a Special:UserLogin link.
	 * This verifies the fix for T304760 (markup moved from i18n to PHP).
	 */
	public function testTemplateDeniedToAnonymousShowsLoginError(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__, NS_TEMPLATE );
		$this->createPage( $title, '[[Visible to::users]] Secret template content.' );

		RequestContext::getMain()->setUser( $this->getAnonUser() );

		$contextTitle = null;
		$skip = false;
		$revRecord = null;

		TestableSemanticACL::onBeforeParserFetchTemplateRevisionRecord(
			$contextTitle, $title, $skip, $revRecord
		);

		$this->assertNotNull( $revRecord );
		$content = $revRecord->getContent( SlotRecord::MAIN );
		$this->assertInstanceOf( WikitextContent::class, $content );
		$wikitext = $content->getText();
		$this->assertStringContainsString( 'cdx-message--error', $wikitext );
		$this->assertStringContainsString( 'Special:UserLogin', $wikitext );
		$this->assertStringNotContainsString( 'Secret template content', $wikitext );
	}

	/**
	 * When a logged-in user (who still lacks access) tries to transclude a
	 * restricted template, the hook must return the "insufficient permissions"
	 * error box — which does not include a login link since the user is already
	 * authenticated.
	 */
	public function testTemplateDeniedToRegisteredShowsPermissionError(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__, NS_TEMPLATE );
		$this->createPage( $title, '[[Visible to::whitelist]][[Visible to group::editors]] Editors only.' );

		// Logged in, but not an editor.
		$user = $this->getMutableTestUser()->getUser();
		RequestContext::getMain()->setUser( $user );

		$contextTitle = null;
		$skip = false;
		$revRecord = null;

		TestableSemanticACL::onBeforeParserFetchTemplateRevisionRecord(
			$contextTitle, $title, $skip, $revRecord
		);

		$this->assertNotNull( $revRecord );
		$content = $revRecord->getContent( SlotRecord::MAIN );
		$this->assertInstanceOf( WikitextContent::class, $content );
		$wikitext = $content->getText();
		$this->assertStringContainsString( 'cdx-message--error', $wikitext );
		$this->assertStringNotContainsString( 'Special:UserLogin', $wikitext );
		$this->assertStringNotContainsString( 'Editors only', $wikitext );
	}

	// --- End-to-end rendering tests ---

	/**
	 * A public page that transcludes a restricted template and embeds a
	 * restricted image.  When rendered for an anonymous user the page itself
	 * must be accessible, but:
	 *   - the template content must be replaced by an error box (not leaked)
	 *   - the image must be suppressed via the bad-image mechanism
	 *
	 * This exercises the full parser pipeline rather than calling hooks directly.
	 */
	public function testPublicPageWithRestrictedInclusionAndImage(): void {
		// 1. Create a users-only template.  The ACL annotation is inside
		//    <noinclude> so it applies to the template page itself without
		//    propagating to pages that transclude it (standard SMW behaviour).
		$tplTitle = Title::newFromText( 'SemanticACLTest_RestrictedTpl', NS_TEMPLATE );
		$this->createPage( $tplTitle,
			'<noinclude>[[Visible to::users]]</noinclude> Top-secret template content.'
		);

		// 2. Create a sysop-only template.
		$sysopTplTitle = Title::newFromText( 'SemanticACLTest_SysopTpl', NS_TEMPLATE );
		$this->createPage( $sysopTplTitle,
			'<noinclude>[[Visible to::whitelist]][[Visible to group::sysop]]</noinclude>'
			. ' Sysop-only template content.'
		);

		// 3. Create a restricted file page.
		$fileTitle = Title::newFromText( 'SemanticACLTest_RestrictedImg.png', NS_FILE );
		$this->createPage( $fileTitle, '[[Visible to::users]] This image is restricted.' );

		// 4. Create a public page that transcludes templates, embeds the image
		//    inline, and also includes the image inside a <gallery>.
		$pageTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $pageTitle,
			"[[Visible to::public]] "
			. "Here is the template: {{SemanticACLTest_RestrictedTpl}} "
			. "Sysop template: {{SemanticACLTest_SysopTpl}} "
			. "Inline image: [[File:SemanticACLTest_RestrictedImg.png]] "
			. "<gallery>\nSemanticACLTest_RestrictedImg.png|A restricted image\n</gallery>"
		);

		// 5. Set context to anonymous user.
		$anonUser = $this->getAnonUser();
		RequestContext::getMain()->setUser( $anonUser );

		// The page itself must be accessible.
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$pageTitle, $anonUser, 'read', $result
		);
		$this->assertTrue( $result, 'Public page itself should be accessible to anonymous' );

		// The hooks in extension.json point to the base SemanticACL class, so
		// we must disable the CLI mode bypass for the full parser pipeline.
		$this->enableBaseClassAcl();

		try {
			// 6. Parse the public page as anonymous — exercises the full pipeline
			//    including BeforeParserFetchTemplateRevisionRecord.
			$parser = $this->getServiceContainer()->getParserFactory()->create();
			$parserOptions = \ParserOptions::newFromAnon();
			$parserOutput = $parser->parse(
				"{{SemanticACLTest_RestrictedTpl}} "
				. "{{SemanticACLTest_SysopTpl}} "
				. "[[File:SemanticACLTest_RestrictedImg.png]] "
				. "<gallery>\nSemanticACLTest_RestrictedImg.png|A restricted image\n</gallery>",
				$pageTitle,
				$parserOptions
			);
			$html = $parserOutput->getText();

			// Users-only template content must NOT leak.
			$this->assertStringNotContainsString(
				'Top-secret template content',
				$html,
				'Users-only template content must not appear for anonymous'
			);
			// Sysop-only template content must NOT leak.
			$this->assertStringNotContainsString(
				'Sysop-only template content',
				$html,
				'Sysop-only template content must not appear for anonymous'
			);
			// Error boxes should replace both templates.
			$this->assertStringContainsString(
				'cdx-message--error',
				$html,
				'Error boxes should replace restricted templates for anonymous'
			);

			// 7. The image must be marked as bad (covers inline and gallery use).
			$bad = false;
			SemanticACL::onBadImage( $fileTitle->getDBkey(), $bad );
			$this->assertTrue( $bad, 'Restricted image should be marked as bad for anonymous' );
		} finally {
			$this->disableBaseClassAcl();
		}
	}

	/**
	 * Same scenario as above but for a registered user (non-sysop): the
	 * users-only template and image must be accessible, but the sysop-only
	 * template must still be denied.
	 */
	public function testPublicPageWithRestrictedInclusionAllowedForRegistered(): void {
		$tplTitle = Title::newFromText( 'SemanticACLTest_AllowedTpl', NS_TEMPLATE );
		$this->createPage( $tplTitle,
			'<noinclude>[[Visible to::users]]</noinclude> Visible template content.'
		);

		$sysopTplTitle = Title::newFromText( 'SemanticACLTest_AllowedSysopTpl', NS_TEMPLATE );
		$this->createPage( $sysopTplTitle,
			'<noinclude>[[Visible to::whitelist]][[Visible to group::sysop]]</noinclude>'
			. ' Sysop-only template content.'
		);

		$fileTitle = Title::newFromText( 'SemanticACLTest_AllowedImg.png', NS_FILE );
		$this->createPage( $fileTitle, '[[Visible to::users]] This image is for users.' );

		$pageTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $pageTitle,
			"[[Visible to::public]] "
			. "{{SemanticACLTest_AllowedTpl}} "
			. "{{SemanticACLTest_AllowedSysopTpl}} "
			. "[[File:SemanticACLTest_AllowedImg.png]] "
			. "<gallery>\nSemanticACLTest_AllowedImg.png|An image\n</gallery>"
		);

		$user = $this->getTestUser()->getUser();
		RequestContext::getMain()->setUser( $user );

		$this->enableBaseClassAcl();

		try {
			// Parse the page as a registered (non-sysop) user.
			$parser = $this->getServiceContainer()->getParserFactory()->create();
			$parserOptions = \ParserOptions::newFromUser( $user );
			$parserOutput = $parser->parse(
				"{{SemanticACLTest_AllowedTpl}} "
				. "{{SemanticACLTest_AllowedSysopTpl}} "
				. "[[File:SemanticACLTest_AllowedImg.png]] "
				. "<gallery>\nSemanticACLTest_AllowedImg.png|An image\n</gallery>",
				$pageTitle,
				$parserOptions
			);
			$html = $parserOutput->getText();

			// Users-only template content should be present.
			$this->assertStringContainsString(
				'Visible template content',
				$html,
				'Registered user should see the users-only template content'
			);
			// Sysop-only template content must NOT leak to a non-sysop.
			$this->assertStringNotContainsString(
				'Sysop-only template content',
				$html,
				'Non-sysop user should not see sysop-only template content'
			);

			// Image should not be marked as bad for a registered user.
			$bad = false;
			SemanticACL::onBadImage( $fileTitle->getDBkey(), $bad );
			$this->assertFalse( $bad, 'Image should not be marked as bad for registered user' );
		} finally {
			$this->disableBaseClassAcl();
		}
	}

	// --- Private link tests ---

	/**
	 * A private link key must only grant read access, never edit access.
	 * Even with the correct key in the URL, an anonymous user must be
	 * denied editing — the 'key' ACL type explicitly checks that the
	 * action is 'read' or 'raw' before granting permission.
	 */
	public function testPrivateLinkNeverGrantsEditAccessToAnonymous(): void {
		$key = 'my_secret_key_123';
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title,
			'[[Visible to::users]][[Visible to::key]] '
			. '[[Editable by::whitelist]][[Editable by group::sysop]] '
			. '{{#SEMANTICACL_PRIVATE_LINK:' . $key . '}}'
		);

		$anonUser = $this->getAnonUser();
		$request = new FauxRequest( [ 'semanticacl-key' => $key ] );
		RequestContext::getMain()->setRequest( $request );
		RequestContext::getMain()->setUser( $anonUser );

		// Read should be granted via private link.
		$readResult = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$title, $anonUser, 'read', $readResult
		);
		$this->assertTrue( $readResult, 'Private link should grant read access to anonymous' );

		// Edit must be denied.
		TestableSemanticACL::resetPermissionCache();
		$editResult = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$title, $anonUser, 'edit', $editResult
		);
		$this->assertFalse( $editResult, 'Private link must never grant edit access to anonymous' );
	}

	/**
	 * A logged-in user who accesses a page via private link can read it,
	 * but must not be able to edit unless they are in the group that has
	 * explicit edit permission.
	 */
	public function testPrivateLinkNeverGrantsEditAccessToRegisteredUser(): void {
		$key = 'my_secret_key_123';
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title,
			'[[Visible to::users]][[Visible to::key]] '
			. '[[Editable by::whitelist]][[Editable by group::sysop]] '
			. '{{#SEMANTICACL_PRIVATE_LINK:' . $key . '}}'
		);

		// Not a sysop.
		$user = $this->getMutableTestUser()->getUser();
		$request = new FauxRequest( [ 'semanticacl-key' => $key ] );
		RequestContext::getMain()->setRequest( $request );
		RequestContext::getMain()->setUser( $user );

		// Read should be granted (user is registered + has key).
		$readResult = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$title, $user, 'read', $readResult
		);
		$this->assertTrue( $readResult, 'Registered user should be able to read' );

		// Edit must be denied (not a sysop).
		TestableSemanticACL::resetPermissionCache();
		$editResult = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$title, $user, 'edit', $editResult
		);
		$this->assertFalse( $editResult,
			'Registered user without sysop rights must not be able to edit despite private link'
		);
	}

	/**
	 * A page restricted to registered users + private link transcludes a
	 * users-only template.  An anonymous visitor with the correct key can
	 * read the page, but the template's own ACL (users-only) must still
	 * block the transclusion — the private link key only grants access to
	 * the page itself, not to its included resources.
	 */
	public function testPrivateLinkDoesNotGrantAccessToRestrictedInclusion(): void {
		$key = 'my_secret_key_123';

		// Users-only template.
		$tplTitle = Title::newFromText( 'SemanticACLTest_PrivateLinkTpl', NS_TEMPLATE );
		$this->createPage( $tplTitle,
			'<noinclude>[[Visible to::users]]</noinclude> Secret inclusion content.'
		);

		// Page restricted to users + key, editable only by sysops,
		// transcludes the template.
		$pageTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $pageTitle,
			'[[Visible to::users]][[Visible to::key]] '
			. '[[Editable by::whitelist]][[Editable by group::sysop]] '
			. '{{#SEMANTICACL_PRIVATE_LINK:' . $key . '}} '
			. '{{SemanticACLTest_PrivateLinkTpl}}'
		);

		// Anonymous visitor with correct key.
		$anonUser = $this->getAnonUser();
		$request = new FauxRequest( [ 'semanticacl-key' => $key ] );
		RequestContext::getMain()->setRequest( $request );
		RequestContext::getMain()->setUser( $anonUser );

		// The page itself must be readable via private link.
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$pageTitle, $anonUser, 'read', $result
		);
		$this->assertTrue( $result, 'Page should be readable with correct private link key' );

		// But editing must still be denied (sysop-only).
		$editResult = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$pageTitle, $anonUser, 'edit', $editResult
		);
		$this->assertFalse( $editResult, 'Page should not be editable by anonymous even with private link key' );

		$this->enableBaseClassAcl();

		try {
			// Parse the page — the template must still be denied.
			$parser = $this->getServiceContainer()->getParserFactory()->create();
			$parserOptions = \ParserOptions::newFromAnon();
			$parserOutput = $parser->parse(
				'{{SemanticACLTest_PrivateLinkTpl}}',
				$pageTitle,
				$parserOptions
			);
			$html = $parserOutput->getText();

			$this->assertStringNotContainsString(
				'Secret inclusion content',
				$html,
				'Private link key must not grant access to a users-only template inclusion'
			);
			$this->assertStringContainsString(
				'cdx-message--error',
				$html,
				'An error box should replace the template for anonymous even with private link'
			);
		} finally {
			$this->disableBaseClassAcl();
		}
	}

	/**
	 * Finding the key of a page means expanding the page with everything it
	 * holds, its queries included: far too slow for the lists checking many
	 * pages (changes lists, logs, query results). Without a key in the
	 * request there is nothing to compare it with: the page must not be
	 * expanded.
	 */
	public function testKeyedPageIsNotExpandedWithoutKeyInRequest(): void {
		$this->overrideConfigValue( 'SemanticACLEnablePrivateLinks', true );
		$key = 'my_secret_key_123';
		$prefix = 'SemanticACLTest_' . __FUNCTION__;
		$template = Title::newFromText( $prefix, NS_TEMPLATE );
		$title = Title::newFromText( $prefix );
		$this->createPage( $template, 'Template content.' );
		$this->createPage( $title,
			'[[Visible to::users]][[Visible to::key]] {{#SEMANTICACL_PRIVATE_LINK:' . $key . '}} ' .
			'{{' . $template->getText() . '}}'
		);

		// The template is fetched whenever the page is expanded.
		$expansions = 0;
		$this->setTemporaryHook(
			'BeforeParserFetchTemplateRevisionRecord',
			static function ( $contextTitle, $fetched ) use ( &$expansions, $template ) {
				if ( $template->isSameLinkAs( $fetched ) ) {
					$expansions++;
				}
			}
		);
		$anon = $this->getAnonUser();
		RequestContext::getMain()->setUser( $anon );
		$check = static function ( array $query ) use ( $title, $anon, &$expansions ) {
			RequestContext::getMain()->setRequest( new FauxRequest( $query ) );
			TestableSemanticACL::resetPermissionCache();
			$expansions = 0;
			return TestableSemanticACL::checkPermission( $title, 'read', $anon, false );
		};

		$this->assertFalse( $check( [] ), 'Denied without a key' );
		$this->assertSame( 0, $expansions, 'The page is not expanded without a key' );
		$this->assertFalse( $check( [ 'semanticacl-key' => 'short' ] ), 'Denied with a key too short' );
		$this->assertSame( 0, $expansions, 'The page is not expanded for a key too short to be one' );
		$this->assertFalse( $check( [ 'semanticacl-key' => 'wrong_key_value' ] ), 'Denied with a wrong key' );
		$this->assertGreaterThan( 0, $expansions, 'The page is expanded to find its key' );
		$this->assertTrue( $check( [ 'semanticacl-key' => $key ] ), 'Allowed with the key' );
	}

	/**
	 * A page restricted to 'users' but also carrying a 'key' ACL type must
	 * grant access to an anonymous visitor who supplies the correct private
	 * link key in the URL.  The key is embedded in the page via the
	 * {{#SEMANTICACL_PRIVATE_LINK:…}} parser function and checked against the
	 * 'semanticacl-key' query parameter.
	 */
	public function testPrivateLinkGrantsAccessWithCorrectKey(): void {
		$key = 'my_secret_key_123';
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title,
			'[[Visible to::users]][[Visible to::key]] {{#SEMANTICACL_PRIVATE_LINK:' . $key . '}}'
		);

		// Simulate a request carrying the correct private link key.
		$request = new FauxRequest( [ 'semanticacl-key' => $key ] );
		RequestContext::getMain()->setRequest( $request );
		RequestContext::getMain()->setUser( $this->getAnonUser() );

		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$title, $this->getAnonUser(), 'read', $result
		);

		$this->assertTrue( $result, 'Anonymous user with correct key should be allowed' );
	}

	/**
	 * The same page must deny access when the URL carries a wrong key.
	 */
	public function testPrivateLinkDeniedWithWrongKey(): void {
		$key = 'my_secret_key_123';
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title,
			'[[Visible to::users]][[Visible to::key]] {{#SEMANTICACL_PRIVATE_LINK:' . $key . '}}'
		);

		$request = new FauxRequest( [ 'semanticacl-key' => 'wrong_key_value' ] );
		RequestContext::getMain()->setRequest( $request );
		RequestContext::getMain()->setUser( $this->getAnonUser() );

		$result = true;
		$hookResult = TestableSemanticACL::onGetUserPermissionsErrors(
			$title, $this->getAnonUser(), 'read', $result
		);

		$this->assertFalse( $result, 'Anonymous user with wrong key should be denied' );
	}

	/**
	 * Without any key in the URL, the anonymous user must be denied by the
	 * 'users' restriction — the 'key' ACL type only grants, never denies.
	 */
	public function testPrivateLinkDeniedWithoutKey(): void {
		$key = 'my_secret_key_123';
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title,
			'[[Visible to::users]][[Visible to::key]] {{#SEMANTICACL_PRIVATE_LINK:' . $key . '}}'
		);

		RequestContext::getMain()->setRequest( new FauxRequest() );
		RequestContext::getMain()->setUser( $this->getAnonUser() );

		$result = true;
		$hookResult = TestableSemanticACL::onGetUserPermissionsErrors(
			$title, $this->getAnonUser(), 'read', $result
		);

		$this->assertFalse( $result, 'Anonymous user without key should be denied' );
	}

	/**
	 * A template transcluded by a key-protected page can call the private
	 * link function too. Whoever can edit that template must not be able to
	 * add a key of their own and read the page with it: conflicting keys
	 * grant nothing.
	 */
	public function testPrivateLinkKeyFromTranscludedTemplateDoesNotGrantAccess(): void {
		$template = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__, NS_TEMPLATE );
		$this->createPage( $template, '{{#SEMANTICACL_PRIVATE_LINK:attacker_key_123}}' );

		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title,
			'[[Visible to::users]][[Visible to::key]] {{#SEMANTICACL_PRIVATE_LINK:my_secret_key_123}}' .
			' Secret. {{' . $template->getText() . '}}'
		);

		foreach ( [ 'attacker_key_123', 'my_secret_key_123' ] as $key ) {
			RequestContext::getMain()->setRequest( new FauxRequest( [ 'semanticacl-key' => $key ] ) );
			RequestContext::getMain()->setUser( $this->getAnonUser() );
			TestableSemanticACL::resetPermissionCache();

			$result = true;
			TestableSemanticACL::onGetUserPermissionsErrors(
				$title, $this->getAnonUser(), 'read', $result
			);

			$this->assertFalse( $result, "Conflicting keys: '$key' must not grant access" );
		}
	}

	/**
	 * The key can be defined through a template the page passes it to, and
	 * the same key can be repeated: neither is a conflict.
	 */
	public function testPrivateLinkKeyPassedThroughTemplateGrantsAccess(): void {
		$key = 'my_secret_key_123';

		$template = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__, NS_TEMPLATE );
		$this->createPage( $template, '{{#SEMANTICACL_PRIVATE_LINK:{{{key}}}}}' );

		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title,
			'[[Visible to::users]][[Visible to::key]] {{' . $template->getText() . '|key=' . $key . '}}' .
			' {{#SEMANTICACL_PRIVATE_LINK:' . $key . '}}'
		);

		RequestContext::getMain()->setRequest( new FauxRequest( [ 'semanticacl-key' => $key ] ) );
		RequestContext::getMain()->setUser( $this->getAnonUser() );

		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$title, $this->getAnonUser(), 'read', $result
		);

		$this->assertTrue( $result, 'A single key, even repeated or set through a template, should grant access' );
	}

	// --- Fail-closed tests (incomplete or mistyped annotations) ---

	/**
	 * 'key' with no audience means the key is the only way in: without it,
	 * the page must not be public.
	 */
	public function testKeyOnlyPageDeniedWithoutKey(): void {
		$key = 'my_secret_key_123';
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::key]] {{#SEMANTICACL_PRIVATE_LINK:' . $key . '}}' );

		RequestContext::getMain()->setRequest( new FauxRequest() );
		$this->assertFalse(
			TestableSemanticACL::checkPermission( $title, 'read', $this->getAnonUser(), false ),
			'Anonymous user without key should be denied'
		);
		$this->assertFalse(
			TestableSemanticACL::checkPermission( $title, 'read', $this->getTestUser()->getUser(), false ),
			'Registered user without key should be denied'
		);

		TestableSemanticACL::resetPermissionCache();
		RequestContext::getMain()->setRequest( new FauxRequest( [ 'semanticacl-key' => $key ] ) );
		$this->assertTrue(
			TestableSemanticACL::checkPermission( $title, 'read', $this->getAnonUser(), false ),
			'Anonymous user with the key should be allowed'
		);
	}

	/**
	 * A value that is not a known specifier (here a typo of 'users') must
	 * deny access instead of leaving the page public.
	 */
	public function testUnknownAclValueDeniesAccess(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::user]] Mistyped restriction.' );

		$this->assertFalse(
			TestableSemanticACL::checkPermission( $title, 'read', $this->getAnonUser(), false )
		);
		$this->assertFalse(
			TestableSemanticACL::checkPermission( $title, 'read', $this->getTestUser()->getUser(), false )
		);
		$this->assertFalse(
			TestableSemanticACL::checkPermission( $title, 'edit', $this->getTestUser()->getUser(), false )
		);
	}

	/**
	 * Naming a whitelisted group without the 'whitelist' specifier implies
	 * it: only the group gets in.
	 */
	public function testWhitelistGroupWithoutSpecifierImpliesWhitelist(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to group::editors]] Editors only.' );

		$member = $this->getTestUser( [ 'editors' ] )->getUser();

		$this->assertFalse(
			TestableSemanticACL::checkPermission( $title, 'read', $this->getAnonUser(), false )
		);
		$this->assertFalse(
			TestableSemanticACL::checkPermission( $title, 'read', $this->getTestUser()->getUser(), false )
		);
		$this->assertTrue(
			TestableSemanticACL::checkPermission( $title, 'read', $member, false )
		);
	}

	/**
	 * Same for an edit whitelist naming a user without the specifier.
	 */
	public function testWhitelistUserWithoutSpecifierImpliesWhitelist(): void {
		$allowed = $this->getMutableTestUser()->getUser();
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage(
			$title,
			'[[Editable by user::' . $allowed->getUserPage()->getPrefixedDBkey() . ']] Editable by one user.'
		);

		$this->assertFalse(
			TestableSemanticACL::checkPermission( $title, 'edit', $this->getTestUser()->getUser(), false )
		);
		$this->assertTrue(
			TestableSemanticACL::checkPermission( $title, 'edit', $allowed, false )
		);
		$this->assertTrue(
			TestableSemanticACL::checkPermission( $title, 'read', $this->getAnonUser(), false ),
			'An edit whitelist does not restrict reading'
		);
	}

	// --- Parser revision lookup tests (Lua modules, parser functions) ---

	/**
	 * Reading another page through the parser's current revision lookup
	 * (which does not run BeforeParserFetchTemplateRevisionRecord) must not
	 * return a page the current user cannot read.
	 */
	public function testParserRevisionLookupDeniedToAnonymous(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::users]] Top secret content.' );

		RequestContext::getMain()->setUser( $this->getAnonUser() );
		$this->enableBaseClassAcl();

		try {
			$parser = $this->getServiceContainer()->getParserFactory()->create();
			$parser->startExternalParse(
				Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '_Host' ),
				ParserOptions::newFromAnon(),
				Parser::OT_HTML
			);

			$this->assertNull( $parser->fetchCurrentRevisionRecordOfTitle( $title ) );
		} finally {
			$this->disableBaseClassAcl();
		}
	}

	/**
	 * A user allowed to read the page still gets its revision.
	 */
	public function testParserRevisionLookupAllowedForRegisteredUser(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::users]] Top secret content.' );

		$user = $this->getTestUser()->getUser();
		RequestContext::getMain()->setUser( $user );
		$this->enableBaseClassAcl();

		try {
			$parser = $this->getServiceContainer()->getParserFactory()->create();
			$parser->startExternalParse(
				Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '_Host' ),
				ParserOptions::newFromUser( $user ),
				Parser::OT_HTML
			);

			$this->assertNotNull( $parser->fetchCurrentRevisionRecordOfTitle( $title ) );
		} finally {
			$this->disableBaseClassAcl();
		}
	}

	/**
	 * A Lua module must not be able to read a restricted page with
	 * mw.title:getContent() on behalf of a user who cannot read it.
	 */
	public function testLuaGetContentDeniedToAnonymous(): void {
		$this->markTestSkippedIfExtensionNotLoaded( 'Scribunto' );

		$restricted = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $restricted, '[[Visible to::users]] Top secret content.' );

		$module = Title::newFromText( 'Module:SemanticACLTest_' . __FUNCTION__ );
		$this->createPage(
			$module,
			"local p = {}\n" .
			"function p.read( frame )\n" .
			"\treturn mw.title.new( frame.args[1] ):getContent() or 'NOTHING READ'\n" .
			"end\n" .
			"return p\n"
		);

		RequestContext::getMain()->setUser( $this->getAnonUser() );
		$this->enableBaseClassAcl();

		try {
			$parser = $this->getServiceContainer()->getParserFactory()->create();
			$html = $parser->parse(
				'{{#invoke:' . $module->getText() . '|read|' . $restricted->getPrefixedText() . '}}',
				Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '_Host' ),
				ParserOptions::newFromAnon()
			)->getRawText();

			$this->assertStringContainsString( 'NOTHING READ', $html );
			$this->assertStringNotContainsString( 'Top secret content', $html );
		} finally {
			$this->disableBaseClassAcl();
		}
	}

	// --- SMW query result filtering tests ---

	/**
	 * Enable ACL enforcement on the base SemanticACL class (not just
	 * TestableSemanticACL) so that hooks registered in extension.json
	 * — which point to SemanticACL, not the test subclass — also enforce
	 * permissions in CLI mode.
	 */
	private function enableBaseClassAcl(): void {
		SemanticACL::enforceInCliMode( true );
	}

	/**
	 * Restore the base class CLI mode bypass.
	 */
	private function disableBaseClassAcl(): void {
		SemanticACL::enforceInCliMode( false );
	}

	/**
	 * A restricted page must be stripped from SMW #ask query results when
	 * the querying user is anonymous.  The AfterQueryResultLookupComplete
	 * hook iterates query results and removes entries the current user
	 * cannot read.
	 */
	public function testSmwQueryFiltersRestrictedPageForAnonymous(): void {
		$publicTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '_Public' );
		$restrictedTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '_Restricted' );

		$this->createPage( $publicTitle, '[[Visible to::public]] Public content.' );
		$this->createPage( $restrictedTitle, '[[Visible to::users]] Members only.' );

		// Set context to anonymous user.
		RequestContext::getMain()->setUser( $this->getAnonUser() );

		// The hook in extension.json targets SemanticACL (not TestableSemanticACL),
		// so we must disable the CLI mode bypass on the base class.
		$this->enableBaseClassAcl();

		try {
			// Build a query equivalent to {{#ask: [[:+]] }} over NS_MAIN.
			$description = new NamespaceDescription( NS_MAIN );
			$query = new SMWQuery( $description );
			$query->setLimit( 50 );

			$store = StoreFactory::getStore();
			$queryResult = $store->getQueryResult( $query );

			$resultTitles = [];
			foreach ( $queryResult->getResults() as $result ) {
				$resultTitles[] = $result->getTitle()->getPrefixedDBkey();
			}

			$this->assertContains(
				$publicTitle->getPrefixedDBkey(),
				$resultTitles,
				'Public page should appear in query results'
			);
			$this->assertNotContains(
				$restrictedTitle->getPrefixedDBkey(),
				$resultTitles,
				'Restricted page should be filtered from query results for anonymous user'
			);
		} finally {
			$this->disableBaseClassAcl();
		}
	}

	/**
	 * Checking a subpage reads the restrictions of its cascading parent with
	 * cascading off. A parent with a private link key is then preprocessed
	 * to find its key, which runs the queries it holds: the subpages they
	 * list were checked with cascading still off, so found readable, and
	 * that verdict was cached for every later check. Listing the subpages
	 * in a query then showed all of them but the first to anyone.
	 */
	public function testSmwQueryKeepsSubpagesOfKeyedParentRestricted(): void {
		$this->overrideConfigValue( 'SemanticACLEnablePrivateLinks', true );
		$parent = 'SemanticACLTest_' . __FUNCTION__;
		$category = 'SemanticACLTest_' . __FUNCTION__ . '_Category';
		// The subpages first, so the query of the parent finds them when saved.
		$subpages = [];
		foreach ( [ 'A', 'B', 'C' ] as $name ) {
			$subpage = Title::newFromText( $parent . '/' . $name );
			$subpages[] = $subpage->getPrefixedText();
			$this->createPage( $subpage, "Subpage $name. [[Category:$category]]" );
		}

		$this->createPage( Title::newFromText( $parent ),
			'[[Visible to::whitelist]][[Visible to::key]][[Visible to group::sysop]] '
			. '[[Cascade permissions to subpages::true]] '
			. '{{#SEMANTICACL_PRIVATE_LINK:a_long_enough_private_key}} '
			. '{{#ask: [[~{{FULLPAGENAME}}/*]] }}'
		);

		RequestContext::getMain()->setUser( $this->getAnonUser() );
		TestableSemanticACL::resetPermissionCache();
		$this->enableBaseClassAcl();
		try {
			$query = \SMWQueryProcessor::createQuery(
				"[[Category:$category]]",
				\SMWQueryProcessor::getProcessedParams( [ 'limit' => 50 ] ),
				\SMWQueryProcessor::SPECIAL_PAGE
			);
			$titles = array_map(
				static fn ( $result ) => $result->getTitle()->getPrefixedText(),
				StoreFactory::getStore()->getQueryResult( $query )->getResults()
			);
		} finally {
			$this->disableBaseClassAcl();
		}

		$this->assertSame( [], array_values( array_intersect( $subpages, $titles ) ),
			'No subpage of the restricted parent is listed to an anonymous user' );

		// The subpages are still listed to who can read them.
		TestableSemanticACL::resetPermissionCache();
		RequestContext::getMain()->setUser( $this->getTestSysop()->getUser() );
		$this->enableBaseClassAcl();
		try {
			$titles = array_map(
				static fn ( $result ) => $result->getTitle()->getPrefixedText(),
				StoreFactory::getStore()->getQueryResult( $query )->getResults()
			);
		} finally {
			$this->disableBaseClassAcl();
		}
		$this->assertSame( $subpages, $titles );
	}

	/**
	 * A subpage under a cascading parent carries no ACL value of its own. A
	 * user allowed to read it gets it in query results, so the embedding
	 * page must not be cached: that rendering would be served to viewers
	 * who cannot read the subpage.
	 */
	public function testSmwQueryDisablesCachingForCascadeRestrictedResult(): void {
		$parent = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage(
			$parent,
			'[[Visible to::users]] [[Cascade permissions to subpages::true]] Parent.'
		);
		$subpage = Title::newFromText( $parent->getText() . '/Sub' );
		$this->createPage( $subpage, 'No ACL of its own.' );

		$user = $this->getTestUser()->getUser();
		RequestContext::getMain()->setUser( $user );
		$this->enableBaseClassAcl();

		try {
			// disableCaching() acts on the main parser, as during a page view.
			$parser = $this->getServiceContainer()->getParser();
			$parser->startExternalParse(
				Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '_Host' ),
				ParserOptions::newFromUser( $user ),
				Parser::OT_HTML
			);

			$query = new SMWQuery( new ValueDescription( DIWikiPage::newFromTitle( $subpage ) ) );
			$query->setLimit( 10 );
			$queryResult = StoreFactory::getStore()->getQueryResult( $query );

			$this->assertCount( 1, $queryResult->getResults(),
				'Registered user should see the cascade-restricted subpage' );
			$this->assertSame( 0, $parser->getOutput()->getCacheExpiry(),
				'A rendering listing a cascade-restricted subpage must not be cached' );
		} finally {
			$this->disableBaseClassAcl();
		}
	}

	/**
	 * A registered user should see restricted-to-users pages in SMW query results.
	 */
	public function testSmwQueryShowsRestrictedPageForRegisteredUser(): void {
		$restrictedTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $restrictedTitle, '[[Visible to::users]] Members only.' );

		$user = $this->getTestUser()->getUser();
		RequestContext::getMain()->setUser( $user );

		$this->enableBaseClassAcl();

		try {
			$description = new NamespaceDescription( NS_MAIN );
			$query = new SMWQuery( $description );
			$query->setLimit( 50 );

			$store = StoreFactory::getStore();
			$queryResult = $store->getQueryResult( $query );

			$resultTitles = [];
			foreach ( $queryResult->getResults() as $result ) {
				$resultTitles[] = $result->getTitle()->getPrefixedDBkey();
			}

			$this->assertContains(
				$restrictedTitle->getPrefixedDBkey(),
				$resultTitles,
				'Restricted page should appear in query results for registered user'
			);
		} finally {
			$this->disableBaseClassAcl();
		}
	}

	// --- Search result permission tests ---

	/**
	 * MediaWiki's search result widget calls definitelyCan('read') on each
	 * result title, which goes through the permission system and fires
	 * getUserPermissionsErrors.  A restricted page must be denied for an
	 * anonymous user through this path — the same path the search UI uses.
	 */
	public function testSearchResultDeniedForAnonymousUser(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::users]] Members only.' );

		$anonUser = $this->getAnonUser();
		RequestContext::getMain()->setUser( $anonUser );

		$this->enableBaseClassAcl();

		try {
			$this->assertFalse(
				$anonUser->definitelyCan( 'read', $title ),
				'Anonymous user should not be able to read a users-only page via definitelyCan()'
			);
		} finally {
			$this->disableBaseClassAcl();
		}
	}

	/**
	 * A registered user must be able to read a users-only page through the
	 * same definitelyCan() path used by the search result widget.
	 */
	public function testSearchResultAllowedForRegisteredUser(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::users]] Members only.' );

		$user = $this->getTestUser()->getUser();
		RequestContext::getMain()->setUser( $user );

		$this->enableBaseClassAcl();

		try {
			$this->assertTrue(
				$user->definitelyCan( 'read', $title ),
				'Registered user should be able to read a users-only page via definitelyCan()'
			);
		} finally {
			$this->disableBaseClassAcl();
		}
	}

	// --- IP whitelist tests ---

	/**
	 * A user whose IP is in $wgSemanticACLWhitelistIPs must bypass all ACL
	 * checks, regardless of the page's visibility settings.
	 */
	public function testIpWhitelistBypassesAcl(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::whitelist]][[Visible to group::editors]] Editors only.' );

		$anonUser = $this->getAnonUser();

		// Set up a FauxRequest with a specific IP via reflection on the
		// protected WebRequest::$ip property.
		$request = new FauxRequest();
		$ipRef = new \ReflectionProperty( \MediaWiki\Request\WebRequest::class, 'ip' );
		$ipRef->setValue( $request, '192.168.1.100' );
		RequestContext::getMain()->setRequest( $request );
		RequestContext::getMain()->setUser( $anonUser );

		$GLOBALS['wgSemanticACLWhitelistIPs'] = [ '192.168.1.100' ];

		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors( $title, $anonUser, 'read', $result );

		$this->assertTrue( $result, 'Whitelisted IP should bypass ACL restrictions' );
	}

	// --- Cascading ACL override test ---

	/**
	 * A subpage with its own ACL annotations must use its own rules and
	 * ignore the parent's cascading permissions.  The cascading code at
	 * hasPermission() only applies when $aclTypes is empty for the current
	 * action's prefix.
	 */
	public function testCascadingOverrideBySubpageOwnAcl(): void {
		// Parent page with cascade + restrictive visibility (editors-only).
		$parentTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $parentTitle,
			'[[Visible to::whitelist]][[Visible to group::editors]] '
			. '[[Cascade permissions to subpages::true]]'
		);

		// Subpage with its own less restrictive ACL — visible to all users.
		$subTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '/Sub' );
		$this->createPage( $subTitle, '[[Visible to::users]] Subpage with own ACL.' );

		// A regular user (not in 'editors') — parent would deny, but subpage allows.
		$user = $this->getMutableTestUser()->getUser();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$subTitle, $user, 'read', $result
		);
		$this->assertTrue( $result,
			'Subpage with own ACL should override parent cascading (visible to users, not editors-only)'
		);

		// Anonymous should still be denied by the subpage's own 'users' restriction.
		TestableSemanticACL::resetPermissionCache();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$subTitle, $this->getAnonUser(), 'read', $result
		);
		$this->assertFalse( $result,
			'Subpage own ACL should still deny anonymous (visible to users, not public)'
		);
	}

	// --- Raw action test ---

	/**
	 * The 'raw' action (API raw content access, e.g. action=raw) must follow
	 * the same visibility rules as 'read'.  A page restricted to users must
	 * deny raw access to anonymous users.
	 */
	public function testRawActionDeniedForAnonymous(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::users]] Members only.' );

		$result = true;
		$hookResult = TestableSemanticACL::onGetUserPermissionsErrors(
			$title, $this->getAnonUser(), 'raw', $result
		);

		$this->assertFalse( $hookResult );
		$this->assertFalse( $result, 'Raw action should be denied for anonymous on users-only page' );
	}

	// --- API tests ---

	/**
	 * Run an API request as the given user, with the ACLs enforced on the
	 * base class (the hooks of extension.json target it).
	 *
	 * @param array $params
	 * @param \MediaWiki\User\User $user
	 * @return array The result data.
	 */
	private function runApiRequest( array $params, $user ): array {
		RequestContext::getMain()->setUser( $user );
		$context = new DerivativeContext( RequestContext::getMain() );
		$context->setRequest( new FauxRequest( $params ) );
		$context->setUser( $user );

		// The wiki's own settings may restrict the API for anonymous users,
		// which would mask what is being tested here.
		$this->clearHook( 'ApiCheckCanExecute' );

		$this->enableBaseClassAcl();
		try {
			$main = new ApiMain( $context );
			$main->execute();
			return $main->getResult()->getResultData( null, [ 'Strip' => 'all' ] );
		} finally {
			$this->disableBaseClassAcl();
		}
	}

	/**
	 * Store a description for a page the way Description2 does: the first
	 * paragraph of the page, copied to the page_props table on save.
	 */
	private function setPageDescription( Title $title, string $description ): void {
		// Replace: Description2 may be installed and have stored its own.
		$this->getDb()->newReplaceQueryBuilder()
			->replaceInto( 'page_props' )
			->uniqueIndexFields( [ 'pp_page', 'pp_propname' ] )
			->row( [
				'pp_page' => $title->getArticleID(),
				'pp_propname' => 'description',
				'pp_value' => $description,
			] )
			->caller( __METHOD__ )
			->execute();
	}

	/**
	 * The prop modules of action=query read their tables without checking
	 * the read permission: the page properties (where Description2 stores
	 * the first paragraph of the page), categories, links… of a restricted
	 * page must not be returned to a user who cannot read it, while the
	 * other pages of the same request are left untouched.
	 */
	public function testApiQueryPropsStrippedForAnonymous(): void {
		$publicTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '_Public' );
		$restrictedTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '_Restricted' );

		$this->createPage( $publicTitle, '[[Visible to::public]] Public content.' );
		$this->createPage( $restrictedTitle, '[[Visible to::users]] Members only.' );
		$this->setPageDescription( $publicTitle, 'Public first paragraph' );
		$this->setPageDescription( $restrictedTitle, 'Secret first paragraph' );

		$data = $this->runApiRequest( [
			'action' => 'query',
			'prop' => 'pageprops|info',
			'titles' => $publicTitle->getPrefixedText() . '|' . $restrictedTitle->getPrefixedText(),
		], $this->getAnonUser() );

		$public = $data['query']['pages'][$publicTitle->getArticleID()];
		$this->assertSame( 'Public first paragraph', $public['pageprops']['description'] ?? null,
			'The properties of a readable page should be returned' );
		$this->assertArrayHasKey( 'lastrevid', $public );

		$restricted = $data['query']['pages'][$restrictedTitle->getArticleID()];
		ksort( $restricted );
		$this->assertSame(
			[ 'ns', 'pageid', 'title' ],
			array_keys( $restricted ),
			'Only the page id, namespace and title of a restricted page should be returned'
		);
		$this->assertStringNotContainsString( 'Secret first paragraph', json_encode( $data ) );
		$this->assertArrayHasKey( 'warnings', $data, 'The requester should be warned that data was left out' );
	}

	/**
	 * A user allowed to read the page still gets its properties from the API.
	 */
	public function testApiQueryPropsReturnedForRegisteredUser(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::users]] Members only.' );
		$this->setPageDescription( $title, 'Secret first paragraph' );

		$data = $this->runApiRequest( [
			'action' => 'query',
			'prop' => 'pageprops|info',
			'titles' => $title->getPrefixedText(),
		], $this->getTestUser()->getUser() );

		$page = $data['query']['pages'][$title->getArticleID()];
		$this->assertSame( 'Secret first paragraph', $page['pageprops']['description'] ?? null );
		$this->assertArrayHasKey( 'lastrevid', $page );
		$this->assertArrayNotHasKey( 'warnings', $data );
	}

	/**
	 * Create a public and a restricted page sharing a title prefix.
	 *
	 * @return Title[] The public page and the restricted page.
	 */
	private function createPublicAndRestrictedPages( string $prefix ): array {
		$publicTitle = Title::newFromText( 'SemanticACLTest_' . $prefix . '_Public' );
		$restrictedTitle = Title::newFromText( 'SemanticACLTest_' . $prefix . '_Restricted' );
		$this->createPage( $publicTitle, '[[Visible to::public]] Public content.' );
		$this->createPage( $restrictedTitle, '[[Visible to::users]] Members only.' );

		return [ $publicTitle, $restrictedTitle ];
	}

	/**
	 * Lists must not enumerate the pages the user cannot read, and must
	 * still be output as lists once entries were removed.
	 */
	public function testApiQueryListOmitsRestrictedPageForAnonymous(): void {
		[ $publicTitle, $restrictedTitle ] = $this->createPublicAndRestrictedPages( __FUNCTION__ );

		$data = $this->runApiRequest( [
			'action' => 'query',
			'list' => 'allpages',
			'apprefix' => 'SemanticACLTest',
		], $this->getAnonUser() );

		$this->assertSame(
			[ $publicTitle->getPrefixedText() ],
			array_column( $data['query']['allpages'], 'title' )
		);
		$this->assertTrue( array_is_list( $data['query']['allpages'] ) );
		$this->assertArrayNotHasKey( 'warnings', $data, 'Nothing should hint at the removed page' );
	}

	/**
	 * A user allowed to read the page still sees it in lists.
	 */
	public function testApiQueryListIncludesRestrictedPageForRegisteredUser(): void {
		[ $publicTitle, $restrictedTitle ] = $this->createPublicAndRestrictedPages( __FUNCTION__ );

		$data = $this->runApiRequest( [
			'action' => 'query',
			'list' => 'allpages',
			'apprefix' => 'SemanticACLTest',
		], $this->getTestUser()->getUser() );

		$this->assertContains( $restrictedTitle->getPrefixedText(), array_column( $data['query']['allpages'], 'title' ) );
	}

	/**
	 * Page ids, generators and redirects must not reveal the title of a
	 * page the user cannot read.
	 */
	public function testApiQueryDoesNotRevealRestrictedTitleForAnonymous(): void {
		[ $publicTitle, $restrictedTitle ] = $this->createPublicAndRestrictedPages( __FUNCTION__ );
		// Tagging the new redirect fails on the test tables (MariaDB error 1020
		// on change_tag_def), and tags are irrelevant here.
		$this->overrideConfigValue( 'SoftwareTags', [] );
		$redirectTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '_Redirect' );
		$this->createPage( $redirectTitle, '#REDIRECT [[' . $restrictedTitle->getPrefixedText() . ']]' );

		$requests = [
			'page ids' => [ 'pageids' => $publicTitle->getArticleID() . '|' . $restrictedTitle->getArticleID() ],
			'generator' => [ 'generator' => 'allpages', 'gapprefix' => 'SemanticACLTest', 'prop' => 'info' ],
			'redirect' => [
				'titles' => $publicTitle->getPrefixedText() . '|' . $redirectTitle->getPrefixedText(),
				'redirects' => 1,
			],
		];

		foreach ( $requests as $name => $params ) {
			$data = $this->runApiRequest( [ 'action' => 'query' ] + $params, $this->getAnonUser() );
			$json = json_encode( $data );

			$this->assertStringContainsString( $publicTitle->getPrefixedText(), $json, $name );
			$this->assertStringNotContainsString( $restrictedTitle->getPrefixedText(), $json, $name );
		}
	}

	/**
	 * Have a new user edit a public and a restricted page, each with a
	 * summary of its own.
	 *
	 * @return array The editor, the public page and the restricted page.
	 */
	private function createContributions( string $prefix ): array {
		$editor = $this->getMutableTestUser()->getUser();
		$publicTitle = Title::newFromText( 'SemanticACLTest_' . $prefix . '_Public' );
		$restrictedTitle = Title::newFromText( 'SemanticACLTest_' . $prefix . '_Restricted' );
		$this->createPage( $publicTitle, '[[Visible to::public]] Public content.', 'Public summary', $editor );
		$this->createPage( $restrictedTitle, '[[Visible to::users]] Members only.', 'Secret summary', $editor );

		return [ $editor, $publicTitle, $restrictedTitle ];
	}

	/**
	 * Render Special:Contributions of a user for a viewer.
	 *
	 * @param string $target The name of the user whose contributions are listed.
	 * @param \MediaWiki\User\User $viewer
	 * @return string The HTML of the page.
	 */
	private function renderContributions( string $target, $viewer ): string {
		return $this->renderSpecialPage( 'Contributions', $target, $viewer );
	}

	/**
	 * Render a special page for a viewer.
	 *
	 * @param string $name The canonical name of the special page.
	 * @param string|null $subPage
	 * @param \MediaWiki\User\User $viewer
	 * @param array $params The parameters of the request.
	 * @param bool $run Run the page as MediaWiki does, with the hooks made
	 *   before and after it is executed.
	 * @return string The HTML of the page.
	 */
	private function renderSpecialPage(
		string $name, ?string $subPage, $viewer, array $params = [], bool $run = false
	): string {
		$title = SpecialPage::getTitleFor( $name, $subPage );
		/* Also the main request: the list of changes is made from it (see
		 * SemanticACL::onFetchChangesList()), and the Atom feed links to
		 * itself with its URL. */
		$request = new FauxRequest( $params );
		$request->setRequestURL( $title->getLocalURL( $params ) );
		$this->setRequest( $request );
		RequestContext::getMain()->setUser( $viewer );
		$context = new DerivativeContext( RequestContext::getMain() );
		$context->setUser( $viewer );
		$context->setRequest( $request );
		$context->setTitle( $title );
		$output = new OutputPage( $context );
		$context->setOutput( $output );

		$page = $this->getServiceContainer()->getSpecialPageFactory()->getPage( $name );
		$page->setContext( $context );

		$this->enableBaseClassAcl();
		try {
			if ( $run ) {
				$page->run( $subPage );
			} else {
				$page->execute( $subPage );
			}
		} finally {
			$this->disableBaseClassAcl();
		}

		return $output->getHTML();
	}

	/**
	 * Special:Contributions shows the title of each page edited and the
	 * summary of the edit: the lines about a page the viewer cannot read must
	 * be left out.
	 */
	public function testContributionsOmitRestrictedPageForAnonymous(): void {
		[ $editor, $publicTitle, $restrictedTitle ] = $this->createContributions( __FUNCTION__ );

		$html = $this->renderContributions( $editor->getName(), $this->getAnonUser() );

		$this->assertStringContainsString( $publicTitle->getPrefixedText(), $html );
		$this->assertStringContainsString( 'Public summary', $html );
		$this->assertStringNotContainsString( $restrictedTitle->getPrefixedText(), $html );
		$this->assertStringNotContainsString( 'Secret summary', $html );
	}

	/**
	 * A user allowed to read the page still sees its lines in
	 * Special:Contributions.
	 */
	public function testContributionsShowRestrictedPageForRegisteredUser(): void {
		[ $editor, , $restrictedTitle ] = $this->createContributions( __FUNCTION__ );

		$html = $this->renderContributions( $editor->getName(), $this->getTestUser()->getUser() );

		$this->assertStringContainsString( $restrictedTitle->getPrefixedText(), $html );
		$this->assertStringContainsString( 'Secret summary', $html );
	}

	/**
	 * Special:Contributions included in a page ({{Special:Contributions/…}},
	 * as in the template of user pages) must leave out the same lines.
	 */
	public function testIncludedContributionsOmitRestrictedPageForAnonymous(): void {
		[ $editor, $publicTitle, $restrictedTitle ] = $this->createContributions( __FUNCTION__ );
		$anon = $this->getAnonUser();
		RequestContext::getMain()->setUser( $anon );

		$this->enableBaseClassAcl();
		try {
			$html = $this->getServiceContainer()->getParserFactory()->create()->parse(
				'{{Special:Contributions/' . $editor->getName() . '}}',
				Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '_Host' ),
				ParserOptions::newFromUser( $anon )
			)->getRawText();
		} finally {
			$this->disableBaseClassAcl();
		}

		$this->assertStringContainsString( 'Public summary', $html );
		$this->assertStringNotContainsString( $restrictedTitle->getPrefixedText(), $html );
		$this->assertStringNotContainsString( 'Secret summary', $html );
	}

	/**
	 * The contributions feed (action=feedcontributions) must leave out the
	 * edits of pages the user cannot read. Core already checks the read
	 * permission for the revisions it lists; the hook covers the items
	 * StructuredDiscussions adds (see the test below).
	 */
	public function testContributionsFeedOmitsRestrictedPageForAnonymous(): void {
		[ $editor, $publicTitle, $restrictedTitle ] = $this->createContributions( __FUNCTION__ );
		$anon = $this->getAnonUser();

		RequestContext::getMain()->setUser( $anon );
		$context = new DerivativeContext( RequestContext::getMain() );
		$context->setRequest( new FauxRequest( [
			'action' => 'feedcontributions',
			'user' => $editor->getName(),
		] ) );
		$context->setUser( $anon );
		$this->clearHook( 'ApiCheckCanExecute' );

		$this->enableBaseClassAcl();
		try {
			$main = new ApiMain( $context );
			$main->execute();
		} finally {
			$this->disableBaseClassAcl();
		}

		$titles = array_map(
			static fn ( $item ) => $item->getTitle(),
			$main->getResult()->getResultData( [ '_feeditems' ] ) ?? []
		);
		$this->assertContains( $publicTitle->getPrefixedText(), $titles );
		$this->assertNotContains( $restrictedTitle->getPrefixedText(), $titles );
	}

	/**
	 * Special:RecentChanges shows the title of each page changed and the
	 * summary of the change: the changes to a page the viewer cannot read
	 * must be left out, in the default mode (one line per change) as in the
	 * grouped mode, where a group of changes to a page is shown under its
	 * title.
	 */
	public function testRecentChangesOmitRestrictedPageForAnonymous(): void {
		[ , $publicTitle, $restrictedTitle ] = $this->createContributions( __FUNCTION__ );
		// A second change, so the grouped mode shows a group for the page.
		$this->createPage( $restrictedTitle, '[[Visible to::users]] Members only, again.', 'Secret summary 2' );

		foreach ( [ 'one line per change' => 0, 'grouped' => 1 ] as $mode => $enhanced ) {
			$html = $this->renderSpecialPage( 'Recentchanges', null, $this->getAnonUser(), [
				'enhanced' => $enhanced, 'days' => 1, 'limit' => 50,
			] );

			$this->assertStringContainsString( 'Public summary', $html, $mode );
			$this->assertStringNotContainsString( $restrictedTitle->getPrefixedText(), $html, $mode );
			$this->assertStringNotContainsString( 'Secret summary', $html, $mode );
		}
	}

	/**
	 * A user allowed to read the page still sees its changes in
	 * Special:RecentChanges.
	 */
	public function testRecentChangesShowRestrictedPageForRegisteredUser(): void {
		[ , , $restrictedTitle ] = $this->createContributions( __FUNCTION__ );

		foreach ( [ 'one line per change' => 0, 'grouped' => 1 ] as $mode => $enhanced ) {
			$html = $this->renderSpecialPage( 'Recentchanges', null, $this->getTestUser()->getUser(), [
				'enhanced' => $enhanced, 'days' => 1, 'limit' => 50,
			] );

			$this->assertStringContainsString( 'Secret summary', $html, $mode );
		}
	}

	/**
	 * Add a log entry, also recorded in the recent changes.
	 *
	 * @param string $type
	 * @param string $subtype
	 * @param Title $target
	 * @param string $comment
	 * @param array $parameters
	 * @param \MediaWiki\User\UserIdentity|null $performer A sysop by default.
	 */
	private function addLogEntry(
		string $type, string $subtype, Title $target, string $comment, array $parameters = [], $performer = null
	): void {
		$entry = new \MediaWiki\Logging\ManualLogEntry( $type, $subtype );
		$entry->setPerformer( $performer ?? $this->getTestSysop()->getUser() );
		$entry->setTarget( $target );
		$entry->setComment( $comment );
		$entry->setParameters( $parameters );
		$entry->publish( $entry->insert() );
		DeferredUpdates::doUpdates();
	}

	/**
	 * Special:Log, and the log entries of Special:RecentChanges, show the
	 * title of the page and the reason of the action: the entries about a
	 * page the viewer cannot read must be hidden, including a move of a page
	 * to a restricted title, whose old title (a redirect) can be read.
	 */
	public function testLogOmitsRestrictedPageForAnonymous(): void {
		[ $publicTitle, $restrictedTitle ] = $this->createPublicAndRestrictedPages( __FUNCTION__ );
		$this->addLogEntry( 'delete', 'delete', $publicTitle, 'Public reason' );
		$this->addLogEntry( 'delete', 'delete', $restrictedTitle, 'Secret reason' );
		$this->addLogEntry( 'move', 'move', $publicTitle, 'Secret move', [
			'4::target' => $restrictedTitle->getPrefixedText(),
			'5::noredir' => '0',
		] );

		$pages = [
			'Special:Log' => $this->renderSpecialPage( 'Log', null, $this->getAnonUser() ),
			'Special:RecentChanges' => $this->renderSpecialPage( 'Recentchanges', null, $this->getAnonUser(), [
				'enhanced' => 0, 'days' => 1, 'limit' => 50,
			] ),
			'Special:RecentChanges, grouped' => $this->renderSpecialPage( 'Recentchanges', null, $this->getAnonUser(), [
				'enhanced' => 1, 'days' => 1, 'limit' => 50,
			] ),
		];
		foreach ( $pages as $page => $html ) {
			$this->assertStringContainsString( 'Public reason', $html, $page );
			$this->assertStringNotContainsString( 'Secret reason', $html, $page );
			$this->assertStringNotContainsString( 'Secret move', $html, $page );
			$this->assertStringNotContainsString( $restrictedTitle->getPrefixedText(), $html, $page );
		}
	}

	/**
	 * In the grouped mode of Special:RecentChanges, log entries are grouped
	 * by type of log whatever their page, under a header listing the users
	 * who made them: the user who made an entry about a page the viewer
	 * cannot read must not be listed.
	 */
	public function testGroupedLogHeaderOmitsUsersOfHiddenEntries(): void {
		[ $publicTitle, $restrictedTitle ] = $this->createPublicAndRestrictedPages( __FUNCTION__ );
		$publicPerformer = $this->getMutableTestUser()->getUser();
		$secretPerformer = $this->getMutableTestUser()->getUser();
		// Two entries of the same type, so they are shown as a group.
		$this->addLogEntry( 'delete', 'delete', $publicTitle, 'Public reason', [], $publicPerformer );
		$this->addLogEntry( 'delete', 'delete', $publicTitle, 'Public reason 2', [], $publicPerformer );
		$this->addLogEntry( 'delete', 'delete', $restrictedTitle, 'Secret reason', [], $secretPerformer );

		$html = $this->renderSpecialPage( 'Recentchanges', null, $this->getAnonUser(), [
			'enhanced' => 1, 'days' => 1, 'limit' => 50,
		] );

		$this->assertStringContainsString( 'Public reason', $html );
		$this->assertStringContainsString( $publicPerformer->getName(), $html );
		$this->assertStringNotContainsString( $secretPerformer->getName(), $html );
	}

	/**
	 * A log entry about a readable page may name a restricted one: a page
	 * moved to a restricted title leaves a redirect anyone can read at its
	 * old title. Such an entry must be left out of the feed of the recent
	 * changes and of the lists of the API, which show the new title.
	 */
	public function testMoveToRestrictedTitleOmittedFromFeedsAndApi(): void {
		[ $publicTitle, $restrictedTitle ] = $this->createPublicAndRestrictedPages( __FUNCTION__ );
		// On another page: the feed cannot tell apart two entries made in the
		// same second on the same page, and would leave both out.
		$otherTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '_Other' );
		$this->createPage( $otherTitle, '[[Visible to::public]] Public content.' );
		$this->addLogEntry( 'delete', 'delete', $otherTitle, 'Public reason' );
		$this->addLogEntry( 'move', 'move', $publicTitle, 'Secret move', [
			'4::target' => $restrictedTitle->getPrefixedText(),
			'5::noredir' => '0',
		] );
		$anon = $this->getAnonUser();

		$items = $this->runApiFeedRequest(
			[ 'action' => 'feedrecentchanges', 'days' => 1, 'limit' => 50 ],
			$anon
		);
		$feed = json_encode( array_map( 'get_object_vars', $items ) );
		$this->assertStringContainsString( 'Public reason', $feed );
		$this->assertStringNotContainsString( 'Secret move', $feed, 'feed of the recent changes' );

		$lists = [
			'list=logevents' => [ 'list' => 'logevents', 'leprop' => 'title|type|details|comment' ],
			'list=recentchanges' => [ 'list' => 'recentchanges', 'rcprop' => 'title|loginfo|comment' ],
		];
		foreach ( $lists as $name => $params ) {
			$data = $this->runApiRequest( [ 'action' => 'query' ] + $params, $anon );
			$json = json_encode( $data );
			$this->assertStringContainsString( 'Public reason', $json, $name );
			$this->assertStringNotContainsString( 'Secret move', $json, $name );
			$this->assertStringNotContainsString( $restrictedTitle->getPrefixedText(), $json, $name );
		}
	}

	/**
	 * Delete a page as a sysop.
	 *
	 * @param Title $title
	 * @param string $reason
	 */
	private function deleteTestPage( Title $title, string $reason ): void {
		$page = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $title );
		$status = $this->getServiceContainer()->getDeletePageFactory()
			->newDeletePage( $page, $this->getTestSysop()->getUser() )
			->deleteUnsafe( $reason );
		$this->assertTrue( $status->isOK(), 'The page should be deleted' );
		SMWCallableUpdate::releasePendingUpdates();
		DeferredUpdates::doUpdates();
		TestableSemanticACL::resetPermissionCache();
	}

	/**
	 * Whether the anonymous user can see things about a title: checked the
	 * way the lists of changes do.
	 */
	private function anonCanSee( Title $title ): bool {
		TestableSemanticACL::resetPermissionCache();
		return TestableSemanticACL::checkPermission( $title, 'read', $this->getAnonUser(), false );
	}

	/**
	 * The restrictions of a page are removed from the store when the page is
	 * deleted, while the log entries about it remain, with its title and the
	 * reason of its deletion: they must stay hidden, the restrictions being
	 * read from the last deleted revision of the page.
	 */
	public function testDeletedRestrictedPageStaysHidden(): void {
		[ $publicTitle, $restrictedTitle ] = $this->createPublicAndRestrictedPages( __FUNCTION__ );
		$this->deleteTestPage( $publicTitle, 'Public reason' );
		$this->deleteTestPage( $restrictedTitle, 'Secret reason' );
		$anon = $this->getAnonUser();

		$this->assertTrue( $this->anonCanSee( $publicTitle ) );
		$this->assertFalse( $this->anonCanSee( $restrictedTitle ) );
		$this->assertTrue(
			TestableSemanticACL::checkPermission( $restrictedTitle, 'read', $this->getTestUser()->getUser(), false ),
			'A user who could read the page still sees things about it'
		);

		$pages = [
			'Special:Log' => $this->renderSpecialPage( 'Log', null, $anon ),
			'Special:RecentChanges' => $this->renderSpecialPage( 'Recentchanges', null, $anon, [
				'days' => 1, 'limit' => 50,
			] ),
			'list=logevents' => json_encode( $this->runApiRequest( [
				'action' => 'query', 'list' => 'logevents', 'leprop' => 'title|type|comment',
			], $anon ) ),
			'feed of the recent changes' => json_encode( array_map( 'get_object_vars', $this->runApiFeedRequest(
				[ 'action' => 'feedrecentchanges', 'days' => 1, 'limit' => 50 ],
				$anon
			) ) ),
		];
		foreach ( $pages as $page => $html ) {
			$this->assertStringContainsString( 'Public reason', $html, $page );
			$this->assertStringNotContainsString( 'Secret reason', $html, $page );
			$this->assertStringNotContainsString( $restrictedTitle->getPrefixedText(), $html, $page );
		}
	}

	/**
	 * Restrictions are mostly set through templates: those of a deleted page
	 * must be found when a template it used sets them, including a template
	 * anonymous users cannot read, and one deleted since.
	 */
	public function testDeletedPageRestrictedByTemplateStaysHidden(): void {
		$prefix = 'SemanticACLTest_' . __FUNCTION__;
		$template = Title::newFromText( $prefix . '_Protection', NS_TEMPLATE );
		$restrictedTemplate = Title::newFromText( $prefix . '_RestrictedProtection', NS_TEMPLATE );
		$deletedTemplate = Title::newFromText( $prefix . '_DeletedProtection', NS_TEMPLATE );
		$this->createPage( $template, '<includeonly>[[Visible to::{{{1|users}}}]]</includeonly>' );
		$this->createPage( $restrictedTemplate,
			'<includeonly>[[Visible to::users]]</includeonly><noinclude>[[Visible to::users]]</noinclude>' );
		$this->createPage( $deletedTemplate, '<includeonly>[[Visible to::users]]</includeonly>' );

		$titles = [];
		foreach ( [
			'Template' => '{{' . $template->getText() . '}} Members only.',
			'TemplateParameter' => '{{' . $template->getText() . '|users}} Members only.',
			'RestrictedTemplate' => '{{' . $restrictedTemplate->getText() . '}} Members only.',
			'DeletedTemplate' => '{{' . $deletedTemplate->getText() . '}} Members only.',
			'Set' => '{{#set:Visible to=users}} Members only.',
			'PublicTemplate' => '{{' . $template->getText() . '|public}} Public content.',
			'Plain' => 'Public content.',
		] as $name => $wikitext ) {
			$titles[$name] = Title::newFromText( $prefix . '_' . $name );
			$this->createPage( $titles[$name], $wikitext );
		}
		$this->assertFalse( $this->anonCanSee( $titles['DeletedTemplate'] ), 'Restricted before the deletions' );

		foreach ( $titles as $title ) {
			$this->deleteTestPage( $title, 'Reason' );
		}
		$this->deleteTestPage( $deletedTemplate, 'Reason' );

		foreach ( [ 'Template', 'TemplateParameter', 'RestrictedTemplate', 'DeletedTemplate', 'Set' ] as $name ) {
			$this->assertFalse( $this->anonCanSee( $titles[$name] ), $name );
		}
		foreach ( [ 'PublicTemplate', 'Plain' ] as $name ) {
			$this->assertTrue( $this->anonCanSee( $titles[$name] ), $name );
		}
	}

	/**
	 * The subpages of a page cascading its permissions stay hidden once the
	 * whole tree is deleted, but a deleted parent does not restrict a
	 * subpage that still exists. A deleted title can be created again.
	 */
	public function testDeletedCascadingParent(): void {
		$parent = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$deletedChild = Title::newFromText( $parent->getText() . '/Deleted' );
		$liveChild = Title::newFromText( $parent->getText() . '/Live' );
		$this->createPage( $parent, '[[Visible to::users]] [[Cascade permissions to subpages::true]]' );
		$this->createPage( $deletedChild, 'Members only.' );
		$this->createPage( $liveChild, 'Was members only.' );
		$this->assertFalse( $this->anonCanSee( $deletedChild ), 'Restricted before the deletions' );

		$this->deleteTestPage( $deletedChild, 'Reason' );
		$this->deleteTestPage( $parent, 'Reason' );

		$this->assertFalse( $this->anonCanSee( $parent ) );
		$this->assertFalse( $this->anonCanSee( $deletedChild ) );
		$this->assertTrue( $this->anonCanSee( $liveChild ) );

		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors( $parent, $this->getAnonUser(), 'edit', $result );
		$this->assertTrue( $result, 'A deleted title can be created again' );
	}

	/**
	 * The restrictions of a deleted page hide what is listed about it, not
	 * its title: it can be viewed, the lines of its deletion log being
	 * hidden, and created again by anyone allowed to create pages, through
	 * the interface too, which checks the right to read a title first.
	 */
	public function testDeletedRestrictedTitleCanBeViewedAndCreatedAgain(): void {
		$prefix = 'SemanticACLTest_' . __FUNCTION__;
		$publicTitle = Title::newFromText( $prefix . '_Public' );
		$restrictedTitle = Title::newFromText( $prefix . '_Restricted' );
		$this->createPage( $publicTitle, 'Public content.' );
		$this->createPage( $restrictedTitle, '[[Visible to::whitelist]] [[Visible to group::sysop]] Secret content.' );
		$this->deleteTestPage( $publicTitle, 'Public reason' );
		$this->deleteTestPage( $restrictedTitle, 'Secret reason' );
		// A registered user, not on the whitelist of the deleted page.
		$user = $this->getTestUser()->getUser();

		$this->assertFalse(
			TestableSemanticACL::checkPermission( $restrictedTitle, 'read', $user, false ),
			'What is listed about the deleted page stays hidden'
		);
		foreach ( [ 'read', 'edit', 'create' ] as $action ) {
			$result = true;
			TestableSemanticACL::onGetUserPermissionsErrors( $restrictedTitle, $user, $action, $result );
			$this->assertTrue( $result, "The title of the deleted page is open to '$action'" );
		}

		// The view of a title with no page shows its deletion log.
		// Other extensions may add to the output of a page, which is not tested here.
		$this->clearHook( 'OutputPageParserOutput' );
		$views = [];
		foreach ( [ 'public' => $publicTitle, 'restricted' => $restrictedTitle ] as $name => $title ) {
			RequestContext::getMain()->setUser( $user );
			$context = new DerivativeContext( RequestContext::getMain() );
			$context->setRequest( new FauxRequest() );
			$context->setUser( $user );
			$context->setTitle( $title );
			$context->setOutput( new OutputPage( $context ) );
			$this->enableBaseClassAcl();
			try {
				Article::newFromTitle( $title, $context )->view();
			} finally {
				$this->disableBaseClassAcl();
			}
			$views[$name] = $context->getOutput()->getHTML();
		}
		$this->assertStringContainsString( 'Public reason', $views['public'] );
		$this->assertStringNotContainsString( 'Secret reason', $views['restricted'] );
	}

	/**
	 * What the lists of changes, the logs, the API and the feeds show to the
	 * anonymous user.
	 *
	 * @param string $contributor The user whose contributions are listed.
	 * @param array $rcParams Extra parameters for the recent changes.
	 * @return string[] The output of each, by name.
	 */
	private function renderChangesForAnon( string $contributor, array $rcParams = [] ): array {
		$anon = $this->getAnonUser();
		$out = [];
		foreach ( [ 'one line per change' => 0, 'grouped' => 1 ] as $mode => $enhanced ) {
			$out["Special:RecentChanges, $mode"] = $this->renderSpecialPage( 'Recentchanges', null, $anon, [
				'enhanced' => $enhanced, 'days' => 1, 'limit' => 50,
			] + $rcParams );
		}
		$out['Special:NewPages'] = $this->renderSpecialPage( 'Newpages', null, $anon );
		$out['Special:Log'] = $this->renderSpecialPage( 'Log', null, $anon );
		$out['Special:Contributions'] = $this->renderContributions( $contributor, $anon );
		$out['list=recentchanges'] = json_encode( $this->runApiRequest( [
			'action' => 'query', 'list' => 'recentchanges', 'rcprop' => 'title|ids|comment|loginfo',
			'rctype' => 'edit|new|log|categorize',
		], $anon ) );
		$out['list=recentchanges without ids'] = json_encode( $this->runApiRequest( [
			'action' => 'query', 'list' => 'recentchanges', 'rcprop' => 'title|comment',
			'rctype' => 'edit|new|log|categorize',
		], $anon ) );
		$out['list=logevents'] = json_encode( $this->runApiRequest( [
			'action' => 'query', 'list' => 'logevents', 'leprop' => 'title|type|details|comment',
		], $anon ) );
		$out['feed of the recent changes'] = json_encode( array_map( 'get_object_vars', $this->runApiFeedRequest(
			[ 'action' => 'feedrecentchanges', 'days' => 1, 'limit' => 50 ] + $rcParams,
			$anon
		) ) );

		ob_start();
		try {
			$this->renderSpecialPage( 'Newpages', null, $anon, [ 'feed' => 'atom' ] );
		} finally {
			$out['feed of the new pages'] = ob_get_clean();
		}

		return $out;
	}

	/**
	 * Changes, log entries and feed items keep the title a page had when
	 * they were made. Once a restricted page is moved, its former title is
	 * nothing, or a redirect, that anyone can read: nothing about the page
	 * must show under that title.
	 */
	public function testMovedRestrictedPageStaysHidden(): void {
		// Tagging the redirect created below fails in the test database
		// ("record has changed since last read" on the tag counters).
		$this->overrideConfigValue( 'SoftwareTags', [] );
		$editor = $this->getMutableTestUser()->getUser();
		$oldTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '_OldName' );
		$newTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '_NewName' );
		$publicTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '_Public' );
		$this->createPage( $publicTitle, '[[Visible to::public]] Public content.', 'Public summary', $editor );
		$this->createPage( $oldTitle, '[[Visible to::users]] Members only.', 'Secret summary', $editor );
		$status = $this->getServiceContainer()->getMovePageFactory()->newMovePage( $oldTitle, $newTitle )
			->move( $this->getTestSysop()->getUser(), 'Secret move', false );
		$this->assertTrue( $status->isOK(), 'The page should be moved' );
		SMWCallableUpdate::releasePendingUpdates();
		DeferredUpdates::doUpdates();

		$needles = [ 'Secret summary', 'Secret move', 'NewName', 'OldName', 'Members only' ];
		$states = [
			'former title left empty' => static function () {
			},
			'former title turned into a redirect' => function () use ( $oldTitle, $newTitle, $editor ) {
				$redirect = '#REDIRECT [[' . $newTitle->getPrefixedText() . ']]';
				$this->createPage( $oldTitle, $redirect, 'Redirect', $editor );
			},
		];
		foreach ( $states as $state => $setUp ) {
			$setUp();
			TestableSemanticACL::resetPermissionCache();

			foreach ( $this->renderChangesForAnon( $editor->getName() ) as $name => $text ) {
				if ( $name !== 'Special:Log' && !str_starts_with( $name, 'list=logevents' ) ) {
					$this->assertStringContainsString( 'Public', $text, "$state, $name" );
				}
				foreach ( $needles as $needle ) {
					$this->assertStringNotContainsString( $needle, $text, "$state, $name" );
				}
			}
		}
	}

	/**
	 * A change of category membership is recorded as a change to the
	 * category, with a comment naming the page added to it: it must be left
	 * out when that page cannot be read.
	 */
	public function testCategorizationOfRestrictedPageHidden(): void {
		$this->overrideConfigValue( 'RCWatchCategoryMembership', true );
		$editor = $this->getMutableTestUser()->getUser();
		$prefix = 'SemanticACLTest_' . __FUNCTION__;
		$publicTitle = Title::newFromText( $prefix . '_Public' );
		$restrictedTitle = Title::newFromText( $prefix . '_Restricted' );
		$this->createPage( $publicTitle,
			"[[Visible to::public]] Public content. [[Category:{$prefix}_Category]]", 'Public summary', $editor );
		$this->createPage( $restrictedTitle,
			"[[Visible to::users]] Members only. [[Category:{$prefix}_Category]]", 'Secret summary', $editor );
		$this->runJobs( [ 'minJobs' => 0 ] );

		$sysopView = json_encode( $this->runApiRequest( [
			'action' => 'query', 'list' => 'recentchanges', 'rcprop' => 'title|comment', 'rctype' => 'categorize',
		], $this->getTestSysop()->getUser() ) );
		$this->assertStringContainsString(
			$restrictedTitle->getPrefixedText(), $sysopView, 'The change should be recorded'
		);

		$outputs = $this->renderChangesForAnon( $editor->getName(), [ 'hidecategorization' => 0 ] );
		foreach ( $outputs as $name => $text ) {
			$this->assertStringNotContainsString( $restrictedTitle->getPrefixedText(), $text, $name );
			$this->assertStringNotContainsString( $restrictedTitle->getPrefixedDBkey(), $text, $name );
		}
		$this->assertStringContainsString(
			'[[:' . $publicTitle->getPrefixedText() . ']]',
			json_decode( $outputs['list=recentchanges'], true )['query']['recentchanges'][0]['comment'] ?? '',
			'The change of a readable page is kept where the page can be told'
		);
	}

	/**
	 * The hooks of Special:Log and Special:NewPages cannot drop a line: the
	 * line of a page the viewer cannot read is emptied and hidden with a
	 * class, in valid HTML.
	 */
	public function testHiddenLinesAreEmptyAndStyled(): void {
		[ , $restrictedTitle ] = $this->createPublicAndRestrictedPages( __FUNCTION__ );
		$this->addLogEntry( 'delete', 'delete', $restrictedTitle, 'Secret reason' );

		$this->assertNotNull(
			$this->getServiceContainer()->getResourceLoader()->getModule( 'ext.semanticacl.styles' ),
			'The styles hiding the lines should be registered'
		);

		foreach ( [ 'Log', 'Newpages' ] as $name ) {
			$html = $this->renderSpecialPage( $name, null, $this->getAnonUser() );

			$this->assertStringContainsString( '<li class="sacl-hidden-line">', $html, $name );
			$this->assertDoesNotMatchRegularExpression(
				'!<li>\s*(</span>)?\s*</li>!', $html, "$name: visible empty line"
			);
			preg_match_all( '!<li class="sacl-hidden-line">(.*?)</li>!s', $html, $lines );
			foreach ( $lines[1] as $line ) {
				$this->assertContains( $line, [ '', '<span></span>' ], "$name: content of a hidden line" );
			}
		}
	}

	/**
	 * The list of the grouped mode is the one of SemanticACL, the list of
	 * the default mode the one of MediaWiki, both filtered.
	 */
	public function testChangesListFollowsRequestedMode(): void {
		$user = $this->getTestUser()->getUser();
		$lists = [];
		foreach ( [ 0, 1 ] as $enhanced ) {
			$this->setRequest( new FauxRequest( [ 'enhanced' => $enhanced ] ) );
			RequestContext::getMain()->setUser( $user );
			$lists[$enhanced] = \MediaWiki\RecentChanges\ChangesList::newFromContext( RequestContext::getMain() );
		}

		$this->assertSame( \MediaWiki\RecentChanges\OldChangesList::class, get_class( $lists[0] ) );
		$this->assertSame(
			\MediaWiki\Extension\SemanticACL\SemanticACLEnhancedChangesList::class,
			get_class( $lists[1] )
		);
	}

	/**
	 * Special:NewPages shows the title of each new page and the summary of
	 * its creation: the lines about a page the viewer cannot read must be
	 * hidden.
	 */
	public function testNewPagesOmitRestrictedPageForAnonymous(): void {
		[ , $publicTitle, $restrictedTitle ] = $this->createContributions( __FUNCTION__ );

		$html = $this->renderSpecialPage( 'Newpages', null, $this->getAnonUser() );

		$this->assertStringContainsString( $publicTitle->getPrefixedText(), $html );
		$this->assertStringNotContainsString( $restrictedTitle->getPrefixedText(), $html );
		$this->assertStringNotContainsString( 'Secret summary', $html );

		$html = $this->renderSpecialPage( 'Newpages', null, $this->getTestUser()->getUser() );
		$this->assertStringContainsString( 'Secret summary', $html, 'A user allowed to read the page still sees it' );
	}

	/**
	 * The feeds are printed item by item without any hook: SemanticACL
	 * replaces the classes printing them, unless the wiki or another
	 * extension set its own.
	 */
	public function testFeedClassesReplaced(): void {
		$feedClasses = $this->getServiceContainer()->getMainConfig()->get( 'FeedClasses' );

		$this->assertSame( \MediaWiki\Extension\SemanticACL\SemanticACLRSSFeed::class, $feedClasses['rss'] );
		$this->assertSame( \MediaWiki\Extension\SemanticACL\SemanticACLAtomFeed::class, $feedClasses['atom'] );

		$backup = $GLOBALS['wgFeedClasses'];
		try {
			$GLOBALS['wgFeedClasses'] = [ 'rss' => 'OtherRSSFeed', 'atom' => \MediaWiki\Feed\AtomFeed::class ];
			SemanticACL::onRegistration();
			$this->assertSame(
				[ 'rss' => 'OtherRSSFeed', 'atom' => \MediaWiki\Extension\SemanticACL\SemanticACLAtomFeed::class ],
				$GLOBALS['wgFeedClasses'],
				'Only the classes of MediaWiki should be replaced'
			);
		} finally {
			$GLOBALS['wgFeedClasses'] = $backup;
		}
	}

	/**
	 * Each item of the feed of Special:NewPages holds the whole wikitext of
	 * the new page, and MediaWiki does not check whether the reader can read
	 * it: the items about pages the reader cannot read must be left out.
	 */
	public function testNewPagesFeedOmitsRestrictedPageForAnonymous(): void {
		[ $publicTitle, $restrictedTitle ] = $this->createPublicAndRestrictedPages( __FUNCTION__ );

		foreach ( [ 'atom', 'rss' ] as $format ) {
			ob_start();
			try {
				$this->renderSpecialPage( 'Newpages', null, $this->getAnonUser(), [ 'feed' => $format ] );
			} finally {
				$feed = ob_get_clean();
			}

			$this->assertStringContainsString( $publicTitle->getPrefixedText(), $feed, $format );
			$this->assertStringContainsString( 'Public content.', $feed, $format );
			$this->assertStringNotContainsString( $restrictedTitle->getPrefixedText(), $feed, $format );
			$this->assertStringNotContainsString( 'Members only.', $feed, $format );
		}
	}

	/**
	 * The feed of Special:RecentChanges (action=feedrecentchanges, which its
	 * ?feed= URL redirects to) leaves out the diff of a page the reader cannot
	 * read, but not its title and the summary: such items must be left out.
	 */
	public function testRecentChangesFeedOmitsRestrictedPageForAnonymous(): void {
		[ , $publicTitle, $restrictedTitle ] = $this->createContributions( __FUNCTION__ );

		$items = $this->runApiFeedRequest(
			[ 'action' => 'feedrecentchanges', 'days' => 1, 'limit' => 50 ],
			$this->getAnonUser()
		);
		$titles = array_map( static fn ( $item ) => $item->title, $items );

		$this->assertContains( $publicTitle->getPrefixedText(), $titles );
		$this->assertNotContains( $restrictedTitle->getPrefixedText(), $titles );
		$this->assertStringNotContainsString( 'Secret summary', json_encode( array_map( 'get_object_vars', $items ) ) );
	}

	/**
	 * Run a feed module of the API.
	 *
	 * @param array $params
	 * @param \MediaWiki\User\User $user
	 * @return \MediaWiki\Feed\FeedItem[]
	 */
	private function runApiFeedRequest( array $params, $user ): array {
		RequestContext::getMain()->setUser( $user );
		$context = new DerivativeContext( RequestContext::getMain() );
		$context->setRequest( new FauxRequest( $params ) );
		$context->setUser( $user );
		$this->clearHook( 'ApiCheckCanExecute' );

		$this->enableBaseClassAcl();
		try {
			$main = new ApiMain( $context );
			$main->execute();
		} finally {
			$this->disableBaseClassAcl();
		}

		return $main->getResult()->getResultData( [ '_feeditems' ] ) ?? [];
	}

	/**
	 * Build a contributions line added by StructuredDiscussions (Flow) for a
	 * post on the board of a page.
	 */
	private function makeFlowContributionRow( Title $board ): object {
		if ( !class_exists( \Flow\Formatter\FormatterRow::class ) ) {
			$this->markTestSkipped( 'StructuredDiscussions (Flow) is not installed' );
		}
		$workflow = $this->createMock( \Flow\Model\Workflow::class );
		$workflow->method( 'getOwnerTitle' )->willReturn( $board );
		$row = new \Flow\Formatter\FormatterRow();
		$row->workflow = $workflow;

		return $row;
	}

	/**
	 * The lines StructuredDiscussions adds to Special:Contributions (the
	 * title of a topic and the board it is on) must be hidden when the board
	 * cannot be read, as must the items it adds to the contributions feed.
	 */
	public function testFlowContributionsHiddenForAnonymous(): void {
		[ $publicTitle, $restrictedTitle ] = $this->createPublicAndRestrictedPages( __FUNCTION__ );
		$anon = $this->getAnonUser();
		$context = new DerivativeContext( RequestContext::getMain() );
		$context->setUser( $anon );
		$pager = $this->createMock( \MediaWiki\Pager\ContributionsPager::class );
		$pager->method( 'getUser' )->willReturn( $anon );

		foreach ( [ $publicTitle, $restrictedTitle ] as $title ) {
			$row = $this->makeFlowContributionRow( $title );
			$ret = 'Secret topic';
			$classes = [ 'mw-flow-contribution' ];
			$attribs = [ 'data-x' => 'y' ];
			TestableSemanticACL::onContributionsLineEnding( $pager, $ret, $row, $classes, $attribs );
			$feedItem = new \MediaWiki\Feed\FeedItem( 'Secret topic', '', '' );
			$keep = TestableSemanticACL::onApiFeedContributions__feedItem( $row, $context, $feedItem );

			if ( $title === $publicTitle ) {
				$this->assertSame( 'Secret topic', $ret, 'A line about a readable board should be kept' );
				$this->assertTrue( $keep );
				$this->assertNotNull( $feedItem );
			} else {
				$this->assertSame( [ '', [], [] ], [ $ret, $classes, $attribs ] );
				$this->assertFalse( $keep );
				$this->assertNull( $feedItem );
			}
		}
	}

	/**
	 * The search suggestions must not complete the title of a page the user
	 * cannot read.
	 */
	public function testOpenSearchOmitsRestrictedPageForAnonymous(): void {
		[ $publicTitle, $restrictedTitle ] = $this->createPublicAndRestrictedPages( __FUNCTION__ );

		$results = [
			[ 'title' => $publicTitle ],
			[ 'title' => $restrictedTitle ],
		];
		RequestContext::getMain()->setUser( $this->getAnonUser() );
		TestableSemanticACL::onApiOpenSearchSuggest( $results );

		$this->assertSame( [ $publicTitle ], array_column( $results, 'title' ) );
	}

	/**
	 * The page lookup of action=smwbrowse must not list the pages the user
	 * cannot read.
	 */
	public function testSmwBrowsePageOmitsRestrictedPageForAnonymous(): void {
		[ $publicTitle, $restrictedTitle ] = $this->createPublicAndRestrictedPages( __FUNCTION__ );

		$data = $this->runApiRequest( [
			'action' => 'smwbrowse',
			'browse' => 'page',
			'params' => json_encode( [ 'search' => 'SemanticACLTest', 'limit' => 10 ] ),
		], $this->getAnonUser() );
		$json = json_encode( $data );

		$this->assertStringContainsString( $publicTitle->getDBkey(), $json );
		$this->assertStringNotContainsString( $restrictedTitle->getDBkey(), $json );
	}

	/**
	 * action=smwbrowse&browse=subject returns the semantic data of a page
	 * (the API counterpart of Special:Browse) and must be refused for a page
	 * the user cannot read.
	 */
	public function testSmwBrowseSubjectDeniedToAnonymous(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::users]] Members only.' );

		$this->assertFalse( $this->checkSmwBrowseSubject( $title, $message ) );
		$this->assertSame( 'apierror-cannotviewtitle', $message[0] ?? null );
	}

	/**
	 * Call the ApiCheckCanExecute handler for a browse=subject request made
	 * by an anonymous user.
	 *
	 * @param Title $title The subject.
	 * @param string|array|null &$message
	 * @return bool
	 */
	private function checkSmwBrowseSubject( Title $title, &$message = null ): bool {
		$message = 'hookaborted';
		$context = new DerivativeContext( RequestContext::getMain() );
		$context->setRequest( new FauxRequest( [
			'action' => 'smwbrowse',
			'browse' => 'subject',
			'params' => json_encode( [ 'subject' => $title->getDBkey(), 'ns' => $title->getNamespace() ] ),
		] ) );
		$module = ( new ApiMain( $context ) )->getModuleManager()->getModule( 'smwbrowse', 'action' );

		return TestableSemanticACL::onApiCheckCanExecute( $module, $this->getAnonUser(), $message );
	}

	/**
	 * Browsing the semantic data of a public page stays allowed.
	 */
	public function testSmwBrowseSubjectAllowedOnPublicPage(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::public]] Public content.' );

		$this->assertTrue( $this->checkSmwBrowseSubject( $title ) );
	}

	// --- Multiple whitelisted groups test ---

	/**
	 * A page restricted to multiple groups via whitelist must grant access
	 * to a member of ANY of those groups (OR logic, not AND).
	 */
	public function testMultipleWhitelistedGroupsGrantAccess(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title,
			'[[Visible to::whitelist]][[Visible to group::group_a]][[Visible to group::group_b]]'
		);

		// User in group_b but NOT group_a — should still have access.
		$userB = $this->getMutableTestUser( [ 'group_b' ] )->getUser();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors( $title, $userB, 'read', $result );
		$this->assertTrue( $result, 'User in group_b should have access (OR logic across groups)' );

		// User in group_a but NOT group_b — should also have access.
		TestableSemanticACL::resetPermissionCache();
		$userA = $this->getMutableTestUser( [ 'group_a' ] )->getUser();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors( $title, $userA, 'read', $result );
		$this->assertTrue( $result, 'User in group_a should have access (OR logic across groups)' );

		// User in neither group — should be denied.
		TestableSemanticACL::resetPermissionCache();
		$noGroupUser = $this->getMutableTestUser()->getUser();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors( $title, $noGroupUser, 'read', $result );
		$this->assertFalse( $result, 'User in neither group should be denied' );
	}

	// --- Non-semantic namespace test ---

	/**
	 * A page in a namespace that is NOT in $smwgNamespacesWithSemanticLinks
	 * must always be accessible — hasPermission() returns true early without
	 * checking any ACL properties.
	 */
	public function testNonSemanticNamespaceAlwaysAccessible(): void {
		// NS_PROJECT (4) is not in our smwgNamespacesWithSemanticLinks
		// (which only includes NS_MAIN, NS_TEMPLATE, and NS_FILE in setUp).
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__, NS_PROJECT );
		$this->createPage( $title, 'Content in non-semantic namespace.' );

		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$title, $this->getAnonUser(), 'read', $result
		);
		$this->assertTrue( $result,
			'Pages in non-semantic namespaces should always be accessible'
		);
	}

	// --- Incomplete permissions cascading test ---

	/**
	 * A subpage that defines only edit restrictions but no visibility
	 * restrictions should fall back to the parent's cascading visibility
	 * rules for read access.  The cascading check in hasPermission() is
	 * per-prefix: $aclTypes is empty for ___VISIBLE on the subpage, so
	 * cascading kicks in for reads, while the subpage's own ___EDITABLE
	 * values are used for edit checks.
	 *
	 * Scenario:
	 *   Parent: visible to users, editable by editors, cascade enabled
	 *   Subpage: editable by reviewers only (no visibility restriction)
	 *
	 * Expected:
	 *   - Read: inherits parent's 'users' visibility via cascading → anonymous denied
	 *   - Edit: uses own 'reviewers' restriction → non-reviewer denied
	 */
	public function testIncompletePermissionsFallBackToCascading(): void {
		// Parent page with cascading permissions — both visibility and edit restrictions.
		$parentTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $parentTitle,
			'[[Visible to::users]] '
			. '[[Editable by::whitelist]][[Editable by group::editors]] '
			. '[[Cascade permissions to subpages::true]]'
		);

		// Subpage with only edit restrictions — no visibility annotation.
		$subTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '/Sub' );
		$this->createPage( $subTitle,
			'[[Editable by::whitelist]][[Editable by group::reviewers]] Subpage with only edit ACL.'
		);

		$anonUser = $this->getAnonUser();
		$regularUser = $this->getMutableTestUser()->getUser();
		$reviewerUser = $this->getMutableTestUser( [ 'reviewers' ] )->getUser();

		// Read: subpage has no ___VISIBLE → should cascade from parent → deny anonymous.
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$subTitle, $anonUser, 'read', $result
		);
		$this->assertFalse( $result,
			'Subpage with only edit ACL should inherit parent visibility (deny anonymous)'
		);

		// Read: registered user should be allowed via cascaded 'users' visibility.
		TestableSemanticACL::resetPermissionCache();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$subTitle, $regularUser, 'read', $result
		);
		$this->assertTrue( $result,
			'Subpage with only edit ACL should inherit parent visibility (allow registered)'
		);

		// Edit: subpage's own edit restriction (reviewers) should apply, not parent's (editors).
		TestableSemanticACL::resetPermissionCache();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$subTitle, $regularUser, 'edit', $result
		);
		$this->assertFalse( $result,
			'Regular user should not be able to edit (subpage requires reviewers group)'
		);

		// Edit: reviewer should be able to edit.
		TestableSemanticACL::resetPermissionCache();
		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$subTitle, $reviewerUser, 'edit', $result
		);
		$this->assertTrue( $result,
			'Reviewer should be able to edit (subpage editable by reviewers)'
		);
	}

	// --- Caching behaviour tests ---

	/**
	 * Whether the main-context OutputPage still allows client caching.
	 * SemanticACL::disableCaching() flips OutputPage::$mEnableClientCache,
	 * for which there is no public getter.
	 */
	private function clientCacheEnabled(): bool {
		$out = RequestContext::getMain()->getOutput();
		$ref = new \ReflectionProperty( $out, 'mEnableClientCache' );

		return $ref->getValue( $out );
	}

	/** Restore the cacheable baseline before exercising a permission check. */
	private function resetClientCache(): void {
		RequestContext::getMain()->getOutput()->enableClientCache();
	}

	/**
	 * A page without any ACL property renders identically for every user, so
	 * a permission check on it must NOT disable caching. This guards against
	 * the historic behaviour of disabling caching on every check — notably
	 * the image and template checks that run during every parse — which kept
	 * pretty much the whole wiki out of HTTP and parser caches.
	 */
	public function testCachingStaysEnabledOnPageWithoutAcl(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, 'A plain page without any ACL.' );

		$this->resetClientCache();
		$allowed = TestableSemanticACL::checkPermission( $title, 'read', $this->getAnonUser() );

		$this->assertTrue( $allowed );
		$this->assertTrue( $this->clientCacheEnabled(),
			'Permission check on a page without ACL should leave caching enabled' );
	}

	/**
	 * A page whose only ACL value is 'public' grants everyone by definition:
	 * the verdict cannot vary by user, so caching must stay fully enabled.
	 * Explicit [[Visible to::public]] annotations are common (e.g. on file
	 * pages cleared for public viewing), and every page embedding such a
	 * file would otherwise become uncacheable.
	 */
	public function testCachingStaysEnabledOnPublicAnnotatedPage(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::public]] Explicitly public.' );

		$user = $this->getMutableTestUser()->getUser();
		RequestContext::getMain()->setUser( $user );

		$this->resetClientCache();
		$allowed = TestableSemanticACL::checkPermission( $title, 'read', $user );

		$this->assertTrue( $allowed );
		$this->assertTrue( $this->clientCacheEnabled(),
			'A public-only ACL annotation must leave caching enabled' );
	}

	/**
	 * When 'public' is combined with a restrictive audience, the specifiers
	 * are ANDed and the verdict varies by user again — caching must be
	 * disabled.
	 */
	public function testCachingDisabledOnMixedPublicAndRestrictedPage(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::public]][[Visible to::users]] Mixed.' );

		$user = $this->getMutableTestUser()->getUser();
		RequestContext::getMain()->setUser( $user );

		$this->resetClientCache();
		TestableSemanticACL::checkPermission( $title, 'read', $user );

		$this->assertFalse( $this->clientCacheEnabled(),
			'public combined with a restrictive audience must disable caching' );
	}

	/**
	 * The HTTP/client cache only ever stores responses to anonymous
	 * sessionless requests, and the canonical anonymous rendering of an ACL
	 * page (here: the denial) is identical for every anonymous visitor — so
	 * a permission check for a plain anonymous request must leave the client
	 * cache enabled. (The parser cache is still invalidated; its sharing
	 * domain includes privileged users.)
	 */
	public function testClientCacheStaysEnabledForAnonOnAclPage(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::users]] Members only.' );

		RequestContext::getMain()->setUser( $this->getAnonUser() );

		$this->resetClientCache();
		$allowed = TestableSemanticACL::checkPermission( $title, 'read', $this->getAnonUser() );

		$this->assertFalse( $allowed );
		$this->assertTrue( $this->clientCacheEnabled(),
			'Canonical anonymous rendering of an ACL page should stay HTTP-cacheable' );
	}

	/**
	 * A registered user's rendering of an ACL page reflects their rights and
	 * must not be client-cacheable (defense in depth on top of core's
	 * session guards).
	 */
	public function testClientCacheDisabledForRegisteredUserOnAclPage(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::users]] Members only.' );

		$user = $this->getMutableTestUser()->getUser();
		RequestContext::getMain()->setUser( $user );

		$this->resetClientCache();
		$allowed = TestableSemanticACL::checkPermission( $title, 'read', $user );

		$this->assertTrue( $allowed );
		$this->assertFalse( $this->clientCacheEnabled(),
			'Registered user rendering of an ACL page must not be client-cacheable' );
	}

	/**
	 * Users exempted from ACLs (sacl-exempt) get access to protected pages
	 * without evaluation — but their privileged rendering must still not be
	 * cacheable, or it would leak to unprivileged users through a shared
	 * cache. Guards the ordering of the caching decision, which must happen
	 * before the exemption early-return.
	 */
	public function testCachingDisabledForExemptUserOnAclPage(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::users]] Members only.' );

		$user = $this->getMutableTestUser( [ 'sysop' ] )->getUser();
		RequestContext::getMain()->setUser( $user );

		$this->resetClientCache();
		$allowed = TestableSemanticACL::checkPermission( $title, 'read', $user );

		$this->assertTrue( $allowed );
		$this->assertFalse( $this->clientCacheEnabled(),
			'Exempt user rendering of an ACL page must not be cacheable' );
	}

	/**
	 * A registered user viewing a subpage without own ACL that inherits from
	 * a cascading parent gets a rights-dependent rendering, so the client
	 * cache must be disabled even though the subpage itself carries no ACL
	 * property.
	 */
	public function testCachingDisabledOnCascadeSubpage(): void {
		$parentTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $parentTitle,
			'[[Visible to::users]] [[Cascade permissions to subpages::true]] Parent.'
		);

		$subTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '/Sub' );
		$this->createPage( $subTitle, 'Subpage without own ACL.' );

		$user = $this->getMutableTestUser()->getUser();
		RequestContext::getMain()->setUser( $user );

		$this->resetClientCache();
		$allowed = TestableSemanticACL::checkPermission( $subTitle, 'read', $user );

		$this->assertTrue( $allowed, 'Registered user passes the users-only cascade' );
		$this->assertFalse( $this->clientCacheEnabled(),
			'Registered user rendering of a cascade-protected subpage must not be cacheable' );
	}

	/**
	 * An exempt user viewing a subpage protected only through a cascading
	 * parent is allowed by the sacl-exempt early-return, which fires BEFORE
	 * the recursive cascade lookup would get a chance to disable caching.
	 * Their privileged rendering must still not be cacheable: were such a
	 * subpage a transcluded template, its content would be baked into the
	 * host page's parser cache and leak to unprivileged users. Guards the
	 * up-front cascade check in the caching decision.
	 */
	public function testCachingDisabledForExemptUserOnCascadeSubpage(): void {
		$parentTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $parentTitle,
			'[[Visible to::whitelist]][[Visible to group::reviewers]] '
			. '[[Cascade permissions to subpages::true]] Parent.'
		);

		$subTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '/Sub' );
		$this->createPage( $subTitle, 'Subpage without own ACL.' );

		$user = $this->getMutableTestUser( [ 'sysop' ] )->getUser();
		RequestContext::getMain()->setUser( $user );

		$this->resetClientCache();
		$allowed = TestableSemanticACL::checkPermission( $subTitle, 'read', $user );

		$this->assertTrue( $allowed, 'Exempt user should be allowed through' );
		$this->assertFalse( $this->clientCacheEnabled(),
			'Exempt user rendering of a cascade-protected subpage must not be cacheable' );
	}

	/**
	 * An edit-permission check by a registered user on a page that only
	 * restricts visibility must still disable the client cache: editability
	 * falls back to visibility, so the verdict is user-dependent.
	 */
	public function testCachingDisabledOnEditCheckWithVisibilityFallback(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::users]] Members only.' );

		$user = $this->getMutableTestUser()->getUser();
		RequestContext::getMain()->setUser( $user );

		$this->resetClientCache();
		$allowed = TestableSemanticACL::checkPermission( $title, 'edit', $user );

		$this->assertTrue( $allowed );
		$this->assertFalse( $this->clientCacheEnabled(),
			'Edit check falling back to visibility ACL must disable client caching' );
	}

	/**
	 * A request carrying a private-link key must not be client-cacheable:
	 * the response would be stored under the keyed URL and keep serving the
	 * page after the key is rotated, since edits only purge canonical URLs.
	 */
	public function testCachingDisabledForKeyCarryingRequest(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::users]] Members only.' );

		RequestContext::getMain()->setRequest(
			new FauxRequest( [ 'semanticacl-key' => 'some_key_123' ] )
		);
		RequestContext::getMain()->setUser( $this->getAnonUser() );

		$this->resetClientCache();
		TestableSemanticACL::checkPermission( $title, 'read', $this->getAnonUser() );

		$this->assertFalse( $this->clientCacheEnabled(),
			'Key-carrying request must not be client-cacheable' );
	}

	/**
	 * A request from an ACL-whitelisted IP bypasses ACLs and may render
	 * protected content; it must never enter the shared HTTP cache.
	 */
	public function testCachingDisabledForWhitelistedIp(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title, '[[Visible to::users]] Members only.' );

		// Same setup as testIpWhitelistBypassesAcl: explicit request IP via
		// reflection, whitelist set through the global (overrideConfigValue()
		// resets services, which breaks SMW indexing mid-test).
		$request = new FauxRequest();
		$ipRef = new \ReflectionProperty( \MediaWiki\Request\WebRequest::class, 'ip' );
		$ipRef->setValue( $request, '192.168.1.100' );
		RequestContext::getMain()->setRequest( $request );
		RequestContext::getMain()->setUser( $this->getAnonUser() );

		$GLOBALS['wgSemanticACLWhitelistIPs'] = [ '192.168.1.100' ];

		$this->resetClientCache();
		$allowed = TestableSemanticACL::checkPermission( $title, 'read', $this->getAnonUser() );

		$this->assertTrue( $allowed, 'Whitelisted IP should be allowed through' );
		$this->assertFalse( $this->clientCacheEnabled(),
			'Whitelisted-IP rendering must not enter the shared HTTP cache' );
	}

	// --- Robustness tests ---

	/**
	 * A malformed 'Visible to user' annotation value (one that is not a valid
	 * title) must not fatal the page view: Title::newFromDBkey() returns null
	 * for it, which used to be passed unchecked to Title::equals().
	 * The page must simply deny access to users not otherwise whitelisted.
	 */
	public function testMalformedUserWhitelistValueDoesNotFatal(): void {
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title,
			'[[Visible to::whitelist]][[Visible to user::{x}]] Restricted.'
		);

		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$title, $this->getAnonUser(), 'read', $result
		);

		$this->assertFalse( $result,
			'Malformed whitelist value should deny gracefully, not fatal' );
	}

	/**
	 * With private links disabled, the parser function must return the
	 * "disabled" notice — not a URL embedding the notice as a key, which is
	 * what the notice text falling through the key-length check produced.
	 */
	public function testPrivateLinkFunctionReturnsNoticeWhenDisabled(): void {
		$this->overrideConfigValue( 'SemanticACLEnablePrivateLinks', false );

		$parser = $this->getServiceContainer()->getParserFactory()->create();
		$output = TestableSemanticACL::getPrivateLink( $parser, 'long_enough_key_123' );

		$this->assertSame(
			wfMessage( 'sacl-private-links-disabled' )->text(),
			$output
		);
		$this->assertStringNotContainsString( SemanticACL::URL_ARG_NAME, $output );
	}

	/**
	 * A private-link key left over from an earlier parse in the same request
	 * (another page's {{#SEMANTICACL_PRIVATE_LINK:}} call) must not grant
	 * access to a different page that declares 'Visible to = key' but defines
	 * no key of its own.
	 */
	public function testStaleKeyFromOtherPageDoesNotGrantAccess(): void {
		$leftoverKey = 'leftover_key_123';

		// Simulate an earlier parse setting the static key.
		$otherTitle = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ . '_Other' );
		$parser = $this->getServiceContainer()->getParserFactory()->create();
		$parser->startExternalParse( $otherTitle, \ParserOptions::newFromAnon(), \Parser::OT_HTML );
		TestableSemanticACL::getPrivateLink( $parser, $leftoverKey );

		// Page declaring the 'key' audience without defining a key.
		$title = Title::newFromText( 'SemanticACLTest_' . __FUNCTION__ );
		$this->createPage( $title,
			'[[Visible to::users]][[Visible to::key]] No key defined here.'
		);

		$request = new FauxRequest( [ 'semanticacl-key' => $leftoverKey ] );
		RequestContext::getMain()->setRequest( $request );
		RequestContext::getMain()->setUser( $this->getAnonUser() );

		$result = true;
		TestableSemanticACL::onGetUserPermissionsErrors(
			$title, $this->getAnonUser(), 'read', $result
		);

		$this->assertFalse( $result,
			'A key defined by another page must not grant access to this one' );
	}

	/**
	 * An invalid file name reaching onBadImage() must not fatal (the title
	 * fails to parse); MediaWiki's own handling takes over.
	 */
	public function testBadImageWithInvalidNameDoesNotFatal(): void {
		$bad = false;
		$hookResult = TestableSemanticACL::onBadImage( '<invalid[name>', $bad );

		$this->assertTrue( $hookResult );
		$this->assertFalse( $bad );
	}

	/**
	 * The API titles the entries about a page of a namespace that does not
	 * exist any more (of an extension since removed) Special:Badtitle/…:
	 * nothing restricts such a page, its entries must be kept.
	 */
	public function testApiKeepsEntriesAboutPagesOfUnknownNamespace(): void {
		$target = Title::makeTitle( 5550, 'SemanticACLTest_' . __FUNCTION__ );
		$this->addLogEntry( 'delete', 'delete', $target, 'Unknown namespace reason' );

		$users = [ 'anonymous user' => $this->getAnonUser(), 'sysop' => $this->getTestSysop()->getUser() ];
		foreach ( $users as $name => $user ) {
			$data = $this->runApiRequest( [
				'action' => 'query', 'list' => 'logevents', 'leprop' => 'title|type|comment', 'lelimit' => 50,
			], $user );
			$this->assertStringContainsString( 'Unknown namespace reason', json_encode( $data ), $name );
		}
	}

	// --- Special:EditTags tests ---

	/**
	 * Special:EditTags lists the revisions or the log entries whose ids it
	 * is given, with the title of their page and their summary or reason, to
	 * any user allowed to change tags, without checking the right to read
	 * the page: it must be refused for a page the user cannot read.
	 */
	public function testEditTagsRefusedForRestrictedPage(): void {
		$hooks = json_decode( file_get_contents( __DIR__ . '/../../../extension.json' ), true )['Hooks'];
		$this->assertSame(
			SemanticACL::class . '::onSpecialPageBeforeExecute',
			$hooks['SpecialPageBeforeExecute'] ?? null,
			'The hook is registered'
		);
		// Only the hook of SemanticACL: the wiki may restrict special pages on its own.
		$this->setTemporaryHook( 'SpecialPageBeforeExecute', SemanticACL::class . '::onSpecialPageBeforeExecute' );

		$prefix = 'SemanticACLTest_' . __FUNCTION__;
		$publicTitle = Title::newFromText( $prefix . '_Public' );
		$restrictedTitle = Title::newFromText( $prefix . '_Restricted' );
		$this->createPage( $publicTitle, 'Public content.', 'Public summary' );
		$this->createPage(
			$restrictedTitle, '[[Visible to::whitelist]] [[Visible to group::sysop]] Secret content.', 'Secret summary'
		);
		$this->addLogEntry( 'delete', 'delete', $publicTitle, 'Public reason' );
		$this->addLogEntry( 'delete', 'delete', $restrictedTitle, 'Secret reason' );
		$logId = fn ( Title $title ) => (int)$this->getDb()->newSelectQueryBuilder()
			->select( 'MAX(log_id)' )->from( 'logging' )
			->where( [ 'log_namespace' => $title->getNamespace(), 'log_title' => $title->getDBkey() ] )
			->caller( __METHOD__ )->fetchField();
		$publicRevision = $publicTitle->getLatestRevID( \Wikimedia\Rdbms\IDBAccessObject::READ_LATEST );
		$restrictedRevision = $restrictedTitle->getLatestRevID( \Wikimedia\Rdbms\IDBAccessObject::READ_LATEST );

		// A registered user, allowed to change tags but not to read the restricted page.
		$user = $this->getTestUser()->getUser();
		$sysop = $this->getTestSysop()->getUser();
		$render = function ( array $params, $viewer ): ?string {
			try {
				return $this->renderSpecialPage( 'EditTags', null, $viewer, $params, true );
			} catch ( PermissionsError $e ) {
				return null;
			}
		};

		$this->assertStringContainsString(
			'Public summary', (string)$render( [ 'type' => 'revision', 'ids' => $publicRevision ], $user )
		);
		$this->assertNull( $render( [ 'type' => 'revision', 'ids' => $restrictedRevision ], $user ), 'A revision' );
		$this->assertNull(
			$render( [ 'ids' => "$publicRevision,$restrictedRevision" ], $user ), 'Several revisions, the type left out'
		);
		$this->assertNull(
			$render( [ 'type' => 'revision', 'ids' => [ $restrictedRevision => 1 ] ], $user ),
			'Revisions given as an array'
		);
		$this->assertNull(
			$render( [ 'type' => 'revision', 'ids' => $restrictedRevision . 'x' ], $user ),
			'An id followed by something'
		);
		$this->assertStringContainsString(
			'Secret summary', (string)$render( [ 'type' => 'revision', 'ids' => $restrictedRevision ], $sysop )
		);

		$this->assertStringContainsString(
			'Public reason', (string)$render( [ 'type' => 'logging', 'ids' => $logId( $publicTitle ) ], $user )
		);
		foreach ( [ 'logging', 'logentry' ] as $type ) {
			$this->assertNull( $render( [ 'type' => $type, 'ids' => $logId( $restrictedTitle ) ], $user ), $type );
		}
	}

	// --- REST API (rest.php) tests ---

	/**
	 * Execute a request of the REST API as a user, as rest.php would.
	 *
	 * @param array $params Parameters of the RequestData constructor, "path"
	 *   standing for the URI, relative to the root of the REST API.
	 * @param \MediaWiki\User\User $user
	 * @return array Status and body of the response.
	 */
	private function runRestRequest( array $params, $user ): array {
		// The path is given relative to the root of the REST API.
		$params['uri'] = new \GuzzleHttp\Psr7\Uri(
			$this->getServiceContainer()->getMainConfig()->get( 'RestPath' ) . $params['path']
		);
		unset( $params['path'] );
		$request = new \MediaWiki\Rest\RequestData( $params );

		// Only the hook of SemanticACL: the wiki may restrict rest.php on its own.
		$this->setTemporaryHook( 'RestCheckCanExecute', SemanticACL::class . '::onRestCheckCanExecute' );

		$context = RequestContext::getMain();
		$context->setUser( $user );
		$responseFactory = new \MediaWiki\Rest\ResponseFactory( [] );
		$router = \MediaWiki\Rest\EntryPoint::createRouter(
			$this->getServiceContainer(),
			$context,
			$request,
			$responseFactory,
			new \MediaWiki\Rest\CorsUtils(
				new \MediaWiki\Config\ServiceOptions(
					\MediaWiki\Rest\CorsUtils::CONSTRUCTOR_OPTIONS,
					$this->getServiceContainer()->getMainConfig()
				),
				$responseFactory,
				$user
			)
		);
		TestableSemanticACL::resetPermissionCache();
		$response = $router->execute( $request );

		return [ $response->getStatusCode(), (string)$response->getBody() ];
	}

	/**
	 * The legacy routes of Parsoid (/{domain}/v3/...) check no right: they
	 * must not serve a restricted page, named by its title or by the id of
	 * one of its revisions, given in the path or in the body, whatever the
	 * title given with it.
	 */
	public function testRestLegacyParsoidRoutesRefuseRestrictedPage(): void {
		// The requests are run with this hook only, see runRestRequest().
		$extension = json_decode( file_get_contents( __DIR__ . '/../../../extension.json' ), true );
		$this->assertSame(
			'MediaWiki\\Extension\\SemanticACL\\SemanticACL::onRestCheckCanExecute',
			$extension['Hooks']['RestCheckCanExecute'] ?? null
		);

		$this->overrideConfigValue( 'RestAPIAdditionalRouteFiles', [
			MW_INSTALL_PATH . '/vendor/wikimedia/parsoid/extension/restRoutes.json',
		] );
		$domain = parse_url( $this->getServiceContainer()->getMainConfig()->get( 'Server' ), PHP_URL_HOST );
		[ $publicTitle, $restrictedTitle ] = $this->createPublicAndRestrictedPages( __FUNCTION__ );
		$restrictedRevision = $restrictedTitle->getLatestRevID();
		$public = rawurlencode( $publicTitle->getPrefixedDBkey() );
		$restricted = rawurlencode( $restrictedTitle->getPrefixedDBkey() );
		$anon = $this->getAnonUser();

		$this->enableBaseClassAcl();
		try {
			[ $status, $body ] = $this->runRestRequest(
				[ 'path' => "/$domain/v3/page/wikitext/$public" ], $anon );
			$this->assertSame( 200, $status, 'A public page is served' );
			$this->assertStringContainsString( 'Public content.', $body );

			$requests = [
				'title in the path' => [ 'path' => "/$domain/v3/page/wikitext/$restricted" ],
				'revision in the path' => [ 'path' => "/$domain/v3/page/wikitext/$public/$restrictedRevision" ],
				'revision in the path with trailing text' => [
					'path' => "/$domain/v3/page/html/$public/{$restrictedRevision}x",
				],
				'revision in the body' => [
					'path' => "/$domain/v3/transform/wikitext/to/html/$public",
					'method' => 'POST',
					'headers' => [ 'Content-Type' => 'application/json' ],
					'bodyContents' => json_encode( [ 'original' => [ 'revid' => $restrictedRevision ] ] ),
				],
				'title in the body' => [
					'path' => "/$domain/v3/transform/wikitext/to/html",
					'method' => 'POST',
					// Without wikitext, the current one of the page is converted.
					'postParams' => [ 'original' => [ 'title' => $restrictedTitle->getPrefixedText() ] ],
					'headers' => [ 'Content-Type' => 'application/x-www-form-urlencoded' ],
				],
			];
			foreach ( $requests as $name => $params ) {
				[ $status, $body ] = $this->runRestRequest( $params, $anon );
				$this->assertSame( 403, $status, "Refused: $name" );
				$this->assertStringNotContainsString( 'Members only', $body, $name );
			}

			[ $status, $body ] = $this->runRestRequest(
				[ 'path' => "/$domain/v3/page/wikitext/$restricted" ],
				$this->getMutableTestUser()->getUser()
			);
			$this->assertSame( 200, $status, 'A registered user reads the page' );
			$this->assertStringContainsString( 'Members only', $body );
		} finally {
			$this->disableBaseClassAcl();
		}
	}

	/**
	 * The routes of MediaWiki check the right to read the page themselves;
	 * the hook must not refuse what they serve to a user allowed to read it,
	 * nor the routes naming no page.
	 */
	public function testRestCoreRoutesStillServed(): void {
		[ $publicTitle, $restrictedTitle ] = $this->createPublicAndRestrictedPages( __FUNCTION__ );
		$public = rawurlencode( $publicTitle->getPrefixedDBkey() );
		$restricted = rawurlencode( $restrictedTitle->getPrefixedDBkey() );

		$this->enableBaseClassAcl();
		try {
			[ $status ] = $this->runRestRequest( [ 'path' => "/v1/page/$public" ], $this->getAnonUser() );
			$this->assertSame( 200, $status );
			[ $status ] = $this->runRestRequest( [ 'path' => "/v1/page/$restricted" ], $this->getAnonUser() );
			$this->assertSame( 403, $status );
			[ $status ] = $this->runRestRequest(
				[ 'path' => "/v1/page/$restricted" ], $this->getMutableTestUser()->getUser() );
			$this->assertSame( 200, $status );
			[ $status ] = $this->runRestRequest(
				[ 'path' => '/v1/search/page', 'queryParams' => [ 'q' => 'x' ] ], $this->getAnonUser() );
			$this->assertSame( 200, $status );
		} finally {
			$this->disableBaseClassAcl();
		}
	}
}
