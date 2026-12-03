---
title: "Plan: Make the wp-env test scripts independent of the checkout folder name"
description: "npm run test:php fails when the clone is not named open-transposh; derive the mounted plugin folder from the checkout instead of hard-coding it."
status: in-progress
date: 2026-12-03
size: trivial
specs: []
---

## Intent

`npm run test:php` and `npm run test:php:install` pass `--env-cwd=wp-content/plugins/open-transposh`, but wp-env mounts `"."` under the basename of the folder that holds `.wp-env.json` (`@wordpress/env` `parse-source-string.js`: `path.basename( path.resolve( sourceString ) )`). In a clone named anything else (this one is `opentransposh`) both scripts fail with exit 127 ("chdir to cwd ... failed"). Commit 0523377 already flipped the hard-coded name once, in the other direction, so a third hard-coded name would only move the failure.

Success: `npm run test:php` runs the suite from a clone with any folder name, and extra arguments (`npm run test:php -- --filter ...`) still reach PHPUnit.

## Acceptance criteria

- `npm run test:php` succeeds in this `opentransposh` clone; it fails with exit 127 before the change.
- `npm run test:php -- --filter <test>` runs only that test.
- The folder the scripts pass is the one wp-env mounts: the basename of the package root, which is what `path.basename( path.resolve( '.' ) )` evaluates to when wp-env runs from that root.

## Non-goals

- Windows (`cmd.exe`) support: npm's POSIX `sh` command substitution is fine for this repo, whose scripts already assume a POSIX shell (`./vendor/bin/phpunit`).
- Renaming the mount: wp-env has no option for it.

## Design

Replace the hard-coded folder in both scripts with `$(basename "$PWD")`. npm runs scripts through `sh -c` from the package root, so `$PWD` is the folder that contains `.wp-env.json`, the same folder wp-env names the mount after.

Runner-up: a `sh -c 'cd wp-content/plugins/*/ && ...'` wrapper lost because it depends on the plugin being the only mapped directory.

Testing: run `npm run test:php` before (exit 127) and after (suite green) the change, plus one `--filter` run.

## Spec delta

None; development tooling only.

## Docs impact

- `docs/guides/testing.md`: one sentence under "Running the suite" on why the scripts derive the folder from the checkout.
- `CHANGELOG.md`: none; `package.json` is stripped from `main-built` and ships to no site.

## Decisions

None.

## Tasks

1. **Test scripts** (`package.json`, `docs/guides/testing.md`): Commit `fix(test): make the wp-env test scripts independent of the checkout folder name`.

## Rulings

- [scripts] POSIX `sh` substitution over a Node helper script — the repo's scripts are already POSIX-only and a helper would be more code than the fix — cost if wrong: low, a Windows user swaps in a helper.

## Deferred

- `package.json` `"version"` (2.1.7) lags the plugin (2.1.9); it is development-only metadata and nothing reads it.
