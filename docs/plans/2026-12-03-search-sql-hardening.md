---
title: "Plan: Harden the translated-search SQL behind characterization tests"
description: "Pin what site search returns today, build the search WHERE clause and its translation lookup with $wpdb->prepare(), match LIKE metacharacters literally, and stop trimming n and r from search terms; release 2.1.10."
status: in-progress
date: 2026-12-03
size: bounded
specs: ["search"]
---

## Intent

`Plugin::posts_where_request()` adds `OR` clauses so a search also finds posts whose original text has a stored translation containing the search term, and `Database::get_orignal_phrases_for_search_term()` finds those originals. Both interpolate values into SQL after escaping them by hand (`wp_slash()` since 2.1.9; `esc_sql()` in the lookup), which `docs/guides/security.md` asks rewritten queries to replace with `$wpdb->prepare()`.

Measured on the wp-env dev site (WordPress 7.1.5, utf8mb4) for 15 inputs, a `prepare()`-based build produced byte-identical SQL and returned identical posts, so that swap is safe to make. The same measurement exposed two older defects in the same code:

- `trim( $a, "\"'\\n\\r " )` (from e3d1c4f) is a backslash, `n`, backslash, `r` inside a double-quoted string, so every search term loses leading and trailing `n`, `r` and `\`: `run` is searched as `u` (six unrelated fixture posts instead of one), `new road` as `ew road`.
- `%`, `_` and `\` reach `LIKE` unescaped, so they act as metacharacters: `foo_bar` also matches `foo bar`, `100%` also matches `100 things`, and `C:\path` matches `C:path` while missing `C:\path`.

Success: the suite pins the SQL and the posts each search returns before anything changes; the `prepare()` swap leaves every pinned expectation untouched; the two fixes change only the expectations they name; 2.1.10 is tagged on `main-built`.

## Acceptance criteria

- Tests in `tests/Plugin/Plugin_Tests.php` and `tests/Database/Database_Tests.php` pin the generated clause, the extracted terms, and the posts returned for a plain word, an apostrophe, a quoted phrase, an accented word, several terms, sentence and exact modes, and a stored translation; they pass unchanged before and after the `prepare()` swap.
- No value is interpolated into SQL by `posts_where_request()`: the only strings appended to the clause are `$wpdb->prepare()` results. WordPress Coding Standards cannot check this method, because it returns SQL for WordPress to execute instead of passing it to `$wpdb`, so the pinned expectations are the proof.
- A term containing `_`, `%` or `\` matches literally in both the clause and the lookup: `foo_bar` no longer matches `foo bar`, and `C:\path` finds `C:\path`.
- Search terms keep leading and trailing `n`, `r` and `\`: `run` searches for `run`.
- `npm run test:php` is green and `docs/specs/search.md` describes the shipped behavior.

## Non-goals

- Restoring the WordPress core search features the override drops (`-term` exclusion, `post_excerpt` matching, relevance ordering, stopword handling). `pre_post_search()` blanks `s`, so core's `parse_search()` emits nothing and the plugin's 2.8.6-era port replaces it wholesale; changing that means appending to core's search instead of replacing it, a redesign of its own.
- Reading `sentence` and `exact` from the `WP_Query` the filter receives rather than from the global `$wp_query`.
- Dropping the empty term that a quoted phrase containing a newline produces (`LIKE '%%'`, harmless outside exact mode).
- The other legacy `esc_sql()` interpolations across the code base; the security guide tracks them.

## Design

**Tests first.** `Plugin_Tests` gets a `search_clause_for()` helper that drives `pre_post_search()` and then `posts_where_request()` with the term slashed the way `wp_magic_quotes()` slashes `$_GET['s']`, captures PHP errors (a deprecation fails the test), and returns the clause after `$wpdb->remove_placeholder_escape()` so the same expectations hold once `prepare()` masks `%`. Two data providers separate the behaviors that must survive every step from the quirks that steps 3 and 4 deliberately flip. Behavioral tests register the two hooks exactly as the plugin does when `enable_search_translate` is on, run a real `WP_Query`, and compare post IDs against fixture posts and one stored translation.

**Step 2, `prepare()`.** A private `Plugin::get_post_like_clause( $wildcard, $term )` returns `(posts.post_title LIKE %s) OR (posts.post_content LIKE %s)` prepared with the pattern as an argument. The three call sites compose it with the same parentheses and connectives as today, so the SQL is byte-identical. `%` wildcards travel inside the argument, never in the query text, so no `%%` doubling is needed. As in core's `parse_search()`, the returned clause keeps WordPress's placeholder mask until `$wpdb->query()` removes it.

**Step 3, `esc_like()`.** The helper builds the pattern as `$wildcard . $wpdb->esc_like( $term ) . $wildcard`. The lookup is rewritten the same way: `$wpdb->prepare()` with the language and the pattern as arguments, `esc_like()` on the decoded term, and the short-term guard measured on that decoded term (today it measures the escaped string; see Rulings).

**Step 4, trim.** `trim( $a, "\"'\n\r\t\v " )`, the list Transposh 1.0.11 uses: quotes and whitespace, no letters.

Runner-up for step 3, escaping only `\` so `%` and `_` stay wildcards, lost because literal matching is what WordPress search does and a half fix leaves the plugin diverging from core. Runner-up for the whole change, replacing the 2.8.6 port with a filter that appends the translation clauses to core's search, is deferred (Non-goals).

## Spec delta

- `docs/specs/search.md`: ADDED in step 1 with today's rules, quirks included; step 3 MODIFIES the metacharacter rule; step 4 MODIFIES the term rule.

## Docs impact

- `CHANGELOG.md`: one `### Changed` line with step 2 and one `### Fixed` line each with steps 3 and 4, moved under 2.1.10 by the version bump commit.
- `docs/guides/security.md`: no change; the rewrite follows its `$wpdb->prepare()` rule.
- `docs/guides/compatibility.md`: no change; none of its identifiers is touched.

## Decisions

- [0003: Match LIKE metacharacters literally in search](../decisions/0003-match-search-wildcards-literally.md)

## Tasks

Each is one commit carrying its code, tests, spec, and changelog line:

1. **Characterize** (`tests/Plugin/Plugin_Tests.php`, `tests/Database/Database_Tests.php`, `docs/specs/search.md`): pin today's SQL, terms, and results. Commit: `test(Plugin): characterize the translated search before hardening its SQL`.
2. **Prepare** (`src/Plugin.php`, `CHANGELOG.md`): Commit: `refactor(Plugin): build the search WHERE clause with wpdb::prepare()`.
3. **Metacharacters** (`src/Plugin.php`, `src/Database.php`, tests, spec, changelog): Commit: `fix(Plugin): match LIKE metacharacters literally in search`.
4. **Trim** (`src/Plugin.php`, tests, spec, changelog): Commit: `fix(Plugin): stop trimming n and r from search terms`.
5. **Release** (`constants.php`, `open-transposh.php`, `CHANGELOG.md`): Commit `chore: update plugin version to 2.1.10`, then tag `2.1.10` on its `main-built` build per `docs/guides/releasing.md`.

## Rulings

- [tests] drive the search through `pre_post_search()` and the global `$wp_query`, as production does, instead of reflecting into the private `search_s` — same path a site search takes — cost if wrong: low.
- [tests] unmask `prepare()`'s placeholder in the helper with `$wpdb->remove_placeholder_escape()` (public since 4.8.3) rather than assert on masked SQL — expectations stay readable and identical across step 2 — low.
- [lookup] measure the three-character guard on the decoded term, not on its SQL-escaped form — the old order was an accident of `esc_sql()` running first; a two-character term containing a quote is no longer looked up — cost if wrong: low, such a term is too short to be a stored phrase worth a clause.
- [spec] create `docs/specs/search.md` although no specs existed — this change alters what visitors see and the spec template asks for same-commit updates — cost if wrong: low, a short file to maintain.
- [tests] keep the quirks in a provider that names them, so the commits that fix them show up in review as expectation changes — low.

## Deferred

- Append the translation clauses to core's search instead of replacing it, restoring `-term` exclusion, `post_excerpt` matching, relevance ordering, and stopword handling.
- Take `sentence` and `exact` from the `WP_Query` the filter receives, so secondary search queries honor their own flags.
- Drop empty terms (a quoted phrase containing a newline yields one).
