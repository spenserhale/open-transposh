---
title: "0003: Match LIKE metacharacters literally in search"
description: "Search terms containing %, _ or \ match those characters, as they do in WordPress search, instead of acting as SQL wildcards."
status: accepted
date: 2026-12-03
decision-makers: "Spenser Hale (approved the plan), agent (drafting)"
---

## Context

`Plugin::posts_where_request()` and `Database::get_orignal_phrases_for_search_term()` interpolate each search term into a `LIKE` pattern without escaping the pattern's metacharacters. Measured on the wp-env dev site with WordPress 7.1.5 ([plan](../plans/2026-12-03-search-sql-hardening.md)): searching `foo_bar` also returned `foo bar` (`_` matches any single character), `100%` also returned `100 things`, and `C:\path` returned `C:path` while missing `C:\path`, because `\` is `LIKE`'s escape character. WordPress core escapes these (`WP_Query::parse_search()` passes every term through `$wpdb->esc_like()`, available since 4.0).

Forces: Open Transposh replaces Transposh, whose search behaved this way, but `docs/guides/compatibility.md` lists no search semantics among the identifiers to keep, and no documentation ever promised wildcards. The clause was being rewritten with `$wpdb->prepare()` anyway (the security guide's rule for rewritten queries), which is the moment to choose.

## Options considered

1. **Escape the metacharacters with `$wpdb->esc_like()` in the clause and the lookup**: terms match literally, as in core. Costs: a deliberate change in what some searches return; anyone who typed `_` expecting "any character" loses that.
2. **Escape only `\`**: fixes the wrong-results case and keeps `_` and `%` as wildcards. Costs: the plugin keeps diverging from core, and the clause and the lookup both carry a special case for one character.
3. **Keep today's behavior**: no change for visitors. Costs: `C:\path` keeps returning `C:path`.

## Decision

We will match the metacharacters literally in both the clause and the lookup (option 1), because it is what WordPress search does and the only option that fixes `C:\path` without inventing a third set of rules.

## Consequences

- Searches for `foo_bar`, `100%` or `C:\path` return only posts containing those exact strings, the same as WordPress search.
- The clause and the lookup agree, so a stored translation is found by the same term that matches it in post content.
- Anyone who relied on `_` as a wildcard gets narrower results; the feature was never documented.

## Revisit when

A site reports relying on wildcard search, or WordPress changes `wpdb::esc_like()`.

## Links

- Spec: [Search](../specs/search.md)
- Plan: [search-sql-hardening](../plans/2026-12-03-search-sql-hardening.md)
- Guide: [Security](../guides/security.md) (SQL policy)
