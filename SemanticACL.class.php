<?php
/**
 * SemanticACL extension - Allows per-page read and edit restrictions to be set with properties.
 *
 * @link https://www.mediawiki.org/wiki/Extension:SemanticACL Documentation
 *
 * @file SemanticACL.class.php
 * @ingroup Extensions
 * @defgroup SemanticACL
 * @package MediaWiki
 * @author Werdna (Andrew Garrett)
 * @author Tinss (Antoine Mercier-Linteau)
 * @copyright (C) 2011 Werdna
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\SemanticACL;

use Article;
use LogicException;
use MediaWiki\Api\ApiQuery;
use MediaWiki\Api\ApiResult;
use MediaWiki\Content\TextContent;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\RequestContext;
use MediaWiki\Exception\PermissionsError;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\PageIdentity;
use MediaWiki\Parser\Parser;
use MediaWiki\Permissions\PermissionStatus;
use MediaWiki\Rest\Handler\ParsoidHandler;
use MediaWiki\Rest\LocalizedHttpException;
use MediaWiki\Revision\MutableRevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use SMW\DataItems\Blob;
use SMW\DIProperty;
use SMW\DIWikiPage;
use SMW\Query\QueryResult;
use SMW\Store;
use SMW\StoreFactory;
use Wikimedia\Message\MessageValue;

/**
 * SemanticACL extension main class.
 */
class SemanticACL {
	/** The minimum key length for private link access. */
	public const MIN_KEY_LENGTH = 6;

	/** The name of URL argument for private link access. */
	public const URL_ARG_NAME = 'semanticacl-key';

	/**
	 * When true, the CLI mode bypass in hasPermission() is skipped.
	 * Intended for use in integration tests, where MW_ENTRY_POINT is always 'cli'.
	 */
	protected static bool $ignoreCliMode = false;

	/**
	 * Enforce ACLs in command line mode, where they are skipped by default.
	 *
	 * Maintenance scripts that publish content on behalf of other users (for
	 * example a sitemap generator checking what anonymous users can read) must
	 * call this, otherwise every permission check succeeds.
	 *
	 * @param bool $enforce
	 */
	public static function enforceInCliMode( bool $enforce ): void {
		static::$ignoreCliMode = $enforce;
	}

	/**
	 * When true, cascading permission lookups are suppressed.
	 * Used as a recursion guard in hasPermission(). The verdicts made
	 * meanwhile are only valid within the lookup: they are cached apart.
	 */
	private static bool $inCascadingLookup = false;

	/**
	 * When true, the restrictions of a deleted page are being read from its
	 * last deleted revision, see getDeletedPageAclValues().
	 */
	private static bool $inDeletedPageLookup = false;

	/** How long the restrictions read from a deleted revision are cached. */
	private const DELETED_PAGE_ACL_TTL = 86400;

	/** The keys telling an entry of the API is about a change to a page. */
	private const API_CHANGE_KEYS = [
		'rcid' => true, 'logid' => true, 'revid' => true, 'old_revid' => true, 'timestamp' => true,
		'comment' => true, 'parsedcomment' => true, 'logtype' => true, 'type' => true,
	];

	/** How many moves and redirects are followed from a former title. */
	private const MAX_MOVES_FOLLOWED = 5;

	/** The properties read from a deleted revision. */
	private const ACL_PROPERTIES = [
		'___VISIBLE', '___VISIBLE_WL_GROUP', '___VISIBLE_WL_USER',
		'___EDITABLE', '___EDITABLE_WL_GROUP', '___EDITABLE_WL_USER',
		'___CASCADE_PERMISSIONS',
	];

	/**
	 * Initialize SMW properties.
	 *
	 * @param \SMW\PropertyRegistry $propertyRegistry
	 * @return bool
	 */
	public static function onSMWPropertyinitProperties( $propertyRegistry ) {
		// VISIBLE
		$propertyRegistry->registerProperty( '___VISIBLE', '_txt', 'Visible to' );
		$propertyRegistry->registerPropertyDescriptionByMsgKey( '___VISIBLE', 'sacl-property-visibility' );

		$propertyRegistry->registerProperty( '___VISIBLE_WL_GROUP', '_txt', 'Visible to group' );
		$propertyRegistry->registerPropertyDescriptionByMsgKey(
			'___VISIBLE_WL_GROUP', 'sacl-property-visibility-wl-group'
		);

		$propertyRegistry->registerProperty( '___VISIBLE_WL_USER', '_txt', 'Visible to user' );
		$propertyRegistry->registerPropertyDescriptionByMsgKey(
			'___VISIBLE_WL_USER', 'sacl-property-visibility-wl-user'
		);

		// EDITABLE
		$propertyRegistry->registerProperty( '___EDITABLE', '_txt', 'Editable by' );
		$propertyRegistry->registerPropertyDescriptionByMsgKey(
			'___EDITABLE', 'sacl-property-Editable'
		);

		$propertyRegistry->registerProperty( '___EDITABLE_WL_GROUP', '_txt', 'Editable by group' );
		$propertyRegistry->registerPropertyDescriptionByMsgKey(
			'___EDITABLE_WL_GROUP', 'sacl-property-editable-wl-group'
		);

		$propertyRegistry->registerProperty( '___EDITABLE_WL_USER', '_txt', 'Editable by user' );
		$propertyRegistry->registerPropertyDescriptionByMsgKey(
			'___EDITABLE_WL_USER', 'sacl-property-editable-wl-user'
		);

		$config = MediaWikiServices::getInstance()->getMainConfig();

		if ( $config->get( 'SemanticACLEnableCascadingACL' ) ) {
			// CASCADE
			$propertyRegistry->registerProperty(
				'___CASCADE_PERMISSIONS', '_boo', 'Cascade permissions to subpages'
			);
			$propertyRegistry->registerPropertyDescriptionByMsgKey(
				'___CASCADE_PERMISSIONS', 'sacl-property-cascade-permissions'
			);
		}

		return true;
	}

	/**
	 * Filter results out of queries the current user is not supposed to see.
	 */
	public static function onSMWStoreAfterQueryResultLookupComplete( Store $store, QueryResult &$queryResult ) {
		/* NOTE: this filtering does not work with count queries. To do filtering on count queries, we would
		 * have to use SMW::Store::BeforeQueryResultLookupComplete to add conditions on ACL properties.
		 * However, doing that would make it extremely difficult to tweak caching on results.
		 */

		$filtered = [];
		// Whether the result list was changed.
		$changed = false;
		$user = RequestContext::getMain()->getUser();

		foreach ( $queryResult->getResults() as $result ) {
			$title = $result->getTitle();
			if ( !$title instanceof Title ) {
				// T296559
				continue;
			}

			$accessible = true;

			/* Check if the current user has permission to view that item.
			 * hasPermission() disables caching of the embedding page whenever
			 * the verdict can vary by viewer (a whitelisted viewer sees the
			 * row, others do not). That covers restrictions the result
			 * carries itself as well as inherited ones — a subpage under a
			 * cascading parent, a talk page following its subject — which
			 * leave no ___VISIBLE value on the result. Only ___VISIBLE
			 * matters for a 'read' check; an edit restriction (___EDITABLE)
			 * never changes what a reader sees in a query result, so it does
			 * not disable caching of the embedding page.
			 */
			if ( !static::hasPermission( $title, 'read', $user, true ) ) {
				// That item is not always visible, disable caching.
				static::disableCaching();
				$accessible = false;
			} elseif ( $title->getNamespace() === NS_FILE && !static::fileHasRequiredCategory( $title ) ) {
				// That item is not always visible, disable caching.
				static::disableCaching();
				$accessible = false;
			}

			if ( $accessible ) {
				$filtered[] = $result;
			} else {
				// Skip that item.
				$changed = true;
			}
		}

		if ( !$changed ) {
			// No changes to the query results.
			return;
		}

		// Build a new query result object
		$queryResult = new QueryResult(
			$queryResult->getPrintRequests(),
			$queryResult->getQuery(),
			$filtered,
			$store,
			$queryResult->hasFurtherResults()
		);
	}

	/**
	 * When checking against the bad image list.
	 * Change $bad and return false to override.
	 * If an image is "bad", it is not rendered inline in wiki pages or galleries in category pages.
	 *
	 * @param string $name image name being checked
	 * @param bool &$bad Whether or not the image is "bad"
	 * @return bool false if the image is bad
	 */
	public static function onBadImage( $name, &$bad ) {
		// Also works with galleries and categories.
		$title = Title::newFromText( $name, NS_FILE );

		if ( !$title ) {
			// Invalid file name; let MediaWiki handle it.
			return true;
		}

		$user = RequestContext::getMain()->getUser();

		if ( !static::fileHasRequiredCategory( $title ) && !$user->isAllowed( 'view-non-categorized-media' ) ) {
			static::disableCaching();
			$bad = true;
			return false;
		}

		if ( static::hasPermission( $title, 'read', $user, true ) ) {
			// The user is allowed to view that file.
			return true;
		}

		static::disableCaching();

		$bad = true;
		return false;
	}

	/**
	 * This hook is called before a template is fetched by Parser.
	 *
	 * @param ?LinkTarget $contextTitle The top-level page title, if any
	 * @param LinkTarget $title The template link (from the literal wikitext)
	 * @param bool &$skip Skip this template and link it?
	 * @param ?RevisionRecord &$revRecord The desired revision record
	 * @return bool|void True or no return value to continue or false to abort
	 */
	public static function onBeforeParserFetchTemplateRevisionRecord( $contextTitle, $title, &$skip, &$revRecord ) {
		if ( self::$inDeletedPageLookup ) {
			// Every template counts, see getDeletedPageAclValues().
			return true;
		}

		$user = RequestContext::getMain()->getUser();
		if ( static::hasPermission( $title, 'read', $user, true ) ) {
			// User is allowed to view that template.
			return true;
		}

		// Display error text instead of template.
		if ( $user->isAnon() ) {
			$msgKey = 'sacl-template-render-denied-anonymous';
		} else {
			$msgKey = 'sacl-template-render-denied-registered';
		}

		// Fetch the RevisionRecord for the replacement messages (used as a template).
		// Use a placeholder so the wikitext message (which may contain [[links]]) is embedded
		// inside the error box div without being pre-rendered to HTML (which would strip <a> tags).
		$placeholder = 'SEMACL_MSG';
		$wikitext = str_replace(
				$placeholder, wfMessage( $msgKey )->plain(), Html::errorBox( $placeholder )
			);
		$revRecord = new MutableRevisionRecord(
				Title::newFromText( $msgKey, NS_MEDIAWIKI )
			);
		$revRecord->setContent( SlotRecord::MAIN, new WikitextContent( $wikitext ) );

		return true;
	}

	/**
	 * The callback that fetched current revisions before this extension took
	 * over, see onParserOptionsRegister().
	 *
	 * @var callable|null
	 */
	private static $_revisionRecordCallback = null;

	/**
	 * Route the parser's current revision lookups through the ACLs.
	 *
	 * BeforeParserFetchTemplateRevisionRecord only covers transclusions.
	 * Anything else reading another page during a parse goes straight to
	 * Parser::fetchCurrentRevisionRecordOfTitle(): Scribunto's
	 * mw.title:getContent(), but also {{PAGESIZE:}}, {{REVISIONUSER:}} and
	 * the like. Replacing the default callback covers all of them.
	 *
	 * @param array &$defaults Default values of the parser options
	 * @param array &$inCacheKey Options fragmenting the parser cache
	 * @param array &$lazyLoad Lazy-initialized options
	 */
	public static function onParserOptionsRegister( &$defaults, &$inCacheKey, &$lazyLoad ) {
		// Keep the previous callback so it still does the actual fetching.
		self::$_revisionRecordCallback = $defaults['currentRevisionRecordCallback']
			?? [ Parser::class, 'statelessFetchRevisionRecord' ];
		$defaults['currentRevisionRecordCallback'] = [ self::class, 'fetchCurrentRevisionRecord' ];
	}

	/**
	 * Fetch the current revision of a page for the parser, unless the current
	 * user is not allowed to read that page.
	 *
	 * @param \MediaWiki\Linker\LinkTarget|\MediaWiki\Page\PageIdentity $link The page to fetch
	 * @param Parser|null $parser The parser doing the fetching, if any
	 * @return \MediaWiki\Revision\RevisionRecord|false False if missing or not readable
	 */
	public static function fetchCurrentRevisionRecord( $link, $parser = null ) {
		if ( $link instanceof Title ) {
			$title = $link;
		} elseif ( $link instanceof PageIdentity ) {
			$title = Title::newFromPageIdentity( $link );
		} else {
			$title = Title::newFromLinkTarget( $link );
		}

		$callback = self::$_revisionRecordCallback ?? [ Parser::class, 'statelessFetchRevisionRecord' ];

		if ( self::$inDeletedPageLookup ) {
			/* Every template counts, whoever is asking, and one deleted
			 * since (often along with the pages that used it) is read from
			 * its last deleted revision, see getDeletedPageAclValues(). */
			return $callback( $link, $parser ) ?: static::getDeletedPageAsRevision( $title );
		}

		$user = RequestContext::getMain()->getUser();
		if ( !static::hasPermission( $title, 'read', $user, true ) ) {
			// Same as a missing page.
			return false;
		}

		return $callback( $link, $parser );
	}

	/**
	 * To interrupt/advise the "user can do X to Y article" check.
	 *
	 * @param Title $title Title object being checked against
	 * @param \MediaWiki\User\User $user Current user object
	 * @param string $action Action being checked
	 * @param array|string|bool &$result User permissions error to add.
	 *   If none, return true. Can be a single error message key (string),
	 *   or an array of error message keys when multiple messages are needed.
	 * @return bool False to abort execution of any other function in this hook, true to allow
	 *   execution of other functions in this hook
	 */
	public static function onGetUserPermissionsErrors( $title, $user, $action, &$result ) {
		// This hook is also triggered when displaying search results.
		/* The restrictions of a deleted page are not applied to its title:
		 * nothing of the page is left there but the lines of its deletion
		 * log, hidden by onLogEventsListLineEnding(), and the title can be
		 * created again by anyone allowed to create pages. */
		if ( !static::hasPermission( $title, $action, $user, false, false ) ) {
			$result = false;
			return false;
		}
		return true;
	}

	/**
	 * Remove the pages the current user cannot read from the results of the
	 * API modules returning data about pages other than their content.
	 *
	 * Core only checks the read permission in the modules returning page
	 * content (prop=revisions, action=parse…). The other modules read their
	 * tables directly: lists and generators enumerated restricted pages,
	 * and the prop modules returned their page properties (including the
	 * description stored by Description2), categories, links, templates…
	 *
	 * @param \MediaWiki\Api\ApiBase $module
	 */
	public static function onAPIAfterExecute( $module ) {
		if ( $module instanceof ApiQuery ) {
			static::filterApiQueryResult( $module );
		} elseif ( $module->getModuleName() === 'smwbrowse' ) {
			static::filterSmwBrowseResult( $module );
		} elseif ( $module->getModuleName() === 'feedrecentchanges' ) {
			static::filterApiFeedResult( $module );
		}
	}

	/**
	 * Remove from the feed of Special:RecentChanges and
	 * Special:RecentChangesLinked (action=feedrecentchanges, which their
	 * ?feed= URLs redirect to) the items about pages the user cannot read.
	 *
	 * MediaWiki leaves out the diff of such a page, but not its title and the
	 * summary of the edit. The items are built from the rows of the special
	 * page without any hook, so they are filtered here, on their title, which
	 * is the page of the change, and for a log entry on the pages the entry
	 * names (see canReadFeedItem()).
	 *
	 * The classes printing the feeds (see onRegistration()) leave these
	 * items out too; this filter does not depend on the wiki leaving those
	 * classes to SemanticACL. The feeds of the watchlist and of the
	 * contributions need no filtering here: action=feedwatchlist is built
	 * from list=watchlist, filtered by filterApiQueryResult(), and
	 * action=feedcontributions by onApiFeedContributions__feedItem().
	 *
	 * @param \MediaWiki\Api\ApiBase $module
	 */
	protected static function filterApiFeedResult( $module ) {
		$result = $module->getResult();
		$items = $result->getResultData( [ '_feeditems' ] );
		if ( !is_array( $items ) ) {
			return;
		}

		$user = $module->getUser();
		$kept = array_values( array_filter( $items, static function ( $item ) use ( $user ) {
			return $item instanceof \MediaWiki\Feed\FeedItem && static::canReadFeedItem( $item, $user );
		} ) );

		if ( count( $kept ) !== count( $items ) ) {
			$result->addValue( null, '_feeditems', $kept, ApiResult::OVERRIDE | ApiResult::NO_VALIDATE );
		}
	}

	/**
	 * Remove unreadable pages from the result of action=query.
	 *
	 * Wherever they appear (page set, lists, links of another page,
	 * redirects…), entries about a page the user cannot read are dropped,
	 * as if the page was not there. A title explicitly asked for with the
	 * titles parameter is kept, stripped of everything but what was given by
	 * the requester, with a warning: the page itself answers with a
	 * permission error anyway, and a silent removal would only confuse.
	 *
	 * @param ApiQuery $module
	 */
	protected static function filterApiQueryResult( ApiQuery $module ) {
		$result = $module->getResult();
		$query = $result->getResultData( [ 'query' ] );
		if ( !is_array( $query ) ) {
			return;
		}

		$user = $module->getUser();
		$decisions = [];
		$readable = static function ( ?Title $title ) use ( $user, &$decisions ) {
			if ( !$title || $title->isExternal() || $title->getNamespace() < 0 ) {
				return true;
			}
			$key = $title->getPrefixedDBkey();
			$decisions[$key] ??= static::hasPermission( $title, 'read', $user, false );
			return $decisions[$key];
		};
		// For the entries about a change, see canReadChangedPage().
		$changedDecisions = [];
		$changedReadable = static function ( ?Title $title ) use ( $user, $readable, &$changedDecisions ) {
			if ( !$readable( $title ) ) {
				return false;
			}
			if ( !$title || $title->isExternal() || $title->getNamespace() < 0 ) {
				return true;
			}
			$key = $title->getPrefixedDBkey();
			$changedDecisions[$key] ??= static::canReadChangedPage( $title, $user );
			return $changedDecisions[$key];
		};
		$exempt = $user->isAllowed( 'sacl-exempt' );
		$pageTitles = [];

		$requested = [];
		foreach ( explode( '|', $module->getRequest()->getVal( 'titles', '' ) ) as $text ) {
			$title = Title::newFromText( $text );
			if ( $title ) {
				$requested[$title->getPrefixedDBkey()] = true;
			}
		}

		$denied = [];
		$filter = static function ( array $node, bool $isPageSet ) use (
			&$filter, &$denied, &$pageTitles, $readable, $changedReadable, $requested, $exempt
		) {
			$wasList = array_is_list( array_filter( $node, static fn ( $key ) => !ApiResult::isMetadataKey( $key ), ARRAY_FILTER_USE_KEY ) );
			$removed = false;

			foreach ( $node as $key => $value ) {
				if ( !is_array( $value ) || ApiResult::isMetadataKey( $key ) ) {
					continue;
				}

				// Find the pages this entry is about.
				$titles = [];
				if ( isset( $value['title'] ) && is_string( $value['title'] ) ) {
					$titles[] = Title::newFromText( $value['title'] );
				} elseif ( isset( $value['pageid'] ) && is_int( $value['pageid'] ) && $value['pageid'] > 0 ) {
					$titles[] = Title::newFromID( $value['pageid'] );
				} elseif ( isset( $value['from'] ) && isset( $value['to'] ) && is_string( $value['from'] ) && is_string( $value['to'] ) ) {
					// Redirects and title normalizations.
					$titles[] = Title::newFromText( $value['from'] );
					$titles[] = Title::newFromText( $value['to'] );
				}
				// The other pages a log entry names, such as the page another
				// one was moved to: "params" in list=logevents, "logparams" in
				// list=recentchanges and list=watchlist.
				foreach ( [ 'params', 'logparams' ] as $parametersKey ) {
					if ( isset( $value[$parametersKey] ) && is_array( $value[$parametersKey] ) ) {
						foreach ( static::getLogParameterTitles( $value[$parametersKey] ) as $title ) {
							if ( $title ) {
								$titles[] = $title;
							}
						}
					}
				}

				/* An entry about a change (list=recentchanges, list=watchlist,
				 * list=logevents, list=usercontribs…) keeps the title the
				 * page had then: the page may have been moved since. */
				$isChange = !$isPageSet && (bool)array_intersect_key( $value, self::API_CHANGE_KEYS );
				// Whether the entry is about a page that cannot be told.
				$unknownPage = false;
				if ( $isChange && isset( $value['title'] ) && isset( $value['pageid'] ) &&
					is_int( $value['pageid'] ) && $value['pageid'] > 0
				) {
					/* The page itself, wherever it is now. For a change of
					 * category membership the title is the category, and
					 * this the page added to it or removed from it, which
					 * the comment names. */
					$pageTitles[$value['pageid']] ??= Title::newFromID( $value['pageid'] );
					$titles[] = $pageTitles[$value['pageid']];
				} elseif ( ( $value['type'] ?? null ) === 'categorize' && !$exempt &&
					( isset( $value['comment'] ) || isset( $value['parsedcomment'] ) )
				) {
					// The page the comment names cannot be told: fail closed.
					$unknownPage = true;
				}
				$check = $isChange ? $changedReadable : $readable;

				$unreadable = null;
				foreach ( $titles as $title ) {
					if ( !$check( $title ) ) {
						$unreadable = $title;
						break;
					}
				}

				if ( !$unreadable && !$unknownPage ) {
					$node[$key] = $filter( $value, $key === 'pages' );
				} elseif ( $unreadable && $isPageSet && isset( $requested[$unreadable->getPrefixedDBkey()] ) ) {
					$node[$key] = array_filter(
						$value,
						static fn ( $name ) => in_array( $name, [ 'pageid', 'ns', 'title' ], true ) || ApiResult::isMetadataKey( $name ),
						ARRAY_FILTER_USE_KEY
					);
					$denied[$unreadable->getPrefixedDBkey()] = $unreadable;
				} else {
					unset( $node[$key] );
					$removed = true;
					// No title has an empty key: no warning is made for it.
					$denied[$unreadable ? $unreadable->getPrefixedDBkey() : ''] ??= null;
				}
			}

			if ( $removed && $wasList ) {
				// Reindex, or the list would be output as an object.
				$metadata = array_filter( $node, [ ApiResult::class, 'isMetadataKey' ], ARRAY_FILTER_USE_KEY );
				$node = array_merge( array_values( array_diff_key( $node, $metadata ) ), $metadata );
			}

			return $node;
		};

		$filtered = $filter( $query, false );
		if ( !$denied ) {
			return;
		}

		$result->removeValue( null, 'query' );
		$result->addValue( null, 'query', $filtered, ApiResult::NO_SIZE_CHECK );

		foreach ( array_filter( $denied ) as $title ) {
			$module->addWarning( [ 'apierror-cannotviewtitle', wfEscapeWikiText( $title->getPrefixedText() ) ] );
		}
		// What is left out depends on who is asking.
		$module->getMain()->setCacheMode( 'private' );
	}

	/**
	 * Remove unreadable pages from the lists of pages returned by
	 * action=smwbrowse (browse=page and browse=psubject).
	 *
	 * @param \MediaWiki\Api\ApiBase $module
	 */
	protected static function filterSmwBrowseResult( $module ) {
		$request = $module->getRequest();
		$browse = $request->getVal( 'browse' );
		$result = $module->getResult();
		$list = $result->getResultData( [ 'query' ] );
		if ( !in_array( $browse, [ 'page', 'psubject' ], true ) || !is_array( $list ) ) {
			return;
		}

		$user = $module->getUser();
		$params = json_decode( $request->getVal( 'params', '' ), true );
		// psubject returns titles without their namespace on demand.
		$prefixed = !is_array( $params ) || !isset( $params['title-prefix'] ) || (bool)$params['title-prefix'];
		$namespaces = array_keys( array_filter( $GLOBALS['smwgNamespacesWithSemanticLinks'] ?? [] ) );

		$removed = false;
		foreach ( $list as $key => $value ) {
			if ( ApiResult::isMetadataKey( $key ) ) {
				continue;
			}

			$titles = [];
			if ( $browse === 'page' ) {
				// Entries are keyed by "DBkey#namespace".
				$parts = explode( '#', (string)$key );
				$namespace = array_pop( $parts );
				$titles[] = Title::makeTitleSafe( (int)$namespace, implode( '#', $parts ) );
			} elseif ( is_string( $value ) && $prefixed ) {
				$titles[] = Title::newFromText( $value );
			} elseif ( is_string( $value ) ) {
				foreach ( $namespaces as $namespace ) {
					$titles[] = Title::makeTitleSafe( $namespace, $value );
				}
			}

			foreach ( $titles as $title ) {
				if ( $title && !static::hasPermission( $title, 'read', $user, false ) ) {
					unset( $list[$key] );
					$removed = true;
					break;
				}
			}
		}

		if ( !$removed ) {
			return;
		}

		if ( $browse === 'psubject' ) {
			$metadata = array_filter( $list, [ ApiResult::class, 'isMetadataKey' ], ARRAY_FILTER_USE_KEY );
			$list = array_merge( array_values( array_diff_key( $list, $metadata ) ), $metadata );
		}
		$result->removeValue( null, 'query' );
		$result->addValue( null, 'query', $list, ApiResult::NO_SIZE_CHECK );
		$module->getMain()->setCacheMode( 'private' );
	}

	/**
	 * Remove the pages the current user cannot read from the search
	 * suggestions of action=opensearch.
	 *
	 * @param array[] &$results Suggestions, each with a Title under 'title'.
	 */
	public static function onApiOpenSearchSuggest( &$results ) {
		$user = RequestContext::getMain()->getUser();
		foreach ( $results as $key => $suggestion ) {
			$title = $suggestion['title'] ?? null;
			if ( $title instanceof Title && !static::hasPermission( $title, 'read', $user, false ) ) {
				unset( $results[$key] );
			}
		}
	}

	/**
	 * Hide the lines of Special:Contributions about pages the user cannot
	 * read: they show the title of the page and the summary of the edit.
	 *
	 * The line is emptied rather than removed from the query results, so the
	 * pager still finds the extra row it fetches to know whether there is a
	 * next page; ContributionsPager::formatRow() then outputs an HTML comment
	 * in its place. This also covers the inclusion of the special page in
	 * another page ({{Special:Contributions/…}}), rendered for the user
	 * viewing the page, or for an anonymous user when the result is cached.
	 *
	 * The lines StructuredDiscussions (Flow) adds are formatted by its own
	 * handler of this hook, which must run before this one: load Flow before
	 * SemanticACL.
	 *
	 * @param \MediaWiki\Pager\ContributionsPager $pager
	 * @param string &$ret The HTML of the line.
	 * @param \stdClass|\Flow\Formatter\FormatterRow $row The row of the line.
	 * @param string[] &$classes
	 * @param array &$attribs
	 */
	public static function onContributionsLineEnding( $pager, &$ret, $row, &$classes, &$attribs ) {
		if ( !static::canReadContributionRow( $row, $pager->getUser() ) ) {
			$ret = '';
			$classes = [];
			$attribs = [];
		}
	}

	/**
	 * Hide the lines of Special:DeletedContributions about pages the user
	 * cannot read.
	 *
	 * @see onContributionsLineEnding()
	 * @param \MediaWiki\Pager\ContributionsPager $pager
	 * @param string &$ret
	 * @param \stdClass|\Flow\Formatter\FormatterRow $row
	 * @param string[] &$classes
	 * @param array &$attribs
	 */
	public static function onDeletedContributionsLineEnding( $pager, &$ret, $row, &$classes, &$attribs ) {
		static::onContributionsLineEnding( $pager, $ret, $row, $classes, $attribs );
	}

	// phpcs:disable MediaWiki.NamingConventions.LowerCamelFunctionsName.FunctionName

	/**
	 * Leave out of the contributions feed (action=feedcontributions) the
	 * edits of pages the user cannot read.
	 *
	 * @param \stdClass|\Flow\Formatter\FormatterRow $row
	 * @param \MediaWiki\Context\IContextSource $context
	 * @param \MediaWiki\Feed\FeedItem|null &$feedItem
	 * @return bool False to leave the item out.
	 */
	public static function onApiFeedContributions__feedItem( $row, $context, &$feedItem ) {
		if ( !static::canReadContributionRow( $row, $context->getUser() ) ) {
			$feedItem = null;
			return false;
		}
		return true;
	}

	// phpcs:enable

	/**
	 * Leave out of Special:RecentChanges, Special:Watchlist and
	 * Special:RecentChangesLinked, in their default (one line per change)
	 * mode, the changes to pages the user cannot read: a line shows the
	 * title of the page and the summary of the edit, or the action of a log
	 * entry.
	 *
	 * Returning false drops the line: the special page then takes the next
	 * row instead, so the list still shows as many lines as asked for when
	 * there are enough. The lines StructuredDiscussions (Flow) adds are about
	 * its board, recorded as the page of the change, and dropped the same way.
	 *
	 * @param \MediaWiki\RecentChanges\ChangesList $changesList
	 * @param string &$s The HTML of the line.
	 * @param \MediaWiki\RecentChanges\RecentChange $rc
	 * @param string[] &$classes
	 * @param array &$attribs
	 * @return bool False to drop the line.
	 */
	public static function onOldChangesListRecentChangesLine( $changesList, &$s, $rc, &$classes, &$attribs ) {
		return static::canReadRecentChange( $rc, $changesList->getUser() );
	}

	/**
	 * Leave out of the grouped mode of the changes lists (the "Group changes
	 * by page" preference) the changes to pages the user cannot read: the
	 * line of a change within a group of changes.
	 *
	 * SemanticACLEnhancedChangesList (see onFetchChangesList()) keeps these
	 * changes out of the list before they are grouped; this hook remains for
	 * a list of the grouped mode provided by another extension. A group
	 * whose lines were all dropped here is not shown at all, but the header
	 * of a group of log entries, grouped by type of log whatever their page,
	 * still lists the users who made the dropped entries.
	 *
	 * @param \MediaWiki\RecentChanges\EnhancedChangesList $changesList
	 * @param array &$data
	 * @param \MediaWiki\RecentChanges\RCCacheEntry[] $block
	 * @param \MediaWiki\RecentChanges\RCCacheEntry $rc
	 * @param string[] &$classes
	 * @param array &$attribs
	 * @return bool False to drop the line.
	 */
	public static function onEnhancedChangesListModifyLineData(
		$changesList, &$data, $block, $rc, &$classes, &$attribs
	) {
		return static::canReadRecentChange( $rc, $changesList->getUser() );
	}

	/**
	 * Leave out of the grouped mode of the changes lists the changes to pages
	 * the user cannot read: the line of a change shown on its own.
	 *
	 * @param \MediaWiki\RecentChanges\EnhancedChangesList $changesList
	 * @param array &$data
	 * @param \MediaWiki\RecentChanges\RCCacheEntry $rc
	 * @return bool False to drop the line.
	 */
	public static function onEnhancedChangesListModifyBlockLineData( $changesList, &$data, $rc ) {
		return static::canReadRecentChange( $rc, $changesList->getUser() );
	}

	/**
	 * Hide the entries of Special:Log about pages the user cannot read: an
	 * entry shows the title of the page, the action and its reason.
	 *
	 * The hook cannot drop an entry, so its content is emptied and the line
	 * is hidden, see hideLine().
	 *
	 * @param \MediaWiki\Logging\LogEventsList $list
	 * @param string &$ret The HTML of the line.
	 * @param \MediaWiki\Logging\LogEntry $entry
	 * @param string[] &$classes
	 * @param array &$attribs
	 */
	public static function onLogEventsListLineEnding( $list, &$ret, $entry, &$classes, &$attribs ) {
		if ( !static::canReadLogEntry( $entry, $list->getUser() ) ) {
			// MediaWiki closes, after this hook, a <span> it opened before it.
			static::hideLine( $list, $ret, $classes, $attribs, Html::openElement( 'span' ) );
		}
	}

	/**
	 * Hide the lines of Special:NewPages about pages the user cannot read: a
	 * line shows the title of the page and the summary of its creation.
	 *
	 * The hook cannot drop a line, so its content is emptied and the line is
	 * hidden, see hideLine().
	 *
	 * @param \MediaWiki\Pager\NewPagesPager $pager
	 * @param string &$ret The HTML of the line.
	 * @param \stdClass $row
	 * @param string[] &$classes
	 * @param array &$attribs
	 */
	public static function onNewPagesLineEnding( $pager, &$ret, $row, &$classes, &$attribs ) {
		// The title the page was created at, and the one it has now.
		$title = Title::makeTitleSafe( (int)$row->rc_namespace, $row->rc_title );
		$currentTitle = Title::makeTitleSafe( (int)$row->page_namespace, $row->page_title );
		$user = $pager->getUser();
		if (
			!$title || !$currentTitle ||
			!static::hasPermission( $currentTitle, 'read', $user, false ) ||
			!static::canReadChangedPage( $title, $user )
		) {
			static::hideLine( $pager, $ret, $classes, $attribs );
		}
	}

	/**
	 * Replace the classes producing the RSS and Atom feeds with ones leaving
	 * out the items about pages the reader cannot read
	 * (SemanticACLRSSFeed and SemanticACLAtomFeed).
	 *
	 * MediaWiki builds several feeds without checking whether the reader can
	 * read the pages of their items, and offers no hook to leave an item out
	 * nor to change the output of a feed, which is printed item by item.
	 * Every feed is printed by the class $wgFeedClasses gives for its format,
	 * though, which makes it the one place to filter them all: in
	 * particular the feed of Special:NewPages, each item of which holds the
	 * whole wikitext of a new page, and the feeds of the API (recent
	 * changes, watchlist, contributions).
	 *
	 * This registration callback runs once LocalSettings.php and the
	 * configuration of every extension are loaded. A class is only replaced
	 * if it is still the one of MediaWiki: a class set by the wiki or by
	 * another extension is left alone, and the feeds it prints are then not
	 * filtered. That cannot be logged here, as logging is not set up yet.
	 * The "config" of extension.json cannot be used instead: the default
	 * values of MediaWiki take precedence over it.
	 */
	public static function onRegistration(): void {
		$replacements = [
			'rss' => [ \MediaWiki\Feed\RSSFeed::class, SemanticACLRSSFeed::class ],
			'atom' => [ \MediaWiki\Feed\AtomFeed::class, SemanticACLAtomFeed::class ],
		];
		foreach ( $replacements as $format => [ $coreClass, $class ] ) {
			$current = $GLOBALS['wgFeedClasses'][$format] ?? null;
			if ( is_string( $current ) && ltrim( $current, '\\' ) === $coreClass ) {
				$GLOBALS['wgFeedClasses'][$format] = $class;
			}
		}
	}

	/**
	 * Whether a user can read the pages an item of a feed is about.
	 *
	 * The items built by MediaWiki (new pages, recent changes, watchlist,
	 * contributions, history) are titled with the page they are about. An
	 * item whose title is not a page, such as one about a topic added by
	 * StructuredDiscussions (Flow), is checked as if it was one: if no such
	 * page is restricted, it is output. The items of Flow are left out
	 * beforehand by onApiFeedContributions__feedItem().
	 *
	 * The title of an item may be a former title of the page, moved since
	 * (see canReadChangedPage()), and the revision an item links to tells
	 * which page it is really about.
	 *
	 * The item of a log entry only gives the target of the entry, while its
	 * description may name other pages, such as the page another one was
	 * moved to. The entry is looked up for those: by the id in the link of
	 * the item (feed of the watchlist), or else, for an item not linking to
	 * a revision (feed of the recent changes), by its target and time. Two
	 * entries made in the same second on the same page cannot be told
	 * apart: if one of them names a page the user cannot read, both are
	 * left out.
	 *
	 * @param \MediaWiki\Feed\FeedItem $item
	 * @param \MediaWiki\User\User|null $user The current user by default.
	 * @return bool
	 */
	public static function canReadFeedItem( $item, $user = null ): bool {
		$user ??= RequestContext::getMain()->getUser();
		$title = Title::newFromText( (string)$item->title );
		if ( !$title || $title->isExternal() || $title->getNamespace() < 0 ) {
			return true;
		}
		// The title may be the one the page had when it was changed.
		if ( !static::canReadChangedPage( $title, $user ) ) {
			return false;
		}

		$query = wfCgiToArray( (string)parse_url( (string)$item->getUrlUnescaped(), PHP_URL_QUERY ) );
		$revId = $query['diff'] ?? $query['oldid'] ?? null;
		if ( $revId !== null ) {
			/* An item linking to a revision: the page of that revision,
			 * wherever it is now. For a change of category membership the
			 * item is titled with the category, and this is the page added
			 * to it or removed from it, which the description names. */
			$revision = ctype_digit( (string)$revId ) && (int)$revId > 0 ?
				MediaWikiServices::getInstance()->getRevisionLookup()->getRevisionById( (int)$revId ) : null;
			return !$revision || static::hasPermission(
				Title::newFromPageIdentity( $revision->getPage() ), 'read', $user, false
			);
		}

		$dbr = MediaWikiServices::getInstance()->getConnectionProvider()->getReplicaDatabase();
		$queryBuilder = \MediaWiki\Logging\DatabaseLogEntry::newSelectQueryBuilder( $dbr );
		if ( isset( $query['logid'] ) && ctype_digit( (string)$query['logid'] ) ) {
			$queryBuilder->where( [ 'log_id' => (int)$query['logid'] ] );
		} elseif ( $item->date ) {
			$queryBuilder->where( [
				'log_namespace' => $title->getNamespace(),
				'log_title' => $title->getDBkey(),
				'log_timestamp' => $dbr->timestamp( $item->date ),
			] );
		} else {
			return true;
		}

		foreach ( $queryBuilder->caller( __METHOD__ )->fetchResultSet() as $row ) {
			if ( !static::canReadLogEntry( \MediaWiki\Logging\DatabaseLogEntry::newFromRow( $row ), $user ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Provide the list of the grouped mode of Special:RecentChanges,
	 * Special:Watchlist and Special:RecentChangesLinked (the "Group changes by
	 * page" preference), SemanticACLEnhancedChangesList, which keeps the
	 * changes to pages the user cannot read out of the list before they are
	 * grouped.
	 *
	 * The hooks on the lines of that mode (see
	 * onEnhancedChangesListModifyLineData()) drop a line once its group is
	 * built: the header of a group of log entries, grouped by type of log
	 * whatever their page, would still list the users who made the dropped
	 * entries. The default mode (one line per change) is left to MediaWiki,
	 * its hook dropping a line entirely.
	 *
	 * The choice of the mode is the one ChangesList::newFromContext() makes.
	 *
	 * @param \MediaWiki\User\User $user
	 * @param \MediaWiki\Skin\Skin $skin
	 * @param \MediaWiki\RecentChanges\ChangesList|null &$list
	 * @param \MediaWiki\RecentChanges\ChangesListFilterGroupContainer|array $groups
	 * @return bool False when the list is provided.
	 */
	public static function onFetchChangesList( $user, $skin, &$list, $groups ) {
		/* The hook does not give the context the list is made for, only its
		 * skin and its user. The context of the skin is that context, unless
		 * the list is made for a context derived from another one, which
		 * shares the skin of its parent: its request, which may ask for a
		 * mode, and its output are then not known. If the user is not even
		 * the same, MediaWiki is left to make the list, filtered line by
		 * line. */
		$context = $skin->getContext();
		if ( !$context->getUser()->equals( $user ) ) {
			return true;
		}
		$grouped = $context->getRequest()->getBool(
			'enhanced',
			MediaWikiServices::getInstance()->getUserOptionsLookup()->getBoolOption( $user, 'usenewrc' )
		);
		if ( !$grouped ) {
			return true;
		}

		$list = new SemanticACLEnhancedChangesList( $context, $groups );
		return false;
	}

	/**
	 * Empty a line of a list and hide it, for the hooks that cannot drop the
	 * line.
	 *
	 * The line is hidden with a class and a style module: MediaWiki only
	 * keeps the data-mw-* attributes a hook sets, so a "hidden" attribute
	 * would be removed, leaving an empty bullet. What is left tells how
	 * many lines were hidden and where, to who reads the source of the page.
	 *
	 * @param \MediaWiki\Context\IContextSource $context The list.
	 * @param string &$ret
	 * @param string[] &$classes
	 * @param array &$attribs
	 * @param string $content What must remain of the content, see
	 *   onLogEventsListLineEnding().
	 */
	protected static function hideLine( $context, &$ret, &$classes, &$attribs, string $content = '' ) {
		$ret = $content;
		$classes = [ 'sacl-hidden-line' ];
		$attribs = [];
		$context->getOutput()->addModuleStyles( 'ext.semanticacl.styles' );
	}

	/**
	 * Whether a user can read the page of a change listed by
	 * Special:RecentChanges and the other changes lists.
	 *
	 * @param \MediaWiki\RecentChanges\RecentChange $rc
	 * @param \MediaWiki\User\User $user
	 * @return bool
	 */
	public static function canReadRecentChange( $rc, $user ): bool {
		if ( $rc->getAttribute( 'rc_source' ) === \MediaWiki\RecentChanges\RecentChange::SRC_LOG ) {
			try {
				$entry = \MediaWiki\Logging\DatabaseLogEntry::newFromRow( $rc->getAttributes() );
			} catch ( \Throwable $e ) {
				return false;
			}
			return static::canReadLogEntry( $entry, $user );
		}

		$title = Title::makeTitleSafe(
			(int)$rc->getAttribute( 'rc_namespace' ),
			(string)$rc->getAttribute( 'rc_title' )
		);
		if ( !$title || !static::canReadChangedPage( $title, $user ) ) {
			return false;
		}

		/* The page itself, wherever it is now: a change keeps the title the
		 * page had then. For a change of category membership the title is
		 * the category, and this the page added to it or removed from it,
		 * which the comment names. */
		$pageId = (int)$rc->getAttribute( 'rc_cur_id' );
		$page = $pageId > 0 ? Title::newFromID( $pageId ) : null;
		return !$page || static::hasPermission( $page, 'read', $user, false );
	}

	/**
	 * Whether a user can read the page a change was made to, given the title
	 * the page had then.
	 *
	 * Changes, log entries and feed items keep the title a page had when
	 * they were made. Once the page is moved, that title is a redirect, or
	 * nothing at all, which anyone can read, while the entries still show
	 * the summaries of the edits made to the page, or its content. From a
	 * title that is not a page of its own any more, the page is followed
	 * where it went: the target of the redirect, and the destination of
	 * every move recorded from that title. The user must be able to read all
	 * of them. This hides the changes made to a redirect to a restricted
	 * page, which tell little anyway.
	 *
	 * @param Title $title
	 * @param \MediaWiki\User\User $user
	 * @param int $followed How many moves and redirects were followed so far.
	 * @return bool
	 */
	public static function canReadChangedPage( Title $title, $user, int $followed = 0 ): bool {
		if ( $title->isExternal() || $title->getNamespace() < 0 ) {
			return true;
		}
		if ( !static::hasPermission( $title, 'read', $user, false ) ) {
			return false;
		}
		if ( $followed >= self::MAX_MOVES_FOLLOWED || ( $title->exists() && !$title->isRedirect() ) ) {
			return true;
		}

		$cacheKey = $title->getPrefixedDBkey() . '-' . $user->getId();
		if ( $followed === 0 && isset( self::$_changedPageCache[$cacheKey] ) ) {
			return self::$_changedPageCache[$cacheKey];
		}

		$services = MediaWikiServices::getInstance();
		$successors = [];
		if ( $title->exists() ) {
			$target = $services->getRedirectLookup()->getRedirectTarget( $title );
			if ( $target ) {
				$successors[] = Title::newFromLinkTarget( $target );
			}
		}
		$rows = \MediaWiki\Logging\DatabaseLogEntry::newSelectQueryBuilder(
				$services->getConnectionProvider()->getReplicaDatabase()
			)
			->where( [
				'log_type' => 'move',
				'log_namespace' => $title->getNamespace(),
				'log_title' => $title->getDBkey(),
			] )
			->orderBy( 'log_timestamp', 'DESC' )
			->limit( 10 )
			->caller( __METHOD__ )
			->fetchResultSet();
		foreach ( $rows as $row ) {
			try {
				$parameters = $services->getLogFormatterFactory()
					->newFromEntry( \MediaWiki\Logging\DatabaseLogEntry::newFromRow( $row ) )
					->formatParametersForApi();
			} catch ( \Throwable $e ) {
				$parameters = null;
			}
			if ( $parameters === null ) {
				// Moved somewhere that cannot be told.
				$successors[] = null;
				continue;
			}
			foreach ( static::getLogParameterTitles( $parameters ) as $successor ) {
				$successors[] = $successor;
			}
		}

		$canRead = true;
		foreach ( $successors as $successor ) {
			if ( !$successor || ( !$successor->equals( $title ) &&
				!static::canReadChangedPage( $successor, $user, $followed + 1 ) )
			) {
				$canRead = false;
				break;
			}
		}

		if ( $followed === 0 ) {
			self::$_changedPageCache[$cacheKey] = $canRead;
		}
		return $canRead;
	}

	/**
	 * Whether a user can read the pages a log entry is about: its target,
	 * and every page its parameters name, which the entry shows too, such as
	 * the page another one was moved or merged to (after a move, the old
	 * title is a redirect anyone can read).
	 *
	 * @param \MediaWiki\Logging\LogEntry $entry
	 * @param \MediaWiki\User\User $user
	 * @return bool
	 */
	public static function canReadLogEntry( $entry, $user ): bool {
		$titles = [ Title::newFromLinkTarget( $entry->getTarget() ) ];
		try {
			// The formatter knows which parameters are titles, as the API does.
			$parameters = MediaWikiServices::getInstance()->getLogFormatterFactory()
				->newFromEntry( $entry )->formatParametersForApi();
		} catch ( \Throwable $e ) {
			return false;
		}
		foreach ( static::getLogParameterTitles( $parameters ) as $title ) {
			$titles[] = $title;
		}

		foreach ( $titles as $title ) {
			if ( !$title ) {
				return false;
			}
			// The target may be a former title of a page moved since.
			if ( !static::canReadChangedPage( $title, $user ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The pages named by the parameters of a log entry, as formatted for the
	 * API (LogFormatter::formatParametersForApi()), where a title parameter
	 * "name" is output as "name_ns" and "name_title".
	 *
	 * @param array $parameters
	 * @return (Title|null)[] Null for a title that is not valid.
	 */
	protected static function getLogParameterTitles( array $parameters ): array {
		$titles = [];
		foreach ( $parameters as $key => $value ) {
			if (
				is_string( $key ) && str_ends_with( $key, '_title' ) && is_string( $value ) &&
				array_key_exists( substr( $key, 0, -strlen( '_title' ) ) . '_ns', $parameters )
			) {
				$titles[] = Title::newFromText( $value );
			}
		}
		return $titles;
	}

	/**
	 * Whether a user can read the page a row of a contributions pager is
	 * about.
	 *
	 * @param \stdClass|\Flow\Formatter\FormatterRow $row A row of the revision query, or a row added by
	 *   StructuredDiscussions (Flow), about a post of a board.
	 * @param \MediaWiki\User\User $user
	 * @return bool False when the page cannot be read or cannot be found.
	 */
	protected static function canReadContributionRow( $row, $user ): bool {
		try {
			if ( $row instanceof \Flow\Formatter\FormatterRow ) {
				$title = $row->workflow->getOwnerTitle();
			} elseif ( isset( $row->page_namespace ) && isset( $row->page_title ) ) {
				$title = Title::makeTitle( (int)$row->page_namespace, $row->page_title );
			} elseif ( isset( $row->ar_namespace ) && isset( $row->ar_title ) ) {
				// Special:DeletedContributions.
				$title = Title::makeTitle( (int)$row->ar_namespace, $row->ar_title );
			} else {
				// A row of another extension, not about a page.
				return true;
			}
		} catch ( \Throwable $e ) {
			return false;
		}

		return $title !== null && static::hasPermission( $title, 'read', $user, false );
	}

	/**
	 * Refuse to browse the semantic data of a page the current user cannot
	 * read through the API (action=smwbrowse&browse=subject).
	 *
	 * @param \MediaWiki\Api\ApiBase $module
	 * @param \MediaWiki\User\User $user
	 * @param string|array &$message Error to return when aborting.
	 * @return bool False to abort the execution of the module.
	 */
	public static function onApiCheckCanExecute( $module, $user, &$message ) {
		$request = $module->getRequest();
		if ( $module->getModuleName() !== 'smwbrowse' || $request->getVal( 'browse' ) !== 'subject' ) {
			return true;
		}

		$params = json_decode( $request->getVal( 'params', '' ), true );
		if ( !is_array( $params ) || !isset( $params['subject'] ) || !is_scalar( $params['subject'] ) ) {
			return true; // The module will report the invalid parameters itself.
		}

		$namespace = isset( $params['ns'] ) && is_numeric( $params['ns'] ) ? (int)$params['ns'] : NS_MAIN;
		$title = Title::makeTitleSafe( $namespace, (string)$params['subject'] );
		if ( $title && !static::hasPermission( $title, 'read', $user, false ) ) {
			$message = [ 'apierror-cannotviewtitle', wfEscapeWikiText( $title->getPrefixedText() ) ];
			return false;
		}

		return true;
	}

	/**
	 * Refuse a request of the REST API (rest.php) naming a page the user
	 * cannot read, or a revision of such a page.
	 *
	 * The handlers of the REST API are expected to check the right to read
	 * the page they serve, which SemanticACL answers through
	 * getUserPermissionsErrors. Those of the legacy Parsoid routes
	 * (/{domain}/v3/page/... and /{domain}/v3/transform/..., registered
	 * when $wgParsoidEnableREST is true, the default) check nothing: they
	 * served the wikitext and HTML of any page, old revisions included, a
	 * revision being looked up by its id whatever the title given with it.
	 *
	 * The check is made on every route, by the names of their parameters:
	 * {title} and {revision} in the path and, for the handlers based on
	 * ParsoidHandler, the original.title and original.revid of the body,
	 * which replace them. A revision is checked against the page it belongs
	 * to. Routes naming a page by another parameter are not covered and
	 * must check the right to read it themselves, as those of MediaWiki do.
	 *
	 * @param \MediaWiki\Rest\Module\Module $module
	 * @param \MediaWiki\Rest\Handler $handler
	 * @param string $path
	 * @param \MediaWiki\Rest\RequestInterface $request
	 * @param \MediaWiki\Rest\HttpException|null &$error
	 * @return bool False to refuse the request, $error being set.
	 */
	public static function onRestCheckCanExecute( $module, $handler, $path, $request, &$error ): bool {
		$pathParams = $request->getPathParams();
		$pageNames = [ $pathParams['title'] ?? null ];
		$revisionIds = [ $pathParams['revision'] ?? null ];

		if ( $handler instanceof ParsoidHandler && $request->getMethod() === 'POST' ) {
			// ParsoidHandler reads the body as parsed for the handler.
			$body = $request->getParsedBody() ?? $request->getPostParams();
			$original = $body['original'] ?? null;
			if ( is_array( $original ) ) {
				$pageNames[] = $original['title'] ?? null;
				$revisionIds[] = $original['revid'] ?? null;
			}
		}

		$services = MediaWikiServices::getInstance();
		$user = $services->getUserFactory()->newFromAuthority( $handler->getAuthority() );

		foreach ( $pageNames as $pageName ) {
			if ( !is_string( $pageName ) || $pageName === '' ) {
				continue;
			}
			$title = Title::newFromText( $pageName );
			// As the permission hook, without the restrictions of a deleted page.
			if ( $title && !static::hasPermission( $title, 'read', $user, false, false ) ) {
				$error = new LocalizedHttpException(
					new MessageValue( 'rest-permission-denied-title', [ $title->getPrefixedText() ] ),
					403
				);
				return false;
			}
		}

		foreach ( $revisionIds as $revisionId ) {
			// Cast as ParsoidHandler does: "12abc" names revision 12.
			$revisionId = is_scalar( $revisionId ) ? (int)$revisionId : 0;
			if ( $revisionId <= 0 ) {
				continue;
			}
			$revision = $services->getRevisionLookup()->getRevisionById( $revisionId );
			if ( !$revision ) {
				// The handler reports the missing revision itself.
				continue;
			}
			$title = Title::newFromPageIdentity( $revision->getPage() );
			if ( !static::hasPermission( $title, 'read', $user, false ) ) {
				// The title of the page is not given: it may be restricted.
				$error = new LocalizedHttpException(
					new MessageValue( 'rest-permission-denied-revision', [ $revisionId ] ),
					403
				);
				return false;
			}
		}

		return true;
	}

	/**
	 * Refuse Special:EditTags for the revisions and the log entries of pages
	 * the user cannot read.
	 *
	 * That special page lists the revisions or the log entries whose ids it
	 * is given, with the title of their page, their author and their summary
	 * or reason, to any user allowed to change tags (by default every
	 * registered user), without checking the right to read the page: every
	 * restricted revision could be read by trying the ids one by one. It
	 * offers no hook on its lines, so the whole request is refused, which
	 * also keeps the tags of what the user cannot read from being changed.
	 *
	 * @param \MediaWiki\SpecialPage\SpecialPage $special
	 * @param string|null $subPage
	 * @return bool
	 */
	public static function onSpecialPageBeforeExecute( $special, $subPage ) {
		if ( $special->getName() !== 'EditTags' ) {
			return true;
		}

		// The ids and the type, as SpecialEditTags::execute() reads them.
		$request = $special->getRequest();
		$ids = $request->getVal( 'ids' );
		$ids = $ids !== null ? explode( ',', $ids ) : array_keys( $request->getArray( 'ids', [] ) );
		$isLog = in_array( $request->getVal( 'type' ), [ 'logentry', 'logging' ], true );

		$services = MediaWikiServices::getInstance();
		$user = $special->getUser();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( $id <= 0 ) {
				continue;
			}
			if ( $isLog ) {
				$entry = \MediaWiki\Logging\DatabaseLogEntry::newFromId(
					$id, $services->getConnectionProvider()->getReplicaDatabase()
				);
				$canRead = !$entry || static::canReadLogEntry( $entry, $user );
			} else {
				$revision = $services->getRevisionLookup()->getRevisionById( $id );
				$canRead = !$revision || static::hasPermission(
					Title::newFromPageIdentity( $revision->getPage() ), 'read', $user, false
				);
			}
			if ( !$canRead ) {
				// The page is not named: its title may be restricted.
				throw new PermissionsError( null, PermissionStatus::newFatal( 'badaccess-group0' ) );
			}
		}

		return true;
	}

	/**
	 * Register render callbacks with the parser.
	 *
	 * @param Parser &$parser
	 */
	public static function onParserFirstCallInit( &$parser ) {
		$parser->setFunctionHook( 'SEMANTICACL_PRIVATE_LINK', __CLASS__ . '::getPrivateLink' );
	}

	/**
	 * @var string[] The keys defined by the private link function calls made
	 *   since the list was last reset.
	 */
	private static array $_keys = [];

	/** @var array Permission cache to avoid repeated expensive SMW store lookups. */
	private static array $_permissionCache = [];

	/** @var bool[] Verdicts of canReadChangedPage() for the titles followed. */
	private static array $_changedPageCache = [];

	/** @var array The last deleted revision of the pages looked up, null if none. */
	private static array $_deletedRevisionCache = [];

	/**
	 * Render callback to get a private link.
	 *
	 * @param Parser &$parser The current parser
	 * @param string $key The key for the private link
	 * @return string A full URL with the correct arguments set on success, error message if $key
	 *   is too short
	 */
	public static function getPrivateLink( Parser &$parser, $key = '' ) {
		$enablePrivateLinks = static::getConfigWithDeprecatedFallback(
			'SemanticACLEnablePrivateLinks', 'EnablePrivateLinks'
		);

		if ( !$enablePrivateLinks ) {
			/* Return the notice directly: assigning it to $key would let it
			 * fall through the length check below and be emitted as a bogus
			 * private link URL. */
			return wfMessage( 'sacl-private-links-disabled' )->text();
		}

		if ( strlen( $key ) <= self::MIN_KEY_LENGTH ) {
			// Must specify a key.
			return wfMessage( 'sacl-key-too-short' )->text();
		}

		static::disableCaching();

		/* Save the key. If this function is called within hasPermission() through template
		 * expansion, it will be used to confirm access using a private link.
		 */
		self::$_keys[] = $key;

		return $parser->getTitle()->getFullURL( [ self::URL_ARG_NAME => urlencode( $key ) ] );
	}

	/**
	 * Checks if the provided user can do an action on a page.
	 *
	 * @param Title $title the title object to check permission on
	 * @param string $action the action the user wants to do
	 * @param \MediaWiki\User\User $user the user to check permissions for
	 * @param bool $disableCaching disable caching of the page being rendered when the
	 *   verdict can vary by user, so it is rerendered for each user; pass false when
	 *   the caller manages caching itself
	 * @param bool|null $checkDeleted check a page that does not exist against the read
	 *   restrictions of its last deleted revision; by default, when the caller manages
	 *   caching itself
	 * @return bool if the user is allowed to conduct the action
	 */
	protected static function hasPermission(
		$title, $action, $user, $disableCaching = true, ?bool $checkDeleted = null
	) {
		global $smwgNamespacesWithSemanticLinks;
		$config = MediaWikiServices::getInstance()->getMainConfig();
		$whitelistIPs = $config->get( 'SemanticACLWhitelistIPs' );

		$isTalkPageWithOwnAcl = false;

		/* A deleted page keeps its read restrictions, read from its last
		 * deleted revision (see getSemanticData()), for the callers deciding
		 * whether to show something about the page, such as its log entries:
		 * those manage caching themselves. During a parse there is nothing
		 * of a deleted page to render, and it can be created again by anyone
		 * allowed to create pages: the callers deciding whether the title
		 * itself can be reached do not ask for them, see
		 * onGetUserPermissionsErrors(). */
		$useDeleted = ( $checkDeleted ?? !$disableCaching ) && ( $action === 'read' || $action === 'raw' );

		if ( $title->isTalkPage() ) {
			// Talk pages can define their own ACL annotations. If the talk
			// namespace supports semantic links and the talk page has any
			// ACL property (visible or editable), it owns its ACL. Missing
			// permission types fall back to the subject page individually.
			$talkNs = $title->getNamespace();

			if (
				isset( $smwgNamespacesWithSemanticLinks[$talkNs] ) &&
				$smwgNamespacesWithSemanticLinks[$talkNs]
			) {
				$talkStore = static::getSemanticData( $title, $useDeleted );
				$hasVisible = (bool)static::getAclValues( $talkStore, '___VISIBLE' );
				$hasEditable = (bool)static::getAclValues( $talkStore, '___EDITABLE' );
				$isTalkPageWithOwnAcl = $hasVisible || $hasEditable;
			}

			if ( !$isTalkPageWithOwnAcl ) {
				$title = $title->getSubjectPage();
			}
		} elseif ( \ExtensionRegistry::getInstance()->isLoaded( 'Flow' ) ) {
			// If the Flow extension is installed.
			if ( $title->getNamespace() === NS_TOPIC ) {
				// Retrieve the board associated with the topic.
				$storage = \Flow\Container::get( 'storage.workflow' );
				$uuid = \Flow\WorkflowLoaderFactory::uuidFromTitle( $title );
				$workflow = $storage->get( $uuid );
				if ( $workflow ) {
					// If for some reason there is no associated workflow, do not fail.
					return static::hasPermission(
						$workflow->getOwnerTitle(), $action, $user, $disableCaching, $checkDeleted
					);
				}
			}
		}

		if (
			!isset( $smwgNamespacesWithSemanticLinks[$title->getNamespace()] ) ||
			!$smwgNamespacesWithSemanticLinks[$title->getNamespace()]
		) {
			// No need to check permissions on namespaces that do not support SemanticMediaWiki
			return true;
		}

		// The prefix for the whitelisted group and user properties
		// Either ___VISIBLE or ___EDITABLE
		$prefix = '';

		// Build the semantic property prefix according to the action.
		if ( $action === 'read' || $action === 'raw' ) {
			$prefix = '___VISIBLE';
		} else {
			$prefix = '___EDITABLE';
		}

		/* Disable caching (parser cache and client/CDN cache) only when the
		 * verdict can vary from one user to another — otherwise every image
		 * and transcluded template check would make its host page
		 * uncacheable. If the page were cached in those cases, the same
		 * rendering would be served without consideration for the user
		 * viewing it.
		 *
		 * This must stay ahead of the sacl-exempt / whitelisted-IP
		 * early-returns below: a privileged rendering of protected content,
		 * baked into a host page's parser cache, would leak to other users.
		 */
		if ( $disableCaching ) {
			if ( $title->getNamespace() === NS_FILE && !static::fileHasRequiredCategory( $title ) ) {
				// Visibility depends on the view-non-categorized-media right.
				static::disableCaching();
			} else {
				$semanticData = static::getSemanticData( $title, $useDeleted );

				$aclValues = static::getAclValues( $semanticData, $prefix );

				if ( !$aclValues && $prefix === '___EDITABLE' ) {
					/* A page with no explicit edit restriction falls back to
					 * its visibility restrictions (a page that is not visible
					 * is not editable either), so those values decide whether
					 * the edit verdict can vary by user. */
					$aclValues = static::getAclValues( $semanticData, '___VISIBLE' );
				}

				if ( static::aclValuesVaryByUser( $aclValues ) ) {
					// The page carries ACL properties relevant to the action.
					static::disableCaching();
				} elseif ( static::inheritsCascadingPermissions( $title ) ) {
					/* A parent cascades its permissions onto this subpage, so
					 * the verdict may vary by user whatever the parent's ACLs
					 * grant. Checked here rather than relying only on the
					 * recursive lookup at the end of this method, because the
					 * exemption early-returns below would skip that lookup
					 * for privileged users — whose rendering must not be
					 * cached either. */
					static::disableCaching();
				}
			}
		}

		// Failsafe: Some users are exempt from Semantic ACLs.
		if ( $user->isAllowed( 'sacl-exempt' ) ) {
			return true;
		}

		// Do not use ACL in command line mode.
		if ( !static::$ignoreCliMode && defined( 'MW_ENTRY_POINT' ) && MW_ENTRY_POINT === 'cli' ) {
			return true;
		}

		// Always allow whitelisted IPs through.
		if ( $whitelistIPs !== null &&
			in_array( RequestContext::getMain()->getRequest()->getIP(), $whitelistIPs )
		) {
			return true;
		}

		if ( $title->getNamespace() === NS_FILE ) {
			if ( !static::fileHasRequiredCategory( $title ) && !$user->isAllowed( 'view-non-categorized-media' ) ) {
				return false;
			}
		}

		/* Return the permission if it was computed before. A verdict made
		 * while cascading is suppressed is cached apart: during the lookup of
		 * a parent, a private link key is found by preprocessing the parent,
		 * which runs the queries it holds, and the pages they list, often its
		 * own subpages, are checked without their parent's restrictions. */
		$cacheKey = $title->getFullText() . '-' . $action . '-' . $user->getId() . ( $useDeleted ? '-deleted' : '' )
			. ( self::$inCascadingLookup ? '-nocascade' : '' );
		if ( isset( self::$_permissionCache[$cacheKey] ) ) {
			return self::$_permissionCache[$cacheKey];
		}

		// Fetch semantic data only after the cheap checks above.
		$store = static::getSemanticData( $title, $useDeleted );
		$aclTypes = static::getAclValues( $store, $prefix );
		// A live subpage is not restricted by a parent deleted since.
		$useDeleted = $useDeleted && !$title->exists();

		$hasPermission = true;

		/* Audience specifiers ('whitelist', 'users', 'public') are combined as a
		 * logical AND: when more than one is set on a page (which is not a
		 * recommended configuration) the safest, most restrictive verdict wins,
		 * so any single denial denies access. The private link 'key' is a
		 * separate override mechanism rather than an audience: a matching key
		 * grants read access regardless of the audience verdict.
		 *
		 * Anything else fails closed. A value that is not recognized (a typo
		 * such as 'user') denies access, and so does 'key' when it comes with
		 * no audience at all: the key is then the only way in.
		 */
		$audienceChecked = false;
		$audienceGranted = true;
		$keyDeclared = false;
		$keyGrantsAccess = false;

		// For each ACL specifier.
		foreach ( $aclTypes as $valueObj ) {
			switch ( strtolower( $valueObj->getString() ) ) {
				case 'whitelist':
					$isWhitelisted = false;

					$groupProperty = new DIProperty( "{$prefix}_WL_GROUP" );
					$userProperty = new DIProperty( "{$prefix}_WL_USER" );
					$whitelistValues = $store->getPropertyValues( $groupProperty );

					// Check if the current user is part of a whitelisted group.
					/* MediaWiki does not seem to specify whether groups are
					 * case sensitive or not. To account for all cases, group
					 * comparison is done in a case insensitive way.
					 * See: https://www.mediawiki.org/wiki/Topic:Vi9pg5qywcfjpqox
					 */
					$effectiveGroups = array_map(
						'strtolower',
						MediaWikiServices::getInstance()
							->getUserGroupManager()
							->getUserEffectiveGroups( $user )
					);

					foreach ( $whitelistValues as $whitelistValue ) {
						$group = strtolower( $whitelistValue->getString() );

						if ( in_array( $group, $effectiveGroups ) ) {
							$isWhitelisted = true;
							break;
						}
					}

					$whitelistValues = $store->getPropertyValues( $userProperty );

					foreach ( $whitelistValues as $whitelistValue ) {
						// newFromDBkey() returns null on malformed titles; a
						// bad annotation value must not fatal the page view.
						$userPage = Title::newFromDBkey( $whitelistValue->getString() );

						if ( $userPage && $user->getUserPage()->equals( $userPage ) ) {
							$isWhitelisted = true;
						}
					}

					$audienceChecked = true;
					$audienceGranted = $audienceGranted && $isWhitelisted;

					break;

				case 'key':
					$keyDeclared = true;

					/* The key is parsed out of the page's content because it cannot be set as semantic
					 * property. Doing so would expose it to searches and queries.
					 */

					$enablePrivateLinks = static::getConfigWithDeprecatedFallback(
						'SemanticACLEnablePrivateLinks', 'EnablePrivateLinks'
					);

					if ( !$enablePrivateLinks ) {
						// Private links have been disabled.
						break;
					}

					// Only works when viewing pages.
					if ( $action !== 'read' && $action !== 'raw' ) {
						break;
					}

					/* Without a key in the request, or with one too short to
					 * be the key of a page, there is nothing to compare the
					 * key of the page with: the page is not expanded.
					 * Expanding it runs everything it holds, its queries
					 * included, which is far too slow for the lists checking
					 * many pages (changes lists, logs, query results). */
					$givenKey = RequestContext::getMain()->getRequest()->getQueryValues()[self::URL_ARG_NAME] ?? null;
					if ( !is_string( $givenKey ) || strlen( $givenKey ) <= self::MIN_KEY_LENGTH ) {
						break;
					}

					/* Expand all the templates in the accessed page to retrieve
					 * the magic word. It will be stored in self::$_keys and set
					 * there by the getPrivateLink() parser hook.
					 */
					// Use a new parser to avoid interfering with the current parser.
					$parser = MediaWikiServices::getInstance()->getParserFactory()->create();
					$parserOpts = \ParserOptions::newFromContext( RequestContext::getMain() );
					$parser->startExternalParse(
						$title, $parserOpts, \Parser::OT_PREPROCESS
					);
					if ( !$title->exists() ) {
						// A deleted page, which no link can show.
						break;
					}
					$revision = Article::newFromTitle( $title, RequestContext::getMain() )
						->getPage()->getRevisionRecord();
					if ( !$revision ) {
						// Should not happen
						throw new LogicException( 'SemanticACL: unknown revision with the \'key\' mechanism' );
					}
					$content = $revision->getContent( SlotRecord::MAIN );
					if ( !( $content instanceof TextContent ) ) {
						// Not implemented on non-text contents
						break;
					}
					/* Clear any key left over from an earlier parse in this
					 * request (e.g. another page's private link function),
					 * so only a key defined by the page being checked can
					 * ever match. The keys collected so far are put back
					 * afterwards: this check may itself run in the middle of
					 * another page's check (a transclusion being expanded). */
					$outerKeys = self::$_keys;
					self::$_keys = [];

					try {
						$text = $parser->recursivePreprocess(
							$content->getText(),
							$title,
							$parser->getOptions()
						);

						// The key should have been set during page parsing and template expansion.
						$keys = array_unique( self::$_keys );
					} finally {
						// Clear the keys to prevent them from leaking to subsequent permission checks.
						self::$_keys = $outerKeys;
					}

					/* The page must define exactly one key. The function can
					 * be called from anything the page transcludes, so if the
					 * last call simply won, whoever can edit one of those
					 * templates or modules could add a key of their own and
					 * read the page with it. Conflicting keys grant nothing. */
					$key = count( $keys ) === 1 ? reset( $keys ) : '';

					// The key must be a certain length.
					if (
						strlen( $key ) > self::MIN_KEY_LENGTH &&
						// Constant-time comparison of the key provided in the
						// request arguments against the key in the page.
						hash_equals( $key, $givenKey )
					) {
						// A matching key overrides the audience verdict.
						$keyGrantsAccess = true;
					}

					break;

				case 'users':
					$audienceChecked = true;
					$audienceGranted = $audienceGranted && !$user->isAnon();
					break;

				case 'public':
					$audienceChecked = true;
					break;

				default:
					// Not a known specifier: the intent was to restrict, deny.
					$audienceChecked = true;
					$audienceGranted = false;
			}
		}

		// Combine the audience verdict with the private link key override.
		if ( $keyGrantsAccess ) {
			$hasPermission = true;
		} elseif ( $audienceChecked ) {
			$hasPermission = $audienceGranted;
		} elseif ( $keyDeclared ) {
			// No audience and no matching key.
			$hasPermission = false;
		}

		// Talk pages with their own ACL fall back to the subject page for
		// any missing permission type (e.g. has Visible to but no Editable by).
		// Cascading ACL is not supported for talk pages.
		if ( !$aclTypes && $isTalkPageWithOwnAcl ) {
			$hasPermission = static::hasPermission(
				$title->getSubjectPage(), $action, $user, $disableCaching, $checkDeleted
			);
			self::$_permissionCache[$cacheKey] = $hasPermission;
			return $hasPermission;
		}

		// When a page has no explicit edit restrictions, fall back to its
		// visibility restrictions — a page that is not visible should not
		// be editable either.
		if ( !$aclTypes && $prefix === '___EDITABLE' ) {
			$visibleTypes = static::getAclValues( $store, '___VISIBLE' );

			if ( $visibleTypes ) {
				// Re-check using the read permission: if the user cannot
				// read the page, they certainly cannot edit it.
				return static::hasPermission( $title, 'read', $user, $disableCaching, $checkDeleted );
			}
		}

		// Check for cascading permissions.
		// Subpages can always override access control.
		// Only cascade for subpages.
		if ( !$aclTypes &&
			!self::$inCascadingLookup &&
			$config->get( 'SemanticACLEnableCascadingACL' ) &&
			$title->isSubPage()
		) {
			$parent = $title;

			do {
				$parent = $parent->getBaseTitle();

				if ( !$parent->exists() && !( $useDeleted && static::getLastDeletedRevision( $parent ) ) ) {
					if ( !$parent->isSubPage() ) {
						break;
					}
					// Skip page, it does not exist.
					continue;
				}

				// Check if cascading is enabled for the parent page.
				$store = static::getSemanticData( $parent, $useDeleted );
				$cascade = $store->getPropertyValues(
					new DIProperty( '___CASCADE_PERMISSIONS' )
				);

				// Get permissions from the parent page.
				if ( isset( $cascade[0] ) && $cascade[0]->getBoolean() ) {
					// Disable cascading during the lookup.
					self::$inCascadingLookup = true;
					try {
						$hasPermission = static::hasPermission(
							$parent, $action, $user, $disableCaching, $checkDeleted
						);
					} finally {
						self::$inCascadingLookup = false;
					}
					break;
				}

				// No cascading on that page, keep going.
			} while ( $parent->isSubPage() );
		}

		// Cache the permission.
		self::$_permissionCache[$cacheKey] = $hasPermission;

		return $hasPermission;
	}

	/**
	 * Get the semantic data of a page, where its restrictions are.
	 *
	 * The data of a page is removed from the store when the page is deleted,
	 * while the log entries about it remain, with its title and the reasons
	 * of what was done to it. For a page that does not exist, the
	 * restrictions can be read from its last deleted revision instead.
	 *
	 * @param Title $title
	 * @param bool $useDeleted Read the restrictions of a page that does not
	 *   exist from its last deleted revision.
	 * @return \SMW\SemanticData
	 */
	protected static function getSemanticData( Title $title, bool $useDeleted = false ) {
		$subject = DIWikiPage::newFromTitle( $title );
		if ( !$useDeleted || $title->exists() ) {
			return StoreFactory::getStore()->getSemanticData( $subject );
		}

		$semanticData = new \SMW\SemanticData( $subject );
		foreach ( static::getDeletedPageAclValues( $title ) as $property => $values ) {
			foreach ( $values as $value ) {
				$semanticData->addPropertyObjectValue(
					new DIProperty( $property ),
					is_bool( $value ) ? new \SMWDIBoolean( $value ) : new Blob( $value )
				);
			}
		}
		return $semanticData;
	}

	/**
	 * Get the last deleted revision of a page.
	 *
	 * @param Title $title
	 * @return \MediaWiki\Revision\RevisionRecord|null Null if the page has none.
	 */
	protected static function getLastDeletedRevision( Title $title ) {
		if ( !$title->canExist() ) {
			return null;
		}

		$key = $title->getPrefixedDBkey();
		if ( !array_key_exists( $key, self::$_deletedRevisionCache ) ) {
			$lookup = MediaWikiServices::getInstance()->getArchivedRevisionLookup();
			$revId = $lookup->getLastRevisionId( $title );
			self::$_deletedRevisionCache[$key] = $revId ?
				$lookup->getArchivedRevisionRecord( $title, (int)$revId ) : null;
		}
		return self::$_deletedRevisionCache[$key];
	}

	/**
	 * Get the content of the last deleted revision of a page as a revision
	 * the parser can transclude.
	 *
	 * The content of a deleted revision is only given out to users allowed
	 * to read deleted text, which the parser, parsing for everyone, is not.
	 *
	 * @param Title $title
	 * @return MutableRevisionRecord|false False if the page has no deleted
	 *   revision that can be read.
	 */
	protected static function getDeletedPageAsRevision( Title $title ) {
		$deleted = static::getLastDeletedRevision( $title );
		try {
			$content = $deleted ?
				$deleted->getContent( SlotRecord::MAIN, \MediaWiki\Revision\RevisionRecord::RAW ) : null;
		} catch ( \Throwable $e ) {
			$content = null;
		}
		if ( !$content ) {
			return false;
		}

		$revision = new MutableRevisionRecord( $title );
		$revision->setContent( SlotRecord::MAIN, $content );
		return $revision;
	}

	/**
	 * Read the restrictions of a deleted page from its last deleted revision.
	 *
	 * The revision is parsed the way it would be if the page was saved
	 * again, and the annotations Semantic MediaWiki collects are read from
	 * the result. The restrictions set by a template the page uses are thus
	 * found as well, which is how they are set on most wikis. Templates are
	 * used as they are now. For this parse:
	 *  - every template is expanded, whoever is asking: the output is
	 *    discarded, and a template the current user cannot read may be the
	 *    one restricting the page;
	 *  - a template deleted since, often along with the pages that used
	 *    it, is read from its own last deleted revision.
	 * See onBeforeParserFetchTemplateRevisionRecord() and
	 * fetchCurrentRevisionRecord().
	 *
	 * A revision holding neither a template nor an annotation ("{{" or "::")
	 * cannot restrict anything and is not parsed. The result is cached, as
	 * a list of log entries may name many deleted pages. If the revision
	 * cannot be read or parsed, the page is taken to be restricted to
	 * everyone but sacl-exempt users.
	 *
	 * @param Title $title A page that does not exist.
	 * @return array[] The values of each ACL property set: strings, or
	 *   booleans for the cascading of permissions.
	 */
	protected static function getDeletedPageAclValues( Title $title ): array {
		$revision = static::getLastDeletedRevision( $title );
		if ( !$revision ) {
			// Never existed, or its revisions were removed for good.
			return [];
		}

		$cache = MediaWikiServices::getInstance()->getMainWANObjectCache();
		return $cache->getWithSetCallback(
			$cache->makeKey( 'semanticacl-deleted-page-acl', 'v1', $revision->getId() ),
			self::DELETED_PAGE_ACL_TTL,
			static function () use ( $title, $revision ) {
				// Unknown to getAclValues(): denies access.
				$unreadable = [ '___VISIBLE' => [ 'unreadable deleted revision' ] ];

				try {
					$content = $revision->getContent( SlotRecord::MAIN, \MediaWiki\Revision\RevisionRecord::RAW );
				} catch ( \Throwable $e ) {
					$content = null;
				}
				if ( !$content ) {
					return $unreadable;
				}
				if ( !( $content instanceof WikitextContent ) ) {
					// Annotations are only made in wikitext.
					return [];
				}
				$text = $content->getText();
				if ( !str_contains( $text, '{{' ) && !str_contains( $text, '::' ) ) {
					return [];
				}

				$outerKeys = self::$_keys;
				$wasInLookup = self::$inDeletedPageLookup;
				self::$inDeletedPageLookup = true;
				try {
					// A parser of its own: this may run during another parse.
					$services = MediaWikiServices::getInstance();
					$output = $services->getParserFactory()->create()->parse(
						$text,
						$title,
						\ParserOptions::newFromAnon(),
						true,
						true,
						$revision->getId()
					);
					$semanticData = \SMW\Services\ServicesFactory::getInstance()
						->newParserData( $title, $output )->getSemanticData();
				} catch ( \Throwable $e ) {
					wfDebugLog( 'SemanticACL', 'Could not parse the last deleted revision of ' .
						$title->getPrefixedText() . ': ' . $e->getMessage() );
					return $unreadable;
				} finally {
					self::$inDeletedPageLookup = $wasInLookup;
					// The private link function may have run.
					self::$_keys = $outerKeys;
				}

				$values = [];
				foreach ( self::ACL_PROPERTIES as $property ) {
					foreach ( $semanticData->getPropertyValues( new DIProperty( $property ) ) as $value ) {
						$values[$property][] = $value instanceof \SMWDIBoolean ?
							$value->getBoolean() : $value->getString();
					}
				}
				return $values;
			}
		);
	}

	/**
	 * Get the ACL specifiers ('whitelist', 'users', 'public', 'key') a page
	 * sets for a type of permission.
	 *
	 * A page that names whitelisted groups or users without the 'whitelist'
	 * specifier itself (e.g. [[Visible to group::sysop]] alone) clearly means
	 * to restrict access, so the specifier is implied rather than leaving
	 * the page open to everyone.
	 *
	 * @param \SMW\SemanticData $semanticData The semantic data of the page
	 * @param string $prefix Either ___VISIBLE or ___EDITABLE
	 * @return \SMWDataItem[]
	 */
	protected static function getAclValues( $semanticData, string $prefix ): array {
		$values = $semanticData->getPropertyValues( new DIProperty( $prefix ) );

		foreach ( $values as $value ) {
			if ( strtolower( $value->getString() ) === 'whitelist' ) {
				return $values;
			}
		}

		if ( $semanticData->getPropertyValues( new DIProperty( "{$prefix}_WL_GROUP" ) ) ||
			$semanticData->getPropertyValues( new DIProperty( "{$prefix}_WL_USER" ) )
		) {
			$values[] = new Blob( 'whitelist' );
		}

		return $values;
	}

	/**
	 * Whether a set of ACL audience values can make the permission verdict
	 * vary from one user to another. 'public' grants everyone and is very
	 * common as an explicit annotation (e.g. on file pages cleared for
	 * public viewing), so a page whose only ACL value is 'public' renders
	 * identically for every user and must stay cacheable.
	 *
	 * @param \SMW\DataItems\SMWDataItem[] $values audience specifier values
	 * @return bool
	 */
	protected static function aclValuesVaryByUser( $values ) {
		foreach ( $values as $value ) {
			if ( strtolower( $value->getString() ) !== 'public' ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a parent page cascades its permissions onto this subpage.
	 * Walks the parent chain the same way the cascading lookup in
	 * hasPermission() does, but only checks for the cascade flag — the
	 * actual ACL evaluation is left to that lookup.
	 *
	 * @param Title $title
	 * @return bool
	 */
	protected static function inheritsCascadingPermissions( $title ) {
		$config = MediaWikiServices::getInstance()->getMainConfig();

		if ( self::$inCascadingLookup ||
			!$config->get( 'SemanticACLEnableCascadingACL' ) ||
			!$title->isSubPage()
		) {
			return false;
		}

		$parent = $title;

		do {
			$parent = $parent->getBaseTitle();

			if ( !$parent->exists() ) {
				if ( !$parent->isSubPage() ) {
					break;
				}
				// Skip page, it does not exist.
				continue;
			}

			$cascade = StoreFactory::getStore()->getSemanticData(
				DIWikiPage::newFromTitle( $parent )
			)->getPropertyValues( new DIProperty( '___CASCADE_PERMISSIONS' ) );

			if ( isset( $cascade[0] ) && $cascade[0]->getBoolean() ) {
				return true;
			}
		} while ( $parent->isSubPage() );

		return false;
	}

	/**
	 * Disable caching for the page currently being rendered.
	 */
	/** @var ?\ReflectionProperty Cached reflection for Parser::$mOutput. */
	private static ?\ReflectionProperty $mOutputRef = null;

	protected static function disableCaching() {
		$parser = MediaWikiServices::getInstance()->getParser();

		// Parser::getOutput() emits E_USER_DEPRECATED when called before the
		// parser has been initialized (since MW 1.42). PHP offers no public API
		// to test for this, so we inspect the uninitialized typed property via
		// reflection
		self::$mOutputRef ??= new \ReflectionProperty( $parser, 'mOutput' );
		if ( self::$mOutputRef->isInitialized( $parser ) ) {
			/* This method is only reached when ACL data can influence the
			 * rendering (see hasPermission()). Such a parse is not safe to
			 * share with ANY other viewer — the parser cache is keyed on
			 * parser options, not identity — so it is always invalidated:
			 * a privileged user's parse may embed restricted content, an
			 * unprivileged user's parse embeds the denial notice. */
			$parser->getOutput()->updateCacheExpiry( 0 );
		}

		/* The HTTP/CDN cache, by contrast, only ever stores responses to
		 * anonymous sessionless requests — MediaWiki marks everything else
		 * Cache-Control: private — and the canonical anonymous rendering is
		 * identical for every anonymous visitor, ACLs included. It therefore
		 * stays enabled except when this request can produce a NON-canonical
		 * rendering:
		 *  - a registered user (their rendering reflects their rights;
		 *    redundant with core's session guards, kept as defense in depth);
		 *  - a request carrying a private-link key (the response would be
		 *    cached under the keyed URL and keep serving the page after the
		 *    key is rotated, since edits only purge canonical URLs);
		 *  - a whitelisted IP (bypasses ACLs entirely).
		 */
		$context = RequestContext::getMain();
		$request = $context->getRequest();
		$whitelistIPs = MediaWikiServices::getInstance()->getMainConfig()
			->get( 'SemanticACLWhitelistIPs' );

		if ( $context->getUser()->isRegistered()
			|| $request->getVal( self::URL_ARG_NAME ) !== null
			|| ( $whitelistIPs !== null && in_array( $request->getIP(), $whitelistIPs ) )
		) {
			$context->getOutput()->disableClientCache();
		}
	}

	/**
	 * Reset the permission cache. Intended for use in integration tests where
	 * multiple users are checked against the same page within a single test.
	 */
	public static function resetPermissionCache(): void {
		self::$_permissionCache = [];
		self::$_deletedRevisionCache = [];
		self::$_changedPageCache = [];
	}

	/**
	 * Files that have not been categorized most likely have an unknown status when it comes to author's rights.
	 * This function tests if a file is part of a category for files whose's permissions have been set.
	 *
	 * @param Title $title the title of the file
	 * @return bool if the file has been properly categorized
	 */
	protected static function fileHasRequiredCategory( $title ) {
		$publicImagesCategory = static::getConfigWithDeprecatedFallback(
			'SemanticACLPublicImagesCategory', 'PublicImagesCategory'
		);

		if ( $publicImagesCategory && $title->getNamespace() === NS_FILE ) {
			/* Not Article::newFromTitle(): its ArticleFromTitle hook lets other
			 * extensions (e.g. ApprovedRevs) substitute a plain Article, which
			 * has neither getFile() nor getForeignCategories(). */
			$page = MediaWikiServices::getInstance()->getWikiPageFactory()->newFromTitle( $title );
			$file = $page->getFile();

			if ( !$file->isLocal() ) {
				// Foreign files are always shown.
				return true;
			}

			foreach ( $page->getForeignCategories() as $category ) {
				$normalized = str_replace( ' ', '_', $publicImagesCategory );
				if ( $category->getDBkey() === $normalized ) {
					return true;
				}
			}

			return false;
		}

		return true;
	}

	/**
	 * Get a config value, falling back to a deprecated global if the old
	 * name is still set in LocalSettings.php.
	 *
	 * @param string $newName The current config key (without "wg" prefix)
	 * @param string $oldName The deprecated global name (without "wg" prefix)
	 * @return mixed The config value
	 */
	private static function getConfigWithDeprecatedFallback( $newName, $oldName ) {
		$globalName = 'wg' . $oldName;
		if ( !empty( $GLOBALS[$globalName] ) ) {
			wfDeprecated(
				"\$$globalName was replaced with \$wg$newName", '0.3'
			);
			return $GLOBALS[$globalName];
		}
		return MediaWikiServices::getInstance()->getMainConfig()->get( $newName );
	}
}
