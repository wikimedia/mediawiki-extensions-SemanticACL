# Changelog

All notable changes to the SemanticACL extension are documented in this file.

## 0.7.0 (2026-12-08)

* **Requires MediaWiki 1.44 or later** (was 1.43): the classes of the
  changes lists and of the logs the extension now relies on only have
  their namespaced names since 1.44
* Fix restricted pages leaking through Special:Contributions, which
  listed their title and the summary of each edit to users who cannot
  read them, including where the special page is included in another
  page (`{{Special:Contributions/…}}`, as in user page templates). The
  lines about such pages are now hidden, as are the lines of
  Special:DeletedContributions. The lines and feed items
  StructuredDiscussions (Flow) adds for a board that cannot be read are
  hidden too; Flow must be loaded before SemanticACL for its lines to be
  hidden
* Fix restricted pages leaking through the other lists of changes, which
  showed their title and the summary of each change or the reason of
  each log entry:
  * Special:RecentChanges, Special:Watchlist and
    Special:RecentChangesLinked, in both display modes (one line per
    change and grouped by page). In grouped mode, the changes are left
    out before they are grouped, so the header of a group of log entries
    does not list the users who made the hidden ones
  * Special:Log, including an entry about a readable page naming a
    restricted one, such as a move of a readable page to a restricted
    title
  * Special:NewPages

  The hooks of Special:Log and Special:NewPages cannot drop a line: it
  is emptied and hidden with a style (`ext.semanticacl.styles`), so the
  source of the page still tells how many lines were hidden
* Fix restricted pages leaking through the RSS and Atom feeds. Each item
  of the feed of Special:NewPages (`Special:NewPages?feed=atom`) held the
  whole wikitext of the new page, and the feed of the recent changes
  (`action=feedrecentchanges`, which `Special:RecentChanges?feed=atom`
  redirects to) the title and the summary of each change. MediaWiki
  prints feeds item by item without any hook, so SemanticACL now replaces
  the classes printing them (`$wgFeedClasses`) with ones leaving out the
  items about pages the reader cannot read. This covers every feed of the
  wiki. A class set by the wiki or by another extension is left alone,
  and the feeds it prints are then not filtered
* Fix log entries about a readable page naming a restricted one, such as
  a move of a readable page to a restricted title, showing that title in
  the feeds and in `list=logevents`, `list=recentchanges` and
  `list=watchlist` of the API

* Fix deleted pages losing their restrictions: the semantic data of a
  page is removed when the page is deleted, so the log entries about a
  restricted page (its creation, moves, deletion…), with its title and
  the reasons given, became visible to everyone. The read restrictions of
  a page that does not exist are now read from its last deleted revision
  wherever something about a page is listed (lists of changes, logs, API,
  feeds):
  * the revision is parsed, so restrictions set by a template the page
    used are found, including a template the reader cannot read and a
    template deleted since (read from its own last deleted revision);
    templates are used as they are now
  * the subpages of a deleted page cascading its permissions stay
    restricted if deleted too; a subpage that still exists is not
    restricted by a deleted parent
  * users who could read the page still see its entries
  * the title of a deleted page stays open: it can be viewed, the lines
    of its deletion log being hidden, and created again by anyone allowed
    to create pages; the page then follows its own restrictions
  * the result is cached for a day per deleted revision

* Fix moved pages leaking under their former title. Changes, log entries
  and feed items keep the title a page had when they were made; once a
  restricted page is moved, that title is a redirect, or nothing, that
  anyone can read, so the summaries of its edits, the reasons of its log
  entries and, in the feeds, its content were shown. The page is now
  followed from a former title: by its page id where there is one, by the
  revision a feed item links to, and otherwise through the redirect left
  behind and the moves logged from that title. As a side effect, the
  changes made to a redirect to a restricted page are hidden
* Fix changes of category membership (`$wgRCWatchCategoryMembership`)
  naming a restricted page added to or removed from a readable category.
  In `list=recentchanges` of the API, such a change is left out for
  users who are not `sacl-exempt` when it is asked for with its comment
  but without its ids (`rcprop=ids`), as the page cannot be told
* Fix restricted pages leaking through the REST API (`rest.php`). The
  legacy routes of Parsoid (`/{domain}/v3/page/…` and
  `/{domain}/v3/transform/…`, registered while `$wgParsoidEnableREST` is
  true, the default) check no right: they served the wikitext and HTML of
  any page to anyone, old revisions included, and a revision could be
  asked for by its id with the title of another page, so every restricted
  revision could be read by trying the ids one by one. SemanticACL now
  refuses (403) every REST request naming, in its path (`{title}`,
  `{revision}`) or, for Parsoid, in its body (`original.title`,
  `original.revid`), a page the user cannot read or a revision of such a
  page (`RestCheckCanExecute` hook)
* Fix subpages of a restricted parent with a private link key
  (`[[Visible to::key]]`) leaking through queries (`{{#ask}}`,
  Special:Ask, `action=ask`) when the parent itself queries its subpages,
  as a page listing meetings or tasks does. To find the key, the parent is
  preprocessed while its restrictions are read for a subpage, which runs
  its queries: the subpages they list were checked without the
  restrictions of their parent, so found readable, and that verdict was
  cached for the rest of the request. All of them but the first were then
  listed to anyone
* Fix restricted pages leaking through Special:EditTags, which lists the
  revisions or the log entries whose ids it is given, with the title of
  their page, their author and their summary or reason, to any user
  allowed to change tags (by default every registered user): every
  restricted revision could be read by trying the ids one by one. The
  page is now refused when one of the ids is about a page the user cannot
  read, which also keeps the tags of such revisions and log entries from
  being changed
* Checking a page with a private link key (`[[Visible to::key]]`) no
  longer expands the page when the request carries no key, as nothing
  could then match. Expanding the page runs everything it holds, its
  queries included, and was done for every such page of every list
  (lists of changes, logs, query results, API), making them very slow

## 0.6.0 (2026-12-01)

* **Behaviour change:** incomplete or mistyped restrictions now deny
  access instead of leaving the page open to everyone:
  * `[[Visible to::key]]` with no other `Visible to` value made the page
    public; the private link is now the only way in
  * an unrecognized value (e.g. `[[Visible to::user]]` instead of
    `users`) was ignored; it now denies access to everyone but
    `sacl-exempt` users
  * `Visible to group`/`Visible to user` (and their `Editable by`
    counterparts) set without the `whitelist` value were ignored; the
    whitelist is now implied
* Fix restricted pages leaking through the API to users who cannot read
  them:
  * `action=query` listed them (`list=allpages`, generators, `pageids`,
    redirects, links of other pages…) and returned their page properties
    (including the description Description2 copies from the first
    paragraph of the page), categories, links, templates and page info,
    as those modules do not check the read permission. Entries about
    such pages are now removed from the results. A title explicitly
    asked for with `titles` is kept, reduced to its page id, namespace
    and title, with a warning
  * `action=opensearch` completed their titles in search suggestions
  * `action=smwbrowse` returned their semantic data (`browse=subject`,
    now refused) and listed them (`browse=page` and `browse=psubject`,
    now filtered)
* Fix a private-link key added by a transcluded template or module
  granting access to the page: the last `{{#SEMANTICACL_PRIVATE_LINK:}}`
  call won, so whoever could edit a template used by a key-protected
  page could read it with a key of their own. A page must now define
  exactly one key (repeating the same key, or setting it through a
  template parameter, still works); conflicting keys grant nothing
* Fix restricted subpages leaking through the parser cache of pages
  embedding SMW queries: a result whose restriction is inherited (a
  subpage under a cascading parent, a talk page following its subject)
  did not disable caching, so a rendering made for a user allowed to
  see it could be served to everyone
* Fix a fatal error (`Call to undefined method Article::getFile()`) when
  checking the public images category of a file page whose `Article`
  was replaced by another extension through the `ArticleFromTitle` hook
  (e.g. ApprovedRevs on approvable file pages)
* Fix restricted pages being readable through the parser's current
  revision lookup, which bypassed the ACLs: a Lua module could return
  the wikitext of any page with `mw.title:getContent()`, and
  `{{PAGESIZE:}}`, `{{REVISIONUSER:}}` and similar parser functions
  exposed metadata. Those lookups now treat a page the current user
  cannot read as missing
* Add `SemanticACL::enforceInCliMode()` so maintenance scripts can opt in
  to ACL checks, which are skipped in command line mode by default (e.g. a
  sitemap generator excluding pages anonymous users cannot read)
* Stop disabling the parser cache when an SMW query result is merely
  edit-restricted: only a non-public `Visible to` value can make the
  result list vary by viewer, so a non-public `Editable by` value on a
  result (e.g. an edit-whitelisted article listed on a portal page) no
  longer makes the embedding page uncacheable

## 0.5.2 (2026-07-23)

* Keep pages whose only ACL value is `public` cacheable: an explicit
  `[[Visible to::public]]` annotation (common on file pages cleared for
  public viewing) grants everyone by definition, but still counted as
  "verdict may vary by user" and disabled caching for the page — and
  for every page embedding such a file or template

## 0.5.1 (2026-07-22)

* Fix pages containing any image or template transclusion never being
  cacheable: the file/bad-image and template permission checks that run
  during every parse unconditionally disabled the parser cache and
  client/CDN caching for the host page. Caching is now only disabled
  when the verdict can vary by user — the checked page carries ACL
  properties for the action (or visibility properties, for edit checks),
  is a non-categorized file while a public images category is required,
  or inherits ACLs from a parent with cascading permissions. The
  decision still happens before the `sacl-exempt` and whitelisted-IP
  early-returns, so a privileged rendering of protected content can
  never enter a shared cache
* Keep ACL pages HTTP-cacheable for plain anonymous requests: the
  HTTP/CDN cache only ever stores anonymous responses, and the
  canonical anonymous rendering (including denials and filtered
  results) is identical for every anonymous visitor. The client cache
  is now only disabled for requests that can produce a non-canonical
  rendering — registered users, requests carrying a private-link key
  (whose response would outlive key rotation under the keyed URL), and
  ACL-whitelisted IPs. The parser cache, being shared across all
  users, is still always invalidated on ACL-influenced renderings
* Fix a fatal error on every view of a page carrying a malformed
  `Visible to user` value (the invalid title parsed to null and crashed
  the whitelist comparison); such values now simply never match
* Fix `{{#SEMANTICACL_PRIVATE_LINK:}}` emitting a bogus URL (with the
  "disabled" notice embedded as the key) when private links are turned
  off; it now returns the notice itself
* Prevent a private-link key defined by another page parsed earlier in
  the same request from granting access to a page that declares the
  `key` audience without defining a key of its own
* Fix the six ACL property descriptions never appearing on
  Special:Properties (they were registered under property ids with two
  leading underscores instead of three)
* Guard `onBadImage()` against invalid file names that fail title
  parsing instead of throwing a fatal error
* Compare private-link keys in constant time (`hash_equals()`)
* Fix a private link key being ignored on a page that also defines a group
  or user whitelist. Multiple `Visible to` audience specifiers are now
  combined as a logical AND (the safest, most restrictive verdict wins),
  while a matching private link key acts as a separate override that grants
  read access regardless of the audience verdict, independent of the order
  in which the Semantic MediaWiki store returns the values

## 0.5 (2026-04-18)

* Add comprehensive PHPUnit integration test suite (49 tests, 107
  assertions) covering visibility, editability, whitelist, private
  links, cascading ACL, talk pages, Flow topics, SMW query filtering,
  search result filtering, IP whitelist, image/file protection, template
  transclusion denial, and end-to-end rendering
* Allow talk pages to define their own ACL annotations before falling
  back to the subject page (requires the talk namespace to have
  semantic links enabled in `$smwgNamespacesWithSemanticLinks`);
  missing permission types fall back to the subject page individually
  and cascading ACL is not supported for talk pages
* Fix visibility-only restriction not implying edit restriction: a page
  with `[[Visible to::users]]` but no `Editable by` annotation now
  correctly denies editing to users who cannot read it

## 0.4 (2025-08-30)

* Add support for Semantic MediaWiki 5.0+ (T392202)
* Require MediaWiki 1.43+
* Move template access denial markup from i18n messages to PHP using
  `Html::errorBox()`, making CSS class changes transparent to
  translators (T304760)

## 0.3 (2024-08-23)

* Implement cascading ACL: parent pages can cascade their permissions to
  subpages via `[[Cascade permissions to subpages::true]]`
  (off by default, enable with `$wgSemanticACLEnableCascadingACL`)
* Migrate to the `BeforeParserFetchTemplateRevisionRecord` hook,
  replacing the deprecated `ParserFetchTemplate`
* Fix deprecated `errorbox` CSS class, now uses `mw-message-box-error`
  (T304760)
* Rename configuration variables to conform with MediaWiki naming
  conventions: `$wgEnablePrivateLinks` -> `$wgSemanticACLEnablePrivateLinks`,
  `$wgPublicImageCategory` -> `$wgSemanticACLPublicImagesCategory`
* Fix inverted CLI-mode ACL bypass logic

## 0.2b (2020-03-20)

* Migrate to `extension.json` architecture
* Add support for private links via `{{#SEMANTICACL_PRIVATE_LINK:...}}`
  parser function and `semanticacl-key` query parameter
* Filter restricted pages from SMW `#ask` query results (T242699)
* Make user group comparison case insensitive
* Fix private link key retrieval when inside a template
* Fix parser recursive processing error with template permission checks
* Fix multiple template permission check
* Create new Parser instance to avoid interference with main Parser
* Handle missing `RequestContext::getMain()->getTitle()` in CLI mode
* Fix key access

## 0.2 (2019-12-20)

* Major rewrite by Antoine Mercier-Linteau
* Port to Semantic MediaWiki 3.0+
* Add support for image/file access control via `onBadImage` hook
* Add support for template transclusion access control via
  `ParserFetchTemplate` hook
* Add support for Flow extension: topics inherit their board page's ACL
* Add talk page ACL inheritance from subject page
* Add `view-non-categorized-media` user right and
  `$wgPublicImageCategory` configuration
* Add IP whitelist support via `$wgSemanticACLWhitelistIPs`
* Add `sacl-exempt` to `$wgAvailableRights`
* Add edit restriction properties (`Editable by`, `Editable by group`,
  `Editable by user`)

## 0.1 (2011-05-24)

* Initial release by Andrew Garrett (Werdna)
* Basic page visibility control using semantic properties
  (`Visible to`, `Visible to group`, `Visible to user`)
* Whitelist support for groups and individual users
* `sacl-exempt` permission for sysops to bypass ACL
