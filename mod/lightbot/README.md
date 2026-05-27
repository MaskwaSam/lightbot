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

## Install

1. Copy the `lightbot/` directory into your Moodle codebase at `mod/lightbot/`.
2. Visit *Site administration → Notifications* and complete the install.
3. Add a Lightbot activity to any course.

## Moodle upload ZIP

Build the Moodle upload ZIP from this repo's `mod/` directory so the archive has
`lightbot/` at its root:

```bash
cd /Users/sam/Desktop/lightbot/mod
rm -f /Users/sam/Desktop/MoodleForFedora/plugins/mod_lightbot.zip
zip -rq /Users/sam/Desktop/MoodleForFedora/plugins/mod_lightbot.zip lightbot -x '*.DS_Store' '*/.DS_Store' '__MACOSX/*'
unzip -t /Users/sam/Desktop/MoodleForFedora/plugins/mod_lightbot.zip
```

Upload `/Users/sam/Desktop/MoodleForFedora/plugins/mod_lightbot.zip` through
Moodle's plugin installer. Do not upload `/Users/sam/Desktop/lightbot/lightbot.zip`;
that file is only the standalone game build when present, not the Moodle plugin.

After packaging or live-copying changes into Moodle, purge Moodle caches so AMD
assets such as `amd/build/fullscreen.min.js` refresh immediately.

## View layout notes

`view.php` owns the Moodle wrapper around the bundled game iframe. The fullscreen
button requests fullscreen on `.lightbot-game-frame`; fullscreen CSS must override
the iframe's inline dimensions with `!important` so the iframe fills the viewport.

`game/index.html` is a fixed 980 × 740 game canvas. The Moodle bundle removes the
top credits text and the empty bottom credits strip, then lets each game screen
use the full canvas (`top-0` and `bottom-0`). This prevents the black bottom bar
that appeared when the old credits area was left empty in fullscreen.

Last verified locally on May 6, 2026:
`http://10.59.21.130:8080/mod/lightbot/view.php?id=488`. The MoodleForFedora
LAN IP can change; run `./start-lan.sh` from `/Users/sam/Desktop/MoodleForFedora`
if that URL stops responding.

## Bundled game build

`mod/lightbot/game/` ships with a pre-built copy of the game (built with the `postMessage` bridge enabled). To rebuild from source:

```bash
cd /path/to/Lightbot          # the upstream game source (this repo's sibling)
npm install
npm run build                  # writes dist/
cp -R dist/. /path/to/moodle/mod/lightbot/game/
```

## Grading

`lightbot_calculate_score()` in `lib.php`:

- **Not Graded** mode: no Moodle grade item; progress and reports still work
- **Completion** mode: `(completed levels) / 16 × grademax`
- **Mastery** mode:    `(levels with gold) / 16 × grademax`
- **Hybrid** mode:     `50% × completed-level ratio + 50% × gold-medal ratio`, then scaled by `grademax`

Default metric is completion and default grademax is 100; override per activity in the form.

## Webservice

`mod_lightbot_record_progress` accepts `{cmid, level, medal, instructions}`. Capability: `mod/lightbot:submit`. It records a completed level even when the result is no medal, and upgrades existing rows only when medal quality improves. Returns aggregate `{completion, mastery, total, score, metric}` so the sidebar can refresh without a reload.

## Tamper resistance (read this)

Server-side validation derives the medal from the claimed `instructions` count using a per-level threshold table (`lightbot_level_thresholds()` in `lib.php`, mirrored from `Lightbot/src/lightbot/lightbot.model.map.js`). The gold threshold is treated as the per-level *minimum solvable* instruction count, so submissions below it are rejected outright (this blocks the `instructions: 1` → gold attack). Above that, a submission with too many `instructions` is downgraded to whatever the count actually deserves; solved rows above bronze are kept as completed with no medal.

This stops casual gradebook tampering (open devtools, paste a forged AJAX call). It does **not** stop a determined cheater who reads the public game source and submits a valid `(level, instructions)` pair within the legitimate range — the threshold check only proves the count is *plausible*, not that the student actually played. If that's a concern, do not use this plugin for high-stakes grading — treat scores as engagement signal, not assessment of independent work.
