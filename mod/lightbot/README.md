# mod_lightbot

A Moodle activity module that embeds the Lightbot puzzle game and tracks each student's per-level completion and medal mastery.

## Features

- Embeds Lightbot in an iframe; receives `postMessage` events on level completion
- Persists best medal per (instance, user, level) in the Moodle DB
- Single grade item per activity; teacher chooses **completion %** or **mastery (gold) %** for the gradebook
- Sidebar widget on the student view shows both metrics; student toggles which is foregrounded (preference persisted)
- Teacher report: per-student × per-level medal grid + class summary by medal
- Privacy API (GDPR) provider declared
- Standard logging via `\mod_lightbot\event\level_completed`

## Install

1. Copy the `lightbot/` directory into your Moodle codebase at `mod/lightbot/`.
2. Visit *Site administration → Notifications* and complete the install.
3. Add a Lightbot activity to any course.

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

- **Completion** mode: `(levels with medal ≥ bronze) / 16 × grademax`
- **Mastery** mode:    `(levels with gold) / 16 × grademax`

Default grademax is 100; override per activity in the form.

## Webservice

`mod_lightbot_record_progress` accepts `{cmid, level, medal, instructions}`. Capability: `mod/lightbot:submit`. Only writes on improvement (mirrors the game's own behaviour). Returns aggregate `{completion, mastery, total, score, metric}` so the sidebar can refresh without a reload.

## Tamper resistance (read this)

Server-side validation derives the medal from the claimed `instructions` count using a per-level threshold table (`lightbot_level_thresholds()` in `lib.php`, mirrored from `Lightbot/src/lightbot/lightbot.model.map.js`). The gold threshold is treated as the per-level *minimum solvable* instruction count, so submissions below it are rejected outright (this blocks the `instructions: 1` → gold attack). Above that, a submission with too many `instructions` is downgraded to whatever the count actually deserves; rows below bronze are rejected.

This stops casual gradebook tampering (open devtools, paste a forged AJAX call). It does **not** stop a determined cheater who reads the public game source and submits a valid `(level, instructions)` pair within the legitimate range — the threshold check only proves the count is *plausible*, not that the student actually played. If that's a concern, do not use this plugin for high-stakes grading — treat scores as engagement signal, not assessment of independent work.
