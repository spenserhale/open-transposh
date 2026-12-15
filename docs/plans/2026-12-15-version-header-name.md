---
title: "Plan: Give the version response header a valid name"
description: "The translation Ajax handlers send a header named `Open Transposh`, which nginx rejects with a 502; rename it to `X-Open-Transposh` so saving translations works behind nginx."
status: in-progress
date: 2026-12-15
size: trivial
specs: []
---

## Intent

Saving a translation in the in-context editor fails on any site served through nginx and PHP-FPM. The editor shows "Problem saving translation, contact support. Server's message: error", and the nginx error log shows `upstream sent invalid header: "Open\x20..."`.

The cause is the header the plugin sends to say a request reached it: `header( 'Open Transposh: v-' . TRANSPOSH_PLUGIN_VER . ' db_version-' . DB_VERSION )`, in `Ajax_Controller::send_headers()` and twice in `Database` (`update_translation()` and `get_translation_alt()`). A header name must be an RFC 9110 token, and a space is not a token character. Since 1.21.1, nginx rejects an upstream header whose name contains a space and answers 502. Upstream Transposh sent `Transposh: ...`; the 2022 rebrand (050c21b) added the space. Apache with mod_php, which wp-env uses, passes the header through, so local testing never caught it.

Reproduced on 2026-12-15 with nginx 1.27.5 in front of `php:8.3-fpm`: a script that sends `Open Transposh: ...` gets a 502 and that log line, and the same script sending `X-Open-Transposh: ...` gets a 200. A downstream site reports that the rename makes saves go through and land in the translations table.

Success: every handler that sends the version header sends a name nginx accepts, so translation saves, history, and alternate translations work behind nginx.

## Acceptance criteria

- The version header name is a valid RFC 9110 token (a unit test checks it).
- `Ajax_Controller` and `Database` send the header through one method, so no call site can drift back to a bad name.
- The header value is unchanged: `v-<plugin version> db_version-<DB_VERSION>`.

## Non-goals

- Restoring upstream's `Transposh` name. No client reads the header (the editor JavaScript never inspects it), and nothing could have relied on `Open Transposh` because nginx dropped every response that carried it.
- Removing the header. It is the only signal that a request reached the plugin's handler, which helps when debugging proxies and caches.
- The `HTTP/1.0 404 Failed to update language database ...` status lines that echo `$wpdb->last_error`; a separate concern.

## Design

Add `Ajax_Controller::VERSION_HEADER_NAME = 'X-Open-Transposh'` and a public static `Ajax_Controller::send_version_header()` that sends `VERSION_HEADER_NAME: v-... db_version-...`. `Ajax_Controller::send_headers()` and both `Database` call sites use it. `Ajax_Controller` owns it because it is the Ajax entry point, and the `Database` call site already carried a `TODO - move to ajax file?`.

Runner-up: `Open-Transposh` (no `X-` prefix, which RFC 6648 discourages for new headers). It lost because `X-Open-Transposh` is the name the reporting site already deployed and verified, and the prefix is the common convention for a plugin's diagnostic header.

Testing: `header()` sends nothing under the PHPUnit CLI, so the test asserts the constant matches the RFC 9110 token grammar. The nginx reproduction above is the end-to-end check.

## Spec delta

None; no spec covers the Ajax handlers.

## Docs impact

- `CHANGELOG.md`: `### Fixed` line under `## [Unreleased]`.
- `docs/guides/compatibility.md`: none; it does not list response headers.

## Decisions

None. Renaming a diagnostic header that no client reads, and that never reached a browser behind nginx, is not hard to reverse.

## Tasks

1. **Version header** (`src/Ajax_Controller.php`, `src/Database.php`, `tests/Plugin/Ajax_Controller_Tests.php`, `CHANGELOG.md`): Commit `fix(Ajax_Controller): send the version header under a valid name`.

## Rulings

- [header] `X-Open-Transposh` over `Open-Transposh` — matches what the reporting site deployed and verified — cost if wrong: low, a later rename of a header nothing reads.
- [header] One shared method over fixing the three string literals — the three copies are how the bad name spread — cost if wrong: low.

## Deferred

- None.
