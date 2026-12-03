---
title: "Plan: Replace the deprecated addslashes_gpc() with wp_slash()"
description: "WordPress 7.0 deprecates addslashes_gpc(); swap the two search-WHERE call sites to wp_slash(), its only body since 3.6, and release 2.1.9."
status: done
date: 2026-12-03
size: trivial
specs: []
---

## Intent

WordPress 7.0 deprecates `addslashes_gpc()` in favor of `wp_slash()` (Trac [r61590](https://core.trac.wordpress.org/changeset/61590): "the former is just a wrapper for the latter"). `Plugin::posts_where_request()` calls it twice while building the extra search `WHERE` clause (once per search term, once per matching stored original), so every site search on WordPress 7.0+ emits a deprecation notice per term. Sites install this plugin from Composer, so the fix has to ship as a release.

Success: a site search emits no `addslashes_gpc()` deprecation on WordPress 7.0+, the generated SQL is unchanged, and 2.1.9 is tagged on `main-built`.

## Acceptance criteria

- `Plugin::posts_where_request()` emits no errors or deprecations for a quoted search term that also matches a stored translation (regression test in `tests/Plugin/Plugin_Tests.php`).
- The generated clause still slashes quotes in both the search term and the matching original (`LIKE '%it\'s%'`).
- No `addslashes_gpc()` call remains: `git grep addslashes_gpc -- '*.php'` only hits the regression test's docblock.
- `npm run test:php` green.

## Non-goals

- Rewriting the interpolated `LIKE` clauses with `$wpdb->prepare()` and `$wpdb->esc_like()`, the way `WP_Query::parse_search()` builds them today. That changes the escaping function, not just its name; see Rulings and Deferred.
- Any other WordPress 7.0 deprecation; this plan covers the one reported.

## Design

Replace `addslashes_gpc( $term )` with `wp_slash( $term )` at both call sites in `src/Plugin.php`. Since WordPress 3.6, `addslashes_gpc()` is `return wp_slash( $gpc );` and the plugin requires WordPress 6.0, so the output is identical on every supported version. The security guide's rule for edited legacy queries ("keep every interpolated value escaped") is met because the escaping is unchanged.

Runner-up: `$wpdb->prepare()` with `$wpdb->esc_like()` lost because the request is the behavior-preserving swap the deprecation itself names; it stays in Deferred.

Testing: a PHPUnit test seeds one stored translation whose `translated` value is the quoted search term, drives `pre_post_search()` and then `posts_where_request()` through the suite's `call_capturing_errors()` helper, asserts no captured errors (the deprecation is an `E_USER_DEPRECATED` on 7.0+), and asserts the slashed `LIKE` fragments produced by both call sites.

## Spec delta

None. `docs/specs/` has no feature specs yet; this restores intended behavior on WordPress 7.0 without changing it.

## Docs impact

- `CHANGELOG.md`: one `### Fixed` line under `## [Unreleased]`, moved under `## [2.1.9]` by the version bump commit.
- `docs/guides/security.md`: no change; the swap follows its "keep every interpolated value escaped" rule.

## Decisions

None. No strong decision: the behavior is unchanged.

## Tasks

1. **Plugin** (`src/Plugin.php`, `tests/Plugin/Plugin_Tests.php`, `CHANGELOG.md`): the two swaps and the regression test. Commit: `fix(Plugin): replace deprecated addslashes_gpc() with wp_slash()`.
2. **Release** (`constants.php`, `open-transposh.php`, `CHANGELOG.md`): commit `chore: update plugin version to 2.1.9`, then tag `2.1.9` on the `main-built` build of that commit per `docs/guides/releasing.md`.

## Rulings

- [sql] keep slash-escaping (`wp_slash()`); do not switch these two interpolations to `esc_sql()` or `$wpdb->prepare()` — the request is the like-for-like swap the deprecation names, and mixing a hardening rewrite into a release fix hides the behavior change — cost if wrong: low, a follow-up can harden the clause on its own.

## Deferred

- Harden `Plugin::posts_where_request()` so its `LIKE` clauses are built with `$wpdb->prepare()` and `$wpdb->esc_like()` (charset-aware escaping, as `docs/guides/security.md` asks of rewritten queries). `wp_slash()`'s own documentation says it is not for data going straight into SQL, which is equally true of the `addslashes_gpc()` it replaces.
