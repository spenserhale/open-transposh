---
title: Search
description: "What site search matches when the translation filter is active: a visitor searches in their own language and also finds posts whose original text translates to the term."
status: current
---

## Intent

A visitor on a translated site types a search in the language they are reading. The plugin extends WordPress search so that the term also finds posts whose original text has a stored translation containing it. To do so it builds the search SQL itself.

## Behavior

Active when the `enable_search_translate` option is on (the default) and the request carries a search term. The plugin takes the term off the main query before WordPress builds its search SQL, then adds its own clause through the `posts_where_request` filter:

- The search string is split on whitespace, commas, `+` and quotes. A quoted phrase without a line break becomes one term with its quotes removed.
- A post matches when its title or content contains every term. When there is more than one term, the whole search string is also matched as one phrase.
- For each term at least three characters long (counted after SQL escaping), stored translations in the target language whose translated text contains the term add their original phrases to the match. When one original contains another, only the shorter is kept. The typed term is HTML-decoded before it is matched.
- A `sentence` search treats the whole string as one term; an `exact` search drops the `%` wildcards. Both flags are read from the main query.
- Password-protected posts are excluded for visitors who are not logged in.

Known defects today:

- Leading and trailing `n`, `r` and `\` are trimmed from every term: `run` is searched as `u`, `new road` as `ew road`.
- `%`, `_` and `\` act as `LIKE` metacharacters in the post clause and in the translation lookup: `foo_bar` also matches `foo bar`, and `C:\path` matches `C:path` while missing `C:\path`.

## Acceptance criteria

- A search for a stored translation finds the post holding the original text (`tests/Plugin/Plugin_Tests.php::testSearchFindsTheOriginalOfAStoredTranslation`).
- Every term must match, and the whole phrase is also tried (`tests/Plugin/Plugin_Tests.php::testSearchRequiresEveryTermToMatch`).
- Quotes and accented characters match (`tests/Plugin/Plugin_Tests.php::testSearchMatchesQuotesAndAccents`).
- The generated clause is pinned character for character (`tests/Plugin/Plugin_Tests.php::testSearchClauseForTypedTerm`), as are `sentence` and `exact` modes (`testSentenceSearchUsesTheWholeStringAsOneTerm`, `testExactSearchDropsTheWildcards`).
- The lookup keeps the shortest of nested originals and decodes the typed term (`tests/Database/Database_Tests.php::testGetOriginalPhrasesForSearchTermDecodesEntitiesAndKeepsTheShortestOriginal`).

## Non-goals

- `-term` exclusion, `post_excerpt` matching, relevance ordering and stopword handling as WordPress core search applies them: the plugin's clause replaces core's.
- Secondary search queries honoring their own `sentence` and `exact` flags; the clause reads the main query's.

## Constraints

- Runtime: PHP 8.1 and WordPress 6.0.
- SQL: rewritten queries are built with `$wpdb->prepare()` (`docs/guides/security.md`).

## Decisions

- None recorded yet; the [hardening plan](../plans/2026-12-03-search-sql-hardening.md) lands one with its literal-matching step.
