# Release state

<!--
The single source of truth for "what version lives where" in GTM4WP.

Rules:
- Every other file (skills, commands, docs, hooks, CLAUDE.md) REFERENCES this
  file for current-state version facts instead of restating them. A file that
  must embed a concrete value anyway (a command snippet, a reply template)
  marks the line with the literal string `release-coupled` so the /release
  propagation sweep finds it: grep -rn "release-coupled" --include="*.md"
- Updated by the /release skill at every release, and by hand when a policy
  changes (e.g. a line's maintenance status).
- tests/unit/ReleaseStateConsistencyTest.php pins the Facts table below to the
  main plugin file, readme.txt and package.json - editing one side without the
  other breaks the PHP test suite. Keep the `| Key |` strings stable; the test
  greps them.
- Historical records (review-ledger run entries, released CHANGELOG sections,
  dated memory/FAQ entries) legitimately contain old versions. The propagation
  sweep never rewrites history, only current-state claims.
-->

Epoch: **2026-09-01** — 2.0.0 became the wordpress.org stable.
Epoch: **2026-11-05** — 2.1.0 became the wordpress.org stable; `2.0` frozen like `1.x`.

## Facts

| Key | Value |
|---|---|
| Released stable version | 2.1.2 |
| Released stable branch | `2.1` |
| wordpress.org Stable tag | 2.1.2 |
| Development branch | `master` |
| Development target | 2.2 |
| Frozen line | `1.x` (last release 1.22.5) |
| Frozen line policy | unmaintained — ONLY a fix for a reported security issue lands there |
| Also frozen | `2.0` (last release 2.0.6), same policy |
| PHP floor | 8.0 |
| WP floor | 6.3 |
| WP tested up to | 7.2 |
| WC floor | 5.0 |
| WC tested up to | 11.3.0 |

## Branch and bugfix flow

- A bugfix to the released stable lands on BOTH `master` and the released
  stable branch, and ships as a patch release (2.1.x) cut from that branch.
- New feature work lands on `master` only.
- At each new minor/major release the /release skill creates a maintenance
  branch at the release commit. What happens to the *previous* stable branch is
  a maintainer decision made at that release — record it here when made (the
  1.x precedent: frozen, reported-security-fixes only; `2.0` the same at 2.1.0).

## Support consequences (for the triage skills and sweeps)

- Fix status and settings labels are verified against the **released stable
  branch** (`git show <released-branch>:<path>`), never against `master`
  (unreleased development work) and never against the working tree.
- A reporter below the WP/PHP floors is never offered the update and stays on
  the frozen line. Never promise a bugfix on a frozen line; the answer is the
  upgrade path plus a workaround where one exists.

## History

| Date | Event |
|---|---|
| 2026-12-09 | `Tested up to: 7.2` after WordPress 7.2 GA (2026-12-08): U92 run on the dev network with the 2.1.2 code (front end incl. a test purchase, settings screen, Site Health) and the Search Console Tag Manager check on gtm4wp.com (U201). Readme-only update on wordpress.org (`trunk` + `tags/2.1.2`), no new version |
| 2026-12-07 | 2.1.2 patch released, cut from `2.1` (release commit `6aef5ce`); 15 changelog bullets, all also on `master`. Gate: review 61 covers `2.1.1..2.1` and its verified fix session (#404, #405, #518, #697, #701-#704), suites green, upstream drift check no blockers (WP 7.1.5 / 7.2-RC5, WC 11.3.1). Readme changelog trimmed to 3,983 words (2.0.x folded into one line). GitHub asset SHA256-verified, 180 files, single slug top folder, Latest. wordpress.org SVN r3849493 (trunk) / r3849497 (`tags/2.1.2`) 10:54 UTC, verified: `trunk`, `tags/2.1.2` and the plain download URL 180 of 180 files identical to the release ZIP, `Stable tag: 2.1.2` in both readmes, info API 2.1.2 within minutes |
| 2026-11-05 | 2.1.1 patch released, cut from `2.1` (release commit `3119ab7`): same code as 2.1.0, only the version strings and `readme.txt` differ, so that a new package URL replaces the incomplete 2.1.0 some sites received after the update opened (fatal on the missing EDD module; where those sites got the old package from is unconfirmed). GitHub asset SHA256-verified, 180 files, single slug top folder; gate: no production change since the reviewed 2.1.0, suites green, upstream drift check no blockers. wordpress.org SVN r3786570/r3786571 19:39 CET, verified: `trunk`, `tags/2.1.1` and the plain download URL 180 of 180 files identical to the release ZIP, `Stable tag: 2.1.1` in both readmes, info API 2.1.1 at once, update-check still 2.1.0 in the review hold |
| 2026-11-05 | 2.1.0 stable released from `master` (release commit `514fe74`, `2.1` branch created there; GitHub 2026-11-04, asset SHA256-verified, 207 entries, 180 files; gate: reviews 58 and 59 no blocker, 81 open rows re-evaluated, none met the bar; upstream drift check no blockers; readme changelog 3,971 words); `2.0` frozen, reported-security-fixes only. wordpress.org SVN 2026-11-05: r3785522/r3785527 carried only modified files, corrected by r3785560 ten minutes later (`trunk` and `tags/2.1.0` then 180 files per-file identical); the update API still held 2.0.6 throughout |
| 2026-10-27 | 2.1.0-rc2 (GitHub pre-release from `master`, release commit `7219f82`; asset SHA256-verified, header + `GTM4WP_VERSION` 2.1.0-rc2, single slug top folder, 207 entries; `Stable tag` stays 2.0.6; gate: review 56 covers the review 55 fix session through `821758a` (no blocker; 7 Low open for 2.1.0 final), upstream drift check no blockers (WP 7.1.3 / 7.2-beta2, WC 11.2.1 / 11.3.0-beta.1, CF7 6.2.3, EDD 3.7.2); readme changelog 3,428 words) |
| 2026-10-12 | 2.1.0-rc1 (GitHub pre-release from `master`, release commit `f7f4580`; feature freeze for 2.1.0; asset SHA256-verified, header + `GTM4WP_VERSION` 2.1.0-rc1, single slug top folder, 206 entries; `Stable tag` stays 2.0.6; gate: review 52 covers `master` through `d376348`, later `src/` change `60798ce` comment-only; upstream drift check no blockers (WC 11.2.1, CF7 6.2.2, EDD 3.7.1.1 reach no coupling); readme changelog 4,238 words, trim below ~4,000 before 2.1.0) |
| 2026-10-12 | 2.0.6 patch released, cut from `2.0` (release commit `b005451`; GitHub asset SHA256-verified, header + `GTM4WP_VERSION` 2.0.6, single slug top folder, 108 files; gate: review 52 covers `2.0` through `ebb8e19`, its fix `041fc08` comment-only in `src/`; upstream drift check no blockers); 18 bullets incl. #477 and #474, all also on `master`; wordpress.org SVN 2026-10-12 09:33 CEST (r3740725), verified: `tags/2.0.6` zip 108 files per-file identical, SVN `trunk` export identical, `tags/2.0.6` + `trunk` carry `build/` and `Stable tag: 2.0.6`, plugins API 2.0.6 the same minute (update-check still in the review cooldown) |
| 2026-10-05 | 2.1.0-beta2 (GitHub pre-release from `master`, release commit `3e6ce45`; asset SHA256-verified, header + `GTM4WP_VERSION` 2.1.0-beta2, single slug top folder, 206 entries; `Stable tag` stays 2.0.5; gate: security review 47 covers R46's #366 fix session (no blocker, #386 fixed), upstream drift check no blockers; readme changelog trimmed to 3,894 words by dropping 1.22.x) |
| 2026-10-01 | 2.0.5 patch released, cut from `2.0` (release commit `cbc6202`; GitHub asset SHA256-verified, header + `GTM4WP_VERSION` 2.0.5, single slug top folder, 108 files; gate: review 41 covers both fixes, review 42 covers R41's #330 fix session, upstream drift check no blockers); both fixes and #330/#331 also on `master`; wordpress.org SVN 2026-10-01 15:47 CEST, verified: `tags/2.0.5` zip 108 files per-file identical, SVN `tags/2.0.5` + `trunk` carry `build/` and `Stable tag: 2.0.5`, plugins API 2.0.5 the same hour |
| 2026-09-29 | 2.0.4 patch released, cut from `2.0` (release commit `ccd7c0a`; GitHub asset SHA256-verified, header + `GTM4WP_VERSION` 2.0.4, single slug top folder; gate: reviews 39/40 cover both fixes, upstream drift check no blockers); both fixes (#472, #327) also on `master`; wordpress.org SVN 2026-09-29 11:08 CEST, verified: `tags/2.0.4` zip 108 files per-file identical, SVN `tags/2.0.4` + `trunk` carry `build/` and `Stable tag: 2.0.4`, plugins API 2.0.4 the same hour |
| 2026-09-28 | 2.1.0-beta1 (GitHub pre-release from `master`, release commit `35ea912`; asset SHA256-verified, header + `GTM4WP_VERSION` 2.1.0-beta1, single slug top folder; `Stable tag` stays 2.0.3; gate: security review 40 clean, upstream drift check no blockers) |
| 2026-09-24 | 2.0.3 patch released, cut from `2.0` (release commit `3da558c`; GitHub asset replaced the same morning by the slug-folder zip, U168, SHA256-verified; wordpress.org SVN 2026-09-24 08:17 CEST, verified: `tags/2.0.3` zip 108 files per-file identical, SVN `trunk` files identical, plugins API 2.0.3 the same hour); all fixes also on `master` |
| 2026-09-14 | 2.0.2 patch released, cut from `2.0` (GitHub 2026-09-14 evening, wordpress.org SVN 2026-09-15 07:35 CEST, verified: 108 files per-file identical in `tags/2.0.2` + `trunk`, plugins API 2.0.2 the same hour); all fixes also on `master` |
| 2026-09-03 | 2.0.1 patch released (GitHub + wordpress.org), cut from `2.0`; both fixes also on `master` |
| 2026-09-01 | 2.0.0 stable released (GitHub + wordpress.org); `2.0` branch created; `1.x` declared frozen (reported-security-fixes only) |
| 2026-08-17 | 2.0.0-rc1 (GitHub pre-release; feature freeze) |
| 2026-08-04 | 1.22.5 (1.x security release) |
| 2026-07-27 | 2.0.0-beta1 (first GitHub pre-release); `1.x` branch created at 1.22.4 |
