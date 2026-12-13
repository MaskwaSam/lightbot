# Lightbot on Moodle 5.3

**Blocker – a valid solution can be lost on save.** In a fresh synthetic course, a learner solved the first level. The progress service raised a reconciliation error and the transaction left no progress row.

## Evidence

The audited package is `mod_lightbot 2026090703`. The repository's `master` branch at `e7d3aec` reports `2026071701` and contains the same queue and lookup sequence. The runtime checks used the audited package with Moodle 5.3.2, PHP 8.3 and PostgreSQL 17. No plugin changes are included.

- Six of 53 bundled tests errored. They cover progress submission, recovery task handling, course resets and changes to grading configuration.
- A separate learner call to `record_progress::execute` with a valid first-level program reproduced the rollback outside PHPUnit. The saved progress count was zero.
- The queue initially contained no matching task. After enqueue, a row existed with 12 attempts remaining. Both forms of the follow-up lookup missed that row.

## JavaScript test fixtures

Six of 14 bundled JavaScript cases passed unchanged. Five failures came from an iframe mock missing `getAttribute`. The other three expected the compiled view-toggle module to omit the AMD `exports` dependency. In separate test fixtures with those two contracts corrected, all eight cases passed against the original plugin. This explains the JavaScript test failures independently of the progress rollback.

## Reproduce and isolate

1. In a disposable course, enrol a learner, add Lightbot and submit a valid level-zero program consisting of two walks and a light command.
2. In a separate rollback-only transaction, call `lightbot_queue_activity_reconciliation` for that learner. Compare the JSON saved in the task row with the in-memory task immediately after enqueue.
3. Repeat with identical key-value pairs in sorted key order. This control found the task with both lookup modes.

In Moodle 5.3.2, `core\task\manager::record_from_adhoc_task` copies the JSON into the database record before `build_task_identity_hash` sorts the keys on the task object. The lookup at `mod/lightbot/lib.php:498` compares the full JSON string. The strings can therefore differ even when the values match.

## Acceptance checklist

- [ ] Reconcile the package and repository versions before changing the maintained source.
- [ ] Make enqueue, lookup and retirement agree on task identity. Preserve retry timing, duplicate suppression and handling of existing queue rows.
- [ ] Bring the iframe and AMD test doubles up to date. Run all 14 JavaScript cases against the source and built files.
- [ ] Run all 53 bundled cases without errors. Add the two key-order variants and check transaction rollback on a genuine queue failure.
- [ ] Use the learner interface to solve, reload and improve a level. Check the gradebook, then repeat after a course reset and a grading change.
- [ ] Confirm the result against the exact rebuilt ZIP and record its version here.
