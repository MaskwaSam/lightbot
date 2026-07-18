# Lightbot Release Fix Checklist

Review date: 2026-07-15  
Reviewed baseline: `ffa7651` plus the current uncommitted follow-up fixes
Target: `mod_lightbot` 0.2.3 / Moodle 5.2.1
Completed: 2026-07-15
Re-audited: 2026-07-17 against the current source, upload ZIP, and live MoodleForFedora deployment
Status: all 13 findings closed; no deferrals

This checklist converts the current code-review findings into implementation and verification work. No item is complete until its regression test and acceptance checks pass.

## Release rule

- [x] Resolve every P1 item before release.
- [x] Resolve every P2 item or record an explicit, approved deferral with impact and follow-up ownership.
- [x] Run the full release gate at the end of this document against a clean rebuild and the exact deployed plugin.
- [x] Do not hand-edit generated game or AMD files without also updating their authoritative source and reproducible build path.

## Triage summary

| ID | Priority | Area | Issue |
| --- | --- | --- | --- |
| LB-001 | P1 | Upgrade / gradebook | Locked stale grades can survive the security migration |
| LB-002 | P1 | Browser retry queue | Opening another activity deletes an unsynced completion |
| LB-003 | P1 | Backup / restore | Legacy backups can silently restore with no progress or grades |
| LB-004 | P1 | Accessibility | All instruction palette buttons have the same accessible name |
| LB-005 | P2 | Browser retry queue | A permanent error blocks every later queued completion |
| LB-006 | P2 | Restore / gradebook | A future grade-item lock time survives strict replacement |
| LB-007 | P2 | Ad-hoc tasks | Successful fast paths leave redundant, amplifiable cron work |
| LB-008 | P2 | Accessibility | Move and delete operations strand keyboard focus |
| LB-009 | P2 | Game build / UI | Rebuild reintroduced the removed credit and inset strips |
| LB-010 | P2 | Teacher report | Suspended users appear in reports but cannot be reviewed |
| LB-011 | P2 | Reproducibility | Artifact tests can pass while shipped files are stale |
| LB-012 | P2 | Sidebar preference | Fire-and-forget saves can silently fail or race |
| LB-013 | P3 | Preference validation | Unsupported sidebar values are accepted |

## P1 — Must fix before release

### LB-001 — Locked stale grades survive the security migration

Evidence: `mod/lightbot/classes/local/upgrade_migrator.php:84-88`, `mod/lightbot/lib.php:370-414`, and `mod/lightbot/tests/upgrade_migrator_test.php:25-113`.

The migration deletes progress that cannot prove completion, but its regrade uses the ordinary lock-respecting path. A locked raw/final grade can therefore remain after its authoritative progress was deleted and after the upgrade savepoint succeeds.

Implementation:

- [x] Add a migration-only strict grade replacement path; do not reuse the ordinary student-play policy that accepts locked targets.
- [x] Temporarily unlock affected grade items/rows as needed, rebuild grades from the post-migration progress rows, and only then restore any lock state that should remain authoritative.
- [x] Ensure invalid-progress owners end with no stale raw or final grade.
- [x] Ensure valid-progress owners receive a grade derived from the verifier-corrected program.
- [x] Keep the migration idempotent when it is rerun after interruption.

Regression tests:

- [x] Extend `upgrade_migrator_test.php` with an invalid legacy row whose grade row is locked and overridden.
- [x] Add the same case with the whole grade item locked.
- [x] Assert the invalid progress is deleted and the stale raw/final grade cannot remain.
- [x] Assert a valid locked legacy grade is corrected to the verifier-derived value.
- [x] Run the migration twice and assert the second run does not change the result.

Acceptance:

- [x] No row rejected by `program_verifier` can continue contributing a grade after upgrade.
- [x] The upgrade fails visibly instead of recording its savepoint if strict reconciliation cannot finish.

### LB-002 — Switching activities deletes unsynced completions

Evidence: `mod/lightbot/amd/src/bridge.js:39-79` and the marker-only coverage in `mod/lightbot/tests/storage_bundle_test.mjs:44-52`.

`loadQueue()` currently removes every pending Lightbot key except the current `(owner, cmid)` key. If activity A has an unsent completion and the student opens activity B in the same tab, B erases A's durable queue.

Implementation:

- [x] Preserve pending queues for other CMIDs when their opaque owner token matches the current owner.
- [x] Remove queues only when their owner token belongs to a different Moodle user/session.
- [x] Parse and validate queue keys defensively; malformed keys must not trigger deletion of valid same-owner queues.
- [x] Keep replay scoped to the current CMID so activity B never submits activity A's payload.
- [x] Rebuild `mod/lightbot/amd/build/bridge.min.js` from the fixed source.

Regression tests:

- [x] Start with an unsynced activity-A queue, initialize activity B with the same owner, and assert A remains stored.
- [x] Return to activity A and assert its payload is replayed exactly once.
- [x] Initialize with a different owner and assert the old owner's queues are purged.
- [x] Cover malformed keys and malformed queue JSON without deleting unrelated valid queues.
- [x] Assert the AMD build contains the tested behavior, not merely marker strings.

Acceptance:

- [x] Navigating among Lightbot activities cannot lose a completion that was already persisted to the retry queue.
- [x] Changing Moodle owner/session cannot replay another user's pending work.

### LB-003 — Legacy restore silently discards progress and grades

Evidence: `mod/lightbot/db/upgrade.php:9-15`, `mod/lightbot/db/install.xml:31`, and `mod/lightbot/backup/moodle2/restore_lightbot_stepslib.php:46-105`.

Backups from before `programjson` existed contain no proof program. Restore silently skips those progress rows, then `after_restore()` removes Moodle's restored grades and rebuilds from the empty accepted set.

Implementation:

- [x] Keep the strict rule that unverifiable progress cannot silently become a trusted grade.
- [x] Detect and count legacy/missing-program progress rows separately from malformed modern rows.
- [x] Emit a clear restore warning or fail the restore according to an explicit product decision; a successful restore must not conceal total assessment-data loss.
- [x] Include the activity name, skipped-row count, and remediation guidance without exposing student program data in logs.
- [x] Document the chosen legacy-backup policy in `mod/lightbot/README.md`.

Regression tests:

- [x] Add an end-to-end restore fixture representing a backup created before `programjson` existed.
- [x] Assert the restore produces a visible warning/failure when legacy rows cannot be imported.
- [x] Assert modern verified progress still restores and grades rebuild correctly.
- [x] Assert a mixed archive reports the skipped count while retaining every verified row.
- [x] Assert invalid archived grades never survive independently of verified programs.

Acceptance:

- [x] Administrators cannot complete a legacy restore believing progress and grades were preserved when they were discarded.
- [x] The strict verifier remains the authority for every restored grade.

### LB-004 — Instruction buttons have indistinguishable accessible names

Evidence: `Lightbot/index.html:298-357` and `Lightbot/src/lightbot/lightbot.view.canvas.ui.translate.js:21-35`.

All six buttons receive `aria-label="Add instruction to program"`, which overrides their visible Walk, Jump, Light, Turn, and Repeat labels.

Implementation:

- [x] Give each palette button a localized accessible name that includes its instruction, or remove the overriding `aria-label` when the visible text is sufficient.
- [x] Keep the accessible name accurate after switching among English, French, and German.
- [x] Update the tracked Moodle patch and rebuild the generated game; do not patch only `game/index.html`.

Regression tests:

- [x] Assert all six buttons have six distinct computed accessible names.
- [x] Assert each name identifies the instruction it adds.
- [x] Run the assertion in English, French, and German.
- [x] Exercise the palette using keyboard-only input and confirm the intended instruction is appended.

Acceptance:

- [x] A screen-reader user can identify and operate every instruction button without relying on visual position.

## P2 — Important fixes

### LB-005 — Permanent errors block the retry queue forever

Evidence: `mod/lightbot/amd/src/bridge.js:92-136`.

Every AJAX rejection is treated as transient and the first queued level is retried indefinitely. Validation, capability, enrolment, or permanently incompatible cached-program failures prevent later valid completions from flushing.

Implementation:

- [x] Define terminal versus retryable failure categories for Moodle AJAX responses and network failures.
- [x] Retry transient connectivity/server failures with bounded backoff.
- [x] Quarantine or remove terminal entries, present an understandable permanent-failure state, and continue flushing later entries.
- [x] Prevent repeated modal/notification spam for both transient and terminal failures.
- [x] Decide how a quarantined item can be retried after the underlying permission or enrolment problem is corrected.

Regression tests:

- [x] Put a terminally invalid level before a valid level and assert the valid level still submits.
- [x] Assert a network failure remains queued and succeeds after connectivity returns.
- [x] Assert retry timing is bounded and only one flush is active.
- [x] Assert the iframe receives accurate `progressPending`, permanent-failure, and `progressSaved` states.

Acceptance:

- [x] One unsendable item cannot starve unrelated valid completions.

### LB-006 — Future grade-item lock time survives restore

Evidence: `mod/lightbot/lib.php:854-880`. Moodle 5.2.1's `grade_item::set_locked(0, ...)` clears `locktime` only when the existing lock time is already in the past.

Implementation:

- [x] Explicitly clear a restored grade item's future `locktime` before or during strict grade replacement.
- [x] Persist the cleared item state before rebuilding grades.
- [x] Confirm the intended policy for grade-row lock fields; restored manual locks and overrides must not reappear later.

Regression tests:

- [x] Restore an item with a future `locktime` and assert it remains unlocked after that timestamp passes.
- [x] Assert subsequent verified progress continues updating the grade.
- [x] Retain the existing locked/overridden restore test and add the future-scheduled-lock case.

Acceptance:

- [x] A restored Lightbot grade item cannot automatically relock from archived scheduling metadata.

### LB-007 — Successful requests leave redundant ad-hoc tasks

Evidence: `mod/lightbot/classes/external/record_progress.php:158-208`, `mod/lightbot/lib.php:227-247`, and `mod/lightbot/lib.php:448-473`.

The recovery task is committed before the synchronous fast path, but it is never retired after that fast path succeeds. Tokens include each improvement, so accepted programs do not coalesce into a bounded per-user recovery record.

Implementation:

- [x] Replace the unbounded per-improvement task pattern with a bounded/revisioned outbox per activity and user, or safely retire the exact recovery task after synchronous success.
- [x] Preserve crash safety between the authoritative progress commit and grade synchronization.
- [x] Coalesce configuration and reset reconciliation so successful observer work does not guarantee a second full pass.
- [x] Ensure task cleanup itself is idempotent and cannot delete a newer reconciliation request.
- [x] Add observability for queued, coalesced, completed, and failed reconciliation work.

Regression tests:

- [x] Submit many progressively better valid programs and assert pending task cardinality remains bounded.
- [x] Assert a synchronous success leaves no unnecessary recovery work.
- [x] Simulate failure after progress commit but before grade update and assert cron still repairs the grade.
- [x] Simulate a newer request arriving while an older task is completing and assert the newer request survives.
- [x] Assert configuration and reset continuations do not restart at cursor zero after the fast path already completed that work.

Acceptance:

- [x] Normal successful play cannot create an unbounded cron backlog.
- [x] A process crash still converges progress and grades without manual repair.

### LB-008 — Move and delete operations strand keyboard focus

Evidence: `Lightbot/src/lightbot/lightbot.view.canvas.ui.editor.js:127-145` and `Lightbot/src/lightbot/lightbot.view.canvas.ui.editor.js:370-390`.

After moving an item, control refresh can disable the just-used button before `focus()` runs. Deleting an item removes the focused element without selecting a successor. Both paths currently leave focus on the document body.

Implementation:

- [x] After a move/indent/outdent, focus the moved row or a stable enabled control on that row.
- [x] After deletion, focus the next row, otherwise the previous row, otherwise the relevant palette button or empty program region.
- [x] Give the focused row a meaningful accessible name if row focus is used.
- [x] Preserve focus through control refresh and Sortable reinitialization.

Regression tests:

- [x] Cover move-up to first, move-down to last, indent, and outdent.
- [x] Cover deleting first, middle, last, and only items.
- [x] Assert `document.activeElement` stays connected, visible, meaningful, and inside the workflow.
- [x] Run the complete editor workflow using keyboard-only Playwright interaction.

Acceptance:

- [x] No structural editor action sends keyboard focus to `<body>` or an unavailable control.

### LB-009 — Rebuild reintroduced removed credit/inset strips

Evidence: `scripts/rebuild-lightbot-game.mjs:63-75`, `Lightbot/index.html:29-38`, `Lightbot/index.html:393-396`, and `mod/lightbot/README.md:47-56`.

The authoritative source/patch again contains upstream credit strips and `top-5`/`bottom-4` screen insets. The previous Moodle bundle removed them so the 980 by 740 canvas filled its iframe and fullscreen frame.

Implementation:

- [x] Remove the top credit element and empty bottom credit strip in the readable source.
- [x] Restore `top-0` and `bottom-0` on every Lightbot screen intended to fill the Moodle canvas.
- [x] Preserve the required upstream and third-party attribution in distributed license/notices files.
- [x] Regenerate `patches/lightbot-moodle.patch` from the pinned base commit.
- [x] Run the reproducible build to regenerate `mod/lightbot/game/index.html`.

Regression tests:

- [x] Assert the built game contains no `#credits` or `#credits2` chrome.
- [x] Assert every primary screen uses the full canvas bounds.
- [x] Capture normal and fullscreen screenshots and check for top/bottom bars.
- [x] Assert `LICENSE`, `THIRD-PARTY-NOTICES.txt`, and declared third-party licenses remain packaged.

Acceptance:

- [x] The embedded and fullscreen game fills the intended frame without credit bars or blank inset strips.

### LB-010 — Suspended users produce dead review links

Evidence: `mod/lightbot/report.php:30-72`, `mod/lightbot/report.php:110-133`, and `mod/lightbot/view.php:22-37`.

The report's enrolment joins exclude deleted users but not site-suspended users. The review controller explicitly rejects suspended targets, so report totals include rows whose links always fail.

Implementation:

- [x] Adopt one consistent policy; recommended: exclude site-suspended users from both report membership and summary aggregation.
- [x] Apply the same predicate to the paged user query, count query, active-only query, and class summary query.
- [x] Keep the direct review authorization check as defense in depth.

Regression tests:

- [x] Create active, enrolment-suspended, site-suspended, deleted, and ordinary inactive users.
- [x] Assert report totals, summary percentages, rows, and review authorization use the same membership set.
- [x] Assert every generated review link opens successfully for an authorized teacher.

Acceptance:

- [x] The report cannot generate a review link that its own review controller rejects under unchanged state.

### LB-011 — Reproducibility tests accept stale artifacts

Evidence: `tests/reproducibility.test.mjs:18-41` and `mod/lightbot/tests/storage_bundle_test.mjs:34-58`.

The current test compares the existing ignored `Lightbot/dist/index.html` with the existing plugin file; it does not produce a clean build. Images, media, `.htaccess`, and deterministic AMD output are not compared, while storage/accessibility checks mostly search for marker strings.

Implementation:

- [x] Materialize a clean temporary checkout from `lightbot-source.json`'s pinned commit.
- [x] Apply the tracked patch, verify the lockfile hash, install from the lockfile, and build into a clean temporary output directory.
- [x] Compare the complete generated game tree against the shipped tree, with explicit rules for preserved non-generated licensing and `.htaccess` files.
- [x] Build AMD modules into temporary files and compare them byte-for-byte with `amd/build`.
- [x] Replace marker-only queue and accessibility assertions with behavioral tests.
- [x] Make the clean reproducibility check runnable from a documented single command and suitable for CI.

Regression tests:

- [x] Prove the gate fails when readable source changes but both old generated files remain unchanged.
- [x] Prove it fails for one stale image/media file.
- [x] Prove it fails for a stale AMD build.
- [x] Prove it catches the credit-strip regression and duplicate accessible-name regression.

Acceptance:

- [x] A clean checkout can reproduce every shipped generated artifact without relying on ignored pre-existing files.

### LB-012 — Sidebar preference saves can silently fail or race

Evidence: `mod/lightbot/amd/src/view_toggle.js` previously discarded the AJAX
promise and allowed another toggle while the first preference update was still
pending.

Implementation and regression coverage:

- [x] Return and await the Moodle AJAX promise.
- [x] Disable the toggle and expose `aria-busy="true"` while a save is pending.
- [x] Ignore duplicate clicks until the request settles.
- [x] Roll the UI back to the last persisted view when the request fails.
- [x] Show a localized, readable Moodle error instead of leaving an optimistic mismatch.
- [x] Add AMD-build behavioral tests for serialization, success, rollback, and missing error details.
- [x] Verify in authenticated Playwright with a delayed request, a forced network failure, and a real reload.

Acceptance:

- [x] A successful Completion/Mastery choice survives reload.
- [x] A failed save cannot leave the page showing a choice that Moodle did not store.

### LB-013 — Unsupported sidebar preference values are accepted

Evidence: `mod_lightbot_user_preferences()` constrained the value to letters,
but did not restrict it to the two supported modes.

Implementation and regression coverage:

- [x] Register `completion` and `mastery` as the only allowed choices.
- [x] Add a Moodle external-API regression test for an unsupported value.
- [x] Submit `unsupported` through the live core AJAX service and verify reload normalizes to Completion.

Acceptance:

- [x] Moodle cannot persist an unsupported Lightbot sidebar mode.

## Final release gate

### Source and package

- [x] `git diff --check`
- [x] `git -C Lightbot diff --check`
- [x] `node scripts/rebuild-lightbot-game.mjs --verify-only`
- [x] Run the new clean, full rebuild-and-compare gate from LB-011.
- [x] `npm run lint` from `Lightbot/`
- [x] `node --test mod/lightbot/tests/*_test.mjs tests/reproducibility.test.mjs`
- [x] PHP-lint every `mod/lightbot/**/*.php` file.
- [x] Validate `db/install.xml` and `thirdpartylibs.xml` with `xmllint --noout`.
- [x] Run `inspect_moodle_plugin.py` against the source directory.
- [x] Package to a temporary ZIP with `package_moodle_plugin.py`.
- [x] Run `unzip -t` and confirm there is no `.DS_Store`, `__MACOSX`, Git metadata, source checkout, `node_modules`, or unrelated root tooling in the ZIP.

### Moodle automated tests

- [x] Make Moodle PHPUnit available in the test stack or run the suite in an equivalent Moodle 5.2.1 test environment.
- [x] Run the full `mod_lightbot` PHPUnit suite, including the new upgrade, restore, task-cardinality, reporting, and lifecycle cases.
- [x] Run an actual plugin upgrade from the last released version with locked/overridden legacy grades.
- [x] Run backup and restore with modern, legacy, mixed-validity, locked, overridden, and future-locktime fixtures.
- [x] Run reset, delete, metric-change, and concurrent progress/regrade lifecycle tests.

### Live MoodleForFedora QA

- [x] Use `$CFG->wwwroot` from inside the Moodle container; do not assume a stale LAN address.
- [x] Confirm the deployed plugin files exactly match the reviewed source/package.
- [x] Create at least two temporary Lightbot activities so cross-CMID retry behavior can be exercised.
- [x] Simulate a failed completion in activity A, open activity B in the same tab, return to A, and verify exactly-once replay.
- [x] Put a terminally invalid entry ahead of a valid queued entry and confirm the valid entry still saves.
- [x] Complete a verified level and confirm progress, gradebook, sidebar, report, review mode, and ad-hoc task count.
- [x] Verify active versus suspended report membership and every generated review link.
- [x] Run the editor keyboard-only in English, French, and German; inspect computed accessible names and focus after every structural action.
- [x] Check normal, embedded, and fullscreen layouts at the fixed game canvas size and at one narrower browser viewport.
- [x] Inspect console errors/warnings and relevant Moodle/PHP/cron logs.
- [x] Remove temporary activities/users and confirm no orphan progress, grade items, or reconciliation tasks remain.

## Definition of done

- [x] All P1 items are closed with automated regression coverage.
- [x] All P2 items are closed or explicitly deferred with approval.
- [x] Clean-source rebuilds reproduce the complete shipped game and AMD artifacts.
- [x] Static inspection, package validation, PHPUnit, upgrade, backup/restore, and live browser gates pass.
- [x] The final Moodle upload ZIP is generated from the verified source and its checksum is recorded.
- [x] Release notes disclose any intentional legacy-restore behavior or approved remaining limitation.

## Completion evidence

### 2026-07-17 follow-up review

- The complete current JavaScript behavior suite passed: **14 tests**. Three
  tests exercise sidebar save serialization, rollback, and readable fallback
  error handling against the shipped AMD build.
- The complete current Moodle 5.2.1 PHPUnit suite passed: **53 tests, 667
  assertions**, including the external-API unsupported-preference regression.
- Authenticated Playwright delayed the preference request and dispatched a
  duplicate click; exactly one request was sent, the control was disabled with
  `aria-busy="true"`, and Mastery survived reload.
- A forced network failure restored Mastery, re-enabled the control, and showed
  `Your sidebar view could not be saved. Please try again.` An unsupported
  preference submitted through Moodle's real core AJAX service reloaded as
  Completion.
- Moodle installed version `2026071701` (release `0.2.3`). The deployed source
  tree matched the repository exactly, and the persistent deploy ZIP matched
  the verified temporary package byte-for-byte.
- Both temporary verification courses were deleted. Final counts were zero
  fixture courses, zero Lightbot instances, and zero Lightbot progress rows.

### 2026-07-15 automated and static gates

- Node behavioral and artifact suite: **19/19 passed**. This includes isolated
  negative fixtures proving the gate rejects stale readable source, media, AMD,
  credit chrome, and duplicate accessible-name artifacts.
- Moodle 5.2.1 PHPUnit suite: **51 tests, 665 assertions passed** on PHP 8.3.32
  and PostgreSQL 16.14.
- A default clean `npm ci` build reproduced the complete shipped game and all
  three AMD bundles byte-for-byte. The readable source patch and pinned lockfile
  hash also matched.
- `git diff --check`, nested-source `git diff --check`, ESLint, every PHP lint,
  both XML validations, and the Moodle plugin inspector passed. The inspector
  reported **PASS, 94 files**.
- Native Moodle course backup/restore created and restored a real mixed `.mbz`:
  its legacy row emitted the administrator warning, its verified row survived,
  its valid grade rebuilt to 6.25, and archived item/row locks, future lock
  times, overrides, and invalid standalone grades did not survive.

### 2026-07-15 live MoodleForFedora gates

- The live target came from container `$CFG->wwwroot`:
  `http://192.168.1.94:8080`.
- A real maintenance-mode CLI upgrade from the actual last released plugin DB
  version `2026060602` (release 0.1.7) to `2026071502` completed successfully.
  Post-upgrade assertions confirmed the invalid proof and stale grade were
  removed, the valid grade was rebuilt to 6.25, item/row locks and future lock
  schedules were restored, the override was cleared, and a second migration
  run left the authoritative assessment state unchanged.
- Authenticated Playwright verified cross-CMID exactly-once replay, continued
  flushing after a terminal rejection, a retained/recovered network failure,
  report membership and every generated review link, and all 30 keyboard focus
  transitions.
- The six palette controls had six distinct computed names in English, French,
  and German. All 18 localized keyboard activations appended the intended
  instruction. Desktop, 900-pixel narrow, and 1280 by 900 fullscreen layouts
  were captured; fullscreen covered the viewport exactly and contained no
  credit chrome or console errors.
- The Codex in-app Browser had no available browser instance, so live QA used
  the repository's authenticated Playwright harness instead.
- Final source/deployment comparison: **94 source files, 94 deployed files, no
  missing, extra, or changed hashes**.
- Temporary courses, users, progress, grade items, and Lightbot reconciliation
  tasks were removed. Final orphan/task counts were zero, and the Moodle admin
  login smoke test passed.

### Release artifact

- Upload ZIP: `/Users/sam/Desktop/MoodleForFedora/plugins/mod_lightbot.zip`
- SHA-256: `9c8df270ff3a4823e291d6d77ad15ad3a28a9eef632c4b37530b5a4dae62d470`
- Archive inspection: **PASS, 95 files**; `unzip -t` passed with no `.DS_Store`,
  `__MACOSX`, Git metadata, nested source checkout, `node_modules`, or unrelated
  root tooling.
- Legacy policy: backups without proof-bearing `programjson` rows skip those
  unverifiable rows, emit an administrator-visible warning with remediation,
  and never recreate grades from unverified archived values.
