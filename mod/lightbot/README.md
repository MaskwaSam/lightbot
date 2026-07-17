# mod_lightbot

A Moodle activity module that embeds the Lightbot puzzle game and tracks each student's per-level completion and medal mastery.

## Features

- Embeds Lightbot in an iframe; receives `postMessage` events on level completion
- Persists completed levels and best medal per (instance, user, level) in the Moodle DB
- Optional grade item per activity; teacher chooses **not graded**, **completion %**, **mastery (gold) %**, or **hybrid %**
- Sidebar widget on the student view shows both metrics; student toggles which is foregrounded (preference persisted)
- Fullscreen button on the Moodle activity view; the bundled game stays centered in fullscreen
- Bundled game credits chrome is removed from the Moodle view to reduce visual noise
- Teacher report: per-student × per-level completion/medal grid, active-student filter, and class summary by completion/medal
- Privacy API (GDPR) provider declared
- Standard logging via `\mod_lightbot\event\level_completed`
- Server-side execution of every submitted program before progress or grades are accepted
- Session-scoped browser drafts that are cleared when the Moodle login owner changes
- Standard course-reset and backup/restore support for verified progress
- Generation-fenced resets preserve legitimate post-reset submissions even if cleanup is retried later
- Grade-owner reconciliation uses bounded keyset pages with durable continuations

Queued reconciliation work is visible in Moodle's ad-hoc task administration
and carries an explicit operation, activity, user/cursor, reset generation, and
lifecycle token in `customdata`. Moodle's standard task logs record execution,
retry, completion, and terminal failure; coalescing and synchronous retirement
are reflected by bounded or absent matching rows in `{task_adhoc}`.

## Install

1. Copy the `lightbot/` directory into your Moodle codebase at `mod/lightbot/`.
2. Visit *Site administration → Notifications* and complete the install.
3. Add a Lightbot activity to any course.

## Moodle upload ZIP

Build the Moodle upload ZIP from this repo's `mod/` directory so the archive has
`lightbot/` at its root:

```bash
python3 /Users/sam/.codex/skills/moodle-plugin-521/scripts/package_moodle_plugin.py \
  /Users/sam/Desktop/lightbot/mod/lightbot \
  --out /Users/sam/Desktop/MoodleForFedora/plugins/mod_lightbot.zip
unzip -t /Users/sam/Desktop/MoodleForFedora/plugins/mod_lightbot.zip
```

Upload `/Users/sam/Desktop/MoodleForFedora/plugins/mod_lightbot.zip` through
Moodle's plugin installer. Do not upload `/Users/sam/Desktop/lightbot/lightbot.zip`;
that file is only the standalone game build when present, not the Moodle plugin.

After packaging or live-copying changes into Moodle, purge Moodle caches so AMD
assets such as `amd/build/fullscreen.min.js` refresh immediately.

## Browser completion retry policy

The Moodle bridge keeps retryable network and server failures in a
per-user/per-activity queue with one bounded-backoff flush timer. Validation,
authentication, capability, and enrolment failures are terminal: the rejected
revision is removed, the game receives one permanent-failure state, and later
queued completions continue. If an administrator corrects the underlying
permission or enrolment, replay is intentionally explicit—the student must run
the affected level again so a fresh completion event is queued under the new
authorization state.

## View layout notes

`view.php` owns the Moodle wrapper around the bundled game iframe. The fullscreen
button requests fullscreen on `.lightbot-game-frame`; fullscreen CSS must override
the iframe's inline dimensions with `!important` so the iframe fills the viewport.

`game/index.html` is a fixed 980 × 740 game canvas. The Moodle bundle removes the
top credits text and the empty bottom credits strip, then lets each game screen
use the full canvas (`top-0` and `bottom-0`). This prevents the black bottom bar
that appeared when the old credits area was left empty in fullscreen.

The Moodle 5.2.1 API, grading, reset, concurrency, upgrade-migration, and
backup/restore paths were last verified in the local MoodleForFedora Docker
stack on July 15, 2026. Its LAN address can change; run `./start-lan.sh` from
`/Users/sam/Desktop/MoodleForFedora` when a network URL needs refreshing.

## Bundled game build

`mod/lightbot/game/` ships with a pre-built copy of the game. The authoritative
customization is the pinned upstream commit and tracked patch in
`lightbot-source.json`; do not rebuild from an arbitrary sibling checkout.

```bash
cd /Users/sam/Desktop/lightbot
node scripts/rebuild-lightbot-game.mjs
```

The script materializes a missing source checkout from the pinned commit,
applies `patches/lightbot-moodle.patch`, verifies the lockfile and exact source
diff, runs `npm ci`, lint, and the offline build, synchronizes only generated
`index.html`, `img/`, and `media/`, then rebuilds Moodle AMD files. Use
`--skip-install` with an already verified `node_modules`, or `--verify-only` to
check that a local source checkout still matches the tracked patch. Licensing
files are deliberately outside the generated set and therefore preserved.

Before packaging, run the clean reproducibility gate. It checks out the pinned
base into a temporary directory, applies the tracked patch, installs exactly
from the lockfile, rebuilds the complete game and AMD modules, and compares all
generated files byte-for-byte with the plugin:

```bash
node scripts/verify-generated.mjs
```

For a fast local repeat after a successful `npm ci`, use
`--reuse-node-modules`; CI and release verification must use the default clean
lockfile install.

## Licensing

The Moodle integration is GPL v3 or later. The customised bundled Lightbot
game remains under its upstream MIT license in `game/LICENSE`. License texts
for inlined JavaScript, CSS, and icon assets are in `game/licenses/`; their
versions and bundle locations are declared in `thirdpartylibs.xml`.

## Grading

`lightbot_calculate_score()` in `lib.php`:

- **Not Graded** mode: no Moodle grade item; progress and reports still work
- **Completion** mode: `(completed levels) / 16 × grademax`
- **Mastery** mode:    `(levels with gold) / 16 × grademax`
- **Hybrid** mode:     `50% × completed-level ratio + 50% × gold-medal ratio`, then scaled by `grademax`

Default metric is completion and default grademax is 100; override per activity in the form.

## Webservice

`mod_lightbot_record_progress` accepts `{cmid, level, medal, instructions,
programjson}`. Capability: `mod/lightbot:submit`. `medal` and `instructions` are
retained only for compatibility with cached clients; the server ignores both
when deciding what to store. It executes the canonical v1 `programjson` against
the bundled level, derives the authored instruction count and medal itself, and
rejects malformed or non-solving programs. It upgrades existing rows only when
the verified result is better. Returns aggregate
`{completion, mastery, total, score, metric}` so the sidebar can refresh without
a reload.

## Tamper resistance (read this)

The server owns an exact copy of all 16 maps and a bounded interpreter matching
the bundled game's movement, repeat, light-toggle, early-completion, and medal
semantics. A submission can affect progress only when that interpreter proves
the submitted program completes the requested level. The client cannot create a
grade by claiming a medal or plausible count. Upgrade 0.2.0 also revalidates
historical rows: valid saved programs are canonicalized and corrected, while
rows that cannot prove completion are removed and their grades recalculated.

On course restore, Lightbot treats verified programs as the sole authority for
grades. Moodle-restored grade locks and manual overrides are cleared, restored
grade rows are removed, and grades are rebuilt from programs accepted by the
current verifier. This intentionally favors reproducible assessment state over
carrying source-course overrides into the restored course.

Backups created before the `programjson` proof field existed cannot establish
that an archived medal came from a solving program. Lightbot therefore skips
those legacy rows and emits a visible restore warning with the activity name,
affected-row count, and remediation guidance. Malformed modern programs and
rows from stale reset generations are likewise skipped and reported. A restore
never silently converts any of those unverified rows into progress or grades.

This prevents forged progress parameters, but it does not turn a public puzzle
into a secure independent assessment: a student can still submit a genuine
solution obtained from another person or from the public game source. Treat the
grade as evidence that the account submitted a valid solution, not proof of who
authored it.
