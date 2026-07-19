# Licensing and third-party notices

This repository contains separately licensed components. The root `LICENSE`
file applies to the Moodle integration and the repository-authored build,
verification, and packaging tools, except where a file or directory identifies
a different license.

## Moodle integration and repository tooling

The Moodle activity module in `mod/lightbot/`, excluding its `game/`
subdirectory, and the repository-authored build, verification, and packaging
tools are licensed under the GNU General Public License, version 3 or any later
version (`GPL-3.0-or-later`). The complete GPL version 3 text is in `LICENSE`.

## Lightbot game

The upstream Lightbot source in `Lightbot/`, the tracked customization patch
in `patches/lightbot-moodle.patch`, and the generated game in
`mod/lightbot/game/` are based on Lightbot 1.3.5 by Laurent Haan and remain
available under the MIT License. The complete upstream MIT text is retained in:

- `Lightbot/LICENSE`
- `mod/lightbot/game/LICENSE`

The exact upstream repository and pinned base commit used for the generated
game are recorded in `lightbot-source.json`.

## Embedded dependencies and assets

The generated game contains MIT-licensed JavaScript, CSS, and icon components,
plus Apache-2.0-licensed Material Icons. Component versions, repository links,
and bundle locations are declared in `mod/lightbot/thirdpartylibs.xml`.
Complete distributed license texts and credits are retained in:

- `mod/lightbot/game/THIRD-PARTY-NOTICES.txt`
- `mod/lightbot/game/licenses/`

Those component-specific terms apply to their respective code and assets; the
root GPL license does not replace them.
